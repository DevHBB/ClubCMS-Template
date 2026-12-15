<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — « L'essentiel » : les réglages importants du site sur une seule page, enregistrés automatiquement
 */
Auth::require('admin');

// Réglages Oui/Non autorisés sur cette page (clé => valeur par défaut)
$essToggles = ['allow_register' => '1', 'gallery_submit_on' => '1', 'booking_auto' => '1', 'home_news_on' => '1', 'community_enabled' => '1'];
foreach (Notify::DEFAULTS as $k => $d) $essToggles['notif_' . $k] = $d;

// ── Enregistrement automatique (un réglage à la fois) ──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ess_key'])) {
    $k = (string)$_POST['ess_key'];
    $v = (string)($_POST['ess_val'] ?? '');
    if (isset($essToggles[$k])) {
        $v = $v === '1' ? '1' : '0';
        if ($k === 'booking_auto') Config::set('booking_mode', $v === '1' ? 'auto' : 'manual', 'planning');
        else Config::set($k, $v, str_starts_with($k, 'notif_') ? 'notify' : ($k === 'allow_register' ? 'auth' : ($k === 'home_news_on' ? 'social' : ($k === 'community_enabled' ? 'community' : 'gallery'))));
        Helpers::json(['ok' => true]);
    }
    if ($k === 'register_mode' && in_array($v, ['instant', 'email', 'admin'], true)) {
        Config::set('register_mode', $v, 'auth');
        Config::set('email_verification', $v === 'email' ? '1' : '0', 'auth');
        Helpers::json(['ok' => true]);
    }
    if ($k === 'notify_emails') {
        $ok = []; $bad = [];
        foreach (preg_split('/[\s,;]+/', $v) as $e) { $e = strtolower(trim($e)); if ($e === '') continue; if (filter_var($e, FILTER_VALIDATE_EMAIL)) $ok[] = $e; else $bad[] = $e; }
        if ($bad) Helpers::json(['ok' => false, 'error' => 'Adresse incorrecte : ' . implode(', ', $bad)], 400);
        Config::set('notify_emails', implode(', ', array_unique($ok)), 'notify');
        Helpers::json(['ok' => true, 'value' => implode(', ', array_unique($ok))]);
    }
    if (preg_match('/^oauth_(google|facebook|discord|microsoft)_on$/', $k)) {
        Config::set($k, $v === '1' ? '1' : '0', 'oauth');
        Helpers::json(['ok' => true]);
    }
    Helpers::json(['ok' => false, 'error' => 'Réglage inconnu'], 400);
}

// ── Clés de connexion Google / Facebook / Discord / Microsoft ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['oauth_save']) && isset(OAuth::PROVIDERS[$_POST['oauth_save']])) {
    $p = (string)$_POST['oauth_save'];
    $id = preg_replace('/[^A-Za-z0-9._\-]/', '', trim((string)($_POST['client_id'] ?? '')));
    $sec = trim((string)($_POST['client_secret'] ?? ''));
    Config::set('oauth_' . $p . '_id', $id, 'oauth');
    if ($sec !== '') Config::set('oauth_' . $p . '_secret', preg_replace('/[^A-Za-z0-9._~\-]/', '', $sec), 'oauth');
    if ($id === '') Config::set('oauth_' . $p . '_secret', '', 'oauth');
    Config::set('oauth_' . $p . '_on', '1', 'oauth');
    adminFlash('success', 'Connexion avec ' . OAuth::PROVIDERS[$p]['label'] . (OAuth::configured($p) ? ' activée.' : ' désactivée.'));
    Helpers::redirect(u('/admin/essentiel') . '#connexions');
}

$tog = function (string $key, string $title, string $help = '') use ($essToggles) {
    $on = $key === 'booking_auto' ? Config::get('booking_mode', 'auto') !== 'manual' : Config::get($key, $essToggles[$key] ?? '1') === '1';
    $id = 'ess-' . preg_replace('/[^a-z_]/', '', $key); ?>
    <label class="ess-row" for="<?=$id?>">
      <span class="ess-t"><b><?=$title?></b><?php if ($help): ?><span><?=$help?></span><?php endif; ?></span>
      <span class="ess-yn" data-yes="Oui" data-no="Non"><?=$on ? 'Oui' : 'Non'?></span>
      <input type="checkbox" class="ess-sw" id="<?=$id?>" data-key="<?=Helpers::e($key)?>" <?=$on ? 'checked' : ''?>>
    </label>
<?php };
$mode = Auth::registerMode();
$notifyEmails = (string)Config::get('notify_emails', '') ?: (string)Config::get('club_email', '');
$pendingUsers = (int)Database::scalar("SELECT COUNT(*) FROM cc_users WHERE status='pending' AND email_verified=1");

