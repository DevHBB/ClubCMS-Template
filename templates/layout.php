<?php defined('CC_ROOT') || exit; if (class_exists('Stats')) Stats::track(); if (class_exists('Scheduler')) Scheduler::tick(); ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<?=Security::csrfScript()?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="<?= Config::get('primary_color','#1d4ed8') ?>">
<?= Seo::head($pageTitle ?? null) ?>
<?=Theme::faviconTags(true)?>
<?=class_exists('Pwa') ? Pwa::headTags() : ''?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<?php
$fh = Config::get('font_heading','Bebas Neue');
$fb = Config::get('font_body','DM Sans');
$gf = urlencode($fh).':wght@400;700&family='.urlencode($fb).':wght@400;500;600;700';
?>
<link href="https://fonts.googleapis.com/css2?family=<?= $gf ?>&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('assets/css/main.css') ?>?v=<?= @filemtime(CC_ROOT.'/assets/css/main.css') ?: CC_VERSION ?>">
<?php $thOn = class_exists('Theme') && Theme::on(); $thStyle = $thOn ? Theme::style() : 'classic'; ?>
<?php if ($thOn): ?>
<?php if (Theme::fontsUrl()): ?><link href="<?= Theme::fontsUrl() ?>" rel="stylesheet"><?php endif; ?>
<link rel="stylesheet" href="<?= asset('assets/css/theme.css') ?>?v=<?= @filemtime(CC_ROOT.'/assets/css/theme.css') ?: CC_VERSION ?>">
<?php endif; ?>
<style>
:root{
  --color-primary:<?= Config::get('primary_color','#1d4ed8') ?>;
  --color-secondary:<?= Config::get('secondary_color','#f59e0b') ?>;
  --scrollbar-color:<?= Config::get('scrollbar_color', Config::get('primary_color','#1d4ed8')) ?>;
  --font-heading:'<?= addslashes($fh) ?>',sans-serif;
  --font-body:'<?= addslashes($fb) ?>',sans-serif;
<?php if ($thOn): $thAcc = Config::get('primary_color','#1d4ed8'); ?>
  --accent:<?= Helpers::e($thAcc) ?>;
  --accent-ink:<?= Theme::inkOn($thAcc) ?>;
  --accent-hi:<?= Theme::luma($thAcc) < 110 ? 'color-mix(in srgb,'.Helpers::e($thAcc).' 55%,#fff)' : Helpers::e($thAcc) ?>;
  --base:<?= Helpers::e(Theme::get('base')) ?>;
<?php if (Theme::get('fonts') !== 'custom'): ?>
  --th-display:<?= $thStyle === 'nightrace' ? "'Anton'" : "'Big Shoulders Display'" ?>,'<?= addslashes($fh) ?>',sans-serif;
  --th-body:<?= $thStyle === 'nightrace' ? "'Space Grotesk'" : "'Inter'" ?>,'<?= addslashes($fb) ?>',sans-serif;
<?php else: ?>
  --th-display:'<?= addslashes($fh) ?>',sans-serif;
  --th-body:'<?= addslashes($fb) ?>',sans-serif;
<?php endif; ?>
<?php endif; ?>
}
/* Scrollbar colorée */
::-webkit-scrollbar { width: 8px; height: 8px; }
::-webkit-scrollbar-track { background: #f1f5f9; }
::-webkit-scrollbar-thumb { background: var(--scrollbar-color); border-radius: 4px; }
::-webkit-scrollbar-thumb:hover { opacity: .8; }
* { scrollbar-width: thin; scrollbar-color: var(--scrollbar-color) #f1f5f9; }
<?= Config::get('custom_css','') ?>
</style>

<!-- Dropdown nav - style forcé inline pour garantir le masquage -->
<style>
.nav-item { position: relative !important; }
.nav-dropdown {
  position: absolute !important;
  top: 100% !important;
  left: 0 !important;
  z-index: 9999 !important;
  display: none !important;  /* FORCÉ : caché par défaut */
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-top: 3px solid var(--color-primary);
  border-radius: 0 0 10px 10px;
  box-shadow: 0 8px 24px rgba(0,0,0,.13);
  min-width: 200px;
  padding: .3rem 0;
  list-style: none !important;
  margin: 0 !important;
  padding-left: 0 !important;
}
/* UNIQUEMENT quand JS ajoute la classe .open */
.nav-dropdown.open {
  display: block !important;
}
.nav-dropdown > li {
  list-style: none !important;
  display: block !important;
  margin: 0 !important;
  padding: 0 !important;
}
.nav-dropdown > li::before, .nav-dropdown > li::marker { display:none !important; content:'' !important; }
.nav-dropdown-link {
  display: block !important;
  padding: .65rem 1.25rem !important;
  font-size: .875rem !important;
  font-weight: 500 !important;
  color: #374151 !important;
  text-decoration: none !important;
  white-space: nowrap !important;
  border-bottom: 1px solid #f1f5f9 !important;
  background: transparent !important;
  transition: background .12s, color .12s !important;
}
.nav-dropdown > li:last-child .nav-dropdown-link { border-bottom: none !important; }
.nav-dropdown-link:hover {
  background: #f8fafc !important;
  color: var(--color-primary) !important;
  text-decoration: none !important;
}
/* ── User dropdown ── */
.nav-user-menu { position:relative; }
.nav-avatar-btn { display:flex;align-items:center;gap:.4rem;background:none;border:none;cursor:pointer;padding:.35rem .6rem;border-radius:8px;font-family:inherit;font-size:.875rem;color:inherit;transition:background .15s; }
.nav-avatar-btn:hover { background:rgba(0,0,0,.06); }
.nav-avatar-initials { width:32px;height:32px;border-radius:50%;background:var(--color-primary);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.8rem;flex-shrink:0; }
.nav-avatar-img { width:32px;height:32px;border-radius:50%;object-fit:cover;flex-shrink:0; }
.nav-avatar-btn { position:relative; }
.nav-av-dot { position:absolute;top:0;left:26px;min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#ef4444;color:#fff;font-size:.65rem;font-weight:800;display:flex;align-items:center;justify-content:center;box-shadow:0 0 0 2px var(--nav-bg,#fff);z-index:1;pointer-events:none; }
.dd-count { margin-left:auto;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:var(--color-primary);color:#fff;font-size:.7rem;font-weight:800;display:inline-flex;align-items:center;justify-content:center; }
.dd-count.soft { background:color-mix(in srgb,var(--color-primary) 18%,transparent);color:var(--color-primary); }
.nav-username { font-weight:600;font-size:.85rem;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap; }
.nav-chevron { font-size:.65rem;opacity:.5;transition:transform .2s; }
.user-dropdown { position:absolute;top:calc(100% + 6px);right:0;min-width:230px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.12);z-index:9999;display:none;overflow:hidden; }
.user-dropdown.open { display:block; }
.dropdown-header { padding:.875rem 1rem;border-bottom:1px solid #f1f5f9;background:#f8fafc; }
.dropdown-header strong { display:block;font-size:.875rem;color:#1e293b;margin-bottom:.25rem; }
.dropdown-item { display:block;padding:.55rem 1rem;font-size:.85rem;color:#374151;text-decoration:none;transition:background .12s; }
.dropdown-item:hover { background:#f1f5f9;color:var(--color-primary); }
.dropdown-divider { height:1px;background:#f1f5f9;margin:.25rem 0; }
.dropdown-item:has(.dd-count) { display:flex;align-items:center;gap:.5rem; }
.dropdown-danger { color:#dc2626 !important; }
.dropdown-danger:hover { background:#fff5f5 !important; }
.btn-nav-login{display:inline-flex;align-items:center;padding:.4rem .875rem;border-radius:8px;border:1.5px solid var(--color-primary);color:var(--color-primary);font-size:.875rem;font-weight:600;text-decoration:none;transition:all .15s}
.btn-nav-login:hover{background:var(--color-primary);color:#fff}
.btn-nav-register{display:inline-flex;align-items:center;padding:.4rem .875rem;border-radius:8px;background:var(--color-primary);color:#fff;font-size:.875rem;font-weight:600;text-decoration:none;transition:all .15s;border:1.5px solid var(--color-primary)}
.btn-nav-register:hover{background:var(--color-primary-dark,#4f46e5)}
/* Sélecteur de langue (en-tête, à côté du compte) */
.nav-lang{position:relative}
.nav-lang-btn{display:flex;align-items:center;gap:.35rem;height:34px;padding:0 .55rem;border-radius:999px;border:1px solid color-mix(in srgb,currentColor 22%,transparent);background:color-mix(in srgb,currentColor 7%,transparent);color:inherit;font-family:inherit;font-size:.75rem;font-weight:700;letter-spacing:.04em;cursor:pointer;transition:background .15s}
.nav-lang-btn:hover{background:color-mix(in srgb,currentColor 14%,transparent)}
.nav-flag{width:20px;height:14px;border-radius:3px;overflow:hidden;flex-shrink:0;display:block;box-shadow:0 0 0 1px rgba(0,0,0,.12)}
.nav-lang-list{position:absolute;top:calc(100% + 8px);right:0;min-width:190px;max-height:min(70vh,420px);overflow:auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 10px 28px rgba(0,0,0,.16);padding:.3rem;z-index:9999;display:none}
.nav-lang.open .nav-lang-list{display:block}
.nav-lang-item{display:flex;align-items:center;gap:.6rem;width:100%;padding:.5rem .6rem;border:none;background:none;border-radius:8px;font-family:inherit;font-size:.85rem;color:#334155;cursor:pointer;text-align:left}
.nav-lang-item:hover{background:#f1f5f9}
.nav-lang-item.active{background:color-mix(in srgb,var(--color-primary) 10%,#fff);color:var(--color-primary);font-weight:700}
.nav-lang-item b{font-size:.72rem;color:#94a3b8;width:22px}
.nav-lang-item.active b{color:inherit}
@media(max-width:768px){.nav-lang-btn{padding:0 .5rem}}
/* Boutons Connexion/Inscription : navbar sur PC, menu hamburger sur mobile */
@media(min-width:769px){.nav-auth-mobile-item{display:none!important}}
@media(max-width:768px){.nav-auth-mobile-item{display:flex!important;gap:.5rem}.nav-actions .btn-nav-login,.nav-actions .btn-nav-register{display:none!important}}
</style>
</head>
<body class="<?= Auth::check() ? 'is-logged-in role-'.Auth::role() : 'is-guest' ?><?= $thOn ? ' th th-'.$thStyle.((($_GET['route'] ?? 'home') === 'home') ? ' th-is-home' : '').(Theme::get('reveal')==='1' ? ' th-reveal' : '').(Theme::get('nav_numbers')==='1' ? ' th-num' : '') : '' ?>">
<div id="toast-wrap"></div>
<a href="<?= u('/') ?>#main-content" class="skip-nav">Aller au contenu</a>

<!-- ── NAVBAR ── -->
<header class="site-header<?= $thOn ? ' th-header' : '' ?>" id="site-header">
  <nav class="navbar container<?= $thOn ? ' th-nav' : '' ?>">
    <a href="<?= u('/') ?>" class="nav-brand" style="text-decoration:none">
      <?php $thNavLogo = $thOn ? Theme::navLogoUrl() : (Config::get('logo') ? asset(Config::get('logo')) : ''); ?>
      <?php if ($thNavLogo): ?>
        <img src="<?= Helpers::e($thNavLogo) ?>" alt="<?= Helpers::e(Config::get('club_name')) ?>" class="nav-logo">
        <?php if ($thOn && Theme::get('nav_name') === '1'): ?><span class="th-brand-name"><?= Helpers::e(Config::get('club_name','')) ?></span><?php endif; ?>
      <?php else: ?>
        <?php
        $clubName = Config::get('club_name','Club');
        $words    = explode(' ', trim($clubName));
        $initials = mb_strtoupper(mb_substr($words[0],0,1) . (isset($words[1]) ? mb_substr($words[1],0,1) : ''));
        $color    = Config::get('primary_color','#1d4ed8');
        $fs       = strlen($initials) === 1 ? '18' : '14';
        ?>
        <svg width="36" height="36" viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg" style="flex-shrink:0;border-radius:8px">
          <rect width="36" height="36" rx="8" fill="<?= Helpers::e($color) ?>"/>
          <text x="18" y="24" text-anchor="middle" font-family="Arial,sans-serif" font-size="<?= $fs ?>" font-weight="700" fill="#fff"><?= Helpers::e($initials) ?></text>
        </svg>
        <span style="font-family:var(--font-heading);font-size:1.3rem;letter-spacing:.05em;color:var(--color-primary);text-decoration:none;font-weight:700"><?= Helpers::e($clubName) ?></span>
      <?php endif; ?>
    </a>

    <ul class="nav-links" id="nav-links"><?php if ($thOn): ?><li class="th-ind" aria-hidden="true"></li><?php endif; $thN = 0; ?>
      <?php
      $navItems = json_decode(Config::get('menu_items','[]'), true);
      if (!is_array($navItems) || empty($navItems)) {
          $navItems = [['label'=>'Accueil','url'=>'/','visible'=>1]];
          foreach (Database::all("SELECT slug,label FROM cc_modules WHERE enabled=1") as $mod) {
              $navItems[] = [
                'label'   => $mod['label'],
                'url'     => match($mod['slug']) {
                    'forum'    => '/forum',
                    'shop'     => '/boutique',
                    'gallery'  => '/galerie',
                    'planning' => '/planning',
                    default    => '/'.$mod['slug'],
                },
                'visible' => 1,
              ];
          }
      }
      // Pages du club fermées au public : leur lien est caché (sauf pour les admins qui peuvent les voir)
      $closedMods = [];
      try { foreach (Database::all("SELECT slug FROM cc_modules WHERE enabled=0") as $cm) $closedMods[$cm['slug']] = true; } catch (Throwable $e) {}
      $canSeeClosed = fn($s) => Auth::check() && (Auth::isSuperAdmin() || (class_exists('Perm') && Perm::can(['members' => 'users'][$s] ?? $s)));
      foreach ($navItems as $ni):
        if (!($ni['visible'] ?? 1)) continue;
        if (($ms = Helpers::moduleFromUrl((string)($ni['url'] ?? ''))) && isset($closedMods[$ms]) && !$canSeeClosed($ms)) continue;
        $niAccess = $ni['access_mode'] ?? ($ni['require_login'] ?? 0 ? 'members' : 'public');
        // 'members' = cacher aux non-connectés | 'teaser'/'public' = toujours visible
        if ($niAccess === 'members' && !Auth::check()) continue;
        if (!Helpers::registerOpen() && Helpers::isRegisterUrl($ni['url'] ?? '')) continue;
        $niUrl     = $ni['url'] ?? '#';
        $niLabel   = $ni['label'] ?? '';
        $niChildren = array_filter($ni['children'] ?? [], function($c) {
          if (!($c['visible']??1)) return false;
          $cAccess = $c['access_mode'] ?? ($c['require_login']??0 ? 'members' : 'public');
          if (!Helpers::registerOpen() && Helpers::isRegisterUrl($c['url'] ?? '')) return false;
          return $cAccess !== 'members' || Auth::check();
        });
        $hasKids   = !empty($niChildren);
        $curRoute  = $_GET['route'] ?? 'home';
        $isActive  = (ltrim($niUrl,'/') === ltrim($curRoute,'/') || ($niUrl==='/' && $curRoute==='home')) ? 'active' : '';
      ?>
      <li class="nav-item<?= $hasKids ? ' has-dropdown' : '' ?>" style="list-style:none;padding:0;margin:0;position:relative">
        <?php $niTeaser = isset($niAccess) && $niAccess === 'teaser' && !Auth::check(); ?>
        <a href="<?= $niTeaser ? u('/login') : ($niUrl === '#' ? '#' : u($niUrl)) ?>" 
           class="nav-link <?= $isActive ?><?= $niTeaser ? ' nav-link-teaser' : '' ?>"
           style="display:inline-flex;align-items:center;gap:.2rem"
           <?= $niTeaser ? 'aria-label="Réservé aux membres — cliquez pour vous connecter"' : '' ?>>
          <?php if ($thOn): $thN++; ?><sup class="th-no"><?= sprintf('%02d', $thN) ?></sup><?php endif; ?><span class="th-lbl"><span><?= Helpers::e($niLabel) ?></span></span><?php if ($hasKids): ?><span class="nav-arrow">▾</span><?php endif; ?>
        </a>
        <?php if ($hasKids): ?>
        <ul class="nav-dropdown">
          <?php foreach ($niChildren as $ch): ?>
          <li style="list-style:none !important;padding:0;margin:0;display:block;width:100%">
            <a href="<?= u($ch['url'] ?? '#') ?>" class="nav-dropdown-link" style="display:block;padding:.6rem 1.25rem;color:#374151;text-decoration:none;white-space:nowrap"><?= Helpers::e($ch['label'] ?? '') ?></a>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
      <?php if(!Auth::check()): ?>
      <li class="nav-auth-mobile-item" style="list-style:none;padding-top:1rem;margin-top:.5rem;border-top:1px solid #f1f5f9;gap:.5rem">
        <?php if(Config::get('allow_login','1')): ?>
        <a href="<?= u('/login') ?>" class="btn-nav-login" style="flex:1;text-align:center;justify-content:center">Connexion</a>
        <?php endif; ?>
        <?php if(Config::get('allow_register','1')): ?>
        <a href="<?= u('/register') ?>" class="btn-nav-register" style="flex:1;text-align:center;justify-content:center">S'inscrire</a>
        <?php endif; ?>
      </li>
      <?php endif; ?>
    </ul>

    <div class="nav-actions">
      <?php if (Config::get('translation_enabled')):
        // Drapeaux dessinés (pas d'emoji) : code langue Google => [lettres, nom, svg]
        $ccFlags = [
          'fr'    => ['FR','Français',  '<rect width="10" height="20" fill="#002654"/><rect x="10" width="10" height="20" fill="#fff"/><rect x="20" width="10" height="20" fill="#ce1126"/>'],
          'en'    => ['EN','English',   '<rect width="30" height="20" fill="#012169"/><path d="M0 0L30 20M30 0L0 20" stroke="#fff" stroke-width="4"/><path d="M0 0L30 20M30 0L0 20" stroke="#c8102e" stroke-width="1.6"/><path d="M15 0v20M0 10h30" stroke="#fff" stroke-width="6"/><path d="M15 0v20M0 10h30" stroke="#c8102e" stroke-width="3.4"/>'],
          'es'    => ['ES','Español',   '<rect width="30" height="20" fill="#aa151b"/><rect y="5" width="30" height="10" fill="#f1bf00"/>'],
          'de'    => ['DE','Deutsch',   '<rect width="30" height="7" fill="#000"/><rect y="6.67" width="30" height="6.67" fill="#dd0000"/><rect y="13.33" width="30" height="6.67" fill="#ffce00"/>'],
          'it'    => ['IT','Italiano',  '<rect width="10" height="20" fill="#009246"/><rect x="10" width="10" height="20" fill="#fff"/><rect x="20" width="10" height="20" fill="#ce2b37"/>'],
          'pt'    => ['PT','Português', '<rect width="12" height="20" fill="#046a38"/><rect x="12" width="18" height="20" fill="#da291c"/><circle cx="12" cy="10" r="4" fill="#ffe900"/>'],
          'nl'    => ['NL','Nederlands','<rect width="30" height="7" fill="#ae1c28"/><rect y="6.67" width="30" height="6.67" fill="#fff"/><rect y="13.33" width="30" height="6.67" fill="#21468b"/>'],
          'ar'    => ['AR','العربية',   '<rect width="30" height="20" fill="#c1272d"/><path d="M15 5.6l1.3 4h4.2l-3.4 2.5 1.3 4L15 13.6l-3.4 2.5 1.3-4-3.4-2.5h4.2z" fill="none" stroke="#006233" stroke-width="1"/>'],
          'zh-CN' => ['ZH','中文',      '<rect width="30" height="20" fill="#de2910"/><path d="M6 3l.9 2.8h3l-2.4 1.7.9 2.8L6 8.6 3.6 10.3l.9-2.8L2.1 5.8h3z" fill="#ffde00"/>'],
          'ru'    => ['RU','Русский',   '<rect width="30" height="7" fill="#fff"/><rect y="6.67" width="30" height="6.67" fill="#0039a6"/><rect y="13.33" width="30" height="6.67" fill="#d52b1e"/>'],
        ];
        $ccLang = 'fr';
        if (preg_match('~^/fr/([A-Za-z-]{2,5})$~', (string)($_COOKIE['googtrans'] ?? ''), $lm) && isset($ccFlags[$lm[1]])) $ccLang = $lm[1];
        $ccFlag = fn($c) => '<svg class="nav-flag" viewBox="0 0 30 20" aria-hidden="true">' . $ccFlags[$c][2] . '</svg>';
      ?>
      <div class="nav-lang notranslate" id="nav-lang" translate="no">
        <button type="button" class="nav-lang-btn" onclick="this.parentNode.classList.toggle('open')" aria-label="Langue : <?= $ccFlags[$ccLang][1] ?>">
          <?= $ccFlag($ccLang) ?><span class="nav-lang-code"><?= $ccFlags[$ccLang][0] ?></span>
        </button>
        <div class="nav-lang-list">
          <?php foreach ($ccFlags as $code => $f): ?>
          <button type="button" class="nav-lang-item<?= $code === $ccLang ? ' active' : '' ?>" onclick="lwTranslate('<?= $code ?>')"><?= $ccFlag($code) ?><b><?= $f[0] ?></b><span><?= $f[1] ?></span></button>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if (Auth::check() && ($u = Auth::user())): $ccN = class_exists('Community') ? Community::counts((int)$u['id']) : ['pm' => 0, 'club' => 0, 'notif' => 0, 'total' => 0]; ?>
        <div class="nav-user-menu" id="user-menu">
          <button class="nav-avatar-btn" onclick="toggleUserMenu()"<?= $ccN['total'] ? ' aria-label="' . $ccN['total'] . ' nouveauté' . ($ccN['total'] > 1 ? 's' : '') . '"' : '' ?>>
            <?php if ($ccN['total']): ?><span class="nav-av-dot"><?= $ccN['total'] > 9 ? '9+' : $ccN['total'] ?></span><?php endif; ?>
            <?php if ($u['avatar']): ?>
              <img src="<?=asset(Helpers::e($u['avatar']))?>" alt="" class="nav-avatar-img">
            <?php else: ?>
              <span class="nav-avatar-initials"><?= Helpers::e(Helpers::initials($u)) ?></span>
            <?php endif; ?>
            <span class="nav-username"><?= Helpers::e($u['firstname']??'Membre') ?></span>
            <span class="nav-chevron">▾</span>
          </button>
          <div class="user-dropdown" id="user-dropdown">
            <div class="dropdown-header">
              <strong><?= Helpers::e(($u['firstname']??'').' '.($u['lastname']??'')) ?></strong>
              <span class="role-badge role-<?= $u['role'] ?>"><?= Auth::ROLE_LABELS[$u['role']] ?? ucfirst($u['role'] ?? '') ?? ucfirst($u['role']) ?></span>
            </div>
            <a href="<?= u('/membre') ?>" class="dropdown-item"><?= Theme::icon('user',16) ?> Mon profil</a>
            <a href="<?= u('/membre/carte') ?>" class="dropdown-item"><?= Theme::icon('card',16) ?> Ma carte membre</a>
            <a href="<?= u('/membre/carte/telecharger') ?>" class="dropdown-item"><?= Theme::icon('download',16) ?> Télécharger ma carte PDF</a>
            <a href="<?= u('/membre/commandes') ?>" class="dropdown-item"><?= Theme::icon('box',16) ?> Mes commandes</a>
            <a href="<?= u('/membre/notifications') ?>" class="dropdown-item"><?= Theme::icon('bell',16) ?> Notifications<?php if ($ccN['notif']): ?><span class="dd-count"><?= $ccN['notif'] > 99 ? '99+' : $ccN['notif'] ?></span><?php endif; ?></a>
            <?php if (class_exists('Community') && Community::enabled()): ?>
            <div class="dropdown-divider"></div>
            <a href="<?= u('/membre/messages') ?>" class="dropdown-item"><?= Theme::icon('chat',16) ?> Messages<?php if ($ccN['pm'] || $ccN['club']): ?><span class="dd-count<?= $ccN['pm'] ? '' : ' soft' ?>"><?= ($ccN['pm'] ?: $ccN['club']) > 99 ? '99+' : ($ccN['pm'] ?: $ccN['club']) ?></span><?php endif; ?></a>
            <a href="<?= u('/membre/annuaire') ?>" class="dropdown-item"><?= Theme::icon('users',16) ?> Membres du club</a>
            <?php endif; ?>
            <?php if (Auth::canAccessBenevole()): ?>
              <div class="dropdown-divider"></div>
              <a href="<?= u('/benevole') ?>" class="dropdown-item" style="color:#7c3aed;font-weight:600"><?= Theme::icon('hands',16) ?> Espace bénévoles</a>
            <?php endif; ?>
            <?php if (Perm::anyAccess()): ?>
              <div class="dropdown-divider"></div>
              <a href="<?= u('/admin') ?>" class="dropdown-item"><?= Theme::icon('settings',16) ?> Administration</a>
            <?php endif; ?>
            <div class="dropdown-divider"></div>
            <a href="<?= u('/logout') ?>" class="dropdown-item dropdown-danger"><?= Theme::icon('logout',16) ?> Déconnexion</a>
          </div>
        </div>
      <?php else: ?>
        <?php if(Config::get('allow_login','1')): ?>
        <a href="<?= u('/login') ?>" class="btn-nav-login">Connexion</a>
        <?php endif; ?>
        <?php if(Config::get('allow_register','1')): ?>
        <a href="<?= u('/register') ?>" class="btn-nav-register">S'inscrire</a>
        <?php endif; ?>
      <?php endif; ?>
      <button class="nav-hamburger" id="nav-hamburger" onclick="toggleMobileNav()" aria-label="Menu">
        <span></span><span></span><span></span>
      </button>
    </div>
  </nav>
</header>

<?php if (!empty($GLOBALS['cc_closed_preview'])): $cp = $GLOBALS['cc_closed_preview']; ?>
<div class="cc-preview-bar" role="status">
  <span><?= Theme::icon('eye', 16) ?> <strong>Aperçu :</strong> « <?= Helpers::e($cp['label']) ?> » est fermé au public. Vous le voyez parce que vous êtes administrateur.</span>
  <?php if ($cp['slug'] === 'shop'): ?>
  <form method="post" action="<?= u('/admin/shop') ?>"><?= Auth::csrfField() ?><input type="hidden" name="shop_open" value="1"><button type="submit">Ouvrir la boutique au public</button></form>
  <?php elseif (Auth::isSuperAdmin()): ?><a href="<?= u('/admin/modules') ?>">Ouvrir au public</a><?php endif; ?>
</div>
<style>.cc-preview-bar{position:sticky;top:0;z-index:90;display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center;justify-content:center;padding:.6rem 1rem;background:#0f172a;color:#fff;font-size:.85rem;text-align:center}
.cc-preview-bar span{display:inline-flex;gap:.4rem;align-items:center;flex-wrap:wrap;justify-content:center}.cc-preview-bar form{margin:0}
.cc-preview-bar button,.cc-preview-bar a{background:#fff;color:#0f172a;border:0;border-radius:99px;padding:.35rem .9rem;font:inherit;font-weight:700;cursor:pointer;text-decoration:none}</style>
<?php endif; ?>
<main id="main-content"><?= Helpers::hideRegisterLinks(class_exists('Theme') ? Theme::stripEmoji($content ?? '') : ($content ?? '')) ?></main>

<!-- ── FOOTER ── -->
<footer class="site-footer">
  <div class="footer-newsletter">
    <div class="container">
      <div class="fn-inner">
        <div class="fn-text">
          <strong>Restez informé</strong>
          <span>Newsletter du club</span>
        </div>
        <form class="fn-form" id="nl-form" onsubmit="subNl(event)">
          <input type="text"  name="firstname" placeholder="Prénom" class="fn-input">
          <input type="email" name="email" placeholder="Votre email" required class="fn-input">
          <button type="submit" class="fn-btn">S'inscrire</button>
        </form>
        <div id="nl-msg" style="display:none;color:#6ee7b7;font-weight:600;font-size:.875rem"></div>
      </div>
    </div>
  </div>
  <div class="container footer-main">
    <div class="footer-col">
      <?php if (Config::get('logo')): ?>
        <img src="<?= asset(Config::get('logo')) ?>" alt="<?= Helpers::e(Config::get('club_name')) ?>" style="height:36px;object-fit:contain;margin-bottom:.35rem;max-width:140px">
      <?php else: ?>
        <span style="font-family:var(--font-heading);font-size:1.2rem;color:#fff;letter-spacing:.05em"><?= Helpers::e(Config::get('club_name','ClubCMS')) ?></span>
      <?php endif; ?>
      <?php if (Config::get('club_sport')): ?><span style="color:var(--color-secondary);font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em"><?= Helpers::e(Config::get('club_sport')) ?></span><?php endif; ?>
      <?php if (Config::get('club_address')): ?><div style="font-size:.8rem;color:rgba(255,255,255,.5);margin-top:.25rem"><?= Theme::icon('pin',14) ?> <?= Helpers::e(Config::get('club_address')) ?><?= Config::get('club_city') ? ', '.Helpers::e(Config::get('club_city')) : '' ?></div><?php endif; ?>
      <?php if (Config::get('club_email')): ?><a href="mailto:<?= Helpers::e(Config::get('club_email')) ?>" class="footer-contact-link"><?= Theme::icon('mail',14) ?> <?= Helpers::e(Config::get('club_email')) ?></a><?php endif; ?>
      <?php if (Config::get('club_phone')): ?><a href="tel:<?= Helpers::e(Config::get('club_phone')) ?>" class="footer-contact-link"><?= Theme::icon('phone',14) ?> <?= Helpers::e(Config::get('club_phone')) ?></a><?php endif; ?>
    </div>
    <div class="footer-col">
      <div class="footer-col-title">Navigation</div>
      <?php
      $fMenuItems = json_decode(Config::get('menu_items','[]'), true) ?? [];
      foreach ($fMenuItems as $fi):
        if (!($fi['visible']??1)) continue;
        $fiAccess = $fi['access_mode'] ?? ($fi['require_login']??0 ? 'members' : 'public');
        if ($fiAccess === 'members' && !Auth::check()) continue;
        if (!Helpers::registerOpen() && Helpers::isRegisterUrl($fi['url'] ?? '')) continue;
        if (($ms = Helpers::moduleFromUrl((string)($fi['url'] ?? ''))) && !empty($closedMods[$ms]) && isset($canSeeClosed) && !$canSeeClosed($ms)) continue;
      ?>
      <a href="<?= u($fi['url']??'#') ?>" class="footer-nav-link"><?= Helpers::e($fi['label']??'') ?></a>
      <?php endforeach; ?>
    </div>
    <div class="footer-col">
      <div class="footer-col-title">Légal</div>
      <?php
      foreach (['mentions-legales'=>'Mentions légales','confidentialite'=>'Confidentialité','cgu'=>'CGU','cgv'=>'CGV','reglement'=>'Règlement','cookies'=>'Cookies'] as $sl=>$lb):
        $key = str_replace('-','_',$sl);
        if (!Config::get('legal_'.$key)) continue;
      ?>
      <a href="<?= u('/'.$sl) ?>" class="footer-nav-link"><?= $lb ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="footer-bottom">
    <div class="container" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.75rem">
      <!-- Icônes réseaux sociaux -->
      <div style="display:flex;gap:.75rem;align-items:center">
        <?php foreach(['social_facebook'=>['Facebook','#1877f2','M24 12.07C24 5.41 18.63 0 12 0S0 5.41 0 12.07C0 18.1 4.39 23.1 10.13 24v-8.44H7.08v-3.49h3.04V9.41c0-3.02 1.8-4.7 4.54-4.7 1.31 0 2.68.24 2.68.24v2.97h-1.5c-1.5 0-1.96.93-1.96 1.89v2.26h3.32l-.53 3.5h-2.8V24C19.62 23.1 24 18.1 24 12.07z'],
          'social_instagram'=>['Instagram','#e4405f','M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zm0-2.163c-3.259 0-3.667.014-4.947.072-4.358.2-6.78 2.618-6.98 6.98-.059 1.281-.073 1.689-.073 4.948 0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98 1.281.058 1.689.072 4.948.072 3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98-1.281-.059-1.69-.073-4.949-.073zm0 5.838c-3.403 0-6.162 2.759-6.162 6.162s2.759 6.163 6.162 6.163 6.162-2.759 6.162-6.163c0-3.403-2.759-6.162-6.162-6.162zm0 10.162c-2.209 0-4-1.79-4-4 0-2.209 1.791-4 4-4s4 1.791 4 4c0 2.21-1.791 4-4 4zm6.406-11.845c-.796 0-1.441.645-1.441 1.44s.645 1.44 1.441 1.44c.795 0 1.439-.645 1.439-1.44s-.644-1.44-1.439-1.44z'],
          'social_twitter'=>['X/Twitter','#000','M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-4.714-6.231-5.401 6.231H2.744l7.73-8.835L1.254 2.25H8.08l4.259 5.631L18.244 2.25zm-1.161 17.52h1.833L7.084 4.126H5.117z'],
          'social_youtube'=>['YouTube','#ff0000','M23.495 6.205a3.007 3.007 0 0 0-2.088-2.088c-1.87-.501-9.396-.501-9.396-.501s-7.507-.01-9.396.501A3.007 3.007 0 0 0 .527 6.205a31.247 31.247 0 0 0-.522 5.805 31.247 31.247 0 0 0 .522 5.783 3.007 3.007 0 0 0 2.088 2.088c1.868.502 9.396.502 9.396.502s7.506 0 9.396-.502a3.007 3.007 0 0 0 2.088-2.088 31.247 31.247 0 0 0 .5-5.783 31.247 31.247 0 0 0-.5-5.805zM9.609 15.601V8.408l6.264 3.602z'],
        ] as $key=>[$name,$color,$svgPath]): ?>
        <?php $url=Config::get($key,''); if($url && preg_match('~^https?://~i', $url)): ?>
        <a href="<?=Helpers::e($url)?>" target="_blank" rel="noopener" aria-label="<?=$name?>"
          style="display:flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:50%;background:<?=$color?>;color:#fff;transition:opacity .15s"
          onmouseover="this.style.opacity='.8'" onmouseout="this.style.opacity='1'">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="<?=$svgPath?>"/></svg>
        </a>
        <?php endif; endforeach; ?>
      </div>
      <div>
      <style>.footer-mention a{color:inherit;text-decoration:underline;text-underline-offset:2px}.footer-mention a:hover{opacity:.8}</style>
      <?php
      $footerMention = Config::get('footer_mention','');
      if($footerMention) {
          // HTML simple autorisé (liens, gras, italique, retour à la ligne), nettoyé contre le code malveillant
          echo '<span class="footer-mention">' . Security::cleanHtml(strip_tags(str_replace('{annee}', date('Y'), $footerMention), '<a><strong><b><em><i><br><span><u>')) . '</span>';
      } else {
          echo '© '.date('Y').' '.Helpers::e(Config::get('club_name','ClubCMS')).' — Propulsé par <strong>ClubCMS</strong>';
      }
      ?>
    </div>
    </div>
  </div>
  <?php if ($thOn): ?><div class="th-foot-mark" aria-hidden="true" style="--n:<?= max(4, mb_strlen(Config::get('club_name','ClubCMS'))) ?>"><?= Helpers::e(Config::get('club_name','ClubCMS')) ?></div><?php endif; ?>
</footer>

<script src="<?= asset('assets/js/main.js') ?>"></script>
<?php if ($thOn): ?><script src="<?= asset('assets/js/theme.js') ?>?v=<?= @filemtime(CC_ROOT.'/assets/js/theme.js') ?: CC_VERSION ?>" defer></script><?php endif; ?>
<script>
function toggleUserMenu(){document.getElementById('user-dropdown').classList.toggle('open')}
function toggleMobileNav(){document.getElementById('nav-links').classList.toggle('open');document.getElementById('nav-hamburger').classList.toggle('active')}

// Dropdown — ouverture via .open, aucun style inline, aucun reflow
(function() {
  function setup() {
    document.querySelectorAll('.nav-item.has-dropdown').forEach(function(item) {
      var dd = item.querySelector('.nav-dropdown');
      if (!dd) return;
      var timer;
      var arr = item.querySelector('.nav-arrow');
      function show() {
        clearTimeout(timer);
        document.querySelectorAll('.nav-dropdown.open').forEach(function(o){ o.classList.remove('open'); });
        dd.classList.add('open');
        if (arr) arr.style.transform = 'rotate(180deg)';
      }
      function hide() {
        timer = setTimeout(function(){
          dd.classList.remove('open');
          if (arr) arr.style.transform = '';
        }, 150);
      }
      item.addEventListener('mouseenter', show);
      item.addEventListener('mouseleave', hide);
      dd.addEventListener('mouseenter', function(){ clearTimeout(timer); });
      dd.addEventListener('mouseleave', hide);
    });
    document.addEventListener('click', function(e) {
      if (!e.target.closest('.has-dropdown'))
        document.querySelectorAll('.nav-dropdown.open').forEach(function(d){ d.classList.remove('open'); });
    });
  }
  document.readyState==='loading' ? document.addEventListener('DOMContentLoaded',setup) : setup();
})();
document.addEventListener('click',e=>{const m=document.getElementById('user-menu');if(m&&!m.contains(e.target))document.getElementById('user-dropdown')?.classList.remove('open')});
window.addEventListener('scroll',()=>document.getElementById('site-header').classList.toggle('scrolled',scrollY>20),{passive:true});
async function subNl(e){
  e.preventDefault();
  const f=e.target,d=new URLSearchParams(new FormData(f));
  const r=await fetch('<?= u('/api/newsletter/subscribe') ?>',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:d.toString()});
  const j=await r.json();
  const msg=document.getElementById('nl-msg');
  f.style.display='none'; msg.style.display='block';
  msg.textContent=j.success?'Merci, vous êtes inscrit !':(j.error||'Erreur.');
  if(!j.success)msg.style.color='#fca5a5';
}
</script>
<?= $extraJs ?? '' ?>

<style>
/* Newsletter footer */
.footer-newsletter{background:color-mix(in srgb,var(--color-primary) 85%,#000);padding:1.25rem 0}
.fn-inner{display:flex;align-items:center;gap:1.5rem;flex-wrap:wrap}
.fn-text{display:flex;flex-direction:column;gap:.15rem;flex-shrink:0}
.fn-text strong{color:#fff;font-size:1rem}
.fn-text span{color:rgba(255,255,255,.7);font-size:.82rem}
.fn-form{display:flex;gap:.5rem;flex:1;flex-wrap:wrap}
.fn-input{flex:1;min-width:130px;padding:.5rem .875rem;border-radius:6px;border:2px solid rgba(255,255,255,.3);font-family:var(--font-body);font-size:.875rem;background:#fff;color:#1e293b;outline:none}
.fn-input::placeholder{color:#94a3b8}
.fn-input:focus{border-color:#fff;box-shadow:0 0 0 3px rgba(255,255,255,.25)}
.fn-btn{background:#fff;color:var(--color-primary);padding:.5rem 1.25rem;border-radius:6px;border:none;font-weight:700;font-size:.875rem;cursor:pointer;white-space:nowrap;font-family:var(--font-body)}
.site-footer{background:#0f172a;color:rgba(255,255,255,.65)}
.footer-main{display:grid;grid-template-columns:1.5fr 1fr 1fr;gap:3rem;padding:2.5rem 0}
.footer-col{display:flex;flex-direction:column;gap:.4rem}
.footer-col-title{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:rgba(255,255,255,.35);margin-bottom:.35rem}
.footer-contact-link{font-size:.82rem;color:rgba(255,255,255,.6);text-decoration:none}
.footer-nav-link{font-size:.82rem;color:rgba(255,255,255,.55);text-decoration:none;padding:.1rem 0}
.footer-nav-link:hover{color:#fff}
.footer-bottom{border-top:1px solid rgba(255,255,255,.08);padding:.875rem 0;font-size:.78rem;color:rgba(255,255,255,.3)}
.footer-bottom strong{color:rgba(255,255,255,.5)}
@media(max-width:768px){.fn-inner{flex-direction:column;align-items:flex-start}.fn-form{width:100%}.footer-main{grid-template-columns:1fr;gap:1.5rem;padding:1.5rem 0}}
</style>
<?php include CC_ROOT . '/templates/popup.php'; ?>

<?php if(Config::get('translation_enabled')): ?>
<!-- Google Translate (invisible, piloté par cookie) ; le sélecteur de langue est dans l'en-tête, à côté du compte -->
<style>.goog-te-banner-frame,.skiptranslate{display:none!important}body{top:0!important}</style>
<div id="google_translate_element" style="display:none"></div>
<script>
function googleTranslateElementInit(){
  new google.translate.TranslateElement({pageLanguage:'fr',autoDisplay:false},'google_translate_element');
}
</script>
<script src="//translate.google.com/translate_a/element.js?cb=googleTranslateElementInit"></script>
<script>
function lwTranslate(lang) {
  if (lang === 'fr') {
    document.cookie = 'googtrans=; expires=Thu,01 Jan 1970 00:00:01 GMT; path=/';
    document.cookie = 'googtrans=; expires=Thu,01 Jan 1970 00:00:01 GMT; path=/; domain=.' + location.hostname;
  } else {
    document.cookie = 'googtrans=/fr/' + lang + '; path=/';
    document.cookie = 'googtrans=/fr/' + lang + '; path=/; domain=.' + location.hostname;
  }
  location.reload();
}
// Fermer la liste des langues en cliquant ailleurs
document.addEventListener('click', function(e) {
  var w = document.getElementById('nav-lang');
  if (w && !w.contains(e.target)) w.classList.remove('open');
});
</script>
<?php else: ?>
<script>
// Traduction désactivée : effacer le cookie
if (document.cookie.indexOf('googtrans') !== -1) {
  document.cookie = 'googtrans=; expires=Thu,01 Jan 1970 00:00:01 GMT; path=/';
  document.cookie = 'googtrans=; expires=Thu,01 Jan 1970 00:00:01 GMT; path=/; domain=.' + location.hostname;
}
</script>
<?php endif; ?>
<?php if(Config::get('cookie_banner_enabled', '1')): ?>
<!-- ── Bandeau cookies ── -->
<div id="cookie-banner" style="display:none;position:fixed;bottom:1.25rem;left:50%;transform:translateX(-50%);z-index:9989;width:min(520px,calc(100vw - 2rem));background:#1e293b;color:#e2e8f0;border-radius:14px;padding:1rem 1.25rem;box-shadow:0 8px 32px rgba(0,0,0,.25);align-items:center;gap:1rem;flex-wrap:wrap">
  <span style="flex-shrink:0;display:flex;color:var(--color-primary)"><?= Theme::icon('cookie',22) ?></span>
  <p style="flex:1;font-size:.82rem;line-height:1.5;margin:0;color:#cbd5e1">
    <?=Helpers::e(Config::get('cookie_text', 'Ce site utilise des cookies pour améliorer votre expérience. En continuant à naviguer, vous acceptez leur utilisation.'))?>
    <?php
      // Lien « En savoir plus » (un ancien bug pouvait mettre l'adresse à la place du texte : on rattrape)
      $ckUrl = trim((string)Config::get('cookie_link_url')); $ckLbl = trim((string)Config::get('cookie_link_label', ''));
      if (preg_match('~^(https?://|/)~i', $ckLbl)) { if ($ckUrl === '') $ckUrl = $ckLbl; $ckLbl = ''; }
      if ($ckLbl === '') $ckLbl = 'En savoir plus';
      $ckHref = $ckUrl === '' ? '' : (preg_match('~^https?://~i', $ckUrl) ? $ckUrl : (preg_match('~^[a-z][a-z0-9+.-]*:~i', $ckUrl) ? '' : u($ckUrl)));
    ?>
    <?php if ($ckHref !== ''): ?>
    <a href="<?=Helpers::e($ckHref)?>" style="color:#818cf8;white-space:nowrap"> <?=Helpers::e($ckLbl)?></a>
    <?php endif; ?>
  </p>
  <button onclick="cookieAccept()" style="background:var(--color-primary);color:#fff;border:none;border-radius:8px;padding:.5rem 1.1rem;font-size:.82rem;font-weight:700;cursor:pointer;white-space:nowrap;flex-shrink:0">
    J'accepte
  </button>
</div>
<script>
(function(){
  if(!localStorage.getItem('cc_cookie_ok')){
    var b=document.getElementById('cookie-banner');
    if(b) setTimeout(function(){b.style.display='flex';},600);
  }
})();
function cookieAccept(){
  localStorage.setItem('cc_cookie_ok','1');
  var b=document.getElementById('cookie-banner');
  if(b){b.style.opacity='0';b.style.transition='opacity .3s';setTimeout(function(){b.style.display='none';},300);}
}
</script>
<?php endif; ?>
<?php
// ── Mini panneau panier ──────────────────────────────────────
$_cp_items = [];
$_cp_total = 0;
$_cp_count = 0;
foreach ($_SESSION['cart'] ?? [] as $_cp_k => $_cp_v) {
    $_cp_items[] = array_merge((array)$_cp_v, ['key' => $_cp_k]);
    $_cp_total  += $_cp_v['price'] * $_cp_v['qty'];
    $_cp_count  += $_cp_v['qty'];
}
$_cp_json  = json_encode($_cp_items, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_QUOT);
$_cp_base  = rtrim(($_SERVER['SCRIPT_NAME'] !== '' ? dirname($_SERVER['SCRIPT_NAME']) : ''), '/');
if ($_cp_base === '/') $_cp_base = '';
$_cp_url_p = u('/boutique/panier');
$_cp_url_c = u('/boutique/commande');
$_cp_csrf  = Auth::getCsrfToken();
?>

<style>
#cp{position:fixed;bottom:0;right:0;width:min(460px,100vw);z-index:9000;transform:translateY(110%);transition:transform .32s cubic-bezier(.4,0,.2,1)}
#cp.cp-open{transform:translateY(0)}
#cp-inner{background:#fff;border-radius:18px 18px 0 0;box-shadow:0 -6px 40px rgba(0,0,0,.16);display:flex;flex-direction:column;max-height:82vh;font-family:inherit}
#cp-head{display:flex;align-items:center;justify-content:space-between;padding:1rem 1.25rem;border-bottom:1px solid #f1f5f9;flex-shrink:0}
#cp-head h3{margin:0;font-size:1rem;font-weight:700;color:#0f172a}
#cp-nbr{font-size:.75rem;color:#94a3b8;margin-left:.4rem;font-weight:400}
#cp-close{background:none;border:none;cursor:pointer;width:28px;height:28px;border-radius:6px;font-size:.95rem;color:#64748b;display:flex;align-items:center;justify-content:center;transition:background .15s}
#cp-close:hover{background:#f1f5f9}
#cp-list{flex:1;overflow-y:auto}
#cp-empty{text-align:center;padding:2.5rem 1rem;color:#94a3b8;display:none}
.cp-row{display:flex;align-items:center;gap:.75rem;padding:.75rem 1.25rem;border-bottom:1px solid #f8fafc}
.cp-row:last-child{border-bottom:none}
.cp-img{width:50px;height:50px;border-radius:8px;object-fit:cover;background:#f1f5f9;flex-shrink:0;overflow:hidden;display:flex;align-items:center;justify-content:center;font-size:1.2rem}
.cp-img img{width:50px;height:50px;object-fit:cover;border-radius:8px;display:block}
.cp-info{flex:1;min-width:0}
.cp-nm{font-size:.875rem;font-weight:600;color:#0f172a;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.cp-vr{font-size:.7rem;color:#94a3b8;margin-top:.1rem}
.cp-pr{font-size:.75rem;color:#64748b;margin-top:.15rem}
.cp-side{display:flex;flex-direction:column;align-items:flex-end;gap:.3rem;flex-shrink:0}
.cp-sb{font-size:.85rem;font-weight:700;color:#0f172a}
.cp-qc{display:flex;align-items:center;gap:.2rem}
.cp-qc button{width:22px;height:22px;border:1.5px solid #e2e8f0;border-radius:5px;background:#fff;cursor:pointer;font-size:.85rem;display:flex;align-items:center;justify-content:center;padding:0;color:#475569;transition:border-color .12s,color .12s;line-height:1}
.cp-qc button:hover{border-color:var(--color-primary,#1d4ed8);color:var(--color-primary,#1d4ed8)}
.cp-qc span{font-size:.8rem;font-weight:600;min-width:20px;text-align:center}
.cp-rm{background:none;border:none;cursor:pointer;color:#e2e8f0;font-size:.85rem;padding:.1rem;line-height:1;transition:color .12s}
.cp-rm:hover{color:#ef4444}
#cp-foot{padding:.875rem 1.25rem;border-top:2px solid #f1f5f9;flex-shrink:0;display:none}
#cp-tot{display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem}
#cp-tot span{font-size:.875rem;color:#64748b}
#cp-tot strong{font-size:1.1rem;font-weight:800;color:#0f172a}
#cp-go{display:block;text-align:center;padding:.8rem 1rem;background:var(--color-primary,#1d4ed8);color:#fff;border-radius:10px;text-decoration:none;font-weight:700;font-size:.95rem;transition:opacity .15s}
#cp-go:hover{opacity:.88}
#cp-bub{position:fixed;bottom:20px;right:20px;z-index:8999;background:var(--color-primary,#1d4ed8);color:#fff;border:none;border-radius:99px;padding:.6rem 1.1rem .6rem .9rem;font-size:.88rem;font-weight:700;cursor:pointer;box-shadow:0 4px 18px rgba(0,0,0,.22);display:none;align-items:center;gap:.45rem;transition:transform .15s,box-shadow .15s;font-family:inherit}
#cp-bub:hover{transform:translateY(-2px);box-shadow:0 7px 22px rgba(0,0,0,.28)}
#cp-bub.on{display:flex}
#cp-bub-n{background:#ef4444;border-radius:99px;font-size:.65rem;padding:.1rem .38rem;font-weight:800;min-width:16px;text-align:center}
</style>

<div id="cp"><div id="cp-inner">
  <div id="cp-head">
    <h3 style="display:flex;align-items:center;gap:.45rem"><?= Theme::icon('cart',18) ?> Panier <span id="cp-nbr"></span></h3>
    <button id="cp-close" onclick="cpClose()">✕</button>
  </div>
  <div id="cp-list">
    <div id="cp-empty">Votre panier est vide</div>
  </div>
  <div id="cp-foot">
    <div id="cp-tot"><span>Total</span><strong id="cp-tv"></strong></div>
    <a id="cp-go" href="<?=u('/boutique/commande')?>">Finaliser la commande →</a>
  </div>
</div></div>

<button id="cp-bub" onclick="cpOpen()"><?= Theme::icon('cart',17) ?> Panier <span id="cp-bub-n">0</span></button>

<?php
$_cpI = [];
foreach ((array)($_SESSION['cart'] ?? []) as $_cpK => $_cpV) {
    $_cpI[] = ['key'=>(string)$_cpK, 'name'=>(string)($_cpV['name']??''), 'price'=>(float)($_cpV['price']??0), 'qty'=>(int)($_cpV['qty']??1), 'image'=>(string)($_cpV['image']??''), 'variant'=>(string)($_cpV['variant']??'')];
}
$_cpJ = json_encode($_cpI, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_QUOT|JSON_HEX_APOS);
$_cpB = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
if ($_cpB === '.') $_cpB = '';
$_cpU = u('/boutique/panier');
$_cpC = Auth::getCsrfToken();
?>
<script>
var _cp = {
  el:    document.getElementById('cp'),
  list:  document.getElementById('cp-list'),
  empty: document.getElementById('cp-empty'),
  foot:  document.getElementById('cp-foot'),
  nbr:   document.getElementById('cp-nbr'),
  tv:    document.getElementById('cp-tv'),
  bub:   document.getElementById('cp-bub'),
  bubn:  document.getElementById('cp-bub-n'),
  items: (function(){ try { return <?=$_cpJ?> || []; } catch(e){ return []; } })(),
  url:   '<?=$_cpU?>',
  csrf:  '<?=$_cpC?>',
  base:  '<?=$_cpB?>',
  pr: function(n){ return parseFloat(n).toFixed(2).replace('.',',')+'\u00a0\u20ac'; },
  es: function(s){ var d=document.createElement('div');d.textContent=String(s);return d.innerHTML; }
};

function cpRender(){
  var rows = _cp.list.querySelectorAll('.cp-row');
  rows.forEach(function(r){r.remove();});
  var sum=0, nb=0;
  _cp.items.forEach(function(it){
    nb+=it.qty; sum+=it.price*it.qty;
    var th = it.image
      ? '<div class="cp-img"><img src="'+_cp.base+'/'+it.image.replace(/^\/+/,'')+'"></div>'
      : '<div class="cp-img"><?= str_replace("'", "\\'", Theme::icon('tag', 20)) ?></div>';
    var div=document.createElement('div');
    div.className='cp-row';
    div.dataset.key=it.key;
    div.innerHTML=th
      +'<div class="cp-info"><div class="cp-nm">'+_cp.es(it.name)+'</div>'
      +(it.variant?'<div class="cp-vr">'+_cp.es(it.variant)+'</div>':'')
      +'<div class="cp-pr">'+_cp.pr(it.price)+'</div></div>'
      +'<div class="cp-side"><span class="cp-sb">'+_cp.pr(it.price*it.qty)+'</span>'
      +'<div class="cp-qc">'
      +'<button type="button" data-q="'+(it.qty-1)+'">−</button>'
      +'<span>'+it.qty+'</span>'
      +'<button type="button" data-q="'+(it.qty+1)+'">+</button>'
      +'</div>'
      +'<button type="button" class="cp-rm" data-q="0">✕</button>'
      +'</div>';
    _cp.list.appendChild(div);
  });
  var has=_cp.items.length>0;
  _cp.empty.style.display=has?'none':'block';
  _cp.foot.style.display=has?'block':'none';
  _cp.nbr.textContent=has?'('+nb+')':'';
  if(_cp.tv) _cp.tv.textContent=_cp.pr(sum);
  if(_cp.bubn) _cp.bubn.textContent=nb;
}

function cpOpen(){
  cpRender();
  _cp.el.classList.add('cp-open');
  if(_cp.bub) _cp.bub.classList.remove('on');
  try{ localStorage.setItem('cp_open','1'); }catch(e){}
}
function cpClose(){
  _cp.el.classList.remove('cp-open');
  try{ localStorage.setItem('cp_open','0'); }catch(e){}
  if(_cp.items.length>0 && _cp.bub) _cp.bub.classList.add('on');
}
function cpQty(key,qty){
  var fd=new FormData();
  fd.append('_action','update'); fd.append('key',key); fd.append('qty',qty); fd.append('csrf_token',_cp.csrf);
  fetch(_cp.url,{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(d){
    if(d && d.error){ if(window.Toast) Toast.show(d.error,'error'); return; }
    if(/boutique(\/|%2F)(panier|commande)/i.test(location.href)){ location.reload(); return; }
    if(qty<=0){ _cp.items=_cp.items.filter(function(i){return i.key!==key;}); }
    else { _cp.items=_cp.items.map(function(i){return i.key===key?Object.assign({},i,{qty:qty}):i;}); }
    cpRender();
    if(_cp.items.length===0) cpClose();
  });
}
function cpAdd(newItems){
  if(typeof _cp === 'undefined' || !_cp) return;
  if(newItems) _cp.items=newItems;
  cpOpen();
}
document.addEventListener('keydown',function(e){if(e.key==='Escape')cpClose();});
_cp.list.addEventListener('click',function(e){var b=e.target.closest('button[data-q]');if(!b)return;var r=b.closest('.cp-row');if(r)cpQty(r.dataset.key,parseInt(b.dataset.q,10));});

// Toast système
window.Toast = window.Toast || {
  show: function(msg, type) {
    var wrap = document.getElementById('toast-wrap');
    if (!wrap) return;
    var t = document.createElement('div');
    t.className = 'toast t-' + (type||'success');
    t.textContent = msg;
    wrap.appendChild(t);
    requestAnimationFrame(function(){ requestAnimationFrame(function(){ t.classList.add('t-in'); }); });
    setTimeout(function(){ t.classList.remove('t-in'); setTimeout(function(){ t.remove(); }, 300); }, 3000);
  }
};

// Init au chargement
(function(){
  if(_cp.items.length === 0) return;
  cpRender();
  if(_cp.bub) _cp.bub.classList.add('on');
})();
</script>
<?=Theme::loaderHtml()?>
<?=class_exists('Pwa') ? Pwa::footer() : ''?>
<?=class_exists('Push') && Auth::check() ? Push::boot(!in_array($module ?? '', ['login', 'register', 'paiement'], true)) : ''?>
</body>
</html>
