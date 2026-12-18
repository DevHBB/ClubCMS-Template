<?php
/**
 * ClubCMS — Front Controller
 * Compatible XAMPP : toutes les URLs = index.php?route=xxx
 */
if (!defined('CC_ROOT'))    define('CC_ROOT', __DIR__);
if (!defined('CC_VERSION')) define('CC_VERSION', '3.9.35');

// ── Vérification config + BDD ────────────────────────────────
if (!file_exists(__DIR__ . '/config/config.php')) {
    header('Location: install.php'); exit;
}

// Charger la config — si la BDD plante, on redirige vers install
require_once __DIR__ . '/config/config.php';

// Test connexion BDD sans bloquer
try {
    Database::get();
} catch (Throwable $e) {
    // BDD inaccessible = installation incomplète ou mauvaise config
    // On redirige vers install.php pour reconfigurer
    header('Location: install.php?error=db'); exit;
}

// ── Classes ajoutées après l'installation (config.php n'est jamais remplacé par les mises à jour)
require_once __DIR__ . '/core/Migrator.php';
require_once __DIR__ . '/core/Theme.php';
require_once __DIR__ . '/core/Security.php';
require_once __DIR__ . '/core/Stats.php';
require_once __DIR__ . '/core/Seo.php';
require_once __DIR__ . '/core/Payments.php';
require_once __DIR__ . '/core/Scheduler.php';
require_once __DIR__ . '/core/Pwa.php';
require_once __DIR__ . '/core/Ical.php';
require_once __DIR__ . '/core/Notify.php';
require_once __DIR__ . '/core/OAuth.php';
require_once __DIR__ . '/core/Meta.php';
require_once __DIR__ . '/core/News.php';
require_once __DIR__ . '/core/Mailbox.php';
require_once __DIR__ . '/core/Mails.php';
require_once __DIR__ . '/core/BookingBlock.php';
require_once __DIR__ . '/core/SlotQuota.php';
require_once __DIR__ . '/core/Push.php';
require_once __DIR__ . '/core/Poll.php';
require_once __DIR__ . '/core/Invoice.php';
require_once __DIR__ . '/core/BlockRenderer.php';
require_once __DIR__ . '/core/CriteriaRenderer.php';
require_once __DIR__ . '/core/WhatsApp.php';
require_once __DIR__ . '/core/Popup.php';
require_once __DIR__ . '/core/Community.php';
require_once __DIR__ . '/core/Tombola.php';
require_once __DIR__ . '/core/Shop.php';
require_once __DIR__ . '/core/ActivityLog.php';
require_once __DIR__ . '/core/Perm.php';
Security::headers();
// ── Base à niveau automatiquement si schema.sql / migrations.php ont changé (mise à jour GitHub)
Migrator::autoRun();
Security::harden();

Auth::startSession();
// ── Basepath (sous-dossier XAMPP ou racine) ───────────────────
$BASE = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
define('CC_BASE', $BASE);

// ── Fonctions URL ─────────────────────────────────────────────
function u(string $path): string {
    $p = ltrim($path, '/');
    // Adresses courtes (/actualites) si activées dans Référencement Google (nécessite la réécriture d'URL)
    static $pretty = null;
    if ($pretty === null) { try { $pretty = Config::get('seo_pretty', '0') === '1'; } catch (Throwable $e) { $pretty = false; } }
    // (l'administration, l'espace bénévoles et l'API gardent la forme classique : leurs liens y ajoutent des paramètres)
    if ($pretty && !preg_match('~^(admin|benevole|api)(/|\?|$)~', $p)) return CC_BASE . '/' . (($p === '' || $p === 'home') ? '' : $p);
    if (empty($p) || $p === 'home') return CC_BASE . '/index.php?route=home';
    if (strpos($p, '?') !== false) {
        [$pp, $qs] = explode('?', $p, 2);
        return CC_BASE . '/index.php?route=' . $pp . '&' . $qs;
    }
    return CC_BASE . '/index.php?route=' . $p;
}

function asset(string $path): string {
    return CC_BASE . '/' . ltrim($path, '/');
}

