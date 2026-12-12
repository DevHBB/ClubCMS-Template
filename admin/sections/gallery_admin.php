<?php defined('CC_ROOT') || exit; // accès direct interdit
Auth::require('admin');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) { adminFlash('error','CSRF'); Helpers::redirect(u('/admin/gallery')); }

// ── Propositions des membres ──────────────────────────────────
$pendDir = CC_ROOT . '/assets/uploads/gallery_pending';
// Aperçu d'une photo en attente (le dossier n'est pas accessible directement)
if (isset($_GET['pending_img'])) {
    $ph = Database::one("SELECT filename FROM cc_gallery_submission_photos WHERE id=?", [(int)$_GET['pending_img']]);
    $fp = $ph && preg_match('/^[\w.-]+\.(jpe?g|png|gif|webp)$/i', $ph['filename']) ? realpath($pendDir . '/' . $ph['filename']) : false;
    if (!$fp || !str_starts_with($fp, realpath($pendDir) . DIRECTORY_SEPARATOR)) { http_response_code(404); exit; }
    $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][strtolower(pathinfo($fp, PATHINFO_EXTENSION))];
    header('Content-Type: ' . $mime); header('Content-Length: ' . filesize($fp)); header('Cache-Control: private, max-age=600'); header('X-Content-Type-Options: nosniff');
    readfile($fp); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gallery_submit_settings'])) {
    Config::set('gallery_submit_on', isset($_POST['gallery_submit_on']) ? '1' : '0', 'gallery');
    adminFlash('success', 'Réglage enregistré.'); Helpers::redirect(u('/admin/gallery?tab=proposals'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['approve_sub']) || isset($_POST['reject_sub']))) {
    $sid = (int)($_POST['sub_id'] ?? 0);
    $sub = Database::one("SELECT s.*, u.email, u.firstname FROM cc_gallery_submissions s LEFT JOIN cc_users u ON u.id=s.user_id WHERE s.id=? AND s.status='pending'", [$sid]);
    if (!$sub) { adminFlash('error', 'Proposition introuvable ou déjà traitée.'); Helpers::redirect(u('/admin/gallery?tab=proposals')); }
    $photos = Database::all("SELECT * FROM cc_gallery_submission_photos WHERE submission_id=?", [$sid]);
    $club = (string)Config::get('club_name', '');
    if (isset($_POST['reject_sub'])) {
        $note = mb_substr(Helpers::sanitize((string)($_POST['admin_note'] ?? '')), 0, 500);
        foreach ($photos as $ph) @unlink($pendDir . '/' . basename($ph['filename']));
        Database::run("DELETE FROM cc_gallery_submission_photos WHERE submission_id=?", [$sid]);
        Database::run("UPDATE cc_gallery_submissions SET status='rejected', admin_note=?, reviewed_by=?, reviewed_at=NOW() WHERE id=?", [$note ?: null, Auth::id(), $sid]);
        if ($sub['email']) { try { Mailer::send($sub['email'], (string)$sub['firstname'], 'Votre proposition de photos - ' . $club, Mailer::template('Proposition de photos',
            '<p>Bonjour ' . htmlspecialchars((string)$sub['firstname']) . ',</p><p>Merci pour votre envoi. Ces photos n\'ont pas été retenues pour la galerie.</p>' . ($note ? '<p><em>' . htmlspecialchars($note) . '</em></p>' : ''))); } catch (Throwable $e) {} }
        adminFlash('success', 'Proposition refusée (photos supprimées).');
        Helpers::redirect(u('/admin/gallery?tab=proposals'));
    }
    // Validation : album existant ou nouvel album, photos cochées uniquement
    $keep = array_map('intval', (array)($_POST['keep'] ?? []));
    $folderId = (int)($_POST['target_folder'] ?? 0);
    if ($folderId && !Database::one("SELECT id FROM cc_gallery_folders WHERE id=?", [$folderId])) $folderId = 0;
    if (!$folderId) {
        $name = trim(Helpers::sanitize((string)($_POST['album_name'] ?? $sub['album_name'] ?? ''))) ?: 'Album proposé';
        $parent = (int)($_POST['parent_id'] ?? 0) ?: null;
        $folderId = (int)Database::insert("INSERT INTO cc_gallery_folders (name, slug, description, parent_id, require_login, `order`, created_at) VALUES (?,?,?,?,?,0,NOW())",
            [mb_substr($name, 0, 150), Helpers::uniqueSlug($name, 'cc_gallery_folders'), (string)($sub['album_description'] ?? ''), $parent, isset($_POST['require_login']) ? 1 : 0]);
    }
    $galDir = CC_ROOT . '/assets/uploads/gallery';
    @mkdir($galDir, 0755, true); Helpers::protectUploadDir($galDir);
    $n = 0;
    foreach ($photos as $ph) {
        $fn = basename($ph['filename']);
        if (in_array((int)$ph['id'], $keep, true) && is_file($pendDir . '/' . $fn) && @rename($pendDir . '/' . $fn, $galDir . '/' . $fn)) {
            Database::insert("INSERT INTO cc_gallery_photos (folder_id, user_id, filename, title, created_at) VALUES (?,?,?,?,NOW())", [$folderId, $sub['user_id'], $fn, $ph['original_name']]);
            $n++;
        } else {
            @unlink($pendDir . '/' . $fn);
        }
    }
    Database::run("DELETE FROM cc_gallery_submission_photos WHERE submission_id=?", [$sid]);
    Database::run("UPDATE cc_gallery_submissions SET status='approved', result_folder_id=?, reviewed_by=?, reviewed_at=NOW() WHERE id=?", [$folderId, Auth::id(), $sid]);
    $f = Database::one("SELECT slug, name FROM cc_gallery_folders WHERE id=?", [$folderId]);
    if ($sub['email'] && $n) { try { Mailer::send($sub['email'], (string)$sub['firstname'], 'Vos photos sont en ligne - ' . $club, Mailer::template('Vos photos sont en ligne',
        '<p>Bonjour ' . htmlspecialchars((string)$sub['firstname']) . ',</p><p>Merci ! ' . $n . ' de vos photos ont été publiées dans l\'album <strong>' . htmlspecialchars((string)$f['name']) . '</strong>.</p>'
        . '<p><a href="' . htmlspecialchars(Seo::origin() . u('/galerie/' . $f['slug'])) . '">Voir l\'album</a></p>')); } catch (Throwable $e) {} }
    if (class_exists('ActivityLog')) ActivityLog::log('gallery_submission_approved', 'gallery', $folderId, ['photos' => $n, 'submission' => $sid]);
    adminFlash('success', "$n photo(s) publiée(s) dans « " . ($f['name'] ?? '') . " ».");
    Helpers::redirect(u('/admin/gallery?tab=proposals'));
}

