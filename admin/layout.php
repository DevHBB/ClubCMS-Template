<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Admin Layout
 */
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<?=Security::csrfScript()?><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=Helpers::e($pageTitle??'Admin')?> — <?=Helpers::e(Config::get('club_name','ClubCMS'))?></title>
<?=Theme::faviconTags(false)?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=<?=urlencode(Config::get('font_heading','Bebas+Neue'))?>:wght@400;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('assets/css/main.css') ?>">
<style>
:root{--color-primary:<?=Config::get('primary_color','#1d4ed8')?>;--color-secondary:<?=Config::get('secondary_color','#f59e0b')?>;--font-heading:'<?=addslashes(Config::get('font_heading','Bebas Neue'))?>',sans-serif;--font-body:'<?=addslashes(Config::get('font_body','DM Sans'))?>',sans-serif}
*{box-sizing:border-box}body{margin:0;display:flex;min-height:100vh;font-family:var(--font-body);background:#f1f5f9}
.admin-sidebar{width:210px;background:#0f172a;color:#e2e8f0;display:flex;flex-direction:column;position:fixed;top:0;left:0;bottom:0;overflow-y:auto;z-index:100;flex-shrink:0}
.admin-brand{padding:.875rem 1.1rem;font-family:var(--font-heading);font-size:1.05rem;letter-spacing:.1em;border-bottom:1px solid rgba(255,255,255,.1);display:flex;align-items:center;gap:.5rem;color:#fff;flex-shrink:0}
.admin-brand img{height:22px;object-fit:contain;max-width:110px;flex-shrink:0}
.admin-nav{padding:.4rem .6rem;flex:1;display:flex;flex-direction:column}
.admin-nav-group{font-size:.62rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:rgba(255,255,255,.3);padding:.65rem .65rem .2rem;margin-top:.2rem}
.admin-nav-item{display:flex;align-items:center;gap:.45rem;padding:.48rem .65rem;border-radius:7px;font-size:.835rem;color:rgba(255,255,255,.6);transition:all .15s;text-decoration:none;margin-bottom:1px}
.admin-nav-item:hover,.admin-nav-item.active{background:rgba(255,255,255,.12);color:#fff !important;text-decoration:none}
.admin-nav-item.active{font-weight:600}
.admin-main{margin-left:210px;flex:1;display:flex;flex-direction:column;min-width:0}
.admin-topbar{background:#fff;border-bottom:1px solid #e2e8f0;padding:.65rem 1.5rem;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:50}
.admin-topbar-left{font-family:var(--font-heading);font-size:1.2rem;letter-spacing:.05em;color:#1e293b}
.admin-topbar-right{display:flex;align-items:center;gap:.75rem;font-size:.82rem;color:#64748b}
.admin-topbar-right a{color:#64748b;text-decoration:none}
.admin-topbar-right a:hover{color:var(--color-primary)}
.admin-content{padding:1.25rem 1.5rem;flex:1}
/* Cards */
.ac{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-bottom:1.5rem}
.ac-header{padding:.75rem 1.25rem;border-bottom:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.5rem}
.ac-header h2{font-size:.95rem;font-weight:700;color:#1e293b;margin:0}
.ac-body{padding:1.25rem}
/* Table */
.at{width:100%;border-collapse:collapse;font-size:.83rem}
.at th{text-align:left;padding:.5rem 1rem;background:#f8fafc;font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b;border-bottom:1px solid #e2e8f0}
.at td{padding:.58rem 1rem;border-bottom:1px solid #f1f5f9;vertical-align:middle}
.at tr:last-child td{border-bottom:none}
.at tr:hover td{background:#fafafa}
/* Btns */
.btn{display:inline-flex;align-items:center;gap:.35rem;padding:.48rem 1rem;border-radius:7px;font-weight:600;font-size:.82rem;cursor:pointer;border:none;font-family:var(--font-body);transition:all .18s;text-decoration:none;white-space:nowrap}
.btn-primary{background:var(--color-primary);color:#fff}.btn-primary:hover{opacity:.9;text-decoration:none}
.btn-sm{padding:.28rem .65rem;font-size:.75rem}
.btn-danger{background:#fee2e2;color:#dc2626;border:1px solid #fecaca}
.btn-ghost{background:#fff;color:#374151;border:1.5px solid #e2e8f0}.btn-ghost:hover{border-color:var(--color-primary);color:var(--color-primary)}
.btn-success{background:#dcfce7;color:#166534;border:1px solid #bbf7d0}
/* Form */
.fg{display:flex;flex-direction:column;gap:.3rem;margin-bottom:.75rem}
.fg label{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b}
.fg input,.fg select,.fg textarea{width:100%;border:1.5px solid #e2e8f0;border-radius:7px;padding:.5rem .8rem;font-family:var(--font-body);font-size:.855rem;color:#1e293b;background:#fff;outline:none;transition:border-color .2s}
.fg input:focus,.fg select:focus,.fg textarea:focus{border-color:var(--color-primary);box-shadow:0 0 0 3px color-mix(in srgb,var(--color-primary) 12%,transparent)}
.fg textarea{resize:vertical;min-height:80px}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
.span2{grid-column:span 2}
/* Badge */
.badge{display:inline-block;padding:.12rem .45rem;border-radius:4px;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.badge-success{background:#dcfce7;color:#166534}.badge-warning{background:#fef3c7;color:#92400e}
.badge-error{background:#fee2e2;color:#991b1b}.badge-muted{background:#f1f5f9;color:#64748b}
.badge-primary{background:color-mix(in srgb,var(--color-primary) 12%,transparent);color:var(--color-primary)}
/* Toggle */
.toggle{position:relative;display:inline-flex;align-items:center;cursor:pointer}
.toggle input{opacity:0;width:0;position:absolute}
.toggle-track{width:38px;height:20px;background:#cbd5e1;border-radius:10px;transition:background .2s;position:relative}
.toggle-track::after{content:'';position:absolute;top:3px;left:3px;width:14px;height:14px;border-radius:50%;background:#fff;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.2)}
.toggle input:checked + .toggle-track{background:#22c55e}
.toggle input:checked + .toggle-track::after{transform:translateX(18px)}
/* Alert */
.alert{padding:.7rem 1rem;border-radius:8px;font-size:.855rem;margin-bottom:1rem;display:flex;align-items:center;gap:.5rem}
.alert-success{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}
.alert-error{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.alert-info{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af}
.alert-warning{background:#fffbeb;border:1px solid #fde68a;color:#92400e}
/* Misc */
.page-head{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.75rem;margin-bottom:1.25rem}
.page-head h1{font-family:var(--font-heading);font-size:1.7rem;letter-spacing:.05em;color:#1e293b;margin:0}
.stats-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:1rem;margin-bottom:1.5rem}
.stat-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:1rem;text-align:center}
.stat-icon{font-size:1.5rem;margin-bottom:.3rem}
.stat-val{font-size:1.7rem;font-weight:700;font-family:var(--font-heading);letter-spacing:.05em;color:#1e293b}
.stat-lbl{font-size:.68rem;color:#64748b;text-transform:uppercase;letter-spacing:.05em}
.role-badge{display:inline-block;font-size:.63rem;font-weight:700;text-transform:uppercase;padding:.1rem .38rem;border-radius:4px;letter-spacing:.05em}
.role-member{background:#dbeafe;color:#1e40af}.role-benevole{background:#ede9fe;color:#7c3aed}.role-coach{background:#d1fae5;color:#065f46}
.role-admin{background:#fef3c7;color:#92400e}.role-superadmin{background:#ede9fe;color:#4c1d95}

/* ── Hamburger mobile ── */
.admin-hamburger{display:none;flex-direction:column;gap:5px;cursor:pointer;padding:.5rem;background:none;border:none;margin-left:auto}
.admin-hamburger span{display:block;width:22px;height:2px;background:#0f172a;border-radius:2px;transition:all .3s}
.admin-sidebar-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:99}

@media(max-width:900px){
  /* Layout de base */
  body{flex-direction:column}
  .admin-sidebar{
    position:fixed;top:0;left:-100%;width:80%;max-width:280px;
    height:100vh;z-index:100;transition:left .28s ease;
    overflow-y:auto;box-shadow:4px 0 20px rgba(0,0,0,.25)
  }
  .admin-sidebar.open{left:0}
  .admin-sidebar-overlay.open{display:block}
  .admin-main{margin-left:0;width:100%}
  .admin-topbar{padding:.65rem 1rem}
  .admin-content{padding:1rem .875rem;overflow-x:hidden}
  .admin-hamburger{display:flex}
  .admin-nav{flex-direction:column;padding:.5rem}
  .admin-nav-group{display:block;margin-top:.5rem}
  .admin-nav-item{padding:.55rem .75rem;font-size:.875rem}

  /* Grilles → colonne unique */
  .form-row{grid-template-columns:1fr}
  .span2{grid-column:span 1}
  .stats-grid{grid-template-columns:repeat(2,1fr)}

  /* Tableaux → défilement horizontal (scroll latéral OK, pas de rétrécissement) */
  .at-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch;border-radius:8px}
  .at{min-width:560px;width:max-content}
  .at th,.at td{padding:.45rem .65rem;font-size:.78rem;white-space:nowrap}

  /* Page-head empile sur mobile */
  .page-head{flex-direction:column;align-items:flex-start;gap:.5rem}
  .page-head h1{font-size:1.35rem}
  .page-head>div{flex-wrap:wrap;gap:.35rem}

  /* Cards : ne pas rétrécir sous une largeur minimum */
  .ac{min-width:0;overflow:hidden}
  .ac-body{padding:.875rem;overflow-x:auto}
  .ac-header{padding:.625rem .875rem}

  /* Grilles à deux colonnes → une colonne */
  [style*="grid-template-columns:1fr 380px"],
  [style*="grid-template-columns: 1fr 380px"],
  [style*="grid-template-columns:1fr 340px"]{
    grid-template-columns:1fr !important
  }

  /* Inputs et selects ne dépassent pas */
  input,select,textarea{max-width:100%;box-sizing:border-box}

  /* Boutons en pleine largeur sur petits écrans */
  .btn-block-mobile{width:100%;justify-content:center}

  /* Barre de boutons tabs → scroll horizontal */
  .page-head + div,
  div[style*="display:flex"][style*="gap:.35rem"]{
    overflow-x:auto;
    flex-wrap:nowrap;
    padding-bottom:.25rem;
    -webkit-overflow-scrolling:touch
  }

  /* QR scanner lisible sur mobile */
  #qr-reader-main{max-width:100% !important}
  #qr-scanner-wrap{padding:.5rem !important}
}

@media(max-width:480px){
  .stats-grid{grid-template-columns:1fr 1fr}
  .admin-content{padding:.75rem .5rem}
  .btn{font-size:.78rem;padding:.4rem .75rem}
  .btn-sm{font-size:.7rem;padding:.25rem .45rem}
  /* Stats cards : texte plus petit */
  .stat-val{font-size:1.5rem !important}
  .stat-label{font-size:.72rem !important}
  /* Tables : encore plus compactes */
  .at th,.at td{padding:.35rem .5rem;font-size:.72rem}
}

/* ════ Panneau d'administration — habillage du design du site ════ */
<?php
  $admAcc  = Config::get('primary_color', '#1d4ed8');
  $admBase = Theme::get('base') ?: '#0e2a3f';
?>
:root{--accent:<?=Helpers::e($admAcc)?>;--accent-ink:<?=Theme::inkOn($admAcc)?>;--accent-hi:<?=Theme::luma($admAcc) < 110 ? 'color-mix(in srgb,'.Helpers::e($admAcc).' 55%,#fff)' : Helpers::e($admAcc)?>;
  --ink:color-mix(in srgb,<?=Helpers::e($admBase)?> 42%,#02060a);--side:264px}
body.adm{background:#f3f5f8;color:#0f172a}
.admin-sidebar{width:var(--side);background:linear-gradient(180deg,color-mix(in srgb,var(--ink) 88%,#fff 2%),var(--ink));color:#cbd5e1;
  border-right:1px solid rgba(255,255,255,.06);overflow:hidden;display:flex;flex-direction:column}
.admin-sidebar::before{content:"";position:absolute;inset:0;pointer-events:none;opacity:.05;
  background:repeating-linear-gradient(-55deg,transparent 0 22px,#fff 22px 24px);-webkit-mask:linear-gradient(transparent 55%,#000);mask:linear-gradient(transparent 55%,#000)}
.admin-brand{position:relative;display:flex;align-items:center;gap:12px;padding:20px 18px 18px;border-bottom:1px solid rgba(255,255,255,.07);text-decoration:none!important;color:#fff;font-family:var(--font-body);letter-spacing:0;font-size:1rem}
.admin-brand img{height:42px;max-width:64px;object-fit:contain;filter:drop-shadow(0 0 1px rgba(255,255,255,.5))}
.admin-brand span{display:flex;flex-direction:column;min-width:0}
.admin-brand b{font-family:var(--font-heading);font-size:1.2rem;line-height:1.02;letter-spacing:.02em;text-transform:uppercase;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.admin-brand small{font-size:.68rem;font-weight:600;letter-spacing:.18em;text-transform:uppercase;color:var(--accent-hi);margin-top:5px}
.admin-nav{position:relative;flex:1;overflow-y:auto;padding:10px 12px 16px;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.15) transparent}
.admin-nav::-webkit-scrollbar{width:6px}.admin-nav::-webkit-scrollbar-thumb{background:rgba(255,255,255,.15);border-radius:6px}
.admin-nav-group{font-size:.64rem;font-weight:700;letter-spacing:.16em;color:rgba(255,255,255,.32);padding:16px 10px 6px;margin:0}
.admin-nav-item{position:relative;display:flex;align-items:center;gap:12px;padding:9px 12px;margin:1px 0;border-radius:10px;font-size:.88rem;font-weight:500;color:rgba(255,255,255,.66);text-decoration:none!important;transition:background .18s,color .18s}
.admin-content .ic{display:inline-block;vertical-align:-3px;flex:none}
.admin-content [style*="font-size:1.5rem"]>.ic,.admin-content [style*="font-size:2rem"]>.ic,.admin-content [style*="font-size:2.5rem"]>.ic,.admin-content [style*="font-size:3rem"]>.ic,.admin-content [style*="font-size:4rem"]>.ic{width:1em;height:1em;opacity:.8}
.adm-nb{margin-left:auto;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:#ef4444;color:#fff;font-style:normal;font-size:.7rem;font-weight:800;display:inline-grid;place-items:center;line-height:1}
.admin-nav-item .ic{opacity:.75;transition:opacity .18s,transform .18s}
.admin-nav-item:hover{background:rgba(255,255,255,.07);color:#fff!important}
.admin-nav-item:hover .ic{opacity:1;transform:translateX(1px)}
.admin-nav-item.active{background:var(--accent);color:var(--accent-ink)!important;font-weight:700;box-shadow:0 8px 22px color-mix(in srgb,var(--accent) 35%,transparent)}
.admin-nav-item.active .ic{opacity:1}
.admin-side-foot{position:relative;border-top:1px solid rgba(255,255,255,.07);padding:14px 14px 16px;background:rgba(0,0,0,.18)}
.adm-me{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.adm-av{display:grid;place-items:center;width:36px;height:36px;border-radius:50%;background:var(--accent);color:var(--accent-ink);font-weight:700;font-size:.8rem;flex:none}
.adm-av-sm{width:32px;height:32px;font-size:.72rem}
.adm-av,.db-av{overflow:hidden}.av-img{width:100%;height:100%;object-fit:cover;display:block;border-radius:inherit}
.adm-me-t{display:flex;flex-direction:column;min-width:0}
.adm-me-t b{color:#fff;font-size:.85rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.adm-me-t small{color:rgba(255,255,255,.45);font-size:.72rem}
.adm-foot-links{display:flex;gap:6px}
.adm-foot-links a{flex:1;display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;border-radius:9px;background:rgba(255,255,255,.06);color:rgba(255,255,255,.75);font-size:.76rem;font-weight:600;text-decoration:none!important;transition:background .18s,color .18s}
.adm-foot-links a:hover{background:rgba(255,255,255,.12);color:#fff}
.admin-main{margin-left:var(--side)}
.admin-topbar{height:64px;padding:0 28px;background:rgba(243,245,248,.85);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);border-bottom:1px solid #e5e9f0}
.admin-topbar-left{font-family:var(--font-heading);font-size:1.35rem;letter-spacing:.02em;text-transform:uppercase;color:#0f172a}
.admin-topbar-right{gap:12px}
.adm-top-btn{display:inline-flex;align-items:center;gap:8px;height:36px;padding:0 14px;border-radius:999px;border:1px solid #dbe1ea;background:#fff;color:#334155!important;font-weight:600;font-size:.8rem;text-decoration:none!important;transition:border-color .2s}
.adm-top-btn:hover{border-color:var(--accent)}
.admin-content{padding:26px 28px 40px}
.page-head h1{font-family:var(--font-heading);text-transform:uppercase;letter-spacing:.02em;font-size:2rem}
.ac{border-radius:16px;border-color:#e5e9f0;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.ac-header{padding:14px 20px}.ac-body{padding:20px}
.btn{border-radius:10px}
.btn-primary{background:var(--accent);color:var(--accent-ink)}
.admin-hamburger{margin-left:0;margin-right:10px}
@media(max-width:900px){
  :root{--side:290px}
  .admin-sidebar{width:86%;max-width:var(--side);left:-100%;height:100vh;height:100dvh;overflow:hidden!important;box-shadow:20px 0 50px rgba(0,0,0,.35)}
  .admin-sidebar.open{left:0}
  .admin-main{margin-left:0}
  .admin-topbar{height:58px;padding:0 14px}
  .admin-topbar-left{font-size:1.15rem;flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .adm-top-btn span{display:none}
  .adm-top-btn{width:36px;padding:0;justify-content:center}
  .admin-content{padding:16px 12px 30px}
  .admin-nav-item{padding:11px 12px;font-size:.92rem}
  .admin-sidebar-overlay{background:rgba(2,6,10,.55);-webkit-backdrop-filter:blur(2px);backdrop-filter:blur(2px)}
  .page-head h1{font-size:1.6rem}
}
.be-tool[data-tip],.be-btn[data-tip]{position:relative}
.be-tool[data-tip]:hover::after,.be-btn[data-tip]:hover::after{content:attr(data-tip);position:absolute;left:50%;top:calc(100% + 6px);transform:translateX(-50%);white-space:nowrap;padding:5px 10px;border-radius:999px;background:var(--color-primary,#e3122d);color:#fff;font:700 11px/1 inherit;letter-spacing:.02em;pointer-events:none;z-index:30;box-shadow:0 6px 16px rgba(0,0,0,.18)}
@media(hover:none){.be-tool[data-tip]:hover::after,.be-btn[data-tip]:hover::after{display:none}}
</style>
</head>
<body class="adm">
<?php
// ── Menu de l'administration (icônes SVG, aucune emoji) ──────────
$tabNow = $_GET['tab'] ?? '';
$admMenu = [
  ['Général', true, [
    ['dashboard', '/admin', 'home', 'Tableau de bord', true],
    ['essentiel', '/admin/essentiel', 'shield', "L'essentiel", Auth::isAdmin()],
    ['users', '/admin/users', 'users', 'Membres', Auth::isAdmin()],
    ['licences', '/admin/licences', 'file', 'Licences', true],
  ]],
  ['Contenu', Auth::isAdmin(), [
    ['pages:home', '/admin/pages?tab=homepage', 'home', 'Accueil', true],
    ['pages:list', '/admin/pages?tab=pages', 'page', 'Pages', true],
    ['articles', '/admin/articles', 'news', 'Articles', true],
    ['menu', '/admin/menu', 'link', 'Menu', true],
    ['seo', '/admin/seo', 'globe', 'Référencement Google', true],
    ['legal', '/admin/legal', 'scale', 'Mentions légales', true],
    ['contact', '/admin/contact', 'mail', 'Contact', true],
  ]],
  ['Modules', true, [
    ['planning', '/admin/planning', 'calendar', 'Planning', true],
    ['benevole', '/admin/benevole', 'hands', 'Bénévoles', Auth::isAdmin() || Auth::canAccessBenevole()],
    ['forum', '/admin/forum', 'chat', 'Forum', Auth::isAdmin()],
    ['shop', '/admin/shop', 'cart', 'Boutique', Auth::isAdmin()],
    ['invoices', '/admin/invoices', 'receipt', 'Facturation', Auth::isAdmin()],
    ['results', '/admin/results', 'trophy', 'Résultats', Auth::isAdmin()],
    ['videos', '/admin/videos', 'video', 'Vidéos', Auth::isAdmin()],
    ['gallery', '/admin/gallery', 'image', 'Galerie', Auth::isAdmin()],
    ['tombola', '/admin/tombola', 'ticket', 'Tombola', Auth::isAdmin()],
    ['polls', '/admin/polls', 'chart', 'Sondages', Auth::isAdmin()],
  ]],
  ['Communication', Auth::isAdmin(), [
    ['social', '/admin/social', 'share', 'Réseaux sociaux', true],
    ['whatsapp', '/admin/whatsapp', 'chat', 'WhatsApp', true],
    ['mails', '/admin/mails', 'template', 'Modèles emails', true],
    ['newsletter', '/admin/newsletter', 'send', 'Newsletter', true],
    ['popup', '/admin/popup', 'megaphone', 'Pop-up annonces', true],
  ]],
  ['Système', Auth::isSuperAdmin(), [
    ['config:design', '/admin/config?tab=design', 'palette', 'Design du site', true],
    ['config', '/admin/config', 'settings', 'Paramètres', true],
    ['update', '/admin/update', 'refresh', 'Mise à jour', true],
    ['roles', '/admin/roles', 'lock', 'Rôles et accès', true],
    ['logs', '/admin/logs', 'list', (Auth::isSuperAdmin() ? 'Journal et sauvegardes' : 'Journal'), true],
  ]],
];
// Pastilles « à traiter » dans le menu
$admBadges = [];
try {
    if (Perm::anyAccess()) {
        $admBadges['users']   = (int)Database::scalar("SELECT COUNT(*) FROM cc_users WHERE status='pending' AND email_verified=1");
        $admBadges['contact'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_contact_messages WHERE read_at IS NULL");
        if (class_exists('Mailbox')) $admBadges['contact'] += Mailbox::unread(); // + emails non lus de la boîte mail du club
        if (class_exists('Community')) $admBadges['logs'] = Community::openReports(); // discussions signalées par des membres
        $admBadges['gallery'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_gallery_submissions WHERE status='pending'");
        $admBadges['shop']    = (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_orders WHERE status IN ('pending','paid')"); // à traiter : à payer + à préparer
        if (class_exists('Meta')) $admBadges['social'] = Meta::unread();
        if (class_exists('WhatsApp')) $admBadges['whatsapp'] = WhatsApp::unread(); // conversations Messenger / Instagram non lues
    }
    // (pas de pastille « Licences » : la validation se fait sur le site de la FFM)
    $admBadges['planning'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_planning_bookings b JOIN cc_planning_slots s ON s.id=b.slot_id WHERE b.status='pending' AND s.date_end >= NOW()");
} catch (Throwable $e) {}
$isActive = function ($key) use ($section, $tabNow) {
    if ($key === 'pages:home') return $section === 'pages' && ($tabNow === '' || $tabNow === 'homepage');
    if ($key === 'pages:list') return ($section === 'pages' && $tabNow === 'pages') || $section === 'pageheaders';
    if ($key === 'config:design') return $section === 'config' && $tabNow === 'design';
    if ($key === 'config') return $section === 'config' && $tabNow !== 'design';
    return $section === $key;
};
$au = Auth::user();
$admLogo = Theme::navLogoUrl();
?>
<aside class="admin-sidebar" id="adm-side">
  <a class="admin-brand" href="<?=u('/admin')?>">
    <?php if ($admLogo): ?><img src="<?=Helpers::e($admLogo)?>" alt=""><?php endif; ?>
    <span><b><?=Helpers::e(Config::get('club_name','ClubCMS'))?></b><small>Administration</small></span>
  </a>
  <nav class="admin-nav" id="adm-nav">
    <?php foreach ($admMenu as [$grp, $show, $items]):
      // Rôles et accès : seules les parties autorisées apparaissent
      $vis = array_filter($items, fn($i) => Perm::can(explode(':', $i[0])[0])); if (!$vis) continue; ?>
    <div class="admin-nav-group"><?=$grp?></div>
    <?php foreach ($vis as [$key, $url, $ic, $label]): $nb = (int)($admBadges[$key] ?? 0); ?>
    <a href="<?=u($url)?>" class="admin-nav-item<?=$isActive($key) ? ' active' : ''?>"><?=Theme::icon($ic, 18)?><span><?=$label?></span><?php if ($nb): ?><i class="adm-nb" aria-label="<?=$nb?> à traiter"><?=$nb > 99 ? '99+' : $nb?></i><?php endif; ?></a>
    <?php endforeach; endforeach; ?>
  </nav>
  <div class="admin-side-foot">
    <div class="adm-me">
      <span class="adm-av"><?=Helpers::avatar($au)?></span>
      <span class="adm-me-t"><b><?=Helpers::e(trim(($au['firstname'] ?? '') . ' ' . ($au['lastname'] ?? '')))?></b><small><?=Auth::ROLE_LABELS[$au['role']] ?? ucfirst($au['role'])?></small></span>
    </div>
    <div class="adm-foot-links">
      <a href="<?=u('/')?>" target="_blank" rel="noopener"><?=Theme::icon('external', 16)?>Voir le site</a>
      <a href="<?=u('/logout')?>"><?=Theme::icon('logout', 16)?>Déconnexion</a>
    </div>
  </div>
</aside>

<div class="admin-main">
  <div class="admin-topbar">
    <button class="admin-hamburger" id="admin-hamburger" onclick="toggleAdminMenu()" aria-label="Menu">
      <span></span><span></span><span></span>
    </button>
    <span class="admin-topbar-left"><?=Helpers::e(Theme::removeEmoji($pageTitle ?? 'Admin'))?></span>
    <div class="admin-topbar-right">
      <a class="adm-top-btn adm-top-bell<?=($section ?? '') === 'notifications' ? ' on' : ''?>" href="<?=u('/admin/notifications')?>" aria-label="Mes notifications"><?=Theme::icon('bell', 16)?><span>Notifications</span></a>
      <a class="adm-top-btn" href="<?=u('/')?>" target="_blank" rel="noopener"><?=Theme::icon('eye', 16)?><span>Voir le site</span></a>
      <span class="adm-av adm-av-sm"><?=Helpers::avatar($au)?></span>
    </div>
  </div>
  <div class="admin-content">
    <?php if($flash): ?><div class="alert alert-<?=$flash['type']?>"><?=Helpers::e($flash['msg'])?></div><?php endif; ?>
    <?php
    $admHtml = $content ?? '';
    $admHtml = preg_replace_callback('#<(h1|h2)\b([^>]*)>(.*?)</\1>#su', function ($m) {
        return '<' . $m[1] . $m[2] . '>' . trim(Theme::removeEmoji($m[3])) . '</' . $m[1] . '>';
    }, $admHtml) ?? $admHtml;
    $admHtml = preg_replace_callback('#<a\b([^>]*class="btn [^"]*(?:btn-primary|btn-ghost)[^"]*"[^>]*)>(.*?)</a>#su', function ($m) {
        $clean = trim(Theme::removeEmoji($m[2]));
        return trim(strip_tags($clean)) === '' ? $m[0] : '<a' . $m[1] . '>' . $clean . '</a>';
    }, $admHtml) ?? $admHtml;
    echo $admHtml;
    ?>
  </div>
</div>
<script src="<?= asset('assets/js/main.js') ?>"></script>
<script>window.csrfToken='<?=Auth::csrfToken()?>';
async function apiPost(url,data){
  // '/admin/x?y=1' -> index.php?route=admin/x&y=1 (fonctionne avec ou sans réécriture d'URL)
  if(url.charAt(0)==='/'&&url.indexOf('index.php')<0){var q=url.slice(1).split('?');url='<?=CC_BASE?>/index.php?route='+q[0]+(q[1]?'&'+q[1]:'');}
  var fd=new URLSearchParams();Object.keys(data||{}).forEach(function(k){fd.append(k,data[k]);});
  fd.append('csrf_token',document.querySelector('meta[name="csrf-token"]').content);
  const r=await fetch(url,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/x-www-form-urlencoded'},body:fd.toString()});
  try{return await r.json();}catch(e){return {error:'Réponse invalide'};}
}</script>
<?=$extraJs??''?>
<div class="admin-sidebar-overlay" id="admin-overlay" onclick="closeAdminMenu()"></div>
<script>
function toggleAdminMenu(){
  document.querySelector('.admin-sidebar').classList.toggle('open');
  document.getElementById('admin-overlay').classList.toggle('open');
}
function closeAdminMenu(){
  document.querySelector('.admin-sidebar').classList.remove('open');
  document.getElementById('admin-overlay').classList.remove('open');
}
window.addEventListener('resize',function(){
  if(window.innerWidth>900) closeAdminMenu();
});
(function(){
  var nav=document.getElementById('adm-nav'); if(!nav) return;
  var K='ccAdmNavScroll';
  try{var y=sessionStorage.getItem(K); if(y!==null) nav.scrollTop=+y;}catch(e){}
  var act=nav.querySelector('.admin-nav-item.active');
  if(act){var r=act.getBoundingClientRect(),n=nav.getBoundingClientRect();
    if(r.top<n.top||r.bottom>n.bottom) nav.scrollTop+=r.top-n.top-n.height/2+r.height/2;}
  var save=function(){try{sessionStorage.setItem(K,nav.scrollTop);}catch(e){}};
  nav.addEventListener('scroll',save,{passive:true});
  nav.querySelectorAll('a').forEach(function(a){a.addEventListener('click',save);});
})();
</script>
<style>
/* Téléphone : chaque ligne de tableau devient une fiche lisible (plus besoin de défiler sur le côté) */
@media (max-width:640px){
  .at.at-cards{min-width:0;width:100%}
  .at.at-cards thead{display:none}
  .at.at-cards,.at.at-cards tbody,.at.at-cards tr,.at.at-cards td{display:block;width:100%}
  .at.at-cards tr{background:#fff;border:1px solid #e5e9f0;border-radius:14px;padding:.55rem .8rem;margin:0 0 .6rem}
  .at.at-cards tr:hover td{background:none}
  .at.at-cards td{display:flex;align-items:center;justify-content:space-between;gap:.8rem;border:0;padding:.32rem 0;font-size:.85rem;white-space:normal;text-align:right;min-height:0}
  .at.at-cards td[data-l]::before{content:attr(data-l);font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;text-align:left;flex:none;max-width:45%}
  .at.at-cards td:not([data-l]),.at.at-cards td[colspan]{justify-content:flex-start;text-align:left}
  .at.at-cards td:empty{display:none}
  .at.at-cards td>*{max-width:100%}
  .at-wrap:has(.at-cards){overflow:visible;background:none;border:0;box-shadow:none}
}
</style>
<?php if (class_exists('Mailbox') && Perm::can('contact') && Mailbox::unreadStale()): ?>
<script>/* Emails non lus : actualisés en arrière-plan */
fetch(<?=json_encode(u('/admin/contact?tab=mail&mbx=unread'))?>,{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){
  if(!j||typeof j.n!=='number')return;
  var l=[].filter.call(document.querySelectorAll('a.admin-nav-item'),function(x){return /admin\/contact$/.test(x.getAttribute('href'))})[0];
  if(!l)return; var b=l.querySelector('.adm-nb'), base=<?=(int)(($admBadges['contact'] ?? 0) - Mailbox::unread())?>, n=base+j.n;
  if(n>0){if(!b){b=document.createElement('i');b.className='adm-nb';l.appendChild(b)}b.textContent=n>99?'99+':n}else if(b)b.remove();
}).catch(function(){});
</script>
<?php endif; ?>
<?php if (class_exists('Meta') && Perm::can('social') && Meta::unreadStale()): ?>
<script>/* Compteur de messages non lus : actualisé en arrière-plan, sans ralentir la page */
fetch(<?=json_encode(u('/admin/social?unread=1'))?>,{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){
  if(!j||typeof j.n!=='number')return;
  var l=[].filter.call(document.querySelectorAll('a.admin-nav-item'),function(x){return /admin\/social$/.test(x.getAttribute('href'))})[0];
  if(!l)return; var b=l.querySelector('.adm-nb');
  if(j.n>0){if(!b){b=document.createElement('i');b.className='adm-nb';l.appendChild(b)}b.textContent=j.n>99?'99+':j.n}else if(b)b.remove();
}).catch(function(){});
</script>
<?php endif; ?>
<script>
/* Libellés des colonnes recopiés sur chaque case (affichage en fiches sur téléphone) */
(function(){
  document.querySelectorAll('table.at').forEach(function(t){
    var hs=[].map.call(t.querySelectorAll('thead th'),function(h){return h.textContent.trim()});
    if(!hs.length) return;
    t.classList.add('at-cards');
    t.querySelectorAll('tbody tr').forEach(function(tr){
      var i=0;[].forEach.call(tr.children,function(td){
        if(td.hasAttribute('colspan')&&+td.getAttribute('colspan')>1){i+=+td.getAttribute('colspan');return}
        var l=hs[i++]; if(l&&!td.hasAttribute('data-l')) td.setAttribute('data-l',l);
      });
    });
  });
})();
</script>
<?=class_exists('Push') ? Push::boot(($section ?? '') !== 'notifications') : ''?>
<style>.adm-top-bell.on{border-color:var(--accent,var(--color-primary));color:var(--accent,var(--color-primary))!important}@media (max-width:700px){.adm-top-btn span{display:none}.adm-top-btn{padding:0 10px}}</style>
</body></html>