// ── Route ─────────────────────────────────────────────────────
$route = trim($_GET['route'] ?? '', '/');
if ($route === '' || $route === 'index.php') $route = 'home';
// Fichiers pour les moteurs de recherche (générés automatiquement)
if ($route === 'robots.txt')  Seo::robots();
if ($route === 'sitemap.xml') Seo::sitemap();
if ($route === 'rss.xml')     Seo::rss();
// Application installable (PWA)
if ($route === 'manifest.webmanifest') Pwa::manifest();
if ($route === 'sw.js')                Pwa::serviceWorker();
if ($route === 'hors-ligne')           Pwa::offlinePage();
// Notifications des prestataires de paiement (sans jeton CSRF : rien n'y est cru, la commande est revérifiée auprès du prestataire)
if ($route === 'paiement-notification' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') Payments::webhook();
// Facebook / Instagram : vérification et notifications de Meta (signature vérifiée) + retour de connexion de la page
if ($route === 'meta-webhook') Meta::webhook();
// Tâches automatiques déclenchées par un cron de l'hébergeur (facultatif)
if ($route === 'taches-auto') Scheduler::cronEndpoint();
// Réponse à un sondage : jeton signé dans le formulaire (marche aussi dans une iframe sur un autre site, sans session)
if ($route === 'sondage-vote' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $pl = Poll::find((int)($_POST['poll'] ?? 0));
    $plCtx = in_array($_POST['ctx'] ?? '', ['page', 'block', 'embed'], true) ? $_POST['ctx'] : 'block';
    if (!$pl || $pl['status'] !== 'published') Helpers::json(['ok' => false, 'error' => 'Sondage introuvable.'], 404);
    $plR = Poll::vote($pl, $_POST);
    if (Helpers::isAjax()) {
        if (!$plR['ok']) Helpers::json(['ok' => false, 'error' => $plR['error'], 'q' => $plR['q'] ?? null]);
        Helpers::json(['ok' => true, 'html' => Poll::render($pl, $plCtx, $pl['thanks'] ?: 'Merci, votre réponse est enregistrée.', true)]);
    }
    $plUrl = u('/sondage/' . $pl['slug'] . ($plCtx === 'embed' ? '?embed=1&' : '?') . ($plR['ok'] ? 'merci=1' : 'err=' . rawurlencode((string)$plR['error'])));
    header('Location: ' . $plUrl); exit;
}
if (preg_match('/\.(css|js|png|jpg|jpeg|gif|ico|woff|woff2|svg|map|txt)$/i', $route)) {
    http_response_code(404); exit;
}

$segments = explode('/', $route);
$module   = $segments[0];
$action   = $segments[1] ?? 'index';
$param    = $segments[2] ?? null;

if ($module === 'install') { header('Location: install.php'); exit; }

// Jeton anti-CSRF obligatoire pour toute requête qui modifie des données
// (sauf le désabonnement « en un clic » envoyé par les messageries : le jeton secret du lien suffit)
if (!($module === 'newsletter' && $action === 'unsubscribe' && ($_POST['List-Unsubscribe'] ?? '') === 'One-Click' && preg_match('/^[a-f0-9]{16,128}$/', (string)($_GET['token'] ?? ''))))
    Security::csrfGuard($module);

// Journal d'activité : chaque formulaire envoyé est noté (qui, quoi, quand) — les connexions sont notées à part
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !in_array($module, ['login', 'connexion', 'register', 'inscription', 'meta-webhook', 'paiement-notification'], true)) {
    ActivityLog::begin($module === 'admin' ? 'admin' : 'site', $module === 'admin' ? ($segments[1] ?? 'dashboard') : ($module === 'contact' ? 'contact-site' : $module));
}

// Maintenance
if (Config::get('maintenance_mode') && !Auth::isSuperAdmin()) {
    http_response_code(503); include CC_ROOT . '/templates/maintenance.php'; exit;
}
// Connexion avec Google / Facebook / Discord / Microsoft
if (preg_match('~^connexion/(google|facebook|discord|microsoft)(/retour)?$~', $route, $om)) {
    if (!empty($om[2])) OAuth::callback($om[1]); else OAuth::start($om[1]);
}
if ($route === 'meta-retour') Meta::handleCallback();
// Abonnement agenda (lu par Google Agenda / iPhone / Outlook, sans session : clé personnelle dans le lien)
if ($route === 'planning/abonnement') Ical::feed();

function moduleEnabled(string $slug): bool {
    static $mods = null;
    if ($mods === null) {
        foreach (Database::all("SELECT slug,label,enabled,require_login FROM cc_modules") as $r)
            $mods[$r['slug']] = $r;
    }
    if (!isset($mods[$slug])) return true;
    if (!$mods[$slug]['enabled']) {
        // Module fermé au public : un administrateur qui le gère peut quand même le voir (aperçu avant ouverture)
        $perm = ['members' => 'users'][$slug] ?? $slug;
        if (Auth::check() && (Auth::isSuperAdmin() || (class_exists('Perm') && Perm::can($perm)))) {
            $GLOBALS['cc_closed_preview'] = ['slug' => $slug, 'label' => (string)($mods[$slug]['label'] ?? $slug)];
            return true;
        }
        http_response_code(404); include CC_ROOT.'/templates/404.php'; exit;
    }
    if ($mods[$slug]['require_login'] && !Auth::check()) { header('Location: '.u('/login')); exit; }
    return true;
}