// Créer dossier
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_folder'])) {
    $id   = (int)($_POST['folder_id'] ?? 0);
    $data = [
        'name'         => Helpers::sanitize($_POST['name'] ?? ''),
        'description'  => Helpers::sanitize($_POST['description'] ?? ''),
        'parent_id'    => (int)($_POST['parent_id'] ?? 0) ?: null,
        'require_login'=> (int)($_POST['require_login'] ?? 0),
        'order'        => (int)($_POST['order'] ?? 0),
    ];
    if ($id) {
        $sets = implode(',', array_map(fn($k) => "`$k`=?", array_keys($data)));
        Database::run("UPDATE cc_gallery_folders SET $sets WHERE id=?", [...array_values($data), $id]);
    } else {
        $data['slug'] = Helpers::uniqueSlug($data['name'], 'cc_gallery_folders');
        $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($data)));
        $vals = implode(',', array_fill(0, count($data), '?'));
        Database::insert("INSERT INTO cc_gallery_folders ($cols, created_at) VALUES ($vals, NOW())", array_values($data));
    }
    adminFlash('success', 'Dossier sauvegardé.'); Helpers::redirect(u('/admin/gallery'));
}

// Upload photos
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_photos'])) {
    $folderId = (int)($_POST['folder_id'] ?? 0);
    if (!$folderId) { adminFlash('error', 'Choisissez un dossier.'); Helpers::redirect(u('/admin/gallery')); }
    $uploaded = 0;
    if (!empty($_FILES['photos']['tmp_name'])) {
        $files = $_FILES['photos'];
        $count = count($files['name']);
        for ($i = 0; $i < $count; $i++) {
            if ($files['error'][$i] !== 0) continue;
            $file = ['name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
            $up = Helpers::uploadImage($file, CC_ROOT . '/assets/uploads/gallery', 20);
            if ($up['success']) {
                Database::insert("INSERT INTO cc_gallery_photos (folder_id, filename, title, created_at) VALUES (?,?,?,NOW())", [$folderId, $up['filename'], pathinfo($files['name'][$i], PATHINFO_FILENAME)]);
                $uploaded++;
            }
        }
        if ($uploaded && Config::get('notify_gallery')) {
            $folder  = Database::one("SELECT * FROM cc_gallery_folders WHERE id=?", [$folderId]);
            $members = Database::all("SELECT email, firstname FROM cc_users WHERE status='active'");
            foreach ($members as $m) Mailer::sendNewGalleryCategory($m['email'], $m['firstname'], $folder);
        }
    }
    adminFlash('success', "{$uploaded} photo(s) uploadée(s)."); Helpers::redirect(u('/admin/gallery'));
}

