<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Réseaux sociaux : publier sur Facebook / Instagram (posts, stories, reels),
 * suivre les publications et commentaires, messages privés et réponses automatiques
 */
Auth::require('admin');

$tab = in_array($_GET['tab'] ?? '', ['publier', 'news', 'publications', 'messages', 'auto', 'reglages'], true) ? $_GET['tab'] : 'publier';
$socialDir = CC_ROOT . '/assets/uploads/social';

/** Prépare une image pour Instagram (JPEG, 1440 px max) ; renvoie son adresse publique */
$toJpeg = function (string $src, int $max = 1440) use ($socialDir): ?string {
    if (!is_file($src)) return null;
    @mkdir($socialDir, 0755, true); Helpers::protectUploadDir($socialDir);
    $info = @getimagesize($src); if (!$info) return null;
    $im = match ($info[2]) { IMAGETYPE_JPEG => @imagecreatefromjpeg($src), IMAGETYPE_PNG => @imagecreatefrompng($src), IMAGETYPE_WEBP => @imagecreatefromwebp($src), IMAGETYPE_GIF => @imagecreatefromgif($src), default => false };
    if (!$im) return null;
    $w = imagesx($im); $h = imagesy($im);
    if ($w > $max || $h > $max) { $r = min($max / $w, $max / $h); $nw = (int)($w * $r); $nh = (int)($h * $r); $t = imagecreatetruecolor($nw, $nh); imagecopyresampled($t, $im, 0, 0, 0, 0, $nw, $nh, $w, $h); imagedestroy($im); $im = $t; $w = $nw; $h = $nh; }
    $bg = imagecreatetruecolor($w, $h); imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255)); imagecopy($bg, $im, 0, 0, 0, 0, $w, $h);
    $name = 'post_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.jpg';
    imagejpeg($bg, $socialDir . '/' . $name, 88); imagedestroy($bg); imagedestroy($im);
    return Seo::origin() . asset('assets/uploads/social/' . $name);
};

// ── Réglages de l'appli Meta ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['meta_app_save'])) {
    $id = preg_replace('/[^0-9]/', '', (string)($_POST['meta_app_id'] ?? ''));
    $sec = preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['meta_app_secret'] ?? ''));
    Config::set('meta_app_id', $id, 'social');
    if ($sec !== '') Config::set('meta_app_secret', $sec, 'social');
    adminFlash('success', 'Appli Meta enregistrée.');
    Helpers::redirect(u('/admin/social?tab=reglages'));
}
if (isset($_GET['connect']) && Meta::appReady()) { header('Location: ' . Meta::connectUrl()); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['meta_disconnect'])) { Meta::disconnect(); adminFlash('success', 'Page déconnectée.'); Helpers::redirect(u('/admin/social?tab=reglages')); }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['meta_choose']) && !empty($_SESSION['meta_pages'])) {
    foreach ($_SESSION['meta_pages'] as $pg) if ($pg['id'] === (string)$_POST['meta_choose']) { Meta::choosePage($pg); adminFlash('success', 'Page « ' . $pg['name'] . ' » connectée.'); }
    unset($_SESSION['meta_pages']);
    Helpers::redirect(u('/admin/social'));
}

// ── Publier ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['publish'])) {
    @set_time_limit(180);
    $kind = $_POST['kind'] ?? ((array)($_POST['formats'] ?? []))[0] ?? 'post'; // sans JavaScript : le premier format coché
    $kind = in_array($kind, ['post', 'story', 'reel'], true) ? $kind : 'post';
    $wanted  = (array)($_POST['targets'] ?? []);
    $toSite  = in_array('site', $wanted, true) && $kind !== 'story'; // une story dure 24 h : pas de news
    $targets = Meta::connected() ? array_values(array_intersect($wanted, ['fb', 'ig'])) : [];
    $text = trim(mb_substr((string)($_POST['text'] ?? ''), 0, 2200));
    $link = ''; $images = []; $video = '';
    // Article du site partagé
    if (($aid = (int)($_POST['article_id'] ?? 0)) && ($art = Database::one("SELECT slug, cover FROM cc_articles WHERE id=? AND published=1", [$aid]))) {
        $link = Seo::origin() . u('/actualites/' . $art['slug']);
        if ($art['cover'] && preg_match('~^assets/uploads/[\w/.\-]+$~', $art['cover']) && ($j = $toJpeg(CC_ROOT . '/' . $art['cover']))) $images[] = $j;
    }
    // Photos envoyées
    if (!empty($_FILES['photos']['name'][0])) {
        foreach ($_FILES['photos']['tmp_name'] as $i => $tmp) {
            if (($_FILES['photos']['error'][$i] ?? 4) !== UPLOAD_ERR_OK || count($images) >= 10) continue;
            $up = Helpers::uploadImage(['name' => $_FILES['photos']['name'][$i], 'type' => $_FILES['photos']['type'][$i], 'tmp_name' => $tmp, 'error' => 0, 'size' => $_FILES['photos']['size'][$i]], $socialDir, 15);
            if ($up['success'] && ($j = $toJpeg($socialDir . '/' . $up['filename']))) { $images[] = $j; @unlink($socialDir . '/' . $up['filename']); }
        }
    }
    // Vidéo (reel / story vidéo)
    if (!empty($_FILES['video']['tmp_name']) && ($_FILES['video']['error'] ?? 4) === UPLOAD_ERR_OK) {
        $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, $_FILES['video']['tmp_name']); finfo_close($fi);
        if (in_array($mime, ['video/mp4', 'video/quicktime'], true) && $_FILES['video']['size'] <= 300 * 1048576) {
            @mkdir($socialDir, 0755, true); Helpers::protectUploadDir($socialDir);
            $vn = 'video_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . ($mime === 'video/mp4' ? '.mp4' : '.mov');
            if (move_uploaded_file($_FILES['video']['tmp_name'], $socialDir . '/' . $vn)) $video = Seo::origin() . asset('assets/uploads/social/' . $vn);
        }
    }
    if (!$targets && !$toSite) adminFlash('error', 'Cochez au moins un endroit où publier (Facebook, Instagram ou le site).');
    elseif ($text === '' && !$images && $video === '') adminFlash('error', 'Écrivez un texte ou ajoutez une photo.');
    else {
        $res = $targets ? Meta::publish($targets, $kind, $text, $images, $video, $link) : [];
        if ($toSite) {
            // News de l'accueil : mêmes texte et photo, avec les liens vers Facebook / Instagram
            $local = fn(string $url) => preg_match('~/(assets/uploads/social/[\w.\-]+)$~', $url, $mm) ? $mm[1] : null;
            $ids = [];
            if (!empty($res['fb']['ok']) && !empty($res['fb']['id'])) $ids['fb'] = $res['fb']['id'];
            if (!empty($res['ig']['ok']) && !empty($res['ig']['id'])) { $ids['ig'] = $res['ig']['id']; $ids['ig_url'] = Meta::igPermalink((string)$res['ig']['id']); }
            try {
                News::create($text, $images ? $local($images[0]) : null, $video !== '' ? $local($video) : null, $link ?: null, $ids);
                $res['site'] = ['ok' => true, 'msg' => 'Publié en news sur l\'accueil du site'];
            } catch (Throwable $e) { error_log('News : ' . $e->getMessage()); $res['site'] = ['ok' => false, 'msg' => 'Site : la news n\'a pas pu être enregistrée.']; }
        }
        $okMsgs = array_column(array_filter($res, fn($r) => $r['ok']), 'msg');
        $koMsgs = array_column(array_filter($res, fn($r) => !$r['ok']), 'msg');
        adminFlash($koMsgs ? ($okMsgs ? 'warning' : 'error') : 'success', implode(' - ', array_merge($okMsgs, $koMsgs)));
    }
    Helpers::redirect(u('/admin/social?tab=publier'));
}

// ── Publication en direct (studio) ─────────────────────────────
// 1) « job_create » : le site reçoit les fichiers et prépare les étapes (rapide)
// 2) « job_run » : la page lance chaque étape en même temps (Facebook, Instagram, site) et affiche l'avancement.
//    Chaque étape continue côté serveur même si on quitte la page.

