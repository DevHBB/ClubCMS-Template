<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * Pages & Accueil
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) {
    adminFlash('error','CSRF'); Helpers::redirect(u('/admin/pages'));
}

// ── Migration colonnes manquantes ────────────────────────────
try { Database::run("ALTER TABLE cc_articles ADD COLUMN IF NOT EXISTS access_mode VARCHAR(20) DEFAULT 'public'"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_articles ADD COLUMN IF NOT EXISTS access_message TEXT DEFAULT NULL"); } catch(Exception $e) {}

// Pages fournies avec le site : clé d'en-tête => [nom, lien]
$modulePages = [
    'articles' => ['Actualités', '/actualites'],
    'planning' => ['Planning', '/planning'],
    'galerie'  => ['Galerie', '/galerie'],
    'videos'   => ['Vidéos', '/videos'],
    'results'  => ['Résultats', '/resultats'],
    'boutique' => ['Boutique', '/boutique'],
    'forum'    => ['Forum', '/forum'],
];

// Sauvegarde des en-têtes des pages fournies (ex-menu « En-têtes pages »)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_headers'])) {
    foreach ($modulePages as $slug => $mp) {
        if (!array_key_exists("ph_{$slug}_title", $_POST)) continue;
        Config::set("ph_{$slug}_title",    Helpers::sanitize($_POST["ph_{$slug}_title"]    ?? ''), 'pageheaders');
        Config::set("ph_{$slug}_subtitle", Helpers::sanitize($_POST["ph_{$slug}_subtitle"] ?? ''), 'pageheaders');
    }
    adminFlash('success', 'En-tête enregistré.');
    Helpers::redirect(u('/admin/pages?tab=pages#pages-modules'));
}

// Sauvegarde page d'accueil
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_homepage'])) {
    $fields = ['hero_title','hero_subtitle','hero_btn1_label','hero_btn1_url','hero_btn2_label','hero_btn2_url',
               'hero_overlay_opacity','hero_animation','hero_gradient','hero_height'];
    // Seulement les champs présents : la bannière se règle désormais dans « Design du site »
    foreach ($fields as $f) { if (array_key_exists($f, $_POST)) Config::set($f, Helpers::sanitize($_POST[$f]), 'homepage'); }
    Config::set('home_news_on', isset($_POST['home_news_on']) ? '1' : '0', 'social');
    // Stats bar
    Config::set('stats_bar_enabled', isset($_POST['stats_bar_enabled']) ? '1' : '0', 'homepage');
    $statBoxes = [];
    for ($si=0; $si<4; $si++) {
        $statBoxes[] = [
            'type'  => $_POST['stat_type'][$si]  ?? 'members',
            'label' => Helpers::sanitize($_POST['stat_label'][$si] ?? ''),
            'value' => Helpers::sanitize($_POST['stat_value'][$si] ?? ''),
        ];
    }
    Config::set('stats_bar_boxes', json_encode($statBoxes), 'homepage');
    $blocks = Security::cleanBlocks(array_values((array)($_POST['blocks'] ?? [])), Security::blockStrings(Config::get('homepage_blocks', '[]')));
    Config::set('homepage_blocks', json_encode($blocks, JSON_UNESCAPED_UNICODE), 'homepage');
    adminFlash('success','Page d\'accueil sauvegardée.');
    Helpers::redirect(u('/admin/pages?tab=homepage'));
}