// Supprimer dossier
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_folder'])) {
    $id = (int)($_POST['folder_id'] ?? 0);
    $photos = Database::all("SELECT filename FROM cc_gallery_photos WHERE folder_id=?", [$id]);
    foreach ($photos as $p) @unlink(CC_ROOT . '/assets/uploads/gallery/' . $p['filename']);
    Database::run("DELETE FROM cc_gallery_photos WHERE folder_id=?", [$id]);
    $subs = Database::all("SELECT id FROM cc_gallery_folders WHERE parent_id=?", [$id]);
    foreach ($subs as $sub) {
        $subPhotos = Database::all("SELECT filename FROM cc_gallery_photos WHERE folder_id=?", [$sub['id']]);
        foreach ($subPhotos as $sp) @unlink(CC_ROOT . '/assets/uploads/gallery/' . $sp['filename']);
        Database::run("DELETE FROM cc_gallery_photos WHERE folder_id=?", [$sub['id']]);
        Database::run("DELETE FROM cc_gallery_folders WHERE id=?", [$sub['id']]);
    }
    Database::run("DELETE FROM cc_gallery_folders WHERE id=?", [$id]);
    adminFlash('success', 'Dossier supprimé.'); Helpers::redirect(u('/admin/gallery'));
}

// Supprimer photo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_photo'])) {
    $id    = (int)($_POST['photo_id'] ?? 0);
    $photo = Database::one("SELECT filename FROM cc_gallery_photos WHERE id=?", [$id]);
    if ($photo) {
        @unlink(CC_ROOT . '/assets/uploads/gallery/' . $photo['filename']);
        Database::run("DELETE FROM cc_gallery_photos WHERE id=?", [$id]);
    }
    adminFlash('success', 'Photo supprimée.'); Helpers::redirect(u('/admin/gallery?folder=' . (int)($_POST['folder_id'] ?? 0)));
}

$editId   = (int)($_GET['edit'] ?? 0);
$viewFold = (int)($_GET['folder'] ?? 0);
$editFold = $editId ? Database::one("SELECT * FROM cc_gallery_folders WHERE id=?", [$editId]) : null;
$folders  = Database::all("SELECT f.*, p.name AS parent_name, (SELECT COUNT(*) FROM cc_gallery_photos ph WHERE ph.folder_id=f.id) AS cnt FROM cc_gallery_folders f LEFT JOIN cc_gallery_folders p ON f.parent_id=p.id ORDER BY f.id DESC");
$rootFolders = Database::all("SELECT * FROM cc_gallery_folders WHERE parent_id IS NULL ORDER BY name");