$pageTitle = "L'essentiel";
ob_start(); ?>
<div class="page-head">
  <div>
    <h1>L'essentiel</h1>
    <p class="ess-sub">Les réglages importants du site, au même endroit. Chaque changement est enregistré tout de suite.</p>
  </div>
  <span class="ess-saved" id="ess-saved" aria-live="polite"><?=Theme::icon('check', 15)?><span>Enregistré</span></span>
</div>
<?=class_exists('Push') ? Push::widget('admin') : ''?>

<div class="ess-card">
  <div class="ess-h"><span class="ess-ic"><?=Theme::icon('users', 22)?></span><div><h2>Inscriptions</h2><p>Qui peut créer un compte, et comment il est activé.</p></div></div>
  <?php $tog('allow_register', 'Les visiteurs peuvent créer un compte', 'Si c\'est sur « Non », le bouton « S\'inscrire » disparaît de tout le site.'); ?>
  <?php $tog('community_enabled', 'Les membres peuvent se voir et s\'écrire', 'Liste des membres du club et messages (privés et discussion du club) dans leur espace. Chacun peut se rendre invisible dans son profil.'); ?>
  <div class="ess-q">Quand quelqu'un s'inscrit, son compte est activé…</div>
  <div class="ess-choices" role="radiogroup">
    <?php foreach (['instant' => ['Tout de suite', 'La personne peut se connecter immédiatement.'],
                    'email' => ['Après avoir confirmé son email', 'Elle clique sur le lien reçu par email. Conseillé.'],
                    'admin' => ['Quand je l\'accepte', 'Vous validez chaque compte dans « Membres ».']] as $mk => [$mt, $md]): ?>
    <label class="ess-choice">
      <input type="radio" name="register_mode" value="<?=$mk?>" <?=$mode === $mk ? 'checked' : ''?>>
      <span class="ess-dot"></span><b><?=$mt?></b><span><?=$md?></span>
    </label>
    <?php endforeach; ?>
  </div>
  <?php if ($pendingUsers): ?><p class="ess-note"><?=Theme::icon('bell', 16)?> <?=$pendingUsers?> compte<?=$pendingUsers > 1 ? 's attendent' : ' attend'?> votre validation. <a href="<?=u('/admin/users?status=pending')?>">Les voir</a></p><?php endif; ?>
  <?php $tog('notif_admin_register', 'Me prévenir par email à chaque inscription', 'Envoyé à l\'adresse indiquée en bas de cette page.'); ?>
  <?php $tog('notif_member_welcome', 'Envoyer un email de bienvenue au nouveau membre', 'Le lien de confirmation, lui, est toujours envoyé quand il est nécessaire.'); ?>

  <div class="ess-row ess-row-col" id="connexions">
    <span class="ess-t"><b>Se connecter avec un autre compte</b><span>Bouton « Continuer avec… » sur les pages de connexion et d'inscription. Touchez un nom pour le régler.</span></span>
    <div class="ess-chips">
      <?php foreach (OAuth::PROVIDERS as $pk => $pc): $cf = OAuth::configured($pk); $on = OAuth::enabled($pk); ?>
      <button type="button" class="ess-chip" data-oauth="<?=$pk?>"><?=OAuth::logo($pk, 18)?><span><?=Helpers::e($pc['label'])?></span>
        <em class="<?=$on ? 'ok' : ($cf ? 'off' : 'todo')?>"><?=$on ? 'Actif' : ($cf ? 'Coupé' : 'À configurer')?></em></button>
      <?php endforeach; ?>
    </div>
    <?php foreach (OAuth::PROVIDERS as $pk => $pc): $cf = OAuth::configured($pk); ?>
    <div class="ess-oauth" id="oauth-<?=$pk?>" hidden>
      <h3><?=OAuth::logo($pk, 20)?> Connexion avec <?=Helpers::e($pc['label'])?></h3>
      <ol class="ess-steps">
        <?php if ($pk === 'google'): ?>
          <li>Ouvrez <a href="<?=$pc['console']?>" target="_blank" rel="noopener">Google Cloud › Identifiants</a> (avec le compte Google du club) et créez un projet si on vous le demande.</li>
          <li>Cliquez sur <b>Créer des identifiants › ID client OAuth</b>, type <b>Application Web</b>. Si Google le demande, configurez d'abord l'« écran de consentement » (Externe, nom du club, email).</li>
        <?php elseif ($pk === 'facebook'): ?>
          <li>Ouvrez <a href="<?=$pc['console']?>" target="_blank" rel="noopener">Meta for Developers › Mes applis</a> et cliquez sur <b>Créer une appli</b>, cas d'usage <b>« Authentifier et demander des données aux utilisateurs avec Facebook Login »</b>.</li>
          <li>Dans <b>Facebook Login › Paramètres</b>, ajoutez l'adresse ci-dessous dans <b>URI de redirection OAuth valides</b>. Récupérez l'<b>ID</b> et la <b>clé secrète</b> dans <b>Paramètres › Général</b>, puis passez l'appli en mode <b>Live</b>.</li>
        <?php elseif ($pk === 'discord'): ?>
          <li>Ouvrez le <a href="<?=$pc['console']?>" target="_blank" rel="noopener">portail développeur Discord</a> et cliquez sur <b>New Application</b> (nom du club).</li>
          <li>Dans <b>OAuth2</b>, ajoutez l'adresse ci-dessous dans <b>Redirects</b>, puis copiez le <b>Client ID</b> et le <b>Client Secret</b> (bouton Reset Secret).</li>
        <?php else: ?>
          <li>Ouvrez le <a href="<?=$pc['console']?>" target="_blank" rel="noopener">portail Azure › Inscriptions d'applications</a> et cliquez sur <b>Nouvelle inscription</b>, « Comptes dans un annuaire organisationnel et comptes Microsoft personnels ».</li>
          <li>Type <b>Web</b> avec l'adresse ci-dessous, puis créez un <b>secret client</b> dans « Certificats et secrets ». Microsoft sert surtout aux membres qui relient leur compte depuis leur profil.</li>
        <?php endif; ?>
        <li>Adresse de retour à copier : <code class="ess-copy"><?=Helpers::e(OAuth::redirectUri($pk))?></code></li>
        <li>Collez les deux codes ici :</li>
      </ol>
      <form method="post" class="ess-oform" autocomplete="off">
        <?=Auth::csrfField()?>
        <input type="hidden" name="oauth_save" value="<?=$pk?>">
        <label>Identifiant (Client ID)<input type="text" name="client_id" value="<?=Helpers::e(Config::get('oauth_' . $pk . '_id', ''))?>"></label>
        <label>Code secret (Client Secret)<input type="password" name="client_secret" autocomplete="new-password" placeholder="<?=$cf ? '•••••••• (inchangé si vide)' : ''?>"></label>
        <div class="ess-oact">
          <?php if ($cf): ?><label class="ess-inline"><input type="checkbox" class="ess-sw ess-sw-sm" data-key="oauth_<?=$pk?>_on" <?=OAuth::enabled($pk) ? 'checked' : ''?>> Bouton affiché sur le site</label><?php endif; ?>
          <button type="submit" class="btn btn-primary">Enregistrer</button>
        </div>
      </form>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="ess-grid">
  <div class="ess-card">
    <div class="ess-h"><span class="ess-ic"><?=Theme::icon('calendar', 22)?></span><div><h2>Réservations</h2><p>Roulages et entraînements.</p></div></div>
    <?php $tog('booking_auto', 'Accepter les réservations automatiquement', 'Sur « Non », un responsable valide chaque demande dans Planning.'); ?>
    <?php $tog('notif_member_booking', 'Email de confirmation au pilote', 'Confirmation, liste d\'attente, validation ou annulation.'); ?>
    <?php $tog('notif_admin_booking_pending', 'Me prévenir quand une réservation attend ma validation', 'Email + notification sur votre téléphone (si activée en haut de cette page).'); ?>
    <?php $tog('notif_admin_booking', 'Me prévenir à chaque réservation'); ?>
  </div>
  <div class="ess-card">
    <div class="ess-h"><span class="ess-ic"><?=Theme::icon('cart', 22)?></span><div><h2>Boutique</h2><p>Maillots et commandes.</p></div></div>
    <?php $tog('notif_member_order', 'Email de confirmation à l\'acheteur', 'Récapitulatif de commande et confirmation de paiement.'); ?>
    <?php $tog('notif_admin_order', 'Me prévenir à chaque commande'); ?>
    <?php $tog('notif_admin_paid', 'Me prévenir quand une commande est payée en ligne'); ?>
    <?php $tog('notif_admin_stock', 'Me prévenir quand un article ou une taille est presque épuisé'); ?>
    <?php if (Auth::isSuperAdmin()): ?><a class="ess-more" href="<?=u('/admin/config?tab=payments')?>">Moyens de paiement (HelloAsso, Stripe, PayPal) <?=Theme::icon('arrow', 15)?></a><?php endif; ?>
  </div>
