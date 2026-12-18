<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Admin Controller
 * Coach : accès planning + licences uniquement
 * Admin/SuperAdmin : accès complet
 */
if (!Auth::check()) { header('Location: '.u('/login')); exit; }
if (!Perm::anyAccess()) { http_response_code(403); include CC_ROOT.'/templates/403.php'; exit; }
// Mémorise l'adresse officielle du site (sert aux liens des emails : un faux en-tête Host ne peut pas la changer)
if (Auth::isAdmin() && class_exists('Seo')) Seo::baseUrl();

$section = $segments[1] ?? 'dashboard';
$subact  = $segments[2] ?? 'index';
$itemId  = (int)($segments[3] ?? 0);

// Rôles et accès : chaque partie de l'administration n'est ouverte qu'aux personnes autorisées
if (!Perm::can($section) && !(in_array($section, Perm::SUPER_ONLY, true) && Auth::isSuperAdmin())) {
    if (Helpers::isAjax() || $_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['mbx']) || isset($_GET['convs'])) { http_response_code(403); Helpers::json(['ok' => false, 'error' => 'Vous n\'avez pas accès à cette partie de l\'administration.'], 403); }
    if ($section !== 'dashboard') $_SESSION['admin_flash'] = ['type' => 'error', 'msg' => 'Vous n\'avez pas accès à « ' . Perm::label($section) . ' ». Demandez-le au super administrateur.'];
    $section = 'dashboard';
}
Perm::$granted = true;

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

function adminFlash(string $type, string $msg): void {
    $_SESSION['admin_flash'] = compact('type','msg');
}

// AJAX rapide modules/users
if (Helpers::isAjax() && $_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf()) {
    if ($section === 'modules') {
        Auth::require('superadmin');
        $slug  = Helpers::sanitize($_POST['slug'] ?? '');
        $field = in_array($_POST['field']??'',['enabled','require_login']) ? $_POST['field'] : null;
        $val   = (int)($_POST['value'] ?? 0);
        if ($slug && $field) Database::run("UPDATE cc_modules SET `$field`=? WHERE slug=?",[$val,$slug]);
        Helpers::json(['success'=>true]);
    }
    if ($section === 'users') {
        if (!Perm::can('users')) Helpers::json(['error' => 'Accès refusé'], 403);
        $uid   = (int)($_POST['user_id'] ?? 0);
        $field = in_array($_POST['field']??'',['role','status']) ? $_POST['field'] : null;
        $val   = Helpers::sanitize($_POST['value'] ?? '');
        if ($uid && $field) {
            $err = Auth::canChangeUser($uid, $field, $val);
            if ($err) Helpers::json(['error'=>$err],403);
            $oldStatus = (string)Database::scalar("SELECT status FROM cc_users WHERE id=?", [$uid]);
            Database::run("UPDATE cc_users SET `$field`=? WHERE id=?",[$val,$uid]);
            if ($field === 'status') Auth::onStatusChange($uid, $oldStatus, $val);
        }
        Helpers::json(['success'=>true]);
    }
}

$map = [
    'dashboard'  => 'dashboard',
    'users'      => 'users',
    'licences'   => 'licences',
    'planning'   => 'planning_admin',
    'forum'      => 'forum_admin',
    'shop'       => 'shop_admin',
    'gallery'    => 'gallery_admin',
    'videos'     => 'videos_admin',
    'results'    => 'results_admin',
    'articles'   => 'articles_admin',
    'pages'      => 'pages_admin',
    'contact'    => 'contact_admin',
    'tombola'    => 'tombola_admin',
    'polls'      => 'polls_admin',
    'invoices'   => 'invoices_admin',
    'logs'       => 'logs_admin',
    'pageheaders'=> 'pageheaders_admin',
    'menu'       => 'menu_admin',
    'mails'      => 'mails_admin',
    'newsletter' => 'newsletter_admin',
    'legal'      => 'legal_admin',
    'modules'    => 'modules_admin',
    'config'     => 'config_admin',
    'update'     => 'update_admin',
    'popup'      => 'popup_admin',
    'benevole'   => 'benevole_admin',
    'rteupload'  => 'rte_upload',
    'seo'        => 'seo_admin',
    'essentiel'  => 'essentiel_admin',
    'social'     => 'social_admin',
    'whatsapp'   => 'whatsapp_admin',
    'notifications' => 'notifications_admin',
    'roles'      => 'roles_admin',
];

$file = $map[$section] ?? 'dashboard';
$path = CC_ROOT . '/admin/sections/' . $file . '.php';
if (file_exists($path)) {
    include $path;
} else {
    adminFlash('error', "Section introuvable : $file");
    include CC_ROOT . '/admin/sections/dashboard.php';
}