$pageTitle = 'Galerie — Administration';
ob_start();
?>
<?php $pendingCount = (int)Database::scalar("SELECT COUNT(*) FROM cc_gallery_submissions WHERE status='pending'"); $galTab = $_GET['tab'] ?? ''; ?>
<div class="page-head">
  <h1><?=Theme::icon('image',16)?> Galerie</h1>
  <a href="<?=u('/admin/gallery?edit=0')?>" class="btn btn-primary">+ Nouveau dossier</a>
</div>
<?php if (!isset($_GET['edit']) && !$viewFold): ?>
<div style="display:flex;gap:.35rem;margin-bottom:1.25rem;flex-wrap:wrap">
  <a href="<?=u('/admin/gallery')?>" class="btn <?=$galTab!=='proposals'?'btn-primary':'btn-ghost'?>">Albums</a>
  <a href="<?=u('/admin/gallery?tab=proposals')?>" class="btn <?=$galTab==='proposals'?'btn-primary':'btn-ghost'?>">Propositions des membres<?php if ($pendingCount): ?> <span style="display:inline-grid;place-items:center;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:#dc2626;color:#fff;font-size:.72rem;font-weight:700;margin-left:.3rem"><?=$pendingCount?></span><?php endif; ?></a>
</div>
<?php endif; ?>

<?php if ($galTab === 'proposals' && !isset($_GET['edit']) && !$viewFold): ?>
<?php
$subs = Database::all("SELECT s.*, u.firstname, u.lastname, u.email, f.name AS fname FROM cc_gallery_submissions s LEFT JOIN cc_users u ON u.id=s.user_id LEFT JOIN cc_gallery_folders f ON f.id=s.folder_id WHERE s.status='pending' ORDER BY s.id ASC");
$done = Database::all("SELECT s.*, u.firstname, u.lastname, f.name AS fname FROM cc_gallery_submissions s LEFT JOIN cc_users u ON u.id=s.user_id LEFT JOIN cc_gallery_folders f ON f.id=COALESCE(s.result_folder_id,s.folder_id) WHERE s.status<>'pending' ORDER BY s.reviewed_at DESC LIMIT 15");
?>
<form method="post" class="ac" style="margin-bottom:1.25rem"><div class="ac-body" style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;justify-content:space-between">
  <?=Auth::csrfField()?>
  <label style="display:flex;align-items:center;gap:.55rem;text-transform:none;letter-spacing:normal;font-weight:500;font-size:.9rem;margin:0;color:#334155"><input type="checkbox" name="gallery_submit_on" value="1" <?=Config::get('gallery_submit_on','1')==='1'?'checked':''?>> Les membres connectés peuvent proposer des albums et des photos (bouton dans la galerie)</label>
  <button type="submit" name="gallery_submit_settings" class="btn btn-ghost btn-sm">Enregistrer</button>
</div></form>