/** Story 1080×1920 : la photo entière au centre, sur un fond flou de la même photo */
$toStory = function (string $src) use ($socialDir): ?string {
    $info = @getimagesize($src); if (!$info) return null;
    $im = match ($info[2]) { IMAGETYPE_JPEG => @imagecreatefromjpeg($src), IMAGETYPE_PNG => @imagecreatefrompng($src), IMAGETYPE_WEBP => @imagecreatefromwebp($src), default => false };
    if (!$im) return null;
    $w = imagesx($im); $h = imagesy($im); $W = 1080; $H = 1920;
    $out = imagecreatetruecolor($W, $H);
    // fond : la photo en plein écran, très floue et assombrie
    $sw = 54; $sh = 96; $small = imagecreatetruecolor($sw, $sh);
    $r = max($sw / $w, $sh / $h); $cw = (int)ceil($sw / $r); $ch = (int)ceil($sh / $r);
    imagecopyresampled($small, $im, 0, 0, (int)(($w - $cw) / 2), (int)(($h - $ch) / 2), $sw, $sh, $cw, $ch);
    for ($i = 0; $i < 6; $i++) imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
    imagefilter($small, IMG_FILTER_BRIGHTNESS, -40);
    imagecopyresampled($out, $small, 0, 0, 0, 0, $W, $H, $sw, $sh);
    // photo entière au centre
    $r = min($W / $w, $H / $h); $nw = (int)($w * $r); $nh = (int)($h * $r);
    imagecopyresampled($out, $im, (int)(($W - $nw) / 2), (int)(($H - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
    $name = 'story_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.jpg';
    imagejpeg($out, $socialDir . '/' . $name, 88); imagedestroy($out); imagedestroy($im); imagedestroy($small);
    return Seo::origin() . asset('assets/uploads/social/' . $name);
};
$stepLabels = ['site' => 'News sur le site', 'fb_post' => 'Facebook : publication', 'ig_post' => 'Instagram : publication', 'fb_story' => 'Facebook : story',
    'ig_story' => 'Instagram : story', 'fb_reel' => 'Facebook : reel', 'ig_reel' => 'Instagram : reel'];
$jobSteps = function (int $jid) use ($stepLabels): array {
    return array_map(fn($r) => ['step' => $r['step'], 'label' => $stepLabels[$r['step']] ?? $r['step'], 'state' => $r['state'], 'msg' => (string)$r['msg']],
        Database::all("SELECT step, state, msg FROM cc_social_job_steps WHERE job_id=? ORDER BY FIELD(step,'site','fb_post','ig_post','fb_reel','ig_reel','fb_story','ig_story')", [$jid]));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['job_create'])) {
    $formats = array_values(array_intersect((array)($_POST['formats'] ?? []), ['post', 'story', 'reel']));
    $wanted  = (array)($_POST['targets'] ?? []);
    $nets    = Meta::connected() ? array_values(array_intersect($wanted, ['fb', 'ig'])) : [];
    if (!Meta::igId()) $nets = array_values(array_diff($nets, ['ig']));
    $toSite  = in_array('site', $wanted, true) && array_intersect($formats, ['post', 'reel']);
    $text = trim(mb_substr((string)($_POST['text'] ?? ''), 0, 2200));
    $link = ''; $images = []; $video = ''; $story = '';
    if (($aid = (int)($_POST['article_id'] ?? 0)) && ($art = Database::one("SELECT slug, cover FROM cc_articles WHERE id=? AND published=1", [$aid]))) {
        $link = Seo::origin() . u('/actualites/' . $art['slug']);
        if (empty($_FILES['photos']['name'][0]) && $art['cover'] && preg_match('~^assets/uploads/[\w/.\-]+$~', $art['cover']) && ($j = $toJpeg(CC_ROOT . '/' . $art['cover']))) $images[] = $j;
    }
    if (!empty($_FILES['photos']['name'][0])) {
        foreach ($_FILES['photos']['tmp_name'] as $i => $tmp) {
            if (($_FILES['photos']['error'][$i] ?? 4) !== UPLOAD_ERR_OK || count($images) >= 10) continue;
            $up = Helpers::uploadImage(['name' => $_FILES['photos']['name'][$i] ?: 'photo.jpg', 'type' => $_FILES['photos']['type'][$i], 'tmp_name' => $tmp, 'error' => 0, 'size' => $_FILES['photos']['size'][$i]], $socialDir, 15);
            if ($up['success'] && ($j = $toJpeg($socialDir . '/' . $up['filename']))) { $images[] = $j; @unlink($socialDir . '/' . $up['filename']); }
        }
    }
    if (!empty($_FILES['story_photo']['tmp_name']) && ($_FILES['story_photo']['error'] ?? 4) === UPLOAD_ERR_OK) {
        $up = Helpers::uploadImage(['name' => 'story.jpg', 'type' => $_FILES['story_photo']['type'], 'tmp_name' => $_FILES['story_photo']['tmp_name'], 'error' => 0, 'size' => $_FILES['story_photo']['size']], $socialDir, 15);
        if ($up['success'] && ($j = $toJpeg($socialDir . '/' . $up['filename'], 1920))) { $story = $j; @unlink($socialDir . '/' . $up['filename']); }
    }
    if (!empty($_FILES['video']['tmp_name']) && ($_FILES['video']['error'] ?? 4) === UPLOAD_ERR_OK) {
        $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, $_FILES['video']['tmp_name']); finfo_close($fi);
        if (in_array($mime, ['video/mp4', 'video/quicktime'], true) && $_FILES['video']['size'] <= 300 * 1048576) {
            @mkdir($socialDir, 0755, true); Helpers::protectUploadDir($socialDir);
            $vn = 'video_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . ($mime === 'video/mp4' ? '.mp4' : '.mov');
            if (move_uploaded_file($_FILES['video']['tmp_name'], $socialDir . '/' . $vn)) $video = Seo::origin() . asset('assets/uploads/social/' . $vn);
        }
    } elseif (!empty($_FILES['video']['name']) && ($_FILES['video']['error'] ?? 0) !== UPLOAD_ERR_OK) {
        Helpers::json(['ok' => false, 'error' => 'La vidéo est trop lourde pour le serveur (' . ini_get('upload_max_filesize') . ' maximum). Raccourcissez-la ou réduisez sa qualité.']);
    }
    if (in_array('story', $formats, true) && $story === '' && $video === '' && $images && ($loc = CC_ROOT . '/assets/uploads/social/' . basename((string)parse_url($images[0], PHP_URL_PATH))) && is_file($loc)) $story = (string)$toStory($loc);

    if (!$formats) Helpers::json(['ok' => false, 'error' => 'Choisissez au moins : publication, story ou reel.']);
    if (!$nets && !$toSite) Helpers::json(['ok' => false, 'error' => 'Choisissez au moins un endroit : Facebook, Instagram ou le site.']);
    if ($text === '' && !$images && $video === '') Helpers::json(['ok' => false, 'error' => 'Écrivez un texte ou ajoutez une photo.']);

    // Étapes (une étape impossible est marquée tout de suite, avec son explication)
    $steps = [];
    if ($toSite) $steps['site'] = ['wait', ''];
    foreach ($nets as $n) {
        if (in_array('post', $formats, true)) $steps[$n . '_post'] = ($n === 'ig' && !$images && $video === '') ? ['ko', 'Sur Instagram, une publication a toujours une photo ou une vidéo.'] : ['wait', ''];
        if (in_array('reel', $formats, true)) $steps[$n . '_reel'] = $video === '' ? ['ko', 'Un reel a besoin d\'une vidéo.'] : ['wait', ''];
        if (in_array('story', $formats, true)) $steps[$n . '_story'] = ($story === '' && $video === '') ? ['ko', 'Une story a besoin d\'une photo ou d\'une vidéo.'] : ['wait', ''];
    }
    Database::run("DELETE s FROM cc_social_job_steps s JOIN cc_social_jobs j ON j.id=s.job_id WHERE j.created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    Database::run("DELETE FROM cc_social_jobs WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $jid = (int)Database::insert("INSERT INTO cc_social_jobs (user_id, payload, created_at) VALUES (?,?,NOW())",
        [(int)(Auth::user()['id'] ?? 0), json_encode(['text' => $text, 'link' => $link, 'images' => $images, 'video' => $video, 'story' => $story, 'formats' => $formats], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    foreach ($steps as $st => [$state, $msg]) Database::run("INSERT INTO cc_social_job_steps (job_id, step, state, msg, updated_at) VALUES (?,?,?,?,NOW())", [$jid, $st, $state, $msg ?: null]);
    if (class_exists('ActivityLog')) ActivityLog::log('social_publish', 'social', $jid, ['formats' => implode(',', $formats), 'targets' => implode(',', $nets) . ($toSite ? ',site' : '')]);
    Helpers::json(['ok' => true, 'id' => $jid, 'steps' => $jobSteps($jid)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['job_run'], $_POST['step'])) {
    $jid = (int)$_POST['job_run']; $step = (string)$_POST['step'];
    $job = Database::one("SELECT * FROM cc_social_jobs WHERE id=?", [$jid]);
    if (!$job || !isset($stepLabels[$step])) Helpers::json(['ok' => false, 'error' => 'Publication introuvable.'], 404);
    // Une seule exécution par étape, même si la page est ouverte deux fois
    if (!Database::run("UPDATE cc_social_job_steps SET state='run', updated_at=NOW() WHERE job_id=? AND step=? AND state='wait'", [$jid, $step])) {
        $cur = Database::one("SELECT state, msg FROM cc_social_job_steps WHERE job_id=? AND step=?", [$jid, $step]);
        Helpers::json(['ok' => true, 'state' => $cur['state'] ?? 'ko', 'msg' => (string)($cur['msg'] ?? '')]);
    }
    @session_write_close(); @ignore_user_abort(true); @set_time_limit(300);
    $P = json_decode($job['payload'], true) ?: [];
    $localPath = fn(?string $url) => ($url && preg_match('~/(assets/uploads/social/[\w.\-]+)$~', $url, $mm)) ? $mm[1] : null;
    [$net, $kind] = $step === 'site' ? ['site', 'post'] : explode('_', $step);
    $media = $kind === 'story' ? ($P['video'] !== '' ? [] : array_filter([$P['story']])) : ($kind === 'reel' ? [] : $P['images']);
    $vid = ($kind === 'reel' || $kind === 'story' || !$P['images']) ? $P['video'] : '';
    try {
        if ($net === 'site') {
            $nid = News::create($P['text'], $P['images'] ? $localPath($P['images'][0]) : null, $P['video'] !== '' ? $localPath($P['video']) : null, $P['link'] ?: null, []);
            $r = ['ok' => true, 'msg' => 'Publié en news sur l\'accueil', 'id' => (string)$nid];
        } else {
            $r = $net === 'fb' ? Meta::publishFb($kind, $P['text'], array_values($media), $vid, $P['link'])
                               : Meta::publishIg($kind, $P['text'], array_values($media), $vid, $P['link']);
        }
    } catch (Throwable $e) { $r = ['ok' => false, 'msg' => mb_substr($e->getMessage(), 0, 300)]; }
    Database::run("UPDATE cc_social_job_steps SET state=?, msg=?, result_id=?, updated_at=NOW() WHERE job_id=? AND step=?", [$r['ok'] ? 'ok' : 'ko', mb_substr((string)$r['msg'], 0, 500), (string)($r['id'] ?? ''), $jid, $step]);
    // La news du site reçoit les liens « Voir sur Facebook / Instagram » dès que la publication y est faite
    if ($r['ok'] && $net !== 'site' && $kind !== 'story' && !empty($r['id'])) {
        $site = Database::one("SELECT result_id FROM cc_social_job_steps WHERE job_id=? AND step='site' AND state='ok'", [$jid]);
        if (!$site) { usleep(400000); $site = Database::one("SELECT result_id FROM cc_social_job_steps WHERE job_id=? AND step='site' AND state='ok'", [$jid]); }
        if ($site && (int)$site['result_id']) {
            try {
                $col = $net === 'fb' ? 'fb' : 'ig';
                $url = $net === 'fb' ? 'https://www.facebook.com/' . rawurlencode((string)$r['id']) : Meta::igPermalink((string)$r['id']);
                if ($url !== null && $net === 'ig' && !preg_match('~^https://(www\.)?instagram\.com/~', $url)) $url = null;
                Database::run("DELETE FROM cc_news WHERE {$col}_id=? AND id<>?", [(string)$r['id'], (int)$site['result_id']]); // déjà importée entre-temps : on garde la nôtre
                Database::run("UPDATE cc_news SET {$col}_id=?, {$col}_url=? WHERE id=?", [(string)$r['id'], $url, (int)$site['result_id']]);
            } catch (Throwable $e) { error_log('News liens : ' . $e->getMessage()); }
        }
    }
    Helpers::json(['ok' => true, 'state' => $r['ok'] ? 'ok' : 'ko', 'msg' => (string)$r['msg']]);
}
if (isset($_GET['job_status'])) Helpers::json(['ok' => true, 'steps' => $jobSteps((int)$_GET['job_status'])]);

// ── Commentaires / messages (appels AJAX) ──────────────────────
// Appels en arrière-plan : on libère la session tout de suite, pour ne pas bloquer les autres pages pendant qu'on attend Facebook
if (array_intersect(['comments', 'pics', 'thread', 'reach', 'unread', 'convs', 'job_status'], array_keys($_GET)) && $_SERVER['REQUEST_METHOD'] === 'GET') @session_write_close();
// Liste des conversations (chargée par la page, en cache 1 minute)
if (isset($_GET['convs']) && Meta::connected()) {
    $plat = $_GET['convs'] === 'instagram' ? 'instagram' : 'messenger';
    $ck = 'meta_conv_cache_' . $plat;
    $c = json_decode((string)Config::get($ck, ''), true);
    // Affichage immédiat de la dernière liste connue ; la page demande ensuite la version à jour en arrière-plan
    if (empty($_GET['fresh']) && is_array($c) && ($c['t'] ?? 0) > time() - 86400) Helpers::json(['ok' => true, 'items' => $c['items'], 'stale' => ($c['t'] ?? 0) < time() - 60]);
    try {
        $items = array_map(fn($x) => $x + ['date' => Helpers::dateTimeFormat(date('Y-m-d H:i:s', $x['time']))], Meta::conversations($plat));
        Config::set($ck, json_encode(['t' => time(), 'items' => $items], JSON_UNESCAPED_UNICODE), 'social');
        Helpers::json(['ok' => true, 'items' => $items]);
    } catch (Throwable $e) { Helpers::json(['ok' => false, 'error' => Meta::human($e->getMessage())]); }
}
if (isset($_GET['unread'])) {
    if (Meta::connected()) Config::set('meta_unread_cache', json_encode(array_merge(Meta::notifs(), ['t' => time()])), 'social'); // une seule actualisation à la fois
    Helpers::json(['ok' => true, 'n' => Meta::connected() ? Meta::refreshUnread() : 0]);
}
if (isset($_GET['comments']) && Meta::connected()) {
    [$net, $pid] = array_pad(explode(':', (string)$_GET['comments'], 2), 2, '');
    try { Helpers::json(['ok' => true, 'items' => Meta::comments($net === 'ig' ? 'ig' : 'fb', $pid)]); } catch (Throwable $e) { Helpers::json(['ok' => false, 'error' => Meta::human($e->getMessage())]); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reply_comment']) && Meta::connected()) {
    try { Meta::replyComment(($_POST['net'] ?? '') === 'ig' ? 'ig' : 'fb', (string)$_POST['reply_comment'], trim(mb_substr((string)($_POST['text'] ?? ''), 0, 2000))); Helpers::json(['ok' => true]); }
    catch (Throwable $e) { Helpers::json(['ok' => false, 'error' => Meta::human($e->getMessage())]); }
}
if (isset($_GET['pics']) && Meta::connected()) {
    Helpers::json(['ok' => true, 'items' => Meta::pics(explode(',', (string)$_GET['pics']))]);
}
if (isset($_GET['thread']) && Meta::connected()) {
    try {
        $items = Meta::thread((string)$_GET['thread'], ($_GET['p'] ?? '') === 'instagram' ? 'instagram' : 'messenger');
        if (!empty($_GET['seen'])) { Meta::markSeen((string)$_GET['seen']); Config::set('meta_unread_cache', '', 'social'); }
        Helpers::json(['ok' => true, 'me' => [Meta::pageId(), Meta::igId()], 'items' => $items]);
    } catch (Throwable $e) { Helpers::json(['ok' => false, 'error' => Meta::human($e->getMessage())]); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_dm']) && Meta::connected()) {
    try { Meta::sendMessage((string)$_POST['send_dm'], trim((string)($_POST['text'] ?? ''))); Helpers::json(['ok' => true]); }
    catch (Throwable $e) { Helpers::json(['ok' => false, 'error' => Meta::human($e->getMessage())]); }
}

// ── News du site ───────────────────────────────────────────────
if (isset($_GET['reach'])) {
    $keys = array_filter(explode(',', (string)$_GET['reach']), fn($k) => preg_match('/^(fb|ig):[0-9_]{1,60}$/', $k));
    Helpers::json(['ok' => true, 'items' => Meta::connected() ? Meta::reach(array_values($keys)) : []]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['news_act'], $_POST['news_id'])) {
    $nid = (int)$_POST['news_id'];
    $row = Database::one("SELECT * FROM cc_news WHERE id=?", [$nid]);
    if ($row) {
        if ($_POST['news_act'] === 'hide') Database::run("UPDATE cc_news SET hidden=1 WHERE id=?", [$nid]);
        elseif ($_POST['news_act'] === 'show') Database::run("UPDATE cc_news SET hidden=0 WHERE id=?", [$nid]);
        elseif ($_POST['news_act'] === 'delete') {
            // On garde la ligne (masquée et vidée) si elle vient de Facebook/Instagram : sinon l'import la recréerait
            foreach (['image', 'video'] as $f) if ($row[$f] && preg_match('~^assets/uploads/(news|social)/[\w.\-]+$~', $row[$f])) @unlink(CC_ROOT . '/' . $row[$f]);
            if ($row['fb_id'] || $row['ig_id']) Database::run("UPDATE cc_news SET hidden=2, text='', image=NULL, video=NULL WHERE id=?", [$nid]);
            else Database::run("DELETE FROM cc_news WHERE id=?", [$nid]);
        }
    }
    Helpers::redirect(u('/admin/social?tab=news'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['news_settings'])) {
    Config::set('home_news_on', isset($_POST['home_news_on']) ? '1' : '0', 'social');
    Config::set('home_news_title', trim(mb_substr(Helpers::sanitize((string)($_POST['home_news_title'] ?? '')), 0, 80)), 'social');
    Config::set('home_news_count', (string)max(2, min(12, (int)($_POST['home_news_count'] ?? 6))), 'social');
    Config::set('home_news_pos', ($_POST['home_news_pos'] ?? '') === 'bottom' ? 'bottom' : 'top', 'social');
    $imp = isset($_POST['news_import_on']);
    if ($imp && !News::importOn()) Config::set('news_since', (string)(time() - 30 * 86400), 'social');
    Config::set('news_import_on', $imp ? '1' : '0', 'social');
    $src = array_values(array_intersect((array)($_POST['news_sources'] ?? []), ['fb', 'ig']));
    Config::set('news_sources', implode(',', $src ?: ['fb', 'ig']), 'social');
    adminFlash('success', 'Réglages des news enregistrés.');
    Helpers::redirect(u('/admin/social?tab=news'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['news_sync'])) {
    try { $n = News::sync(); adminFlash('success', $n ? "$n nouvelle(s) news ajoutée(s)." : 'Aucune nouvelle publication à ajouter.'); }
    catch (Throwable $e) { adminFlash('error', Meta::human($e->getMessage())); }
    Helpers::redirect(u('/admin/social?tab=news'));
}

// ── Réponses automatiques ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_auto'])) {
    Config::set('meta_auto_on', isset($_POST['meta_auto_on']) ? '1' : '0', 'social');
    Config::set('meta_auto_welcome', trim(mb_substr(Helpers::sanitize((string)($_POST['welcome'] ?? '')), 0, 1000)), 'social');
    $rules = [];
    foreach ((array)($_POST['rule_keys'] ?? []) as $i => $k) {
        $k = trim(mb_substr(Helpers::sanitize((string)$k), 0, 200)); $r = trim(mb_substr(Helpers::sanitize((string)($_POST['rule_reply'][$i] ?? '')), 0, 1000));
        if ($k !== '' && $r !== '') $rules[] = ['keys' => $k, 'reply' => $r];
    }
    Config::set('meta_auto_rules', json_encode(array_slice($rules, 0, 30), JSON_UNESCAPED_UNICODE), 'social');
    adminFlash('success', 'Réponses automatiques enregistrées.');
    Helpers::redirect(u('/admin/social?tab=auto'));
}

$pageTitle = 'Réseaux sociaux';
ob_start(); ?>
<div class="page-head">
  <div><h1>Réseaux sociaux</h1><p style="margin:.25rem 0 0;color:#64748b">Facebook, Instagram et Messenger sans quitter le site.</p></div>
</div>

<?php if (!empty($_SESSION['meta_pages'])): ?>
<div class="so-card"><h2>Quelle page voulez-vous relier au site ?</h2>
  <form method="post" class="so-pages"><?=Auth::csrfField()?>
  <?php foreach ($_SESSION['meta_pages'] as $pg): ?><button type="submit" name="meta_choose" value="<?=Helpers::e($pg['id'])?>" class="so-page"><b><?=Helpers::e($pg['name'])?></b><span><?=$pg['ig_user'] ? 'Instagram : @' . Helpers::e($pg['ig_user']) : 'Pas de compte Instagram relié'?></span></button><?php endforeach; ?>
  </form></div>
<?php endif; ?>

<div class="so-accounts">
  <div class="so-acc"><span class="so-lg" style="background:#1877f2"><?=OAuth::logo('facebook', 26)?></span><div><b>Page Facebook</b><span><?=Meta::connected() ? Helpers::e(Meta::pageName()) : 'Non connectée'?></span></div><em class="<?=Meta::connected() ? 'ok' : ''?>"><?=Meta::connected() ? 'Connectée' : 'À connecter'?></em></div>
  <div class="so-acc"><span class="so-lg so-ig"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="#fff" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="#fff" stroke="none"/></svg></span><div><b>Instagram</b><?php $igOk = Meta::connected() && Meta::igId(); ?><span><?=$igOk && Meta::igName() ? '@' . Helpers::e(Meta::igName()) : (Meta::connected() ? 'Aucun compte pro relié à la page' : 'Non connecté')?></span></div><em class="<?=$igOk ? 'ok' : ''?>"><?=$igOk ? 'Connecté' : 'À connecter'?></em></div>
</div>

<?php if (!Meta::connected() && $tab !== 'reglages'): ?>
<div class="so-link">
  <div><b>Facebook et Instagram ne sont pas encore reliés au site</b><span>À faire une seule fois (environ 10 minutes). En attendant, vous pouvez déjà publier des news sur le site.</span></div>
  <a href="<?=u('/admin/social?tab=reglages')?>" class="btn btn-primary"><?=Theme::icon('share', 17)?> Relier Facebook et Instagram</a>
</div>
<?php endif; ?>

<div class="so-tabs">
  <?php foreach (['publier' => 'Publier', 'news' => 'News du site', 'publications' => 'Publications et commentaires', 'messages' => 'Messages', 'auto' => 'Réponses automatiques', 'reglages' => 'Connexion'] as $tk => $tl): ?>
  <a href="<?=u('/admin/social?tab=' . $tk)?>" class="<?=$tab === $tk ? 'on' : ''?>"><?=$tl?></a>
  <?php endforeach; ?>
</div>

<?php if (!in_array($tab, ['reglages', 'publier', 'news'], true) && !Meta::connected()): ?>
<div class="so-card so-empty"><?=Theme::icon('share', 34)?><p>Connectez d'abord la page Facebook du club (et son compte Instagram) dans l'onglet « Connexion ».</p><a href="<?=u('/admin/social?tab=reglages')?>" class="btn btn-primary">Connecter</a></div>

<?php elseif ($tab === 'publier'):
  $arts = Database::all("SELECT id, title, excerpt FROM cc_articles WHERE type='article' AND published=1 ORDER BY created_at DESC LIMIT 20");
  $jobs = Database::all("SELECT j.id, j.created_at, j.payload, SUM(s.state='ok') ok, SUM(s.state='ko') ko, SUM(s.state IN ('wait','run')) todo FROM cc_social_jobs j JOIN cc_social_job_steps s ON s.job_id=j.id GROUP BY j.id ORDER BY j.id DESC LIMIT 5");
  $cfg = ['csrf' => Auth::csrfToken(), 'base' => u('/admin/social?tab=publier'), 'pubs' => u('/admin/social?tab=publications'),
          'accent' => Config::get('primary_color', '#d32f2f'), 'fontHeading' => Config::get('font_heading', 'Bebas Neue'), 'fontBody' => Config::get('font_body', 'DM Sans')]; ?>
<div id="st-studio" data-cfg="<?=Helpers::e(json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))?>"></div>
<div id="st-live" hidden></div>
<form method="post" enctype="multipart/form-data" class="so-card so-comp st-comp" id="so-comp">
  <?=Auth::csrfField()?>
  <input type="hidden" name="publish" value="1">
  <div class="st-sec">
    <h3>1. Quoi publier ?</h3>
    <div class="st-pick">
      <label><input type="checkbox" name="formats[]" value="post" checked><span><b>Publication</b><small>Dans le fil, reste en ligne</small></span></label>
      <label><input type="checkbox" name="formats[]" value="story"><span><b>Story</b><small>Plein écran, visible 24 h</small></span></label>
      <label><input type="checkbox" name="formats[]" value="reel"><span><b>Reel</b><small>Vidéo verticale, 3 à 90 s</small></span></label>
    </div>
    <p class="st-note">Cochez-en plusieurs pour tout créer en une fois (par exemple publication + story).</p>
  </div>
  <div class="st-sec">
    <h3>2. Où ?</h3>
    <div class="so-where">
      <label class="so-chk <?=Meta::connected() ? '' : 'dis'?>"><input type="checkbox" name="targets[]" value="fb" <?=Meta::connected() ? 'checked' : 'disabled'?>><?=OAuth::logo('facebook', 16)?> Facebook</label>
      <label class="so-chk <?=Meta::connected() && Meta::igId() ? '' : 'dis'?>"><input type="checkbox" name="targets[]" value="ig" <?=Meta::connected() && Meta::igId() ? 'checked' : 'disabled'?>><span class="so-ig so-ig-s"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="#fff" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="#fff" stroke="none"/></svg></span> Instagram</label>
      <label class="so-chk so-site"><input type="checkbox" name="targets[]" value="site" checked><?=Theme::icon('home', 16)?> Le site (news)</label>
    </div>
    <?php if (!Meta::connected()): ?><p class="st-note">Facebook et Instagram ne sont pas encore reliés (onglet « Connexion ») : vous pouvez déjà publier des news sur le site.</p><?php endif; ?>
  </div>
  <div class="st-sec">
    <h3>3. Photos et vidéo</h3>
    <div class="st-thumbs" id="st-thumbs"></div>
    <div id="st-story"></div>
    <div id="st-vid"></div>
    <noscript><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple> <input type="file" name="video" accept="video/mp4,video/quicktime"></noscript>
  </div>
  <div class="st-sec">
    <h3>4. Texte</h3>
    <select name="article_id" id="so-art"><option value="">Partager un article du site (facultatif)</option><?php foreach ($arts as $a): ?><option value="<?=(int)$a['id']?>" <?=(int)($_GET['article'] ?? 0) === (int)$a['id'] ? 'selected' : ''?> data-t="<?=Helpers::e($a['title'] . ($a['excerpt'] ? "\n\n" . strip_tags($a['excerpt']) : ''))?>"><?=Helpers::e($a['title'])?></option><?php endforeach; ?></select>
    <textarea name="text" id="so-text" rows="5" maxlength="2200" placeholder="Écrivez votre message… (sur Instagram il devient la légende)"></textarea>
    <div class="so-count"><span id="so-n">0</span> / 2200</div>
  </div>
  <div class="st-go">
    <p id="st-sum" class="st-sum"></p>
    <p id="st-err" class="so-err" hidden></p>
    <div class="st-up" id="st-up" hidden><i></i></div>
    <button type="submit" class="btn btn-primary so-go" id="so-go"><?=Theme::icon('send', 18)?> Publier</button>
  </div>
</form>
<?php if ($jobs): ?>
<div class="so-card st-recent">
  <h2>Derniers envois</h2>
  <?php foreach ($jobs as $jb): $pl = json_decode($jb['payload'], true) ?: []; ?>
  <button type="button" class="st-job" data-job="<?=(int)$jb['id']?>">
    <span><b><?=Helpers::e(mb_strimwidth((string)($pl['text'] ?? '') ?: 'Sans texte', 0, 60, '…'))?></b><small><?=Helpers::e(Helpers::dateTimeFormat($jb['created_at']))?></small></span>
    <em class="<?=$jb['todo'] ? 'run' : ($jb['ko'] ? 'ko' : 'ok')?>"><?=$jb['todo'] ? 'En cours' : ($jb['ko'] ? ((int)$jb['ok'] ? 'Erreurs' : 'Échec') : 'Publié')?></em>
  </button>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<script src="<?=asset('assets/js/social-studio.js')?>?v=<?=filemtime(CC_ROOT . '/assets/js/social-studio.js')?>" defer></script>

<?php elseif ($tab === 'news'):
  $news = Database::all("SELECT * FROM cc_news WHERE hidden<2 ORDER BY published_at DESC LIMIT 60");
  $srcs = News::sources(); ?>
<div class="so-card">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:.6rem;flex-wrap:wrap;margin-bottom:.3rem"><h2 style="margin:0">News affichées sur l'accueil</h2>
    <a href="<?=u('/admin/social?tab=publier')?>" class="btn btn-primary btn-sm"><?=Theme::icon('plus', 15)?> Nouvelle news</a></div>
  <p class="so-sub">Les petites nouvelles du club, en plus des articles. Cochez « Le site » dans « Publier » pour en ajouter une.</p>
  <?php if (!$news): ?><p style="color:#94a3b8">Aucune news pour le moment.</p><?php endif; ?>
  <?php foreach ($news as $nw): ?>
  <div class="so-post <?=$nw['hidden'] ? 'so-off' : ''?>">
    <?php if ($nw['image']): ?><img src="<?=Helpers::e(asset($nw['image']))?>" alt="" loading="lazy"><?php else: ?><span class="so-noimg"><?=Theme::icon($nw['video'] ? 'video' : 'news', 22)?></span><?php endif; ?>
    <div class="so-pb">
      <span class="so-net site">Site</span><?php if ($nw['fb_id']): ?> <span class="so-net fb">Facebook</span><?php endif; ?><?php if ($nw['ig_id']): ?> <span class="so-net ig">Instagram</span><?php endif; ?>
      <?php if ($nw['hidden']): ?> <span class="so-net off">Masquée</span><?php endif; ?>
      <small><?=Helpers::e(Helpers::dateTimeFormat($nw['published_at']))?></small>
      <p><?=Helpers::e(mb_strimwidth((string)$nw['text'], 0, 220, '…'))?></p>
      <div class="so-stats">
        <?php if ($nw['fb_id']): ?><span class="so-reach" data-reach="fb:<?=Helpers::e($nw['fb_id'])?>"><?=Theme::icon('users', 15)?> <i>…</i> sur Facebook</span><?php endif; ?>
        <?php if ($nw['ig_id']): ?><span class="so-reach" data-reach="ig:<?=Helpers::e($nw['ig_id'])?>"><?=Theme::icon('users', 15)?> <i>…</i> sur Instagram</span><?php endif; ?>
        <form method="post" style="display:inline"><?=Auth::csrfField()?><input type="hidden" name="news_id" value="<?=(int)$nw['id']?>">
          <button type="submit" name="news_act" value="<?=$nw['hidden'] ? 'show' : 'hide'?>" class="so-cbtn"><?=Theme::icon($nw['hidden'] ? 'eye' : 'eye-off', 15)?> <?=$nw['hidden'] ? 'Afficher' : 'Masquer'?></button></form>
        <form method="post" style="display:inline" class="so-del"><?=Auth::csrfField()?><input type="hidden" name="news_id" value="<?=(int)$nw['id']?>">
          <button type="submit" name="news_act" value="delete" class="so-cbtn so-danger"><?=Theme::icon('trash', 15)?> Supprimer</button></form>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<form method="post" class="so-card"><?=Auth::csrfField()?>
  <h2>Réglages</h2>
  <label class="so-row"><span><b>Afficher les news sur l'accueil</b><small>Une rangée de cartes avec photo, texte et liens vers Facebook / Instagram.</small></span><input type="checkbox" name="home_news_on" class="ess-sw" <?=News::homeOn() ? 'checked' : ''?>></label>
  <div class="so-grid2">
    <label class="so-f">Titre de la rangée<input type="text" name="home_news_title" maxlength="80" value="<?=Helpers::e(Config::get('home_news_title', ''))?>" placeholder="Les news du club"></label>
    <label class="so-f">Nombre de news affichées<select name="home_news_count"><?php foreach ([3, 4, 6, 8, 9, 12] as $c): ?><option value="<?=$c?>" <?=(int)Config::get('home_news_count', 6) === $c ? 'selected' : ''?>><?=$c?></option><?php endforeach; ?></select></label>
    <label class="so-f">Place sur l'accueil<select name="home_news_pos"><option value="top">En haut (sous la bannière)</option><option value="bottom" <?=Config::get('home_news_pos', 'top') === 'bottom' ? 'selected' : ''?>>En bas de la page</option></select></label>
  </div>
  <label class="so-row"><span><b>Ajouter aussi les publications faites directement sur Facebook / Instagram</b><small>Ce que vous publiez depuis l'appli Facebook ou Instagram apparaît tout seul sur le site (une seule news si c'est publié sur les deux).<?=Meta::connected() ? '' : ' Nécessite de connecter la page (onglet « Connexion »).'?></small></span><input type="checkbox" name="news_import_on" class="ess-sw" <?=News::importOn() ? 'checked' : ''?> <?=Meta::connected() ? '' : 'disabled'?>></label>
  <div class="so-where" style="margin:.2rem 0 .4rem">
    <label class="so-chk"><input type="checkbox" name="news_sources[]" value="fb" <?=in_array('fb', $srcs, true) ? 'checked' : ''?>><?=OAuth::logo('facebook', 16)?> Depuis Facebook</label>
    <label class="so-chk"><input type="checkbox" name="news_sources[]" value="ig" <?=in_array('ig', $srcs, true) ? 'checked' : ''?>><span class="so-ig so-ig-s"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="#fff" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="#fff" stroke="none"/></svg></span> Depuis Instagram</label>
  </div>
  <div style="display:flex;gap:.6rem;flex-wrap:wrap;margin-top:.8rem">
    <button type="submit" name="news_settings" value="1" class="btn btn-primary">Enregistrer</button>
    <?php if (News::importOn() && Meta::connected()): ?><button type="submit" name="news_sync" value="1" class="btn btn-ghost"><?=Theme::icon('refresh', 15)?> Récupérer maintenant</button><?php endif; ?>
  </div>
</form>

<?php elseif ($tab === 'publications'):
  $posts = []; $err = '';
  try { $posts = Meta::recent(20, !isset($_GET['refresh'])); if ($posts) Meta::commentsSeen($posts); } catch (Throwable $e) { $err = Meta::human($e->getMessage()); } ?>
<div class="so-card">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem"><h2 style="margin:0">Dernières publications</h2><a href="<?=u('/admin/social?tab=publications&refresh=1')?>" class="btn btn-ghost btn-sm"><?=Theme::icon('refresh', 15)?> Actualiser</a></div>
  <?php if ($err): ?><p class="so-err"><?=Helpers::e($err)?></p><?php endif; ?>
  <?php if (!$posts): ?><p style="color:#94a3b8">Aucune publication pour le moment.</p><?php endif; ?>
  <?php foreach ($posts as $p): ?>
  <div class="so-post">
    <?php if ($p['img']): ?><img src="<?=Helpers::e($p['img'])?>" alt="" loading="lazy" referrerpolicy="no-referrer"><?php else: ?><span class="so-noimg"><?=Theme::icon('news', 22)?></span><?php endif; ?>
    <div class="so-pb">
      <span class="so-net <?=$p['net']?>"><?=$p['net'] === 'ig' ? 'Instagram' : 'Facebook'?></span> <small><?=Helpers::e(Helpers::dateTimeFormat(date('Y-m-d H:i:s', $p['time'])))?></small>
      <p><?=Helpers::e(mb_strimwidth($p['text'], 0, 220, '…'))?></p>
      <div class="so-stats"><span class="so-reach" data-reach="<?=Helpers::e($p['net'] . ':' . $p['id'])?>"><?=Theme::icon('users', 15)?> <i>…</i> personnes touchées</span><span><?=Theme::icon('heart', 15)?> <?=$p['likes']?></span>
        <button type="button" class="so-cbtn" data-c="<?=Helpers::e($p['net'] . ':' . $p['id'])?>"><?=Theme::icon('chat', 15)?> <?=$p['comments']?> commentaire<?=$p['comments'] > 1 ? 's' : ''?></button>
        <?php if ($p['url']): ?><a href="<?=Helpers::e($p['url'])?>" target="_blank" rel="noopener"><?=Theme::icon('external', 15)?> Voir</a><?php endif; ?></div>
      <div class="so-comments" hidden></div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<?php elseif ($tab === 'messages'):
  $plat = ($_GET['p'] ?? '') === 'instagram' ? 'instagram' : 'messenger'; ?>
<div class="so-card">
  <div class="so-plat" id="so-plat"><button type="button" data-p="messenger" class="<?=$plat === 'messenger' ? 'on' : ''?>">Messenger <i class="so-cnt" hidden></i></button><button type="button" data-p="instagram" class="<?=$plat === 'instagram' ? 'on' : ''?>">Instagram <i class="so-cnt" hidden></i></button>
    <a class="so-ext" href="https://business.facebook.com/latest/inbox" target="_blank" rel="noopener"><?=Theme::icon('external', 15)?> Boîte de réception Meta</a></div>
  <div class="so-inbox">
    <div class="so-list" id="so-list" data-p="<?=$plat?>"><div class="so-skel"></div><div class="so-skel"></div><div class="so-skel"></div></div>
    <div class="so-thread" id="so-thread"><p class="so-pick">Choisissez une conversation.</p></div>
  </div>
  <p class="so-hint"><?=Theme::icon('info', 15)?> Meta autorise une réponse jusqu'à 24 h après le dernier message reçu. Pour voir les messages de tout le monde (et pas seulement des administrateurs de l'appli), l'appli Meta doit être validée par Meta (onglet Connexion, étape 5).</p>
</div>

<?php elseif ($tab === 'auto'):
  $rules = json_decode((string)Config::get('meta_auto_rules', '[]'), true) ?: []; ?>
<form method="post" class="so-card">
  <?=Auth::csrfField()?>
  <h2>Réponses automatiques (Messenger et Instagram)</h2>
  <label class="so-row"><span><b>Répondre automatiquement aux messages</b><small>Le site répond tout seul, même la nuit.</small></span><input type="checkbox" name="meta_auto_on" class="ess-sw" <?=Config::get('meta_auto_on', '0') === '1' ? 'checked' : ''?>></label>
  <label class="so-lbl">Message d'accueil (envoyé une fois par jour à chaque personne qui écrit)</label>
  <textarea name="welcome" rows="3" maxlength="1000" placeholder="Bonjour et merci pour votre message ! Un membre du bureau vous répond très vite. Horaires et réservations : motoclubcabannais.fr"><?=Helpers::e(Config::get('meta_auto_welcome', ''))?></textarea>
  <label class="so-lbl" style="margin-top:1rem">Réponses selon les mots du message</label>
  <div id="so-rules">
    <?php foreach (array_merge($rules, [['keys' => '', 'reply' => '']]) as $r): ?>
    <div class="so-rule"><input type="text" name="rule_keys[]" value="<?=Helpers::e($r['keys'])?>" placeholder="Mots-clés : horaires, ouvert, roulage"><textarea name="rule_reply[]" rows="2" placeholder="Réponse envoyée"><?=Helpers::e($r['reply'])?></textarea></div>
    <?php endforeach; ?>
  </div>
  <button type="button" class="btn btn-ghost btn-sm" id="so-add-rule">+ Ajouter une réponse</button>
  <div style="display:flex;justify-content:flex-end;margin-top:1rem"><button type="submit" name="save_auto" value="1" class="btn btn-primary">Enregistrer</button></div>
  <p class="so-hint"><?=Theme::icon('info', 15)?> Nécessite l'adresse de notification réglée dans l'onglet Connexion (étape 4).</p>
</form>

<?php else: /* Connexion */ ?>
<div class="so-card">
  <h2>Relier Facebook et Instagram au site</h2>
  <p style="color:#64748b;margin-top:0">À faire une seule fois, avec le compte Facebook qui gère la page du club (environ 15 minutes).</p>
  <ol class="ess-steps so-steps">
    <li><b>Instagram en compte professionnel</b> : dans l'appli Instagram, Paramètres › Type de compte › <b>Passer à un compte professionnel</b>, puis reliez-le à la page Facebook du club.</li>
    <li><b>Créer l'appli Meta</b> sur <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener">developers.facebook.com</a> : Créer une appli › type <b>Entreprise</b>. Ajoutez les produits <b>Facebook Login for Business</b>, <b>Instagram</b> et <b>Messenger</b>. Si vous avez déjà créé une appli pour « Se connecter avec Facebook », vous pouvez réutiliser la même.</li>
    <li>Dans <b>Facebook Login › Paramètres</b>, ajoutez cette adresse aux <b>URI de redirection OAuth valides</b> : <code class="ess-copy"><?=Helpers::e(Meta::redirectUri())?></code><br>Puis copiez l'<b>ID</b> et la <b>clé secrète</b> (Paramètres › Général) ici :
      <form method="post" class="ess-oform" style="margin-top:.6rem" autocomplete="off"><?=Auth::csrfField()?>
        <label>ID de l'appli<input type="text" name="meta_app_id" value="<?=Helpers::e(Config::get('meta_app_id', ''))?>" placeholder="<?=Helpers::e(Config::get('oauth_facebook_id', ''))?>"></label>
        <label>Clé secrète<input type="password" name="meta_app_secret" autocomplete="new-password" placeholder="<?=Meta::appReady() ? '•••••••• (inchangé si vide)' : ''?>"></label>
        <div class="ess-oact"><span></span><button type="submit" name="meta_app_save" value="1" class="btn btn-primary">Enregistrer</button></div>
      </form></li>
    <li><b>Messages et réponses automatiques</b> (facultatif) : dans <b>Messenger › Paramètres › Webhooks</b>, et dans <b>Instagram › Webhooks</b>, indiquez l'adresse <code class="ess-copy"><?=Helpers::e(Meta::webhookUrl())?></code> et le code de vérification <code class="ess-copy"><?=Helpers::e(Meta::verifyToken())?></code>, puis cochez <b>messages</b>.</li>
    <li><b>Validation par Meta</b> : tant que l'appli est « en développement », tout fonctionne pour les administrateurs de l'appli (publier, commentaires). Pour lire et répondre aux messages de <b>tout le monde</b>, demandez dans <b>Examen de l'appli</b> l'accès avancé à <em>pages_messaging</em> et <em>instagram_manage_messages</em> (Meta demande la vérification de l'association).</li>
  </ol>
  <div class="so-connect">
    <?php if (!Meta::appReady()): ?>
      <span class="so-err" style="margin:0">Enregistrez d'abord l'ID et la clé secrète (étape 3).</span>
    <?php else: ?>
      <a href="<?=u('/admin/social?connect=1')?>" class="btn btn-primary so-go"><?=OAuth::logo('facebook', 18)?> <?=Meta::connected() ? 'Reconnecter la page' : 'Connecter ma page Facebook'?></a>
      <?php if (Meta::connected()): ?><form method="post" style="margin:0" onsubmit="return confirm('Déconnecter la page du site ?')"><?=Auth::csrfField()?><button type="submit" name="meta_disconnect" value="1" class="btn btn-ghost">Déconnecter</button></form><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<style>
.so-card{background:#fff;border:1px solid #e5e9f0;border-radius:20px;padding:1.3rem 1.4rem;margin-bottom:1.1rem}
.so-card h2{font-size:1.15rem;margin:0 0 .8rem}
.so-link{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;background:#eff6ff;border:1px solid #bfdbfe;border-radius:18px;padding:1rem 1.2rem;margin:0 0 1rem}
.so-link b{display:block;color:#1e3a8a}.so-link span{color:#475569;font-size:.88rem}
.so-accounts{display:grid;grid-template-columns:1fr 1fr;gap:.9rem;margin:0 0 1rem}
.so-acc{display:flex;align-items:center;gap:.8rem;background:#fff;border:1px solid #e5e9f0;border-radius:18px;padding:.9rem 1rem}
.so-acc b{display:block}.so-acc span{color:#64748b;font-size:.88rem}
.so-acc em{margin-left:auto;font-style:normal;font-size:.75rem;font-weight:700;border-radius:999px;padding:.25rem .65rem;background:#f1f5f9;color:#64748b}.so-acc em.ok{background:#dcfce7;color:#166534}
.so-lg{width:46px;height:46px;border-radius:14px;display:grid;place-items:center;flex:none;color:#fff;font-weight:900}
.so-ig{background:linear-gradient(45deg,#f09433,#dc2743,#bc1888);color:#fff;font-weight:900;display:inline-grid;place-items:center}
.so-ig-s{width:18px;height:18px;border-radius:5px;font-size:.55rem}
.so-tabs{display:flex;gap:.35rem;flex-wrap:wrap;margin-bottom:1rem}
.so-tabs a{padding:.55rem 1rem;border-radius:999px;border:1.5px solid #e2e8f0;background:#fff;font-weight:600;font-size:.9rem;color:#334155;text-decoration:none}
.so-tabs a.on{background:var(--accent);border-color:var(--accent);color:var(--accent-ink,#fff)}
.so-empty{text-align:center;color:#64748b}.so-empty svg{color:var(--accent)}
.so-pages{display:grid;gap:.5rem}.so-page{display:flex;flex-direction:column;align-items:flex-start;gap:.15rem;border:1.5px solid #e2e8f0;border-radius:14px;background:#fff;padding:.8rem 1rem;cursor:pointer;font:inherit;text-align:left}
.so-page:hover{border-color:var(--accent)}.so-page span{color:#64748b;font-size:.85rem}
.so-kinds{display:grid;grid-template-columns:repeat(3,1fr);gap:.6rem;margin-bottom:1rem}
.so-kind{position:relative;border:2px solid #e2e8f0;border-radius:14px;padding:.75rem .9rem;cursor:pointer;display:flex;flex-direction:column;text-transform:none;letter-spacing:normal;font-weight:400;margin:0}
.so-kind input{position:absolute;opacity:0}.so-kind b{font-size:.98rem}.so-kind span{font-size:.82rem;color:#64748b}
.so-kind:has(input:checked){border-color:var(--accent);background:color-mix(in srgb,var(--accent) 6%,#fff)}
.so-grid{display:grid;grid-template-columns:1.3fr 1fr;gap:1.2rem}
.so-lbl{display:block;font-size:.85rem;font-weight:700;color:#334155;margin:0 0 .35rem;text-transform:none;letter-spacing:normal}
.so-txt{margin-top:.8rem}
.so-comp select,.so-comp textarea,.so-card textarea,.so-rule input{width:100%;font:inherit;font-size:.98rem;padding:.7rem .8rem;border:1.5px solid #e2e8f0;border-radius:12px;resize:vertical}
.so-count{text-align:right;font-size:.75rem;color:#94a3b8}
.so-drop{display:flex;flex-direction:column;align-items:center;gap:.2rem;padding:1rem;border:2px dashed #cbd5e1;border-radius:14px;cursor:pointer;color:#64748b;text-transform:none;letter-spacing:normal;font-weight:400;margin-bottom:.6rem}
.so-drop:hover{border-color:var(--accent)}.so-drop svg{color:var(--accent)}.so-drop b{color:#0f172a}.so-drop span{font-size:.78rem}
.so-drop input{position:absolute;width:1px;height:1px;opacity:0}
.so-thumbs{display:grid;grid-template-columns:repeat(5,1fr);gap:5px;margin-bottom:.6rem}.so-thumbs img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:8px}
#so-comp:has(input[value=reel]:checked) .so-ph{display:none}
#so-comp:has(input[value=post]:checked) .so-vd{display:none}
.so-foot{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-top:1rem;padding-top:1rem;border-top:1px solid #f1f4f8}
.so-where{display:flex;gap:.6rem}
.so-chk{display:flex;align-items:center;gap:.45rem;border:2px solid #e2e8f0;border-radius:12px;padding:.55rem .85rem;font-weight:700;cursor:pointer;text-transform:none;letter-spacing:normal;margin:0}
.so-chk svg{background:#1877f2;border-radius:4px}.so-site svg{background:none;color:var(--accent)}.so-where{flex-wrap:wrap}
.so-chk:has(input:checked){border-color:var(--accent);background:color-mix(in srgb,var(--accent) 6%,#fff)}.so-chk.dis{opacity:.5}
.so-go{font-size:1rem;padding:.75rem 1.4rem;display:inline-flex;align-items:center;gap:.5rem}
.so-net.site{background:#eef2ff;color:#4338ca}.so-net.off{background:#f1f5f9;color:#64748b}.so-off{opacity:.55}
.so-sure{background:#fee2e2!important;border-radius:8px;padding:.2rem .5rem}.so-sub{color:#64748b;font-size:.88rem;margin:0 0 .6rem}.so-danger{color:#dc2626!important}
.so-grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.8rem;margin:.8rem 0}
.so-f{display:flex;flex-direction:column;gap:.3rem;font-size:.85rem;font-weight:600;color:#334155}.so-f input,.so-f select{padding:.6rem .7rem;border:1px solid #d6dde8;border-radius:10px;font:inherit;font-weight:400}
.so-reach i{font-style:normal;font-weight:700;color:#0f172a}.so-stats{flex-wrap:wrap}
/* ── Studio de publication ── */
.st-comp{display:flex;flex-direction:column;gap:0;padding:0!important;overflow:hidden}
.st-sec{padding:1.1rem 1.25rem;border-bottom:1px solid #eef1f6}
.st-sec h3{margin:0 0 .7rem;font-size:.82rem;letter-spacing:.08em;text-transform:uppercase;color:#64748b;font-weight:800}
.st-note{color:#64748b;font-size:.85rem;margin:.5rem 0 0}
.st-pick{display:grid;grid-template-columns:repeat(3,1fr);gap:.6rem}
.st-pick label{position:relative;margin:0;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:400}
.st-pick input{position:absolute;opacity:0;pointer-events:none}
.st-pick span{display:flex;flex-direction:column;gap:.15rem;height:100%;border:2px solid #e2e8f0;border-radius:14px;padding:.8rem .9rem .8rem 2.4rem;transition:border-color .15s,background .15s,transform .1s;position:relative}
.st-pick span::before{content:"";position:absolute;left:.85rem;top:.95rem;width:18px;height:18px;border-radius:6px;border:2px solid #cbd5e1;background:#fff;transition:all .15s}
.st-pick input:checked+span{border-color:var(--accent);background:color-mix(in srgb,var(--accent) 7%,#fff)}
.st-pick input:checked+span::before{background:var(--accent);border-color:var(--accent);box-shadow:inset 0 0 0 3px #fff}
.st-pick label:active span{transform:scale(.98)}
.st-pick b{font-size:1rem;color:#0f172a}.st-pick small{font-size:.8rem;color:#64748b}
.st-comp .so-where{margin:0}
.st-comp .so-chk.dis{opacity:.45}
.st-thumbs{display:flex;flex-wrap:wrap;gap:.6rem}
.st-th{position:relative;width:104px;height:130px;border-radius:12px;overflow:hidden;background:#0f172a}
.st-th img{width:100%;height:100%;object-fit:contain}
.st-th i{position:absolute;left:.35rem;top:.35rem;font-style:normal;font-size:.62rem;font-weight:800;background:#16a34a;color:#fff;border-radius:999px;padding:.1rem .4rem}
.st-th-ed{position:absolute;left:0;right:0;bottom:0;border:0;background:rgba(15,23,42,.78);color:#fff;font:inherit;font-size:.78rem;font-weight:700;padding:.45rem 0;cursor:pointer}
.st-th-rm{position:absolute;right:.3rem;top:.3rem;width:26px;height:26px;border-radius:50%;border:0;background:rgba(15,23,42,.7);color:#fff;font-size:1.1rem;line-height:1;cursor:pointer}
.st-add-ph,.st-add-vid{width:104px;height:130px;border:2px dashed #cbd5e1;border-radius:12px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:.2rem;cursor:pointer;color:#475569;text-align:center;margin:0;text-transform:none;letter-spacing:normal;font-weight:600;font-size:.8rem;padding:.3rem}
.st-add-ph:hover,.st-add-vid:hover{border-color:var(--accent);color:var(--accent)}
.st-add-ph b,.st-add-vid b{font-size:1.8rem;line-height:1;font-weight:400}
.st-add-ph input,.st-add-vid input{display:none}
.st-add-vid{width:100%;height:auto;flex-direction:row;padding:.9rem;gap:.6rem;margin-top:.7rem;justify-content:flex-start}
.st-add-vid small{color:#94a3b8;font-weight:400;margin-left:auto}
.st-vid-on{display:flex;align-items:center;gap:.8rem;margin-top:.7rem;border:1.5px solid #e2e8f0;border-radius:12px;padding:.55rem}
.st-vid-on video{width:56px;height:80px;object-fit:cover;border-radius:8px;background:#000}
.st-vid-on span{flex:1;font-weight:600;font-size:.88rem;word-break:break-all}.st-vid-on small{display:block;color:#64748b;font-weight:400}
.st-vid-on button,.st-del{border:0;background:#fee2e2;color:#dc2626;font:inherit;font-weight:700;font-size:.82rem;border-radius:10px;padding:.5rem .8rem;cursor:pointer}
#st-story:empty{display:none}
.st-story{display:flex;gap:1rem;align-items:center;margin-top:.9rem;background:#f8fafc;border-radius:14px;padding:.75rem}
.st-story img{width:90px;height:160px;object-fit:cover;border-radius:12px;box-shadow:0 6px 18px rgba(0,0,0,.18);background:#000}
.st-story div{display:flex;flex-direction:column;gap:.35rem;align-items:flex-start}
.st-story span{color:#64748b;font-size:.85rem}
.st-mini{font-size:.8rem;color:#475569;font-weight:600;text-transform:none;letter-spacing:normal;margin:0}
.st-mini select{width:auto;padding:.3rem .5rem;font-size:.85rem;border-radius:8px;margin-left:.3rem}
.st-comp select{margin-bottom:.6rem}
.st-go{padding:1rem 1.25rem;display:flex;flex-direction:column;gap:.6rem;background:#fff}
.st-sum{margin:0;font-weight:600;color:#334155;font-size:.92rem}
.st-up{height:6px;background:#eef1f6;border-radius:999px;overflow:hidden}.st-up i{display:block;height:100%;width:0;background:var(--accent);transition:width .2s}
.st-go .so-go{align-self:flex-end;min-width:220px;justify-content:center}
.st-live h2{margin:0 0 .2rem}
.st-steps{list-style:none;margin:1rem 0;padding:0;display:flex;flex-direction:column;gap:.55rem}
.st-steps li{display:flex;gap:.8rem;align-items:center;border:1.5px solid #e2e8f0;border-radius:14px;padding:.75rem .9rem}
.st-steps li i{width:26px;height:26px;border-radius:50%;flex:none;border:3px solid #e2e8f0;position:relative}
.st-steps li.st-run i{border-color:#e2e8f0;border-top-color:var(--accent);animation:stSpin .8s linear infinite}
.st-steps li.st-ok i{background:#16a34a;border-color:#16a34a}.st-steps li.st-ok i::after{content:"";position:absolute;left:6px;top:2px;width:6px;height:11px;border:solid #fff;border-width:0 3px 3px 0;transform:rotate(45deg)}
.st-steps li.st-ko{border-color:#fecaca;background:#fff5f5}.st-steps li.st-ko i{background:#dc2626;border-color:#dc2626}.st-steps li.st-ko i::after{content:"!";position:absolute;inset:0;color:#fff;font-weight:900;font-size:.85rem;display:grid;place-items:center;font-style:normal}
.st-steps li div{display:flex;flex-direction:column}.st-steps li span{font-size:.85rem;color:#64748b}.st-steps li.st-ko span{color:#b91c1c}
@keyframes stSpin{to{transform:rotate(360deg)}}
.st-live-end{display:flex;gap:.6rem;flex-wrap:wrap}
.st-recent h2{font-size:1rem;margin:0 0 .6rem}
.st-job{display:flex;width:100%;align-items:center;gap:.8rem;border:0;border-bottom:1px solid #eef1f6;background:none;padding:.65rem 0;font:inherit;text-align:left;cursor:pointer}
.st-job span{flex:1;display:flex;flex-direction:column}.st-job small{color:#94a3b8;font-size:.78rem}
.st-job em{font-style:normal;font-size:.75rem;font-weight:800;border-radius:999px;padding:.2rem .6rem}.st-job em.ok{background:#dcfce7;color:#166534}.st-job em.ko{background:#fee2e2;color:#991b1b}.st-job em.run{background:#e0f2fe;color:#075985}
/* ── Éditeur plein écran ── */
html.st-noscroll,html.st-noscroll body{overflow:hidden;overscroll-behavior:none}
.st-ed{position:fixed;inset:0;z-index:10000;background:#0b0f17;color:#fff;display:flex;flex-direction:column;height:100dvh;font-family:var(--font-body,system-ui)}
.st-ed-top{display:flex;align-items:center;justify-content:space-between;padding:calc(.6rem + env(safe-area-inset-top)) .8rem .6rem;gap:.5rem}
.st-ed-top b{font-size:1rem}
.st-ed-top button{border:0;background:none;color:#cbd5e1;font:inherit;font-weight:700;font-size:1rem;padding:.5rem .6rem;cursor:pointer}
.st-ed-top .st-ed-ok{background:var(--accent);color:var(--accent-ink,#fff);border-radius:999px;padding:.5rem 1.1rem}
.st-ed-stage{flex:1;min-height:0;display:flex;align-items:center;justify-content:center;position:relative}
.st-ed-stage canvas{touch-action:none;border-radius:6px;box-shadow:0 10px 40px rgba(0,0,0,.6);cursor:grab}
.st-ed-tip{position:absolute;bottom:.8rem;left:50%;transform:translateX(-50%);background:rgba(0,0,0,.6);padding:.4rem .8rem;border-radius:999px;font-size:.8rem;pointer-events:none;white-space:nowrap}
.st-ed-panel{padding:.7rem .9rem 0;max-height:38dvh;overflow-y:auto}
.st-ed-tools{display:flex;justify-content:center;gap:.4rem;padding:.6rem .6rem calc(.6rem + env(safe-area-inset-bottom))}
.st-ed-tools button{flex:1;max-width:160px;border:0;background:#1e2533;color:#cbd5e1;font:inherit;font-weight:700;font-size:.95rem;padding:.75rem .5rem;border-radius:12px;cursor:pointer}
.st-ed-tools button.on{background:#fff;color:#0b0f17}
.st-chips{display:flex;gap:.4rem;overflow-x:auto;padding-bottom:.5rem;scrollbar-width:none}.st-chips::-webkit-scrollbar{display:none}
.st-chips button{flex:none;border:1.5px solid #334155;background:none;color:#e2e8f0;font:inherit;font-size:.85rem;font-weight:600;padding:.45rem .8rem;border-radius:999px;cursor:pointer}
.st-chips button.on{background:#fff;color:#0b0f17;border-color:#fff}
.st-sw button{width:34px;height:34px;padding:0;border-radius:50%;background:var(--c);border:3px solid #0b0f17;box-shadow:0 0 0 2px #334155}
.st-sw button.on{background:var(--c);border-color:#0b0f17;box-shadow:0 0 0 3px #fff}
.st-row{display:flex;align-items:center;gap:.8rem;padding:.35rem 0 .6rem;font-size:.85rem;color:#94a3b8;font-weight:600}
.st-row input[type=range]{flex:1;accent-color:var(--accent)}
.st-center{justify-content:center;flex-wrap:wrap}
.st-big{border:0;background:#fff;color:#0b0f17;font:inherit;font-weight:800;font-size:1rem;padding:.75rem 1.4rem;border-radius:999px;cursor:pointer}
.st-ed .st-note{color:#94a3b8;text-align:center}
.st-ta{width:100%;background:#1e2533;border:1.5px solid #334155;color:#fff;font:inherit;font-size:1.05rem;border-radius:12px;padding:.6rem .8rem;margin-bottom:.6rem;resize:none}
.st-filters{display:flex;gap:.6rem;overflow-x:auto;padding-bottom:.6rem;scrollbar-width:none}.st-filters::-webkit-scrollbar{display:none}
.st-filters button{flex:none;border:0;background:none;color:#cbd5e1;font:inherit;font-size:.78rem;font-weight:600;display:flex;flex-direction:column;align-items:center;gap:.3rem;cursor:pointer;padding:0}
.st-filters canvas{width:64px;height:64px;border-radius:12px;border:3px solid transparent}
.st-filters button.on canvas{border-color:#fff}.st-filters button.on{color:#fff}
@media (max-width:640px){
  .st-sec{padding:1rem}.st-pick{grid-template-columns:1fr}.st-pick span{padding:.7rem .8rem .7rem 2.4rem;flex-direction:row;align-items:baseline;gap:.5rem}
  .st-th,.st-add-ph{width:calc(33.33% - .4rem);height:auto;aspect-ratio:4/5}
  .st-go{position:sticky;bottom:0;box-shadow:0 -6px 20px rgba(15,23,42,.08);z-index:5}
  .st-go .so-go{width:100%;align-self:stretch}
  .st-add-vid small{display:none}
}
.so-skel{height:64px;margin:.5rem;border-radius:12px;background:linear-gradient(90deg,#f1f5f9 25%,#e2e8f0 50%,#f1f5f9 75%);background-size:200% 100%;animation:soSk 1.1s infinite linear}@keyframes soSk{to{background-position:-200% 0}}
.so-plat button{font:inherit;cursor:pointer}
.so-hint{display:flex;gap:.45rem;align-items:flex-start;font-size:.82rem;color:#64748b;margin:.8rem 0 0}
.so-hint svg{flex:none;color:#3b82f6;margin-top:.1rem}
.so-err{background:#fef2f2;color:#991b1b;border-radius:10px;padding:.6rem .8rem;font-size:.88rem}
.so-post{display:flex;gap:.9rem;padding:.9rem 0;border-top:1px solid #f1f4f8}
.so-post img,.so-noimg{width:84px;height:84px;border-radius:12px;object-fit:cover;flex:none;background:#f1f5f9;display:grid;place-items:center;color:#94a3b8}
.so-pb{flex:1;min-width:0}.so-pb p{margin:.3rem 0;font-size:.92rem;color:#334155;white-space:pre-line}
.so-net{font-size:.72rem;font-weight:800;border-radius:999px;padding:.15rem .55rem;color:#fff;background:#1877f2}.so-net.ig{background:linear-gradient(45deg,#f09433,#dc2743,#bc1888)}
.so-pb small{color:#94a3b8;font-size:.78rem}
.so-stats{display:flex;gap:1rem;align-items:center;font-size:.85rem;color:#64748b}
.so-stats span,.so-stats a,.so-cbtn{display:inline-flex;align-items:center;gap:.3rem}.so-stats a{color:#64748b;text-decoration:none}
.so-cbtn{background:none;border:0;font:inherit;color:var(--accent-hi,var(--accent));font-weight:700;cursor:pointer;padding:0}
.so-comments{margin-top:.6rem;background:#f8fafc;border-radius:12px;padding:.6rem .8rem}
.so-cm{padding:.45rem 0;border-bottom:1px solid #eef1f5;font-size:.88rem}.so-cm b{margin-right:.35rem}
.so-cm .rp{margin:.3rem 0 0 1rem;color:#475569;font-size:.84rem}
.so-cm form{display:flex;gap:.4rem;margin-top:.35rem}.so-cm input{flex:1;font:inherit;font-size:.85rem;padding:.4rem .6rem;border:1.5px solid #e2e8f0;border-radius:9px}
.so-plat{display:flex;gap:.4rem;align-items:center;margin-bottom:.8rem}
.so-plat a,.so-plat button{background:#fff;padding:.45rem .9rem;border-radius:999px;border:1.5px solid #e2e8f0;font-weight:600;font-size:.88rem;color:#334155;text-decoration:none}.so-plat a.on,.so-plat button.on{border-color:var(--accent);color:var(--accent-hi,var(--accent))}
.so-plat .so-ext{margin-left:auto;border:0;display:inline-flex;gap:.3rem;align-items:center}
.so-inbox{display:grid;grid-template-columns:300px 1fr;border:1px solid #e5e9f0;border-radius:14px;min-height:380px;overflow:hidden}
.so-list{border-right:1px solid #e5e9f0;overflow:auto;max-height:520px}
.so-conv{display:flex!important;flex-direction:row!important;align-items:flex-start;gap:.65rem!important;}
.so-av{width:40px;height:40px;border-radius:50%;flex:none;display:grid;place-items:center;background:#e2e8f0;color:#475569;font-weight:800;font-size:.95rem;overflow:hidden;background-size:cover;background-position:center}
.so-cb{display:flex;flex-direction:column;gap:.1rem;min-width:0;flex:1}
.so-conv.new b{color:#0f172a}.so-conv.new .so-cb>span{color:#0f172a;font-weight:600}
.so-new{font-style:normal;font-size:.65rem;font-weight:800;background:var(--accent);color:var(--accent-ink,#fff);border-radius:999px;padding:.1rem .45rem;margin-left:.4rem;vertical-align:middle;text-transform:uppercase;letter-spacing:.04em}
.so-cnt{font-style:normal;font-size:.7rem;font-weight:800;background:#dc2626;color:#fff;border-radius:999px;padding:.05rem .45rem;margin-left:.25rem}
.so-md{display:flex;flex-wrap:wrap;gap:.35rem;margin-top:.3rem}.so-m .so-md:first-child{margin-top:0}
.so-md img{max-width:220px;max-height:220px;border-radius:10px;display:block;cursor:zoom-in;background:#f1f5f9}.so-md img.stk{max-width:90px;background:none;cursor:default}
.so-md video{max-width:260px;max-height:260px;border-radius:10px;display:block;background:#000}
.so-md a.so-file{display:inline-flex;align-items:center;gap:.35rem;padding:.35rem .6rem;border-radius:8px;background:rgba(0,0,0,.06);color:inherit;text-decoration:none;font-size:.85rem}
.so-m.media-only{background:none;border:0;padding:0}
.so-conv{display:flex;flex-direction:column;gap:.1rem;width:100%;text-align:left;background:#fff;border:0;border-bottom:1px solid #f1f4f8;padding:.75rem .9rem;font:inherit;cursor:pointer}
.so-conv.on,.so-conv:hover{background:color-mix(in srgb,var(--accent) 6%,#fff)}.so-conv span{font-size:.85rem;color:#475569}.so-conv small{font-size:.72rem;color:#94a3b8}
.so-thread{display:flex;flex-direction:column;background:#f8fafc}.so-pick{margin:auto;color:#94a3b8}
.so-msgs{flex:1;overflow:auto;padding:1rem;display:flex;flex-direction:column;gap:.45rem;max-height:440px}
.so-m{max-width:75%;padding:.5rem .8rem;border-radius:14px;background:#fff;border:1px solid #e5e9f0;font-size:.9rem;white-space:pre-wrap}.so-m.me{align-self:flex-end;background:var(--accent);color:var(--accent-ink,#fff);border:0}
.so-reply{display:flex;gap:.5rem;padding:.7rem;border-top:1px solid #e5e9f0;background:#fff}.so-reply input{flex:1;font:inherit;padding:.6rem .8rem;border:1.5px solid #e2e8f0;border-radius:10px}
.so-row{display:flex;align-items:center;gap:1rem;padding:.4rem 0 1rem;text-transform:none;letter-spacing:normal;font-weight:400;cursor:pointer}
.so-row span{flex:1;display:flex;flex-direction:column}.so-row small{color:#64748b}
.so-rule{display:grid;grid-template-columns:1fr 2fr;gap:.5rem;margin-bottom:.5rem}
.so-steps li{margin-bottom:.8rem}
.so-connect{display:flex;gap:.6rem;align-items:center;flex-wrap:wrap;margin-top:.6rem}
.ess-steps{padding-left:1.2rem;font-size:.92rem;line-height:1.6;color:#334155}
.ess-copy{display:inline-block;background:#fff;border:1px dashed #cbd5e1;border-radius:8px;padding:.15rem .45rem;font-size:.8rem;word-break:break-all;cursor:copy}
.ess-oform{display:grid;grid-template-columns:1fr 1fr;gap:.7rem}
.ess-oform>label{display:flex;flex-direction:column;gap:.25rem;font-size:.82rem;font-weight:600;color:#475569;text-transform:none;letter-spacing:normal}
.ess-oform input{font:inherit;font-size:.95rem;padding:.6rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px}
.ess-oact{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between}
.ess-sw{appearance:none;-webkit-appearance:none;width:58px;height:32px;border-radius:999px;background:#cbd5e1;position:relative;flex:none;cursor:pointer;transition:background .2s;margin:0}
.ess-sw:after{content:"";position:absolute;top:4px;left:4px;width:24px;height:24px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:left .2s}
.ess-sw:checked{background:#16a34a}.ess-sw:checked:after{left:30px}
@media (max-width:640px){
  .so-tabs{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none;margin:0 -.5rem 1rem;padding:0 .5rem .2rem;scroll-snap-type:x proximity}
  .so-tabs::-webkit-scrollbar{display:none}.so-tabs a{flex:none;white-space:nowrap;font-size:.85rem;padding:.5rem .85rem;scroll-snap-align:start}
  .so-accounts{grid-template-columns:1fr 1fr!important;gap:.5rem}.so-acc{padding:.6rem;gap:.5rem;flex-wrap:wrap}.so-acc .so-lg{width:34px;height:34px}.so-acc span{font-size:.78rem}.so-acc em{margin-left:0}
  .so-kinds{grid-template-columns:repeat(3,1fr)!important;gap:.4rem}.so-kind span{display:none}
  .so-where{flex-direction:column}.so-chk{width:100%}
  .so-link .btn,.so-go{width:100%;justify-content:center}
}
@media (max-width:900px){.so-accounts,.so-grid,.so-kinds,.so-inbox,.ess-oform,.so-rule{grid-template-columns:1fr}.so-list{border-right:0;border-bottom:1px solid #e5e9f0;max-height:260px}}
</style>
<script>
(function(){
  var esc=function(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})};
  var base=location.href.split('#')[0];
  function warn(el,msg){var e=el.parentNode.querySelector('.so-err-inline');if(!e){e=document.createElement('p');e.className='so-err so-err-inline';el.after(e)}e.textContent=msg}
  function post(data){var fd=new FormData();for(var k in data)fd.append(k,data[k]);return fetch(base,{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json()})}
  // Commentaires
  document.querySelectorAll('.so-cbtn[data-c]').forEach(function(b){b.addEventListener('click',function(){
    var box=b.closest('.so-pb').querySelector('.so-comments');
    if(!box.hidden){box.hidden=true;return}
    box.hidden=false;box.textContent='Chargement…';
    var net=b.dataset.c.split(':')[0];
    fetch(base+(base.indexOf('?')<0?'?':'&')+'comments='+encodeURIComponent(b.dataset.c)).then(function(r){return r.json()}).then(function(j){
      if(!j.ok){box.textContent=j.error;return}
      if(!j.items.length){box.textContent='Aucun commentaire.';return}
      box.innerHTML=j.items.map(function(c){return '<div class="so-cm"><b>'+esc(c.who)+'</b>'+esc(c.text)+(c.replies||[]).map(function(r){return '<div class="rp"><b>'+esc(r.who)+'</b>'+esc(r.text)+'</div>'}).join('')+'<form data-id="'+esc(c.id)+'"><input placeholder="Répondre…" maxlength="2000"><button class="btn btn-primary btn-sm">Répondre</button></form></div>'}).join('');
      box.querySelectorAll('form').forEach(function(f){f.addEventListener('submit',function(e){e.preventDefault();var i=f.querySelector('input');if(!i.value.trim())return;
        post({reply_comment:f.dataset.id,net:net,text:i.value}).then(function(j){if(j.ok){var d=document.createElement('div');d.className='rp';d.innerHTML='<b>Vous</b>'+esc(i.value);f.before(d);i.value=''}else warn(f,j.error)})})});
    });
  })});
  function media(list){return (list||[]).map(function(m){
    if(m.type==='image')return '<a href="'+esc(m.url)+'" target="_blank" rel="noopener noreferrer"><img src="'+esc(m.preview||m.url)+'" alt="" loading="lazy" referrerpolicy="no-referrer"'+(m.sticker?' class="stk"':'')+'></a>';
    if(m.type==='video')return '<video src="'+esc(m.url)+'"'+(m.preview?' poster="'+esc(m.preview)+'"':'')+' controls preload="metadata" playsinline></video>';
    return '<a class="so-file" href="'+esc(m.url)+'" target="_blank" rel="noopener noreferrer">'+esc(m.name||'Ouvrir le fichier')+'</a>'}).join('')}
  // Messages : les deux listes se chargent en même temps, on passe de l'une à l'autre sans recharger la page
  var thread=document.getElementById('so-thread'), list=document.getElementById('so-list'), plats={};
  function q(k,v){return base+(base.indexOf('?')<0?'?':'&')+k+'='+encodeURIComponent(v)}
  function convHtml(c){return '<button type="button" class="so-conv'+(c.unread?' new':'')+'" data-id="'+esc(c.id)+'" data-uid="'+esc(c.uid)+'" data-who="'+esc(c.who)+'"><span class="so-av" data-pic="'+esc(c.uid)+'">'+esc((c.who||'?').charAt(0).toUpperCase())+'</span><span class="so-cb"><b>'+esc(c.who)+(c.unread?'<i class="so-new">Nouveau</i>':'')+'</b><span>'+(c.mine?'Vous : ':'')+esc((c.last||'').length>70?c.last.slice(0,69)+'…':c.last)+'</span><small>'+esc(c.date)+'</small></span></button>'}
  function showPlat(p){
    if(!list)return; list.dataset.p=p;
    document.querySelectorAll('#so-plat button').forEach(function(b){b.classList.toggle('on',b.dataset.p===p)});
    try{history.replaceState(null,'',location.href.replace(/&p=\w+/,'')+(p==='instagram'?'&p=instagram':''))}catch(e){}
    var d=plats[p];
    if(!d){list.innerHTML='<div class="so-skel"></div><div class="so-skel"></div><div class="so-skel"></div>';return}
    if(!d.ok){list.innerHTML='<p class="so-err">'+esc(d.error||'Erreur')+'</p>';return}
    list.innerHTML=d.items.length?d.items.map(convHtml).join(''):'<p style="color:#94a3b8;padding:1rem">Aucune conversation.</p>';
    bindConvs(); loadPics();
  }
  function loadPlat(p,fresh){return fetch(q('convs',p)+(fresh?'&fresh=1':'')).then(function(r){return r.json()}).catch(function(){return {ok:false,error:'Connexion impossible'}}).then(function(j){
    if(fresh&&!j.ok&&plats[p]&&plats[p].ok)return; // la mise à jour a échoué : on garde la liste déjà affichée
    if(j.stale&&!fresh)setTimeout(function(){loadPlat(p,true)},50); // liste ancienne affichée tout de suite, version à jour juste après
    if(fresh&&list&&list.dataset.p===p&&thread.querySelector('.so-msgs'))return void(plats[p]=j); // une conversation est ouverte : on ne la ferme pas
    plats[p]=j; var n=j.ok?j.items.filter(function(c){return c.unread}).length:0, b=document.querySelector('#so-plat button[data-p="'+p+'"] .so-cnt');
    if(b){b.hidden=!n;b.textContent=n} if(list&&list.dataset.p===p)showPlat(p);})}
  if(list){loadPlat(list.dataset.p);loadPlat(list.dataset.p==='messenger'?'instagram':'messenger');
    document.querySelectorAll('#so-plat button').forEach(function(b){b.addEventListener('click',function(){thread.innerHTML='<p class="so-pick">Choisissez une conversation.</p>';showPlat(b.dataset.p)})});}
  function loadPics(){var avs=[].slice.call(document.querySelectorAll('.so-av[data-pic]')).filter(function(a){return a.dataset.pic&&!a.dataset.done});
    if(!avs.length)return; avs.forEach(function(a){a.dataset.done=1});
    fetch(q('pics',avs.map(function(a){return a.dataset.pic}).join(','))).then(function(r){return r.json()}).then(function(j){
      avs.forEach(function(a){var u=j.items&&j.items[a.dataset.pic];if(u&&/^https:\/\//.test(u)){a.style.backgroundImage='url("'+u.replace(/["\\]/g,'')+'")';a.textContent=''}});}).catch(function(){})}
  function bindConvs(){document.querySelectorAll('.so-conv').forEach(function(c){c.addEventListener('click',function(){
    document.querySelectorAll('.so-conv').forEach(function(x){x.classList.remove('on')});c.classList.add('on');
    thread.innerHTML='<p class="so-pick">Chargement…</p>';
    var seen=c.classList.contains('new')?'&seen='+encodeURIComponent(c.dataset.uid):'';
    c.classList.remove('new');var nw=c.querySelector('.so-new');if(nw)nw.remove();
    fetch(base+(base.indexOf('?')<0?'?':'&')+'thread='+encodeURIComponent(c.dataset.id)+'&p='+encodeURIComponent(list.dataset.p||'messenger')+seen).then(function(r){return r.json()}).then(function(j){
      if(!j.ok){thread.innerHTML='<p class="so-pick">'+esc(j.error)+'</p>';return}
      thread.innerHTML='<div class="so-msgs">'+j.items.map(function(m){var md=media(m.media);return '<div class="so-m'+(j.me.indexOf(m.from)>=0?' me':'')+(md&&!m.text?' media-only':'')+'">'+esc(m.text)+(md?'<div class="so-md">'+md+'</div>':'')+'</div>'}).join('')+'</div><form class="so-reply"><input placeholder="Écrire à '+esc(c.dataset.who)+'…" maxlength="1900"><button class="btn btn-primary">Envoyer</button></form>';
      var ms=thread.querySelector('.so-msgs');ms.scrollTop=ms.scrollHeight;
      thread.querySelector('form').addEventListener('submit',function(e){e.preventDefault();var i=this.querySelector('input');if(!i.value.trim())return;var t=i.value;
        post({send_dm:c.dataset.uid,text:t}).then(function(j){if(j.ok){var d=document.createElement('div');d.className='so-m me';d.textContent=t;ms.appendChild(d);ms.scrollTop=ms.scrollHeight;i.value=''}else warn(thread.querySelector('form'),j.error)})});
    });
  })})}
  // Personnes touchées
  var rs=[].slice.call(document.querySelectorAll('[data-reach]'));
  if(rs.length){var ks=rs.map(function(r){return r.dataset.reach});
    fetch(base+(base.indexOf('?')<0?'?':'&')+'reach='+encodeURIComponent(ks.join(','))).then(function(r){return r.json()}).then(function(j){
      rs.forEach(function(r){var v=j.items&&j.items[r.dataset.reach];if(v===null||v===undefined){r.hidden=true}else{r.querySelector('i').textContent=Number(v).toLocaleString('fr-FR')}});
    }).catch(function(){rs.forEach(function(r){r.hidden=true})});}
  // Suppression d'une news : confirmation dans la page
  document.querySelectorAll('.so-del').forEach(function(f){f.addEventListener('submit',function(e){if(f.dataset.ok)return;e.preventDefault();var b=f.querySelector('button');f.dataset.ok='1';b.lastChild.textContent=' Confirmer la suppression';b.classList.add('so-sure')})});
  // Règles
  var add=document.getElementById('so-add-rule');
  if(add)add.addEventListener('click',function(){var r=document.querySelector('.so-rule').cloneNode(true);r.querySelectorAll('input,textarea').forEach(function(x){x.value=''});document.getElementById('so-rules').appendChild(r)});
  document.querySelectorAll('.ess-copy').forEach(function(c){c.addEventListener('click',function(){navigator.clipboard&&navigator.clipboard.writeText(c.textContent)})});
})();
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