</div>

<div class="ess-grid">
  <div class="ess-card">
    <div class="ess-h"><span class="ess-ic"><?=Theme::icon('image', 22)?></span><div><h2>Photos et messages</h2></div></div>
    <?php $tog('gallery_submit_on', 'Les membres peuvent proposer des photos', 'Rien n\'est publié sans votre accord.'); ?>
    <?php $tog('notif_admin_gallery', 'Me prévenir d\'une nouvelle proposition de photos'); ?>
    <?php $tog('notif_admin_contact', 'Me prévenir d\'un nouveau message de contact'); ?>
    <?php $tog('notif_admin_whatsapp', 'Me prévenir d\'un nouveau message WhatsApp', 'Si les messages WhatsApp arrivent dans l\'administration. Une alerte par conversation toutes les 5 minutes au plus.'); ?>
    <?php $tog('notif_admin_mailbox', 'Notification à chaque nouvel email de la boîte du club', 'Sur votre téléphone seulement (les emails sont déjà dans la boîte). Vérifié toutes les 5 minutes quand l\'administration est ouverte, et à chaque passage des tâches automatiques.'); ?>
    <?php $tog('home_news_on', 'Afficher les news sur l\'accueil', 'Les petites nouvelles publiées depuis « Réseaux sociaux ».'); ?>
  </div>
  <div class="ess-card">
    <div class="ess-h"><span class="ess-ic"><?=Theme::icon('mail', 22)?></span><div><h2>Emails</h2></div></div>
    <?php $rt = Mailer::route(); ?><p class="ess-help"><?=Theme::icon('info', 16)?> <span>Les alertes « Me prévenir » arrivent à <b><?=Helpers::e($notifyEmails ?: 'aucune adresse')?></b>. Les emails du site partent <?=$rt !== '' ? 'par ' . Helpers::e($rt) : '<b>pas du tout</b> (rien de réglé)'?>.</span></p>
    <?php if (Auth::isSuperAdmin()): ?><a class="ess-more" href="<?=u('/admin/config?tab=email')?>">Régler les emails (boîte mail, envoi, alertes) <?=Theme::icon('arrow', 15)?></a>
    <a class="ess-more" href="<?=u('/admin/config?tab=automation')?>">Rappels automatiques et sauvegardes <?=Theme::icon('arrow', 15)?></a><?php endif; ?>
  </div>