// Sauvegarde / création page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_page'])) {
    $id   = (int)($_POST['page_id'] ?? 0);
    $data = [
        'title'         => Helpers::sanitize($_POST['title'] ?? ''),
        'excerpt'       => Helpers::sanitize($_POST['excerpt'] ?? ''),
        'content'       => json_encode(Security::cleanBlocks(array_values((array)($_POST['blocks'] ?? [])), Security::blockStrings($id ? Database::scalar("SELECT content FROM cc_articles WHERE id=? AND type='page'", [$id]) : null)), JSON_UNESCAPED_UNICODE),
        'published'     => (int)($_POST['published'] ?? 0),
        'access_mode'   => in_array($_POST['access_mode']??'',['public','teaser','members'])?$_POST['access_mode']:'public',
        'require_login' => ($_POST['access_mode'] ?? '') === 'members' ? 1 : 0,
        'access_message'=> Helpers::sanitize($_POST['access_message']??''),
        'type'          => 'page',
        'user_id'       => Auth::id(),
    ];
    // Champs SEO stockés en config (clé = page_{id}_seo)
    $seoData = [
        'meta_title'       => Helpers::sanitize($_POST['meta_title'] ?? ''),
        'meta_description' => Helpers::sanitize($_POST['meta_description'] ?? ''),
        'og_title'         => Helpers::sanitize($_POST['og_title'] ?? ''),
        'og_description'   => Helpers::sanitize($_POST['og_description'] ?? ''),
    ];
    $hdrStyle = in_array($_POST['header_style'] ?? '', ['auto','banner','simple','none'], true) ? $_POST['header_style'] : 'auto';
    if (!empty($_POST['cover_remove'])) $data['cover'] = null;
    if (!empty($_FILES['cover']['tmp_name'])) {
        @mkdir(CC_ROOT.'/assets/uploads/pages', 0755, true);
        $up = Helpers::uploadImage($_FILES['cover'], CC_ROOT.'/assets/uploads/pages', 5);
        if ($up['success']) $data['cover'] = 'assets/uploads/pages/'.$up['filename'];
        else adminFlash('error', 'Erreur upload image : '.$up['error']);
    } elseif ($id && empty($_POST['cover_remove'])) {
        $existing = Database::one("SELECT cover FROM cc_articles WHERE id=? AND type='page'", [$id]);
        if ($existing && $existing['cover']) $data['cover'] = $existing['cover'];
    }
    if ($id) {
        $sets = implode(',', array_map(fn($k)=>"`$k`=?", array_keys($data)));
        Database::run("UPDATE cc_articles SET $sets, updated_at=NOW() WHERE id=? AND type='page'", [...array_values($data), $id]);
        Config::set("page_{$id}_seo", json_encode($seoData), 'pages');
        Config::set("page_{$id}_header", $hdrStyle, 'pages');
        adminFlash('success','Page sauvegardée.');
    } else {
        $data['slug'] = Helpers::uniqueSlug($data['title'], 'cc_articles');
        $cols = implode(',', array_map(fn($k)=>"`$k`", array_keys($data)));
        $vals = implode(',', array_fill(0, count($data), '?'));
        $newId = Database::insert("INSERT INTO cc_articles ($cols, created_at) VALUES ($vals, NOW())", array_values($data));
        Config::set("page_{$newId}_seo", json_encode($seoData), 'pages');
        Config::set("page_{$newId}_header", $hdrStyle, 'pages');
        adminFlash('success','Page créée.');
    }
    Helpers::redirect(u('/admin/pages?tab=pages'));
}

// Supprimer page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_page'])) {
    Database::run("DELETE FROM cc_articles WHERE id=? AND type='page'", [(int)$_POST['page_id']]);
    adminFlash('success','Page supprimée.');
    Helpers::redirect(u('/admin/pages?tab=pages'));
}

$tab      = $_GET['tab'] ?? 'homepage';
$editId   = (int)($_GET['edit'] ?? 0);
$editPage = $editId ? Database::one("SELECT * FROM cc_articles WHERE id=? AND type='page'", [$editId]) : null;
$editPageSeo = [];
if ($editPage) {
    $editPageSeo = json_decode(Config::get("page_{$editPage['id']}_seo", '{}'), true) ?? [];
}
$pages    = Database::all("SELECT * FROM cc_articles WHERE type='page' ORDER BY created_at DESC");
$homepageBlocks = json_decode(Config::get('homepage_blocks','[]'), true) ?? [];


$pageTitle = $tab === 'homepage' ? 'Accueil' : 'Pages';
ob_start();
?>