<?php if (!$subs): ?>
<div style="background:#f8fafc;border-radius:12px;padding:2.5rem;text-align:center;color:#94a3b8">Aucune proposition en attente.</div>
<?php endif; ?>
<?php foreach ($subs as $sb): $sp = Database::all("SELECT * FROM cc_gallery_submission_photos WHERE submission_id=? ORDER BY id", [$sb['id']]); ?>
<form method="post" class="ac gsub" style="margin-bottom:1.25rem">
  <?=Auth::csrfField()?><input type="hidden" name="sub_id" value="<?=(int)$sb['id']?>">
  <div class="ac-header" style="flex-wrap:wrap;gap:.5rem">
    <h2 style="font-size:1rem"><?=Helpers::e(trim(($sb['firstname']??'').' '.($sb['lastname']??'')) ?: 'Membre supprimé')?> - <?=count($sp)?> photo<?=count($sp)>1?'s':''?></h2>
    <small style="color:#64748b"><?=Helpers::dateFormat($sb['created_at'])?></small>
  </div>
  <div class="ac-body">
    <?php if ($sb['message']): ?><p style="background:#f8fafc;border-left:3px solid #cbd5e1;padding:.6rem .8rem;border-radius:6px;font-size:.88rem;margin:0 0 1rem">« <?=Helpers::e($sb['message'])?> »</p><?php endif; ?>
    <div class="form-row">
      <div class="fg"><label>Publier dans</label>
        <select name="target_folder" onchange="this.closest('form').querySelector('.gsub-new').style.display=this.value==='0'?'':'none'">
          <option value="0" <?=$sb['folder_id']?'':'selected'?>>Nouvel album</option>
          <?php foreach ($folders as $fo): ?><option value="<?=(int)$fo['id']?>" <?=(int)$sb['folder_id']===(int)$fo['id']?'selected':''?>><?=Helpers::e($fo['name'])?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="fg gsub-new" style="<?=$sb['folder_id']?'display:none':''?>"><label>Nom du nouvel album</label><input type="text" name="album_name" maxlength="150" value="<?=Helpers::e($sb['album_name'] ?? '')?>"></div>
      <div class="fg gsub-new" style="<?=$sb['folder_id']?'display:none':''?>"><label>Dans l'album (facultatif)</label><select name="parent_id"><option value="">Aucun (album principal)</option><?php foreach ($rootFolders as $rf): ?><option value="<?=(int)$rf['id']?>"><?=Helpers::e($rf['name'])?></option><?php endforeach; ?></select></div>
    </div>
    <?php if (!$sb['folder_id'] && $sb['album_description']): ?><p style="font-size:.82rem;color:#64748b;margin:-.25rem 0 .75rem">Description proposée : <?=Helpers::e($sb['album_description'])?></p><?php endif; ?>
    <p style="font-size:.8rem;color:#64748b;margin:0 0 .5rem">Décochez les photos à ne pas publier :</p>
    <div class="gsub-grid">
      <?php foreach ($sp as $ph): $src = u('/admin/gallery?pending_img='.(int)$ph['id']); ?>
      <label class="gsub-ph"><input type="checkbox" name="keep[]" value="<?=(int)$ph['id']?>" checked><img src="<?=Helpers::e($src)?>" alt="" loading="lazy"><span><?=Theme::icon('check',14)?></span><a href="<?=Helpers::e($src)?>" target="_blank" class="gsub-zoom" aria-label="Agrandir" onclick="event.stopPropagation()"><?=Theme::icon('search',14)?></a></label>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-top:1rem">
      <input type="text" name="admin_note" maxlength="500" placeholder="Motif du refus (facultatif, envoyé au membre)" style="flex:1;min-width:220px;max-width:420px">
      <div style="display:flex;gap:.5rem">
        <button type="submit" name="reject_sub" value="1" class="btn btn-ghost" onclick="return confirm('Refuser et supprimer ces photos ?')"><?=Theme::icon('close',16)?> Refuser</button>
        <button type="submit" name="approve_sub" value="1" class="btn btn-primary"><?=Theme::icon('check',16)?> Publier la sélection</button>
      </div>
    </div>
  </div>
</form>
<?php endforeach; ?>
<?php if ($done): ?>
<div class="ac"><div class="ac-header"><h2>Dernières décisions</h2></div><div class="at-wrap"><table class="at">
  <thead><tr><th>Membre</th><th>Album</th><th>Décision</th><th>Date</th></tr></thead><tbody>
  <?php foreach ($done as $d): ?><tr><td><?=Helpers::e(trim(($d['firstname']??'').' '.($d['lastname']??'')))?></td><td><?=Helpers::e($d['fname'] ?: ($d['album_name'] ?? ''))?></td><td><span class="badge badge-<?=$d['status']==='approved'?'success':'error'?>"><?=$d['status']==='approved'?'Publiée':'Refusée'?></span></td><td style="font-size:.8rem"><?=Helpers::dateFormat($d['reviewed_at'] ?? $d['created_at'])?></td></tr><?php endforeach; ?>
  </tbody></table></div></div>
