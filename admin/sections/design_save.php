<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Enregistrement de l'onglet « Design du site » (Admin > Paramètres > Design du site)
 * Inclus par modules_admin.php (section config). Tout est stocké dans cc_config (clés th_*).
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf() && isset($_POST['save_design'])) {

    // Textes / listes
    $texts = ['style','base','fonts','center','plate_mode','plate_text','plate_sub','title','kicker','tag','big',
              'badge_small','badge_big','marquee_text','events_count','cd_source','cd_type','cd_date','cd_label',
              'cd_place','ghost_text','tag_small','tag_big','hero_bg_opacity','cards','plate_band','plate_bg'];
    foreach ($texts as $k) {
        if (array_key_exists('th_'.$k, $_POST)) Config::set('th_'.$k, trim((string)$_POST['th_'.$k]), 'design');
    }
    // Interrupteurs (absents du POST = éteints)
    foreach (['outline_last','marquee','events','countdown','dust','tracks','hazard','ghost','nav_numbers','nav_name','reveal','strip_emoji','favicon_anim','loader'] as $k) {
        Config::set('th_'.$k, isset($_POST['th_'.$k]) ? '1' : '0', 'design');
    }
    // Textes de l'accueil partagés avec « Pages & accueil »
    foreach (['hero_subtitle','hero_btn1_label','hero_btn1_url','hero_btn2_label','hero_btn2_url'] as $k) {
        if (array_key_exists($k, $_POST)) Config::set($k, trim((string)$_POST[$k]), 'general');
    }
    // Couleurs (ex-onglet Apparence)
    foreach (['primary_color','secondary_color','scrollbar_color'] as $ck) {
        $col = trim((string)($_POST[$ck] ?? ''));
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $col)) Config::set($ck, $col, 'general');
    }
    // Polices, titre de la bannière (style classique), CSS personnalisé
    foreach (['font_heading','font_body','hero_title'] as $k) {
        if (array_key_exists($k, $_POST)) Config::set($k, Helpers::sanitize(trim((string)$_POST[$k])), 'general');
    }
    if (array_key_exists('custom_css', $_POST)) Config::set('custom_css', (string)$_POST['custom_css'], 'general');
    // Couleurs de la plaque : vide autorisé, sinon couleur valide
    foreach (['plate_band','plate_bg'] as $k) {
        $v = trim((string)($_POST['th_'.$k] ?? ''));
        if ($v !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $v)) Config::set('th_'.$k, '', 'design');
    }

    $err = [];
    // Logo du club (utilisé partout : menu, carte membre, factures, e-mails) — même dossier qu'avant
    if (!empty($_FILES['logo']['tmp_name']) && ($_FILES['logo']['error'] ?? 1) === UPLOAD_ERR_OK) {
        $up = Helpers::uploadImage($_FILES['logo'], CC_ROOT . '/assets/uploads/logos', 10, ['image/svg+xml']);
        if (empty($up['success'])) $err[] = 'Logo : ' . ($up['error'] ?? 'envoi impossible');
        if (!empty($up['success'])) Config::set('logo', 'assets/uploads/logos/' . $up['filename'], 'general');
    }

    // Fichiers : emblème (SVG/PNG), image centrale, photo de fond
    $dir = CC_ROOT . '/assets/uploads/design';
    @mkdir($dir, 0755, true);
    Helpers::protectUploadDir($dir);
    foreach (['emblem' => true, 'nav_logo' => true, 'center_image' => false, 'hero_bg' => false] as $k => $svgOk) {
        if (!empty($_POST['th_'.$k.'_remove'])) {
            Config::set('th_'.$k, '', 'design');
            if ($k === 'hero_bg') Config::set('hero_image', '', 'general');
        }
        $f = $_FILES['th_'.$k] ?? null;
        if (!$f || empty($f['tmp_name']) || $f['error'] !== UPLOAD_ERR_OK) continue;
        if ($f['size'] > 8 * 1024 * 1024) { $err[] = 'Fichier trop lourd (8 Mo max).'; continue; }
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        if ($ext === 'svg') {
            if (!$svgOk) { $err[] = 'Le SVG n\'est accepté que pour l\'emblème et le logo du menu.'; continue; }
            $svg = (string)file_get_contents($f['tmp_name']);
            // Sécurité : un SVG ne doit contenir ni script ni événement
            if (stripos($svg, '<svg') === false || Helpers::svgUnsafe($svg)) {
                $err[] = 'SVG refusé (contenu non autorisé).'; continue;
            }
            $name = $k . '_' . time() . '.svg';
            file_put_contents($dir . '/' . $name, $svg);
        } else {
            $info = @getimagesize($f['tmp_name']);
            if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
                $err[] = 'Format non reconnu (PNG, JPG, WEBP, GIF' . ($svgOk ? ' ou SVG' : '') . ').'; continue;
            }
            $ext  = image_type_to_extension($info[2], false);
            $name = $k . '_' . time() . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { $err[] = 'Envoi impossible (droits du dossier assets/uploads).'; continue; }
            if ($ext !== 'gif') Helpers::optimizeImage($dir . '/' . $name, $ext === 'jpeg' ? 'jpg' : $ext, $k === 'hero_bg' ? 2400 : 1600);
        }
        Config::set('th_'.$k, 'assets/uploads/design/' . $name, 'design');
        if ($k === 'hero_bg') Config::set('hero_image', 'assets/uploads/design/' . $name, 'general');
    }

    if ($err) adminFlash('error', implode(' ', $err));
    else adminFlash('success', 'Design enregistré.');
    Helpers::redirect(u('/admin/config?tab=design'));
}