<div class="page-head">
  <h1><?=$tab === 'homepage' ? 'Page d\'accueil' : 'Pages du site'?></h1>
  <div style="display:flex;gap:.5rem">
    <?php if($tab==='homepage'): ?>
    <a href="<?=u('/')?>" target="_blank" class="btn btn-ghost">Voir l'accueil</a>
    <?php elseif(!isset($_GET['edit'])): ?>
    <a href="<?=u('/admin/pages?tab=pages&edit=0')?>" class="btn btn-primary">+ Créer une page</a>
    <?php endif; ?>
  </div>
</div>

<?php if($tab==='homepage'): ?>
<!-- ════ ACCUEIL ════ -->
<form method="post" id="hp-form" enctype="multipart/form-data">
  <?=Auth::csrfField()?>

  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('image',16)?> Bannière principale (Hero)</h2></div>
    <div class="ac-body">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;background:#f0f9ff;border:1.5px solid #bae6fd;border-radius:10px;padding:.9rem 1.1rem;font-size:.88rem;color:#0369a1">
        <span>Titre, phrase, boutons, photo et animations de la bannière se règlent maintenant au même endroit que tout l'aspect du site.</span>
        <a href="<?=u('/admin/config?tab=design')?>" class="btn btn-primary"><?=Theme::icon('palette',16)?> Ouvrir Design du site</a>
      </div>
    </div>
  </div>

  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('template',16)?> Blocs de contenu</h2></div>
    <div class="ac-body">
      <?php
      $blocks = $homepageBlocks;
      $fieldPrefix = 'blocks';
      include CC_ROOT . '/admin/partials/block_editor.php';
      include_once CC_ROOT . '/admin/partials/block_js.php';
      ?>
    </div>
  </div>

  <!-- ── News du club ── -->
  <div style="border:1.5px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-top:1.5rem">
    <div style="background:#f8fafc;padding:.875rem 1.25rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap">
      <div style="font-weight:700;font-size:.9rem"><?=Theme::icon('news',16)?> News du club <a href="<?=u('/admin/social?tab=news')?>" style="font-weight:500;font-size:.8rem;margin-left:.4rem">Gérer les news</a></div>
      <label style="display:flex;align-items:center;gap:.5rem;font-size:.85rem;cursor:pointer">
        <input type="checkbox" name="home_news_on" value="1" <?=Config::get('home_news_on','1') === '1' ? 'checked' : ''?> style="accent-color:var(--color-primary);width:16px;height:16px">
        Afficher les news sur l'accueil
      </label>
    </div>
  </div>

  <!-- ── Barre de statistiques ── -->
  <div style="border:1.5px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-top:1.5rem">
    <div style="background:#f8fafc;padding:.875rem 1.25rem;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between">
      <div style="font-weight:700;font-size:.9rem"><?=Theme::icon('chart',16)?> Barre de statistiques</div>
      <label style="display:flex;align-items:center;gap:.5rem;font-size:.85rem;cursor:pointer">
        <input type="checkbox" name="stats_bar_enabled" value="1" <?=Config::get('stats_bar_enabled','1')?'checked':''?> style="accent-color:var(--color-primary);width:16px;height:16px">
        Afficher la barre
      </label>
    </div>
    <div style="padding:1rem">
      <p style="font-size:.8rem;color:#64748b;margin-bottom:1rem">Configurez jusqu'à 4 cases. <em>Auto</em> = chiffre récupéré en temps réel. <em>Personnalisé</em> = texte libre.</p>
      <?php
      $curBoxes = json_decode(Config::get('stats_bar_boxes','[]'), true) ?: [
        ['type'=>'members', 'label'=>'MEMBRES',         'value'=>''],
        ['type'=>'topics',  'label'=>'DISCUSSIONS',     'value'=>''],
        ['type'=>'slots',   'label'=>'CRÉNEAUX À VENIR','value'=>''],
        ['type'=>'photos',  'label'=>'PHOTOS',          'value'=>''],
      ];
      $statTypes = [
        'members'  => 'Membres actifs (auto)',
        'topics'   => 'Discussions forum (auto)',
        'slots'    => 'Créneaux à venir (auto)',
        'photos'   => 'Photos galerie (auto)',
        'articles' => 'Articles publiés (auto)',
        'videos'   => 'Vidéos (auto)',
        'custom'   => 'Valeur personnalisée',
      ];
      for ($si=0; $si<4; $si++):
        $box = $curBoxes[$si] ?? ['type'=>'members','label'=>'','value'=>''];
      ?>
      <div style="display:grid;grid-template-columns:180px 1fr 140px;gap:.625rem;padding:.75rem;background:#f8fafc;border-radius:8px;margin-bottom:.5rem;border:1px solid #e2e8f0;align-items:end">
        <div>
          <label style="font-size:.72rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem">Case <?=$si+1?></label>
          <select name="stat_type[]" class="input-std" style="font-size:.82rem" onchange="toggleStat(this,<?=$si?>)">
            <?php foreach($statTypes as $k=>$v): ?>
            <option value="<?=$k?>" <?=$box['type']===$k?'selected':''?>><?=Helpers::e($v)?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label style="font-size:.72rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem">Label</label>
          <input type="text" name="stat_label[]" class="input-std" style="font-size:.82rem" value="<?=Helpers::e($box['label'])?>" placeholder="Ex: MEMBRES">
        </div>
        <div id="sv<?=$si?>" style="<?=$box['type']!=='custom'?'opacity:.3;pointer-events:none':''?>">
          <label style="font-size:.72rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem">Valeur</label>
          <input type="text" name="stat_value[]" class="input-std" style="font-size:.82rem" value="<?=Helpers::e($box['value'])?>" placeholder="150+">
        </div>
      </div>
      <?php endfor; ?>
      <script>
      function toggleStat(s,i){var d=document.getElementById('sv'+i);d.style.opacity=s.value==='custom'?'1':'.3';d.style.pointerEvents=s.value==='custom'?'auto':'none';}
      </script>
    </div>
  </div>

  <div style="display:flex;justify-content:flex-end;gap:.75rem;margin-top:1rem">
    <button type="submit" name="save_homepage" class="btn btn-primary" style="font-size:1rem;padding:.75rem 2rem">Enregistrer l'accueil</button>
  </div>
