<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Module Galerie
 * Routes : /galerie, /galerie/{slug}
 */

$action = $segments[1] ?? 'index';

// ── Propositions de photos par les membres (validées par un administrateur) ──
$canPropose = Config::get('gallery_submit_on', '1') === '1';
$propErr = ''; $propOk = false;
if ($action === 'proposer') {
    if (!$canPropose) Helpers::redirect(u('/galerie'));
    Auth::require('member');
    $maxFiles = 30;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $uid = (int)Auth::id();
        $folderId = (int)($_POST['folder_id'] ?? 0);
        $folderOk = $folderId ? Database::one("SELECT id FROM cc_gallery_folders WHERE id=?", [$folderId]) : null;
        $albumName = trim(Helpers::sanitize(mb_substr((string)($_POST['album_name'] ?? ''), 0, 150)));
        $files = $_FILES['photos'] ?? null;
        $n = $files && is_array($files['name']) ? count($files['name']) : 0;
        if (Database::scalar("SELECT COUNT(*) FROM cc_gallery_submissions WHERE user_id=? AND status='pending'", [$uid]) >= 5) {
            $propErr = 'Vous avez déjà 5 propositions en attente de validation : patientez un peu.';
        } elseif (Security::tooManyAttempts('gal_submit', 'u' . $uid, 10, 60)) {
            $propErr = 'Trop de propositions en peu de temps : réessayez plus tard.';
        } elseif ($folderId && !$folderOk) {
            $propErr = 'Album introuvable.';
        } elseif (!$folderId && $albumName === '') {
            $propErr = 'Donnez un nom à l\'album.';
        } elseif ($n < 1 || ($n === 1 && ($files['error'][0] ?? 4) === UPLOAD_ERR_NO_FILE)) {
            $propErr = 'Ajoutez au moins une photo.';
        } elseif ($n > $maxFiles) {
            $propErr = "$maxFiles photos maximum par proposition.";
        } else {
            Security::recordAttempt('gal_submit', 'u' . $uid);
            // Dossier d'attente : jamais accessible directement (photos visibles seulement par les administrateurs)
            $pend = CC_ROOT . '/assets/uploads/gallery_pending';
            @mkdir($pend, 0755, true);
            if (is_writable($pend) && !is_file($pend . '/.htaccess')) @file_put_contents($pend . '/.htaccess', Security::DENY_HTACCESS);
            $saved = []; $errs = 0;
            for ($i = 0; $i < $n; $i++) {
                if (($files['error'][$i] ?? 4) !== UPLOAD_ERR_OK) { $errs++; continue; }
                $f = ['name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
                $up = Helpers::uploadImage($f, $pend, 20);
                if ($up['success']) $saved[] = [$up['filename'], mb_substr(pathinfo((string)$files['name'][$i], PATHINFO_FILENAME), 0, 200)];
                else $errs++;
            }
            if (!$saved) {
                $propErr = 'Aucune photo n\'a pu être envoyée (formats acceptés : JPG, PNG, WEBP, GIF ; 20 Mo maximum par photo).';
            } else {
                $sid = Database::insert("INSERT INTO cc_gallery_submissions (user_id, folder_id, album_name, album_description, message, status, created_at) VALUES (?,?,?,?,?,'pending',NOW())", [
                    $uid, $folderOk ? $folderId : null, $folderOk ? null : $albumName,
                    $folderOk ? null : mb_substr(Helpers::sanitize((string)($_POST['album_description'] ?? '')), 0, 500),
                    mb_substr(Helpers::sanitize((string)($_POST['message'] ?? '')), 0, 2000),
                ]);
                foreach ($saved as [$fn, $orig]) Database::run("INSERT INTO cc_gallery_submission_photos (submission_id, filename, original_name) VALUES (?,?,?)", [$sid, $fn, $orig]);
                try {
                    $adm = (string)Config::get('club_email', '');
                    $u = Auth::user();
                    if ($adm) Mailer::send($adm, 'Admin', 'Galerie : nouvelle proposition de photos', Mailer::template('Nouvelle proposition de photos',
                        '<p><strong>' . htmlspecialchars(trim(($u['firstname'] ?? '') . ' ' . ($u['lastname'] ?? ''))) . '</strong> propose ' . count($saved) . ' photo(s) '
                        . ($folderOk ? 'pour un album existant.' : 'pour un nouvel album « ' . htmlspecialchars($albumName) . ' ».') . '</p>'
                        . '<p><a href="' . htmlspecialchars(Seo::baseUrl() . u('/admin/gallery?tab=proposals')) . '">Voir et valider</a></p>'));
                } catch (Throwable $e) {}
                $propOk = true;
                if ($errs) $propErr = $errs . ' fichier(s) ignoré(s) (format non accepté ou trop lourd).';
            }
        }
    }
}