</div>

<style>
.ess-sub{margin:.25rem 0 0;color:#64748b}
.ess-saved{position:fixed;right:20px;bottom:20px;z-index:50;display:inline-flex;align-items:center;gap:.4rem;background:#166534;color:#fff;font-weight:700;font-size:.9rem;border-radius:999px;padding:.6rem 1.1rem;box-shadow:0 10px 30px rgba(0,0,0,.2);opacity:0;transform:translateY(10px);transition:.25s;pointer-events:none}
.ess-saved.show{opacity:1;transform:none}.ess-saved.err{background:#b91c1c}
.ess-card{background:#fff;border:1px solid #e5e9f0;border-radius:20px;padding:1.3rem 1.4rem;margin-bottom:1.1rem}
.ess-grid{display:grid;grid-template-columns:1fr 1fr;gap:1.1rem}.ess-grid .ess-card{margin-bottom:1.1rem}
.ess-h{display:flex;align-items:center;gap:.9rem;margin-bottom:.6rem}
.ess-ic{width:46px;height:46px;border-radius:14px;background:color-mix(in srgb,var(--accent) 12%,#fff);color:var(--accent);display:grid;place-items:center;flex:none}
.ess-h h2{font-size:1.2rem;margin:0}.ess-h p{margin:.1rem 0 0;color:#64748b;font-size:.9rem}
.ess-row{display:flex;align-items:center;gap:1rem;padding:.85rem 0;border-top:1px solid #f1f4f8;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:400;margin:0}
.ess-row-col{flex-direction:column;align-items:stretch;cursor:default}
.ess-t{flex:1;display:flex;flex-direction:column}.ess-t b{font-size:1rem;color:#0f172a}.ess-t span{color:#64748b;font-size:.86rem;margin-top:.1rem}
.ess-yn{font-weight:700;font-size:.85rem;color:#16a34a;min-width:28px;text-align:right}.ess-yn.off{color:#94a3b8}
.ess-sw{appearance:none;-webkit-appearance:none;width:58px;height:32px;border-radius:999px;background:#cbd5e1;position:relative;flex:none;cursor:pointer;transition:background .2s;margin:0}
.ess-sw:after{content:"";position:absolute;top:4px;left:4px;width:24px;height:24px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:left .2s}
.ess-sw:checked{background:#16a34a}.ess-sw:checked:after{left:30px}
.ess-sw:focus-visible{outline:3px solid color-mix(in srgb,var(--accent) 45%,transparent);outline-offset:2px}
.ess-sw-sm{width:44px;height:24px}.ess-sw-sm:after{width:18px;height:18px;top:3px;left:3px}.ess-sw-sm:checked:after{left:23px}
.ess-q{font-weight:700;font-size:1rem;margin:.6rem 0 .6rem;padding-top:.85rem;border-top:1px solid #f1f4f8}
.ess-choices{display:grid;grid-template-columns:repeat(3,1fr);gap:.6rem;margin-bottom:.6rem}
.ess-choice{position:relative;border:2px solid #e2e8f0;border-radius:16px;padding:.85rem 2.2rem .8rem .9rem;cursor:pointer;display:flex;flex-direction:column;gap:.2rem;text-transform:none;letter-spacing:normal;font-weight:400;margin:0;transition:border-color .15s,background .15s}
.ess-choice b{font-size:.97rem;color:#0f172a}.ess-choice>span:last-child{font-size:.84rem;color:#64748b;line-height:1.4}
.ess-choice input{position:absolute;opacity:0}
.ess-dot{position:absolute;top:.8rem;right:.8rem;width:20px;height:20px;border-radius:50%;border:2px solid #cbd5e1}
.ess-choice:has(input:checked){border-color:var(--accent);background:color-mix(in srgb,var(--accent) 6%,#fff)}
.ess-choice:has(input:checked) .ess-dot{border-color:var(--accent);background:radial-gradient(var(--accent) 45%,transparent 50%)}
.ess-choice:has(input:focus-visible){outline:3px solid color-mix(in srgb,var(--accent) 45%,transparent)}
.ess-note{display:flex;align-items:center;gap:.4rem;background:#fff7ed;color:#9a3412;border-radius:12px;padding:.6rem .8rem;font-size:.9rem;margin:.2rem 0 .4rem}
.ess-note a{font-weight:700;color:inherit}
.ess-chips{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.7rem}
.ess-chip{display:flex;align-items:center;gap:.5rem;border:1.5px solid #e2e8f0;background:#fff;border-radius:12px;padding:.55rem .75rem;font:inherit;font-weight:600;font-size:.92rem;cursor:pointer;color:#0f172a}
.ess-chip:hover,.ess-chip.open{border-color:var(--accent)}
.ess-chip svg{border-radius:4px}
.ess-chip[data-oauth=facebook] svg,.ess-chip[data-oauth=discord] svg{background:#1877f2;padding:2px}.ess-chip[data-oauth=discord] svg{background:#5865f2}
.ess-chip em{font-style:normal;font-size:.72rem;font-weight:700;border-radius:999px;padding:.15rem .5rem}
.ess-chip em.ok{background:#dcfce7;color:#166534}.ess-chip em.todo{background:#f1f5f9;color:#64748b}.ess-chip em.off{background:#fef3c7;color:#92400e}
.ess-oauth{margin-top:.9rem;border:1.5px solid #e2e8f0;border-radius:16px;padding:1rem 1.1rem;background:#fafbfc}
.ess-oauth h3{display:flex;align-items:center;gap:.5rem;margin:0 0 .6rem;font-size:1.02rem}
.ess-oauth h3 svg{border-radius:4px}
.ess-steps{margin:0 0 .8rem;padding-left:1.2rem;font-size:.9rem;line-height:1.55;color:#334155}.ess-steps li{margin-bottom:.35rem}
.ess-copy{display:inline-block;background:#fff;border:1px dashed #cbd5e1;border-radius:8px;padding:.15rem .45rem;font-size:.8rem;word-break:break-all;cursor:copy}
.ess-oform{display:grid;grid-template-columns:1fr 1fr;gap:.7rem}
.ess-oform>label{display:flex;flex-direction:column;gap:.25rem;font-size:.82rem;font-weight:600;color:#475569;text-transform:none;letter-spacing:normal}
.ess-oform input[type=text],.ess-oform input[type=password]{font:inherit;font-size:.95rem;padding:.6rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px}
.ess-oact{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between;gap:.8rem;flex-wrap:wrap}
.ess-inline{display:flex;align-items:center;gap:.5rem;font-size:.9rem;text-transform:none;letter-spacing:normal;font-weight:500;margin:0}
.ess-mail{width:100%;font:inherit;font-size:1rem;padding:.75rem .9rem;border:1.5px solid #e2e8f0;border-radius:12px}
.ess-mail:focus{border-color:var(--accent);outline:none}
.ess-help{display:flex;gap:.45rem;align-items:flex-start;background:#f8fafc;border-radius:12px;padding:.6rem .75rem;font-size:.85rem;color:#475569;margin:.6rem 0 .3rem}
.ess-help svg{color:#3b82f6;margin-top:.1rem}
.ess-more{display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.7rem 0 .1rem;border-top:1px solid #f1f4f8;margin-top:.6rem;font-weight:600;font-size:.9rem;color:var(--accent-hi,var(--accent));text-decoration:none}
@media (max-width:900px){.ess-grid,.ess-choices,.ess-oform{grid-template-columns:1fr}}
</style>
<script>
(function(){
  var saved=document.getElementById('ess-saved'),tm;
  function flash(ok,msg){saved.classList.toggle('err',!ok);saved.querySelector('span').textContent=ok?'Enregistré':(msg||'Erreur, réessayez');saved.classList.add('show');clearTimeout(tm);tm=setTimeout(function(){saved.classList.remove('show')},ok?1600:4000);}
  function save(key,val,cb){
    var fd=new FormData();fd.append('ess_key',key);fd.append('ess_val',val);
    fetch(location.href,{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json()}).then(function(j){flash(!!j.ok,j.error);cb&&cb(j)}).catch(function(){flash(false)});
  }
  document.querySelectorAll('.ess-sw').forEach(function(sw){
    sw.addEventListener('change',function(){
      var yn=sw.closest('.ess-row')&&sw.closest('.ess-row').querySelector('.ess-yn');
      if(yn){yn.textContent=sw.checked?'Oui':'Non';yn.classList.toggle('off',!sw.checked)}
      save(sw.dataset.key,sw.checked?'1':'0',function(j){if(!j.ok){sw.checked=!sw.checked;if(yn){yn.textContent=sw.checked?'Oui':'Non';yn.classList.toggle('off',!sw.checked)}}});
    });
  });
  document.querySelectorAll('.ess-yn').forEach(function(y){y.classList.toggle('off',y.textContent.trim()==='Non')});
  document.querySelectorAll('input[name=register_mode]').forEach(function(r){r.addEventListener('change',function(){save('register_mode',r.value)})});

  document.querySelectorAll('.ess-chip').forEach(function(c){c.addEventListener('click',function(){
    var box=document.getElementById('oauth-'+c.dataset.oauth),open=box.hidden;
    document.querySelectorAll('.ess-oauth').forEach(function(b){b.hidden=true});document.querySelectorAll('.ess-chip').forEach(function(x){x.classList.remove('open')});
    box.hidden=!open;c.classList.toggle('open',open);
  })});
  document.querySelectorAll('.ess-copy').forEach(function(c){c.addEventListener('click',function(){
    var t=c.textContent;(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){flash(true);saved.querySelector('span').textContent='Adresse copiée'}).catch(function(){var r=document.createRange();r.selectNodeContents(c);var s=getSelection();s.removeAllRanges();s.addRange(r)});
  })});
  if(location.hash==='#connexions'){var f=document.querySelector('.ess-chip');}
})();
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