</form>

<?php elseif($tab==='pages' && isset($_GET['edit'])): ?>
<!-- ════ ÉDITEUR PAGE ════ -->
<div class="ac">
  <div class="ac-header">
    <h2><?=$editPage ? Helpers::e($editPage['title']) : 'Nouvelle page'?></h2>
    <a href="<?=u('/admin/pages?tab=pages')?>" class="btn btn-ghost btn-sm">← Retour</a>
  </div>
  <div class="ac-body">
    <form method="post" enctype="multipart/form-data">
      <?=Auth::csrfField()?>
      <?php if($editPage): ?><input type="hidden" name="page_id" value="<?=$editPage['id']?>"><?php endif; ?>

      <?php
      $hdr = $editPage ? Config::get('page_'.$editPage['id'].'_header', 'auto') : 'auto';
      $acc = $editPage['access_mode'] ?? (($editPage['require_login'] ?? 0) ? 'members' : 'public');
      ?>
      <style>
      .pg-sec{border:1.5px solid #e2e8f0;border-radius:14px;padding:1.1rem 1.2rem;margin-bottom:1.1rem;background:#fff}
      .pg-sec>h3{margin:0 0 .9rem;font-size:.8rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#64748b}
      .pg-hs{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:.6rem}
      .pg-hs label{position:relative;cursor:pointer;border:2px solid #e2e8f0;border-radius:12px;padding:.55rem;display:block;text-transform:none;letter-spacing:0;font-weight:600;font-size:.82rem;color:#0f172a}
      .pg-hs input{position:absolute;opacity:0}
      .pg-hs label:has(input:checked){border-color:var(--accent,#e3122d);box-shadow:0 0 0 3px color-mix(in srgb,var(--accent,#e3122d) 18%,transparent)}
      .pg-hs i{display:block;height:54px;border-radius:8px;margin-bottom:.45rem;background:#f1f5f9;position:relative;overflow:hidden}
      .pg-hs i b{position:absolute;left:10%;height:6px;border-radius:3px;background:#94a3b8}
      .pg-hs .v-banner i{background:linear-gradient(135deg,#334155,#0f172a)}.pg-hs .v-banner i b{background:#fff}
      .pg-hs small{display:block;font-weight:400;color:#64748b;font-size:.72rem;margin-top:.15rem}
      .pg-cov{display:flex;align-items:center;gap:.75rem;flex-wrap:wrap}
      .pg-cov img{height:64px;border-radius:8px}
      .pg-sec input[type=checkbox]{width:auto;flex:none;margin:0;accent-color:var(--accent,#e3122d)}
      </style>

      <div class="pg-sec">
        <h3>En-tête de la page</h3>
        <div class="form-row">
          <div class="fg span2"><label>Titre de la page *</label><input type="text" name="title" value="<?=Helpers::e($editPage['title']??'')?>" required placeholder="Ex : Le club, Nos pilotes, Tarifs…"></div>
          <div class="fg span2"><label>Sous-titre (petite phrase sous le titre, optionnel)</label><input type="text" name="excerpt" value="<?=Helpers::e($editPage['excerpt']??'')?>" placeholder="Ex : Tout savoir sur le Motoclub depuis 2009"></div>
          <div class="fg span2"><label>Image d'en-tête (optionnel)</label>
            <div class="pg-cov">
              <?php if($editPage['cover']??null): ?><img src="<?=asset($editPage['cover'])?>" alt="">
              <label style="display:flex;align-items:center;gap:.35rem;text-transform:none;letter-spacing:0;font-weight:400;font-size:.82rem"><input type="checkbox" name="cover_remove" value="1"> Retirer l'image</label><?php endif; ?>
              <input type="file" name="cover" accept="image/*">
            </div>
          </div>
        </div>
        <label style="display:block;font-size:.78rem;font-weight:600;color:#64748b;margin:.4rem 0 .5rem">Style de l'en-tête</label>
        <div class="pg-hs">
          <label><input type="radio" name="header_style" value="auto" <?=$hdr==='auto'?'checked':''?>><i><b style="top:18px;width:55%"></b><b style="top:32px;width:35%;height:4px"></b></i>Automatique<small>Grande bannière s'il y a une image</small></label>
          <label class="v-banner"><input type="radio" name="header_style" value="banner" <?=$hdr==='banner'?'checked':''?>><i><b style="top:22px;width:55%"></b><b style="top:34px;width:35%;height:4px"></b></i>Grande bannière<small>Titre sur l'image, pleine largeur</small></label>
          <label><input type="radio" name="header_style" value="simple" <?=$hdr==='simple'?'checked':''?>><i><b style="top:12px;width:100%;left:0;height:22px;border-radius:0;background:#cbd5e1"></b><b style="top:38px;width:45%"></b></i>Simple<small>Image puis titre en dessous</small></label>
          <label><input type="radio" name="header_style" value="none" <?=$hdr==='none'?'checked':''?>><i></i>Sans en-tête<small>Seulement le contenu</small></label>
        </div>
        <?php if($editPage): ?>
        <p style="margin:.9rem 0 0;font-size:.8rem;color:#64748b">Adresse : <code style="background:#f1f5f9;padding:.15rem .4rem;border-radius:5px">index.php?route=<?=Helpers::e($editPage['slug']??'')?></code> — <a href="<?=u('/'.($editPage['slug']??''))?>" target="_blank">voir la page</a></p>
        <?php endif; ?>
      </div>

      <div class="pg-sec">
        <h3>Contenu de la page</h3>
        <?php
        $blocks = [];
        if (!empty($editPage['content'])) {
            $decoded = @json_decode($editPage['content'], true);
            if (is_array($decoded)) { $blocks = $decoded; }
            else { $blocks = [['type'=>'paragraph','content'=>$editPage['content']]]; }
        }
        $fieldPrefix = 'blocks';
        include CC_ROOT . '/admin/partials/block_editor.php';
        include_once CC_ROOT . '/admin/partials/block_js.php';
        ?>
      </div>

      <?php $seoVals = $editPageSeo ?? []; $seoSlug = $editPage['slug'] ?? null; include CC_ROOT . '/admin/partials/seo_fields.php'; ?>

      <div class="pg-sec">
        <h3>Visibilité</h3>
        <div class="form-row">
          <div class="fg"><label>Publication</label>
            <label style="display:flex;align-items:center;gap:.45rem;text-transform:none;letter-spacing:0;font-weight:400;font-size:.9rem;margin-top:.4rem"><input type="checkbox" name="published" value="1" <?=($editPage['published']??0)?'checked':''?>> Publiée (visible sur le site)</label>
          </div>
          <div class="fg"><label>Qui peut la lire ?</label>
            <select name="access_mode" class="input-std" onchange="document.getElementById('pg-accmsg').style.display=this.value==='teaser'?'':'none'">
              <option value="public"  <?=$acc==='public'?'selected':''?>>Tout le monde</option>
              <option value="teaser"  <?=$acc==='teaser'?'selected':''?>>Titre visible, contenu réservé aux membres</option>
              <option value="members" <?=$acc==='members'?'selected':''?>>Membres connectés uniquement</option>
            </select>
          </div>
          <div class="fg span2" id="pg-accmsg" style="<?=$acc==='teaser'?'':'display:none'?>"><label>Message affiché aux visiteurs</label><input type="text" name="access_message" value="<?=Helpers::e($editPage['access_message']??'')?>" placeholder="Contenu réservé aux membres"></div>
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:.75rem;margin-top:1.25rem">
        <a href="<?=u('/admin/pages?tab=pages')?>" class="btn btn-ghost">Annuler</a>
        <button type="submit" name="save_page" class="btn btn-primary" style="font-size:1rem;padding:.75rem 2rem">Enregistrer la page</button>
      </div>
    </form>
  </div>
</div>

<?php else: ?>
<!-- ════ LISTE PAGES ════ -->
<style>
.pgl{display:grid;gap:.6rem}
.pgl-i{display:flex;align-items:center;gap:.9rem;background:#fff;border:1.5px solid #e2e8f0;border-radius:14px;padding:.7rem .9rem}
.pgl-th{width:64px;height:46px;flex:none;border-radius:9px;background:#f1f5f9 center/cover no-repeat;display:grid;place-items:center;color:#94a3b8}
.pgl-t{flex:1;min-width:0}
.pgl-t b{display:block;font-size:.95rem;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.pgl-t small{color:#64748b;font-size:.78rem}
.pgl-st{font-size:.7rem;font-weight:700;padding:.2rem .55rem;border-radius:999px;background:#dcfce7;color:#166534;white-space:nowrap}
.pgl-st.off{background:#fee2e2;color:#991b1b}
.pgl-a{display:flex;gap:.35rem;align-items:center}
.pgl-mod summary{list-style:none;cursor:pointer}
.pgl-mod summary::-webkit-details-marker{display:none}
.pgl-mod[open] .pgl-i{border-radius:14px 14px 0 0;border-bottom-color:transparent}
.pgl-f{border:1.5px solid #e2e8f0;border-top:0;border-radius:0 0 14px 14px;padding:.2rem .9rem .9rem;background:#fff}
.pgl-f .form-row{margin:0}
.pgl-h{margin:1.6rem 0 .7rem;font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#64748b}
.pgl-h:first-child{margin-top:0}
@media(max-width:640px){.pgl-i{flex-wrap:wrap}.pgl-a{width:100%;justify-content:flex-end}}
</style>
<div style="max-width:980px">
  <div class="pgl-h">Vos pages</div>
  <div class="pgl">
    <?php foreach($pages as $p):
      $hs = Config::get('page_'.$p['id'].'_header', 'auto'); ?>
    <div class="pgl-i">
      <span class="pgl-th"<?=$p['cover']?' style="background-image:url(\''.Helpers::e(asset($p['cover'])).'\')"':''?>><?=$p['cover']?'':Theme::icon('page',20)?></span>
      <span class="pgl-t"><b><?=Helpers::e($p['title'])?></b><small><?=$p['excerpt']?Helpers::e(Helpers::excerpt($p['excerpt'],70)):'index.php?route='.Helpers::e($p['slug'])?></small></span>
      <span class="pgl-st<?=$p['published']?'':' off'?>"><?=$p['published']?'En ligne':'Brouillon'?></span>
      <span class="pgl-a">
        <a href="<?=u('/admin/pages?tab=pages&edit='.$p['id'])?>" class="btn btn-primary btn-sm">Modifier</a>
        <a href="<?=u('/'.$p['slug'])?>" target="_blank" class="btn btn-ghost btn-sm" aria-label="Voir"><?=Theme::icon('eye',16)?></a>
        <form method="post" onsubmit="return confirm('Supprimer cette page ?')" style="display:inline">
          <?=Auth::csrfField()?>
          <input type="hidden" name="page_id" value="<?=$p['id']?>">
          <button type="submit" name="delete_page" class="btn btn-danger btn-sm" aria-label="Supprimer"><?=Theme::icon('trash',16)?></button>
        </form>
      </span>
    </div>
    <?php endforeach; ?>
    <?php if(empty($pages)): ?>
    <div class="pgl-i" style="justify-content:center;padding:1.6rem;color:#64748b">Aucune page pour l'instant.&nbsp;<a href="<?=u('/admin/pages?tab=pages&edit=0')?>">Créer la première</a></div>
    <?php endif; ?>
  </div>

  <div class="pgl-h" id="pages-modules">Pages fournies avec le site <span style="text-transform:none;letter-spacing:0;font-weight:500">— cliquez pour changer le titre et la phrase en haut de la page</span></div>
  <div class="pgl">
    <div class="pgl-i">
      <span class="pgl-th"><?=Theme::icon('home',20)?></span>
      <span class="pgl-t"><b>Accueil</b><small>Bannière dans Design du site, blocs dans Accueil</small></span>
      <span class="pgl-a"><a href="<?=u('/admin/pages?tab=homepage')?>" class="btn btn-ghost btn-sm">Blocs</a><a href="<?=u('/admin/config?tab=design')?>" class="btn btn-ghost btn-sm">Bannière</a></span>
    </div>
    <?php foreach($modulePages as $slug => [$label, $link]):
      $t = Config::get("ph_{$slug}_title", ''); $st = Config::get("ph_{$slug}_subtitle", ''); ?>
    <details class="pgl-mod">
      <summary class="pgl-i">
        <span class="pgl-th"><?=Theme::icon('tag',20)?></span>
        <span class="pgl-t"><b><?=Helpers::e($label)?></b><small><?=$t||$st?Helpers::e(trim($t.($st?' — '.$st:''))):'Titre par défaut'?></small></span>
        <span class="pgl-a"><span class="btn btn-ghost btn-sm">Modifier l'en-tête</span></span>
      </summary>
      <form method="post" class="pgl-f">
        <?=Auth::csrfField()?>
        <div class="form-row">
          <div class="fg"><label>Titre</label><input type="text" name="ph_<?=$slug?>_title" value="<?=Helpers::e($t)?>" placeholder="<?=Helpers::e($label)?>"></div>
          <div class="fg"><label>Sous-titre</label><input type="text" name="ph_<?=$slug?>_subtitle" value="<?=Helpers::e($st)?>" placeholder="Petite phrase sous le titre"></div>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:.5rem;margin-top:.6rem;flex-wrap:wrap">
          <a href="<?=u($link)?>" target="_blank" style="font-size:.82rem">Voir la page</a>
          <button type="submit" name="save_headers" class="btn btn-primary btn-sm">Enregistrer</button>
        </div>
      </form>
    </details>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php
// Style boutons toolbar
$tbStyle = 'background:#fff;border:1px solid #e2e8f0;border-radius:4px;padding:.2rem .55rem;font-size:.82rem;cursor:pointer;font-family:var(--font-body)';


$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