// ── Routage ────────────────────────────────────────────────────
switch ($module) {
    case 'home':               include CC_ROOT.'/modules/home/controller.php'; break;
    case 'login':              include CC_ROOT.'/modules/auth/login.php'; break;
    case 'logout':
        // Déconnexion seulement depuis le site lui-même (un autre site ne peut pas déconnecter un membre à son insu)
        $sfs = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
        $refHost = parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST);
        if (in_array($sfs, ['same-origin', 'none'], true) || ($sfs === '' && ($refHost === null || $refHost === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)))) Auth::logout();
        header('Location: '.u('/')); exit;
    case 'register':           include CC_ROOT.'/modules/auth/register.php'; break;
    case 'verify-email':       include CC_ROOT.'/modules/auth/verify.php'; break;
    case 'forgot-password':
    case 'reset-password':     include CC_ROOT.'/modules/auth/password.php'; break;
    case 'membre':
    case 'profile':            Auth::require('member'); include CC_ROOT.'/modules/members/controller.php'; break;
    case 'document-licence':
        // Justificatif de licence : visible uniquement par son propriétaire et l'équipe (coach, admin)
        if (!Auth::check()) { header('Location: '.u('/login')); exit; }
        $lid = (int)($_GET['id'] ?? 0);
        if ($lid !== Auth::id() && !Perm::can('licences')) { http_response_code(403); include CC_ROOT.'/templates/403.php'; exit; }
        $lf  = (string)Database::scalar("SELECT license_file FROM cc_users WHERE id=?", [$lid]);
        $dir = realpath(CC_ROOT . '/assets/uploads/licenses');
        $fp  = $lf ? realpath(CC_ROOT . '/' . ltrim($lf, '/')) : false;
        if (!$fp || !$dir || !str_starts_with($fp, $dir . DIRECTORY_SEPARATOR) || !is_file($fp)) { http_response_code(404); include CC_ROOT.'/templates/404.php'; exit; }
        $mime = ['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','gif'=>'image/gif'][strtolower(pathinfo($fp, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="licence-' . $lid . '.' . pathinfo($fp, PATHINFO_EXTENSION) . '"');
        header('X-Robots-Tag: noindex'); header('Cache-Control: private, no-store');
        readfile($fp); exit;
    case 'verifier-carte':     include CC_ROOT.'/modules/members/verify_card.php'; break;
    case 'actualites':
    case 'articles':           include CC_ROOT.'/modules/articles/controller.php'; break;
    case 'forum':              moduleEnabled('forum');   include CC_ROOT.'/modules/forum/controller.php'; break;
    case 'boutique':
    case 'shop':               moduleEnabled('shop');    include CC_ROOT.'/modules/shop/controller.php'; break;
    case 'galerie':
    case 'gallery':            moduleEnabled('gallery'); include CC_ROOT.'/modules/gallery/controller.php'; break;
    case 'videos':
    case 'video':              include CC_ROOT.'/modules/videos/controller.php'; break;
    case 'resultats':
    case 'results':            include CC_ROOT.'/modules/results/controller.php'; break;
    case 'contact':            include CC_ROOT.'/modules/contact/controller.php'; break;
    case 'tombola':            include CC_ROOT.'/modules/tombola/controller.php'; break;
    case 'sondage':
    case 'sondages':           moduleEnabled('polls'); include CC_ROOT.'/modules/polls/controller.php'; break;
    case 'planning':
    case 'agenda':             moduleEnabled('planning');include CC_ROOT.'/modules/planning/controller.php'; break;
    case 'benevole':           include CC_ROOT.'/modules/benevole/controller.php'; break;
    case 'admin':
        if (!Auth::check())          { header('Location: '.u('/login')); exit; }
        if (!Perm::anyAccess())      { http_response_code(403); include CC_ROOT.'/templates/403.php'; exit; }
        include CC_ROOT.'/admin/controller.php'; break;
    case 'api':
        header('Content-Type: application/json');
        include CC_ROOT.'/modules/api/router.php'; break;
    case 'newsletter':
        if ($action === 'unsubscribe') {
            $token = Helpers::sanitize($_GET['token'] ?? '');
            if ($token) Database::run("UPDATE cc_newsletter_subscribers SET active=0 WHERE token=?", [$token]);
            // Désabonnement « en un clic » depuis la messagerie (Gmail, iCloud…) : réponse vide
            if ($_SERVER['REQUEST_METHOD'] === 'POST') { http_response_code(200); exit; }
            $pageTitle = 'Désabonnement'; ob_start();
            echo '<div style="text-align:center;padding:5rem 2rem"><h1 style="font-family:var(--font-heading)">Désabonnement effectué</h1><a href="'.u('/').'">← Accueil</a></div>';
            $content = ob_get_clean(); include CC_ROOT.'/templates/layout.php';
        }
        break;
    case 'mentions-legales': case 'confidentialite': case 'cgu':
    case 'cgv': case 'reglement': case 'cookies':
        $lkey = str_replace('-','_',$module);
        $lt   = ['mentions_legales'=>'Mentions légales','confidentialite'=>'Politique de confidentialité','cgu'=>'CGU','cgv'=>'CGV','reglement'=>'Règlement intérieur','cookies'=>'Politique de cookies'];
        $pageTitle = ($lt[$lkey]??$module).' — '.Config::get('club_name');
        ob_start();
        echo '<div class="container" style="padding:3rem 1.5rem;max-width:860px">';
        echo '<h1 style="font-family:var(--font-heading);font-size:2.5rem;letter-spacing:.06em;margin-bottom:2rem">'.Helpers::e($lt[$lkey]??$module).'</h1>';
        $lc = Config::get('legal_'.$lkey,'');
        echo $lc ? '<div style="line-height:1.85">'.$lc.'</div>' : '<p style="color:var(--color-muted)">Page en cours de rédaction.</p>';
        echo '</div>';
        $content=ob_get_clean(); include CC_ROOT.'/templates/layout.php';
        break;
    default:
        if (!class_exists('BlockRenderer')) require_once CC_ROOT . '/core/BlockRenderer.php';
require_once CC_ROOT . '/core/CriteriaRenderer.php';
        $article = Database::one("SELECT * FROM cc_articles WHERE slug=? AND (published=1 OR ?=1)", [$route, (Perm::can('articles') || Perm::can('pages'))?1:0]);
        if ($article) {
            if (!$article['published'] && !(Perm::can('articles') || Perm::can('pages'))) { http_response_code(404); include CC_ROOT.'/templates/404.php'; break; }
            // Gestion accès : public / teaser (visible mais message) / members (redirect)
            $access = $article['access_mode'] ?? ($article['require_login'] ? 'members' : 'public');
            if ($access === 'members' && !Auth::check()) {
                header('Location: '.u('/login')); exit;
            }
            $showAccessTeaser = ($access === 'teaser' && !Auth::check());
            Seo::$page = $article + ['seo' => json_decode((string)Config::get('page_' . $article['id'] . '_seo', '{}'), true) ?: []];
            $pageTitle = Helpers::e($article['title']).' — '.Config::get('club_name');
            // En-tête des pages créées : auto (bannière si image) / banner / simple / none
            $isPage = $article['type'] === 'page';
            $hdr = $isPage ? Config::get('page_'.$article['id'].'_header', 'auto') : 'article';
            if ($hdr === 'auto') $hdr = $article['cover'] ? 'banner' : 'simple';
            if ($hdr === 'banner' && !$article['cover']) $hdr = 'banner-plain';
            ob_start(); ?>
<?php if ($isPage && str_starts_with($hdr, 'banner')): ?>
<style>
.cc-phead{position:relative;isolation:isolate;display:flex;align-items:flex-end;min-height:clamp(260px,42vh,440px);padding:clamp(2rem,5vw,3.5rem) 0;color:#fff;background:var(--ink,#0b1520) center/cover no-repeat;overflow:hidden}
.cc-phead::before{content:"";position:absolute;inset:0;z-index:-1;background:linear-gradient(180deg,rgba(0,0,0,.25),rgba(0,0,0,.15) 35%,rgba(0,0,0,.78))}
.cc-phead.plain{background:radial-gradient(60% 120% at 90% 0%,color-mix(in srgb,var(--accent,var(--color-primary)) 60%,transparent),transparent 70%),var(--ink,#0b1520)}
.cc-phead.plain::before{background:repeating-linear-gradient(-55deg,transparent 0 22px,rgba(255,255,255,.05) 22px 24px)}
.cc-phead .container{width:100%;max-width:1100px}
.cc-phead h1{margin:0;font-family:var(--font-heading);font-size:clamp(2.3rem,6vw,4.6rem);line-height:.95;text-transform:uppercase;letter-spacing:.02em;text-shadow:0 3px 20px rgba(0,0,0,.4)}
.cc-phead h1::before{content:"";display:block;width:64px;height:5px;border-radius:3px;background:var(--accent,var(--color-primary));margin-bottom:1rem}
.cc-phead p{margin:.8rem 0 0;max-width:640px;font-size:clamp(1rem,1.6vw,1.2rem);color:rgba(255,255,255,.85)}
</style>
<section class="cc-phead<?=$hdr === 'banner-plain' ? ' plain' : ''?>"<?=$hdr === 'banner' ? ' style="background-image:url(\''.Helpers::e(asset($article['cover'])).'\')"' : ''?>>
  <div class="container"><h1><?=Helpers::e($article['title'])?></h1><?php if ($article['excerpt']): ?><p><?=Helpers::e($article['excerpt'])?></p><?php endif; ?></div>
</section>
<?php endif; ?>
<div class="container" style="padding:3rem 1.5rem;max-width:860px">
  <?php if(!$article['published']&&(Perm::can('articles') || Perm::can('pages'))):?><div style="background:#fef3c7;border:1px solid #fde68a;border-radius:8px;padding:.75rem 1rem;margin-bottom:1.5rem;font-size:.875rem;color:#92400e"><strong>Non publié</strong> — visible admins seulement. <a href="<?=u('/admin/articles?edit='.$article['id'])?>">Modifier</a></div><?php endif;?>
  <?php if($isPage && $hdr === 'simple' && $article['cover']):?><img src="<?=asset($article['cover'])?>" alt="<?=Helpers::e($article['title'])?>" style="width:100%;max-height:420px;object-fit:cover;border-radius:12px;margin-bottom:2rem"><?php endif;?>
  <?php if($article['type']==='article'&&$article['cover']):?><img src="<?=asset($article['cover'])?>" alt="<?=Helpers::e($article['title'])?>" style="width:100%;max-height:420px;object-fit:cover;border-radius:12px;margin-bottom:2rem"><?php endif;?>
  <?php if($article['type']==='article'):?><div style="color:var(--color-muted);font-size:.875rem;margin-bottom:.5rem"><?=Helpers::dateFormat($article['created_at'])?></div><?php endif;?>
  <?php if(!$isPage || $hdr === 'simple'):?>
  <h1 style="font-family:var(--font-heading);font-size:clamp(1.8rem,4vw,3rem);letter-spacing:.05em;margin-bottom:<?=$isPage && $article['excerpt'] ? '.5rem' : '1.75rem'?>;line-height:1.1"><?=Helpers::e($article['title'])?></h1>
  <?php if($isPage && $article['excerpt']):?><p style="color:var(--color-muted);font-size:1.1rem;margin:0 0 1.75rem"><?=Helpers::e($article['excerpt'])?></p><?php endif;?>
  <?php endif;?>
  <?php if ($showAccessTeaser ?? false): ?>
  <div style="background:#fef3c7;border:2px solid #fde68a;border-radius:14px;padding:2rem 2.5rem;text-align:center;margin:2rem 0">
    <div style="margin-bottom:.75rem;color:#b45309"><?=Theme::icon('lock',34)?></div>
    <h3 style="font-family:var(--font-heading);font-size:1.4rem;margin-bottom:.5rem;color:#92400e">
      <?=Helpers::e($article['access_message'] ?: 'Contenu réservé aux membres')?>
    </h3>
    <p style="color:#b45309;margin-bottom:1.5rem;font-size:.95rem">Pour accéder à cette partie du site, merci de vous connecter.</p>
    <a href="<?=u('/login?return=' . rawurlencode('/' . ltrim($_GET['route'] ?? '', '/')))?>" class="btn btn-primary" style="font-size:1rem;padding:.75rem 2rem">Se connecter</a>
    <?php if (Helpers::registerOpen()): ?><a href="<?=u('/register')?>" style="display:block;margin-top:.75rem;font-size:.875rem;color:#b45309">Pas encore membre ? S'inscrire →</a><?php endif; ?>
  </div>
  <?php else: ?>
  <div><?=BlockRenderer::render($article['content'])?></div>
  <?php endif; ?>
  <div style="margin-top:2rem;padding-top:1.5rem;border-top:1px solid var(--color-border)">
    <a href="<?=u($article['type']==='article'?'/actualites':'/')?>" style="color:var(--color-muted);font-size:.875rem">← <?=$article['type']==='article'?'Toutes les actualités':'Accueil'?></a>
  </div>
</div>
            <?php
            $content=ob_get_clean(); include CC_ROOT.'/templates/layout.php';
        } else {
            http_response_code(404); include CC_ROOT.'/templates/404.php';
        }
}