$pageTitle = 'Galerie — ' . Config::get('club_name');
ob_start();?>
<?php if ($action === 'proposer'): ?>
<?php
$preId = (int)($_GET['album'] ?? $_POST['folder_id'] ?? 0);
$albums = Database::all("SELECT id, name, parent_id FROM cc_gallery_folders ORDER BY name");
$myProps = Database::all("SELECT s.*, f.name AS fname, (SELECT COUNT(*) FROM cc_gallery_submission_photos p WHERE p.submission_id=s.id) AS n FROM cc_gallery_submissions s LEFT JOIN cc_gallery_folders f ON f.id=COALESCE(s.result_folder_id, s.folder_id) WHERE s.user_id=? ORDER BY s.id DESC LIMIT 10", [Auth::id()]);
?>
<div class="gallery-hero">
  <div class="container">
    <nav class="breadcrumb"><a href="<?=u('/galerie')?>">Galerie</a> <span>›</span> <span>Proposer des photos</span></nav>
    <h1 class="forum-title">Proposer des photos</h1>
    <p class="forum-subtitle">Partagez vos photos du club : elles seront publiées après validation par un responsable.</p>
  </div>
</div>
<div class="container gallery-wrap" style="max-width:760px">
  <?php if ($propOk): ?>
    <div class="alert alert-success">Merci ! Vos photos ont bien été envoyées. Elles apparaîtront dans la galerie dès qu'un responsable les aura validées.</div>
  <?php endif; ?>
  <?php if ($propErr): ?><div class="alert alert-<?= $propOk ? 'warning' : 'error' ?>"><?= Helpers::e($propErr) ?></div><?php endif; ?>
  <form method="post" enctype="multipart/form-data" class="card gp-form" id="gp-form">
    <?= Auth::csrfField() ?>
    <div class="gp-choice">
      <label class="gp-opt"><input type="radio" name="gp_mode" value="existing" <?= $preId ? 'checked' : '' ?> <?= $albums ? '' : 'disabled' ?>><span><b>Ajouter à un album existant</b><small>Vos photos rejoignent un album déjà en ligne</small></span></label>
      <label class="gp-opt"><input type="radio" name="gp_mode" value="new" <?= $preId ? '' : 'checked' ?>><span><b>Proposer un nouvel album</b><small>Pour un événement, une sortie, une course...</small></span></label>
    </div>
    <div class="form-group gp-existing">
      <label for="gp-album">Album</label>
      <select name="folder_id" id="gp-album">
        <option value="0">Choisir un album</option>
        <?php foreach ($albums as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $preId === (int)$a['id'] ? 'selected' : '' ?>><?= $a['parent_id'] ? '- ' : '' ?><?= Helpers::e($a['name']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="gp-new">
      <div class="form-group"><label for="gp-name">Nom de l'album</label><input type="text" id="gp-name" name="album_name" maxlength="150" placeholder="Ex. Course de Lapalud - mars 2027" value="<?= Helpers::e($propOk ? '' : ($_POST['album_name'] ?? '')) ?>"></div>
      <div class="form-group"><label for="gp-desc">Description (facultatif)</label><input type="text" id="gp-desc" name="album_description" maxlength="500" value="<?= Helpers::e($propOk ? '' : ($_POST['album_description'] ?? '')) ?>"></div>
    </div>
    <div class="form-group">
      <label>Photos (30 maximum)</label>
      <label class="gp-drop" id="gp-drop">
        <input type="file" name="photos[]" id="gp-files" accept="image/jpeg,image/png,image/webp,image/gif" multiple required>
        <?= Theme::icon('upload', 28) ?>
        <b>Choisir des photos</b>
        <small>ou les glisser ici - JPG, PNG, WEBP (elles sont allégées automatiquement)</small>
      </label>
      <div class="gp-thumbs" id="gp-thumbs"></div>
    </div>
    <div class="form-group"><label for="gp-msg">Un mot pour les responsables (facultatif)</label><textarea id="gp-msg" name="message" rows="2" maxlength="2000" placeholder="Qui a pris les photos, à quelle occasion..."></textarea></div>
    <p class="gp-note"><?= Theme::icon('info', 14) ?> En envoyant ces photos, vous confirmez en être l'auteur ou avoir l'accord de l'auteur, et que les personnes reconnaissables sont d'accord pour apparaître sur le site.</p>
    <button type="submit" class="btn btn-primary" id="gp-send"><?= Theme::icon('send', 16) ?> Envoyer pour validation</button>
  </form>

  <?php if ($myProps): ?>
  <h2 class="gallery-section-title" style="margin-top:2.5rem;font-size:1.2rem">Mes propositions</h2>
  <div class="gp-list">
    <?php foreach ($myProps as $mp): $st = ['pending' => ['En attente', '#d97706'], 'approved' => ['Publiée', '#16a34a'], 'rejected' => ['Refusée', '#dc2626']][$mp['status']] ?? [$mp['status'], '#64748b']; ?>
    <div class="gp-item">
      <div><b><?= Helpers::e($mp['fname'] ?: ($mp['album_name'] ?: 'Album')) ?></b><small><?= (int)$mp['n'] ?> photo<?= $mp['n'] > 1 ? 's' : '' ?> - <?= Helpers::dateFormat($mp['created_at']) ?></small>
        <?php if ($mp['status'] === 'rejected' && $mp['admin_note']): ?><small style="color:#b91c1c">Motif : <?= Helpers::e($mp['admin_note']) ?></small><?php endif; ?></div>
      <span class="gp-badge" style="color:<?= $st[1] ?>;background:color-mix(in srgb,<?= $st[1] ?> 12%,transparent)"><?= $st[0] ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
<style>
.gp-form{padding:1.5rem}
.gp-choice{display:grid;grid-template-columns:1fr 1fr;gap:.7rem;margin-bottom:1.25rem}
.gp-opt{display:flex;gap:.7rem;align-items:flex-start;padding:.9rem 1rem;border:2px solid var(--color-border,#e2e8f0);border-radius:14px;cursor:pointer;text-transform:none;letter-spacing:normal;font-size:.92rem;font-weight:400;margin:0}
.gp-opt:has(input:checked){border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 7%,transparent)}
.gp-opt input{accent-color:var(--color-primary);margin-top:.2rem}
.gp-opt span{display:flex;flex-direction:column;line-height:1.35}.gp-opt small{color:var(--color-muted);font-size:.78rem}
#gp-form:has(input[value=new]:checked) .gp-existing,#gp-form:has(input[value=existing]:checked) .gp-new{display:none}
.gp-drop{display:flex;flex-direction:column;align-items:center;gap:.35rem;padding:1.6rem 1rem;border:2px dashed var(--color-border,#cbd5e1);border-radius:16px;text-align:center;cursor:pointer;color:var(--color-muted);text-transform:none;letter-spacing:normal;font-weight:400;transition:border-color .15s,background .15s}
.gp-drop b{color:var(--color-text);font-size:1rem}.gp-drop small{font-size:.78rem}
.gp-drop svg{color:var(--color-primary)}
.gp-drop.over,.gp-drop:hover{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 5%,transparent)}
.gp-drop input{position:absolute;width:1px;height:1px;opacity:0}
.gp-thumbs{display:grid;grid-template-columns:repeat(auto-fill,minmax(78px,1fr));gap:6px;margin-top:.6rem}
.gp-thumbs img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:8px}
.gp-note{display:flex;gap:.45rem;align-items:flex-start;font-size:.78rem;color:var(--color-muted);margin:.2rem 0 1rem}
.gp-note svg{flex:none;margin-top:.15rem}
.gp-list{display:grid;gap:.5rem}
.gp-item{display:flex;justify-content:space-between;align-items:center;gap:1rem;padding:.8rem 1rem;border:1px solid var(--color-border,#e2e8f0);border-radius:12px;background:#fff}
.gp-item>div{display:flex;flex-direction:column}.gp-item small{color:var(--color-muted);font-size:.78rem}
.gp-badge{font-size:.75rem;font-weight:700;padding:.25rem .65rem;border-radius:999px;white-space:nowrap}
@media(max-width:600px){.gp-choice{grid-template-columns:1fr}}
</style>
<script>
(function(){
  var inp=document.getElementById('gp-files'),box=document.getElementById('gp-thumbs'),drop=document.getElementById('gp-drop'),form=document.getElementById('gp-form');
  function show(){box.innerHTML='';var fs=[].slice.call(inp.files,0,30);fs.forEach(function(f){if(!/^image\//.test(f.type))return;var i=document.createElement('img');i.alt='';i.src=URL.createObjectURL(f);box.appendChild(i)});
    drop.querySelector('b').textContent=inp.files.length?inp.files.length+' photo'+(inp.files.length>1?'s':'')+' choisie'+(inp.files.length>1?'s':''):'Choisir des photos';}
  inp.addEventListener('change',show);
  ['dragenter','dragover'].forEach(function(e){drop.addEventListener(e,function(ev){ev.preventDefault();drop.classList.add('over')})});
  ['dragleave','drop'].forEach(function(e){drop.addEventListener(e,function(ev){ev.preventDefault();drop.classList.remove('over')})});
  drop.addEventListener('drop',function(ev){if(ev.dataTransfer.files.length){inp.files=ev.dataTransfer.files;show()}});
  form.addEventListener('submit',function(e){
    var mode=form.querySelector('input[name=gp_mode]:checked').value;
    if(mode==='new'){form.querySelector('#gp-album').value='0';if(!form.querySelector('#gp-name').value.trim()){e.preventDefault();form.querySelector('#gp-name').focus();return}}
    else if(form.querySelector('#gp-album').value==='0'){e.preventDefault();form.querySelector('#gp-album').focus();return}
    if(inp.files.length>30){e.preventDefault();alert('30 photos maximum par envoi.');return}
    var b=document.getElementById('gp-send');b.disabled=true;b.lastChild.textContent=' Envoi en cours...';
  });
})();
</script>

<?php elseif ($action === 'index'): ?>
<!-- ═══════════════════════════ RACINE : dossiers de niveau 0 -->
<div class="gallery-hero">
  <div class="container">
    <?php $ph_t=Config::get('ph_galerie_title',''); $ph_s=Config::get('ph_galerie_subtitle',''); ?>
    <h1 class="forum-title"><?=$ph_t?Helpers::e($ph_t):'Galerie'?></h1>
    <?php if($ph_s): ?><p class="forum-subtitle"><?=Helpers::e($ph_s)?></p>
    <?php else: ?><p class="forum-subtitle">Photos et albums du club</p><?php endif; ?>
    <?php if ($canPropose): ?><a href="<?= u(Auth::check() ? '/galerie/proposer' : '/login?return=/galerie/proposer') ?>" class="gp-cta"><?= Theme::icon('upload', 16) ?> Proposer un album</a><?php endif; ?>
  </div>
</div>

<div class="container gallery-wrap">
  <?php
  $folders = Database::all(
      "SELECT f.*,
              (SELECT COUNT(*) FROM cc_gallery_photos p WHERE p.folder_id = f.id) AS photo_count,
              (SELECT COUNT(*) FROM cc_gallery_folders sf WHERE sf.parent_id = f.id) AS sub_count
       FROM cc_gallery_folders f
       WHERE f.parent_id IS NULL
       " . (Auth::check() ? '' : "AND f.require_login = 0") . "
       ORDER BY f.order ASC, f.id DESC"
  );
  ?>
  <div class="gallery-grid">
    <?php foreach ($folders as $f):
      $coverSrc = $f['cover']
        ? asset('assets/uploads/gallery/' . $f['cover'])
        : null;
      if (!$coverSrc) {
          $lastPhoto = Database::one(
              "SELECT filename FROM cc_gallery_photos WHERE folder_id = ? ORDER BY id DESC LIMIT 1",
              [$f['id']]
          );
          if ($lastPhoto) $coverSrc = asset('assets/uploads/gallery/' . $lastPhoto['filename']);
      }
    ?>
    <a href="<?=u('/galerie/' . (Helpers::e($f['slug'])))?>" class="gallery-folder-card">
      <div class="gf-cover">
        <?php if ($coverSrc): ?>
          <img src="<?= Helpers::e($coverSrc) ?>" alt="<?= Helpers::e($f['name']) ?>" loading="lazy">
        <?php else: ?>
          <div class="gf-no-cover"><?= Theme::icon('folder', 40) ?></div>
        <?php endif; ?>
        <?php if ($f['require_login']): ?>
          <span class="gf-lock"><?= Theme::icon('lock', 14) ?></span>
        <?php endif; ?>
      </div>
      <div class="gf-info">
        <div class="gf-name"><?= Helpers::e($f['name']) ?></div>
        <div class="gf-meta">
          <?= $f['photo_count'] ?> photo<?= $f['photo_count'] > 1 ? 's' : '' ?>
          <?php if ($f['sub_count']): ?> · <?= $f['sub_count'] ?> album<?= $f['sub_count'] > 1 ? 's' : '' ?><?php endif; ?>
        </div>
      </div>
    </a>
    <?php endforeach; ?>

    <?php if (empty($folders)): ?>
      <div class="empty-state" style="grid-column:1/-1">
        <div class="empty-icon"><?= Theme::icon('image', 40) ?></div>
        <p>Aucun album photo disponible.</p>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php else: ?>
<!-- ═══════════════════════════ DOSSIER / SOUS-DOSSIERS + PHOTOS -->
<?php
$slug   = $action; // /galerie/{slug}
$folder = Database::one("SELECT * FROM cc_gallery_folders WHERE slug = ?", [$slug]);
if (!$folder) { http_response_code(404); include CC_ROOT . '/templates/404.php'; exit; }

// Accès restreint ?
if ($folder['require_login'] && !Auth::check()) {
    Helpers::redirect(u('/login?return=/galerie/' . urlencode($slug)));
}

$pageTitle = Helpers::e($folder['name']) . ' — Galerie — ' . Config::get('club_name');

// Dossier parent
$parent = $folder['parent_id']
    ? Database::one("SELECT * FROM cc_gallery_folders WHERE id = ?", [$folder['parent_id']])
    : null;

// Sous-dossiers
$subFolders = Database::all(
    "SELECT f.*,
            (SELECT COUNT(*) FROM cc_gallery_photos p WHERE p.folder_id = f.id) AS photo_count
     FROM cc_gallery_folders f WHERE f.parent_id = ?
     " . (Auth::check() ? '' : "AND f.require_login = 0") . "
     ORDER BY f.order ASC",
    [$folder['id']]
);

// Photos du dossier
$total  = (int)Database::scalar("SELECT COUNT(*) FROM cc_gallery_photos WHERE folder_id = ?", [$folder['id']]);
$pager  = Helpers::paginate($total, 36);
$photos = Database::all(
    "SELECT * FROM cc_gallery_photos WHERE folder_id = ? ORDER BY `order` ASC, id DESC LIMIT ? OFFSET ?",
    [$folder['id'], $pager['perPage'], $pager['offset']]
);
?>

<div class="gallery-hero">
  <div class="container">
    <nav class="breadcrumb">
      <a href="<?=u('/galerie')?>">Galerie</a>
      <?php if ($parent): ?>
        <span>›</span> <a href="<?=u('/galerie/' . (Helpers::e($parent['slug'])))?>"><?= Helpers::e($parent['name']) ?></a>
      <?php endif; ?>
      <span>›</span> <span><?= Helpers::e($folder['name']) ?></span>
    </nav>
    <h1 class="forum-title"><?= Helpers::e($folder['name']) ?></h1>
    <?php if ($folder['description']): ?>
      <p class="forum-subtitle"><?= Helpers::e($folder['description']) ?></p>
    <?php endif; ?>
    <?php if ($canPropose): ?><a href="<?= u(Auth::check() ? '/galerie/proposer?album=' . (int)$folder['id'] : '/login?return=' . rawurlencode('/galerie/proposer?album=' . (int)$folder['id'])) ?>" class="gp-cta"><?= Theme::icon('upload', 16) ?> Ajouter mes photos à cet album</a><?php endif; ?>
  </div>
</div>

<div class="container gallery-wrap">

  <!-- Sous-dossiers -->
  <?php if ($subFolders): ?>
  <section style="margin-bottom:3rem">
    <h2 class="gallery-section-title">Albums</h2>
    <div class="gallery-grid sub">
      <?php foreach ($subFolders as $sf):
        $coverSrc = null;
        $lp = Database::one("SELECT filename FROM cc_gallery_photos WHERE folder_id = ? ORDER BY id DESC LIMIT 1", [$sf['id']]);
        if ($lp) $coverSrc = asset('assets/uploads/gallery/' . $lp['filename']);
      ?>
      <a href="<?=u('/galerie/' . (Helpers::e($sf['slug'])))?>" class="gallery-folder-card sub">
        <div class="gf-cover">
          <?php if ($coverSrc): ?>
            <img src="<?= Helpers::e($coverSrc) ?>" alt="<?= Helpers::e($sf['name']) ?>" loading="lazy">
          <?php else: ?>
            <div class="gf-no-cover"><?= Theme::icon('folder', 40) ?></div>
          <?php endif; ?>
        </div>
        <div class="gf-info">
          <div class="gf-name"><?= Helpers::e($sf['name']) ?></div>
          <div class="gf-meta"><?= $sf['photo_count'] ?> photo<?= $sf['photo_count'] > 1 ? 's' : '' ?></div>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- Photos -->
  <?php if ($photos): ?>
  <section>
    <?php if ($subFolders): ?><h2 class="gallery-section-title">Photos</h2><?php endif; ?>
    <div class="photos-masonry">
      <?php foreach ($photos as $i => $ph):
        $src = asset('assets/uploads/gallery/' . $ph['filename']);
      ?>
      <div class="photo-item reveal" style="animation-delay:<?= ($i % 12) * 0.04 ?>s">
        <img src="<?= Helpers::e($src) ?>"
             alt="<?= Helpers::e($ph['title'] ?? '') ?>"
             loading="lazy"
             data-lightbox="<?= Helpers::e($src) ?>"
             data-caption="<?= Helpers::e($ph['caption'] ?? $ph['title'] ?? '') ?>"
             class="photo-thumb">
        <?php if ($ph['title']): ?>
          <div class="photo-caption"><?= Helpers::e($ph['title']) ?></div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>

    <?php if ($pager['pages'] > 1): ?>
    <div class="pagination">
      <?php for ($i = 1; $i <= $pager['pages']; $i++): ?>
        <a href="<?=u('/galerie/'.$folder['slug'].'?page='.$i)?>" class="page-btn <?= $i === $pager['page'] ? 'active' : '' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
    <?php endif; ?>
  </section>
  <?php elseif (empty($subFolders)): ?>
    <div class="empty-state">
      <div class="empty-icon"><?= Theme::icon('image', 40) ?></div>
      <p>Aucune photo dans cet album.</p>
      <?php if (Auth::isAdmin()): ?>
        <a href="<?=u('/admin/gallery?folder=' . (int)$folder['id'])?>" class="btn btn-primary">Ajouter des photos</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>

</div>
<?php endif; ?>

<style>
.gallery-hero{background:linear-gradient(135deg,var(--color-primary),color-mix(in srgb,var(--color-primary) 70%,#000));padding:3rem 0;color:#fff;margin-bottom:2rem}
.gallery-wrap{padding-bottom:4rem}
.gp-cta{display:inline-flex;align-items:center;gap:.45rem;margin-top:1rem;padding:.6rem 1.1rem;border-radius:999px;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.3);color:#fff;text-decoration:none;font-weight:600;font-size:.88rem;backdrop-filter:blur(6px);transition:background .15s}
.gp-cta:hover{background:rgba(255,255,255,.24);color:#fff}
.gallery-section-title{font-family:var(--font-heading);font-size:1.5rem;letter-spacing:.06em;margin-bottom:1.25rem}
.breadcrumb{display:flex;align-items:center;gap:.4rem;font-size:.85rem;color:rgba(255,255,255,.7);margin-bottom:.75rem}
.breadcrumb a{color:rgba(255,255,255,.8);text-decoration:none}
.breadcrumb a:hover{color:#fff}
/* Grille dossiers */
.gallery-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:1.25rem}
.gallery-grid.sub{grid-template-columns:repeat(auto-fill,minmax(180px,1fr))}
.gallery-folder-card{display:block;border-radius:var(--radius-md);overflow:hidden;border:1px solid var(--color-border);transition:all .25s;text-decoration:none;background:#fff}
.gallery-folder-card:hover{transform:translateY(-3px);box-shadow:var(--shadow-md);border-color:var(--color-primary)}
.gf-cover{position:relative;aspect-ratio:4/3;overflow:hidden;background:var(--color-surface)}
.gf-cover img{width:100%;height:100%;object-fit:cover;transition:transform .35s}
.gallery-folder-card:hover .gf-cover img{transform:scale(1.06)}
.gf-no-cover{display:flex;align-items:center;justify-content:center;height:100%;font-size:3rem;color:var(--color-muted)}
.gf-lock{position:absolute;top:.5rem;right:.5rem;display:grid;place-items:center;color:#fff;background:rgba(0,0,0,.55);border-radius:8px;padding:.3rem}
.gf-info{padding:.875rem 1rem}
.gf-name{font-weight:700;font-size:.95rem;color:var(--color-text);margin-bottom:.15rem}
.gf-meta{font-size:.78rem;color:var(--color-muted)}
/* Masonry photos */
.photos-masonry{columns:4 220px;column-gap:8px;margin-bottom:2rem}
.photo-item{break-inside:avoid;margin-bottom:8px;position:relative;border-radius:var(--radius-sm);overflow:hidden;cursor:pointer}
.photo-thumb{width:100%;display:block;transition:transform .3s;border-radius:var(--radius-sm)}
.photo-item:hover .photo-thumb{transform:scale(1.02)}
.photo-caption{position:absolute;bottom:0;left:0;right:0;background:linear-gradient(transparent,rgba(0,0,0,.65));color:#fff;font-size:.75rem;padding:.75rem .5rem .4rem;transform:translateY(100%);transition:transform .25s}
.photo-item:hover .photo-caption{transform:none}
@media(max-width:600px){.gallery-grid{grid-template-columns:repeat(auto-fill,minmax(150px,1fr))}.photos-masonry{columns:2 140px}}
</style>

<?php
$content = ob_get_clean();
include CC_ROOT . '/templates/layout.php';