<?php endif; ?>
<style>
.gsub-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:.6rem}
.gsub-ph{position:relative;display:block;border-radius:10px;overflow:hidden;border:3px solid #16a34a;cursor:pointer;margin:0;text-transform:none}
.gsub-ph input{position:absolute;opacity:0}
.gsub-ph img{width:100%;aspect-ratio:1;object-fit:cover;display:block}
.gsub-zoom{position:absolute;left:6px;bottom:6px;width:26px;height:26px;border-radius:8px;background:rgba(15,23,42,.7);color:#fff;display:grid;place-items:center}
.gsub-ph span{position:absolute;top:6px;right:6px;width:24px;height:24px;border-radius:50%;background:#16a34a;color:#fff;display:grid;place-items:center}
.gsub-ph:has(input:not(:checked)){border-color:#e2e8f0;opacity:.45}
.gsub-ph:has(input:not(:checked)) span{background:#94a3b8}
</style>

<?php elseif (isset($_GET['edit'])): ?>
<!-- Formulaire dossier -->
<div class="ac">
  <div class="ac-header"><h2><?= $editFold ? 'Modifier le dossier' : 'Nouveau dossier' ?></h2><a href="<?=u('/admin/gallery')?>" class="btn btn-ghost btn-sm">← Retour</a></div>
  <div class="ac-body">
    <form method="post">
      <?= Auth::csrfField() ?>
      <?php if ($editFold): ?><input type="hidden" name="folder_id" value="<?= $editFold['id'] ?>"><?php endif; ?>
      <div class="form-row">
        <div class="fg"><label>Nom *</label><input type="text" name="name" value="<?= Helpers::e($editFold['name'] ?? '') ?>" required></div>
        <div class="fg"><label>Ordre</label><input type="number" name="order" value="<?= $editFold['order'] ?? 0 ?>" style="width:80px"></div>
        <div class="fg span2"><label>Description</label><input type="text" name="description" value="<?= Helpers::e($editFold['description'] ?? '') ?>"></div>
        <div class="fg"><label>Dossier parent (sous-album)</label>
          <select name="parent_id">
            <option value="">Aucun (dossier racine)</option>
            <?php foreach ($rootFolders as $rf): ?>
              <?php if ($editFold && $rf['id'] === $editFold['id']) continue; ?>
              <option value="<?= $rf['id'] ?>" <?= ($editFold['parent_id'] ?? 0) == $rf['id'] ? 'selected' : '' ?>><?= Helpers::e($rf['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fg"><label style="display:flex;align-items:center;gap:.5rem;text-transform:none;margin-top:1.5rem"><input type="checkbox" name="require_login" value="1" <?= ($editFold['require_login'] ?? 0) ? 'checked' : '' ?>> Réservé aux membres connectés</label></div>
      </div>
      <div style="display:flex;gap:.75rem;justify-content:flex-end">
        <a href="<?=u('/admin/gallery')?>" class="btn btn-ghost">Annuler</a>
        <button type="submit" name="save_folder" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
      </div>
    </form>
  </div>
</div>

<?php elseif ($viewFold): ?>
<!-- Photos d'un dossier -->
<?php
$folder = Database::one("SELECT * FROM cc_gallery_folders WHERE id=?", [$viewFold]);
$photos = Database::all("SELECT * FROM cc_gallery_photos WHERE folder_id=? ORDER BY `order` ASC, id DESC", [$viewFold]);
?>
<div class="page-head" style="margin-bottom:1rem">
  <h2><?= Helpers::e($folder['name'] ?? '') ?> (<?= count($photos) ?> photos)</h2>
  <a href="<?=u('/admin/gallery')?>" class="btn btn-ghost btn-sm">← Retour</a>
</div>

<!-- Upload dans ce dossier -->
<div class="ac" style="margin-bottom:1.25rem">
  <div class="ac-body">
    <form method="post" enctype="multipart/form-data" style="display:flex;gap:.75rem;align-items:flex-end;flex-wrap:wrap">
      <?= Auth::csrfField() ?>
      <input type="hidden" name="folder_id" value="<?= $viewFold ?>">
      <div class="fg" style="flex:1;min-width:200px;margin:0"><label>Photos à uploader (multiple)</label><input type="file" name="photos[]" multiple accept="image/*" required></div>
      <button type="submit" name="upload_photos" class="btn btn-primary"><?=Theme::icon('upload',16)?> Uploader</button>
    </form>
  </div>
</div>

<!-- Grille photos -->
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:.75rem">
  <?php foreach ($photos as $ph): ?>
  <div style="position:relative;border-radius:8px;overflow:hidden;border:1px solid #e2e8f0;background:#f8fafc">
    <img src="<?=asset('assets/uploads/gallery/'.Helpers::e($ph['filename']))?>" style="width:100%;aspect-ratio:1;object-fit:cover;display:block" loading="lazy">
    <div style="padding:.35rem .5rem;font-size:.72rem;color:#64748b;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= Helpers::e($ph['title'] ?? $ph['filename']) ?></div>
    <form method="post" style="position:absolute;top:.3rem;right:.3rem" onsubmit="return confirm('Supprimer cette photo ?')">
      <?= Auth::csrfField() ?>
      <input type="hidden" name="photo_id" value="<?= $ph['id'] ?>">
      <input type="hidden" name="folder_id" value="<?= $viewFold ?>">
      <button type="submit" name="delete_photo" style="background:rgba(220,38,38,.85);border:none;color:#fff;width:22px;height:22px;border-radius:50%;cursor:pointer;font-size:.7rem;display:flex;align-items:center;justify-content:center">✕</button>
    </form>
  </div>
  <?php endforeach; ?>
  <?php if (empty($photos)): ?><p style="grid-column:1/-1;text-align:center;padding:3rem;color:#94a3b8">Aucune photo dans ce dossier.</p><?php endif; ?>
</div>

<?php else: ?>
<!-- Liste dossiers + Upload rapide -->
<div style="display:grid;grid-template-columns:1fr 320px;gap:1.5rem;align-items:start">
  <div class="ac">
    <div class="ac-header"><h2>Dossiers & albums</h2></div>
    <div class="at-wrap"><table class="at">
      <thead><tr><th>Nom</th><th>Parent</th><th>Photos</th><th><?=Theme::icon('lock',16)?></th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($folders as $f): ?>
        <tr>
          <td><strong><?= Helpers::e($f['name']) ?></strong><br><small style="color:#94a3b8">/galerie/<?= $f['slug'] ?></small></td>
          <td><?= $f['parent_name'] ? Helpers::e($f['parent_name']) : '<span style="color:#94a3b8">Racine</span>' ?></td>
          <td><a href="<?=u('/admin/gallery?folder='.(int)$f['id'])?>" class="btn btn-ghost btn-sm"><?= $f['cnt'] ?> <?=Theme::icon('image',16)?></a></td>
          <td><?= $f['require_login'] ? Theme::icon('check',16) : '—' ?></td>
          <td style="display:flex;gap:.35rem">
            <a href="<?=u('/admin/gallery?edit='.(int)$f['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('edit',16)?></a>
            <a href="<?=u('/galerie/' . ($f['slug']))?>" target="_blank" class="btn btn-ghost btn-sm"><?=Theme::icon('eye',16)?></a>
            <form method="post" onsubmit="return confirm('Supprimer ce dossier et toutes ses photos ?')">
              <?= Auth::csrfField() ?><input type="hidden" name="folder_id" value="<?= $f['id'] ?>">
              <button type="submit" name="delete_folder" class="btn btn-danger btn-sm"><?=Theme::icon('trash',16)?></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($folders)): ?><tr><td colspan="5" style="text-align:center;padding:2rem;color:#94a3b8">Aucun dossier</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>

  <!-- Upload rapide -->
  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('upload',16)?> Upload rapide</h2></div>
    <div class="ac-body">
      <form method="post" enctype="multipart/form-data">
        <?= Auth::csrfField() ?>
        <div class="fg"><label>Dossier *</label>
          <select name="folder_id" required>
            <option value="">Choisir…</option>
            <?php foreach ($folders as $f): ?><option value="<?= $f['id'] ?>"><?= Helpers::e($f['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="fg"><label>Photos (multiple)</label><input type="file" name="photos[]" multiple accept="image/*" required></div>
        <div class="fg"><label style="display:flex;align-items:center;gap:.5rem;text-transform:none"><input type="checkbox" name="notify" value="1"> Notifier les membres par email</label></div>
        <button type="submit" name="upload_photos" class="btn btn-primary" style="width:100%"><?=Theme::icon('upload',16)?> Uploader</button>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
