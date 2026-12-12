<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Pop-up d'annonce : contenu, apparence, disposition, programmation, aperçu en direct
 */
Auth::require('admin');
if (!class_exists('Popup')) require_once CC_ROOT . '/core/Popup.php';

$cur = Popup::config();

// ── Aperçu en direct (le formulaire est envoyé tel quel, rien n'est enregistré) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['preview'])) {
    $c = Popup::clean($_POST, $cur);
    $c['enabled'] = 1;
    $img = '';
    if (preg_match('~^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+$~', (string)($_POST['image_data'] ?? '')) && strlen($_POST['image_data']) < 8_000_000) $img = $_POST['image_data'];
    elseif (empty($_POST['image_remove']) && $c['image'] !== '') $img = Seo::origin() . asset($c['image']);
    else $c['image'] = '';
    $fontH = (string)Config::get('font_heading', 'Bebas Neue'); $fontB = (string)Config::get('font_body', 'DM Sans');
    $css = fn($s) => preg_replace('/[^a-zA-Z0-9 \-]/', '', $s);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=' . urlencode($fontH) . '&family=' . urlencode($fontB) . ':wght@400;600;700;800&display=swap">'
        . '<style>:root{--font-heading:"' . $css($fontH) . '",sans-serif}html,body{margin:0;height:100%;font-family:"' . $css($fontB) . '",system-ui,sans-serif;overflow:hidden}'
        . 'body{background:linear-gradient(180deg,#e9edf3 0 64px,#f8fafc 64px)}.fk{padding:90px 24px 0;max-width:900px;margin:0 auto}.fk i{display:block;height:14px;border-radius:7px;background:#e2e8f0;margin:0 0 14px}.fk i:nth-child(1){height:34px;width:55%;margin-bottom:26px}.fk i:nth-child(3){width:80%}.fk i:nth-child(5){width:65%}'
        . '</style></head><body><div class="fk"><i></i><i></i><i></i><i></i><i></i><i></i></div>'
        . Popup::render($c, true, $img) . '</body></html>';
    exit;
}

// ── Enregistrer ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_popup'])) {
    $c = Popup::clean($_POST, $cur);
    if (!empty($_FILES['image']['tmp_name'])) {
        $dir = CC_ROOT . '/assets/uploads/popup';
        @mkdir($dir, 0755, true);
        $up = Helpers::uploadImage($_FILES['image'], $dir, 8);
        if ($up['success']) {
            if ($cur['image'] && str_starts_with($cur['image'], 'assets/uploads/popup/')) @unlink(CC_ROOT . '/' . $cur['image']);
            $c['image'] = 'assets/uploads/popup/' . $up['filename'];
        } else adminFlash('error', "Image non enregistrée : " . $up['error']);
    } elseif (!empty($_POST['image_remove']) && $cur['image'] && str_starts_with($cur['image'], 'assets/uploads/popup/')) {
        @unlink(CC_ROOT . '/' . $cur['image']);
    }
    Popup::save($c);
    if (empty($_SESSION['admin_flash'])) adminFlash('success', $c['enabled'] ? 'Pop-up enregistré et en ligne.' : 'Pop-up enregistré (hors ligne).');
    Helpers::redirect(u('/admin/popup'));
}

$c = $cur;
$I = fn($n, $s = 16) => Theme::icon($n, $s);
$e = fn($v) => Helpers::e((string)$v);
$club = preg_match('/^#[0-9a-fA-F]{6}$/', (string)Config::get('primary_color', '')) ? Config::get('primary_color') : '#1d4ed8';
$now = date('Y-m-d\TH:i');
$state = !$c['enabled'] ? ['off', 'Hors ligne'] : (($c['start'] !== '' && $now < $c['start']) ? ['wait', 'Programmé'] : (($c['end'] !== '' && $now >= $c['end']) ? ['off', 'Terminé'] : ['on', 'En ligne']));

/** Boutons à choix (un seul) */
$seg = function (string $name, array $opts, string $val) use ($e) {
    $h = '<div class="pp-seg">';
    foreach ($opts as $k => $l) $h .= '<label><input type="radio" name="' . $name . '" value="' . $e($k) . '"' . ((string)$val === (string)$k ? ' checked' : '') . '><span>' . $l . '</span></label>';
    return $h . '</div>';
};
/** Interrupteur */
$sw = fn(string $name, $on, string $label, string $hint = '') => '<label class="pp-sw"><span><b>' . $label . '</b>' . ($hint ? '<small>' . $hint . '</small>' : '') . '</span><input type="checkbox" name="' . $name . '" value="1"' . ($on ? ' checked' : '') . '><i></i></label>';

$pageTitle = 'Pop-up';
ob_start();
?>
<div class="page-head"><h1>Pop-up d'annonce</h1><span class="pp-state <?=$state[0]?>"><i></i><?=$state[1]?></span></div>

<form method="post" enctype="multipart/form-data" id="pp-form" class="pp">
<?=Auth::csrfField()?>
<input type="hidden" name="accent" value="<?=$e($c['accent'])?>" id="pp-accent">
<input type="hidden" name="preset" value="<?=$e($c['preset'])?>" id="pp-preset">

<div class="pp-cols">
<div class="pp-main">

  <section class="pp-card">
    <h2><?=$I('bolt')?> Mise en ligne</h2>
    <?=$sw('enabled', $c['enabled'], 'Afficher le pop-up sur le site')?>
    <div class="pp-2">
      <label class="pp-f">Début (facultatif)<input type="datetime-local" name="start" value="<?=$e($c['start'])?>"></label>
      <label class="pp-f">Fin (facultatif)<input type="datetime-local" name="end" value="<?=$e($c['end'])?>"></label>
    </div>
    <p class="pp-hint">Avec des dates, il s'affiche et disparaît tout seul.</p>
  </section>

  <section class="pp-card">
    <h2><?=$I('edit')?> Contenu</h2>
    <div class="pp-2">
      <label class="pp-f">Petit texte du bandeau<input type="text" name="badge" maxlength="60" value="<?=$e($c['badge'])?>" placeholder="Ex : Événement, Nouveau, Promo…"></label>
      <label class="pp-f">Icône ou émoji (facultatif)<input type="text" name="icon" maxlength="8" value="<?=$e($c['icon'])?>" placeholder="Laissez vide si vous n'en voulez pas"></label>
    </div>
    <label class="pp-f">Titre<input type="text" name="title" maxlength="160" value="<?=$e($c['title'])?>" placeholder="Ex : Grand moto-cross le 14 juin"></label>
    <label class="pp-f">Message<textarea name="message" rows="4" maxlength="2000" placeholder="Votre annonce…"><?=$e($c['message'])?></textarea></label>
    <div class="pp-f">Image (facultatif)
      <div class="pp-img">
        <span class="pp-thumb" id="pp-thumb"<?=$c['image'] ? ' style="background-image:url(\'' . $e(asset($c['image'])) . '\')"' : ''?>><?=$c['image'] ? '' : $I('image', 22)?></span>
        <div>
          <label class="btn btn-ghost btn-sm pp-file"><?=$I('upload', 14)?> Choisir une image<input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/gif" id="pp-file"></label>
          <?php if ($c['image']): ?><label class="pp-chk"><input type="checkbox" name="image_remove" value="1"> Retirer l'image</label><?php endif; ?>
          <input type="hidden" name="image_data" id="pp-imgdata">
        </div>
      </div>
      <?=$seg('image_pos', ['top' => 'Au-dessus', 'side' => 'À côté', 'bg' => 'En fond'], $c['image_pos'])?>
    </div>
    <?=$sw('countdown', $c['countdown'], 'Compte à rebours', "Jusqu'à une date (événement, fin d'inscription…)")?>
    <div class="pp-2 pp-dep" data-dep="countdown">
      <label class="pp-f">Jusqu'au<input type="datetime-local" name="countdown_end" value="<?=$e($c['countdown_end'])?>"></label>
      <label class="pp-f">Texte au-dessus<input type="text" name="countdown_label" maxlength="80" value="<?=$e($c['countdown_label'])?>" placeholder="Ex : Départ dans"></label>
    </div>
  </section>

  <section class="pp-card">
    <h2><?=$I('link')?> Boutons</h2>
    <div class="pp-2">
      <label class="pp-f">Bouton principal : texte<input type="text" name="btn_text" maxlength="60" value="<?=$e($c['btn_text'])?>" placeholder="Ex : Je m'inscris"></label>
      <label class="pp-f">Lien<input type="text" name="btn_url" maxlength="500" value="<?=$e($c['btn_url'])?>" placeholder="/planning ou https://…"></label>
    </div>
    <label class="pp-chk"><input type="checkbox" name="btn_newtab" value="1"<?=$c['btn_newtab'] ? ' checked' : ''?>> Ouvrir dans un nouvel onglet</label>
    <div class="pp-2">
      <label class="pp-f">Second bouton : texte<input type="text" name="btn2_text" maxlength="60" value="<?=$e($c['btn2_text'])?>" placeholder="Facultatif"></label>
      <label class="pp-f">Lien<input type="text" name="btn2_url" maxlength="500" value="<?=$e($c['btn2_url'])?>" placeholder="Vide = ferme le pop-up"></label>
    </div>
    <div class="pp-2">
      <div class="pp-f">Forme des boutons<?=$seg('btn_shape', ['pill' => 'Arrondie', 'round' => 'Douce', 'square' => 'Carrée'], $c['btn_shape'])?></div>
      <label class="pp-f">Lien « Fermer » en bas<input type="text" name="close_text" maxlength="40" value="<?=$e($c['close_text'])?>" placeholder="Vide = pas de lien"></label>
    </div>
  </section>

  <section class="pp-card">
    <h2><?=$I('palette')?> Couleurs et titre</h2>
    <div class="pp-pal" id="pp-pal">
      <?php foreach (Popup::PRESETS as $k => [$lbl, $acc, $bg, $tx]): $a = $acc ?: $club; ?>
      <button type="button" data-p="<?=$k?>" data-a="<?=$e($acc ?? '')?>" data-bg="<?=$bg?>" data-tx="<?=$tx?>" class="<?=$c['preset'] === $k ? 'on' : ''?>"><span style="background:<?=$bg?>"><i style="background:<?=$a?>"></i><b style="background:<?=$tx?>"></b></span><?=$e($lbl)?></button>
      <?php endforeach; ?>
    </div>
    <div class="pp-colors">
      <label><input type="color" id="pp-acc" value="<?=$e($c['accent'] ?: $club)?>"><span>Couleur principale<small id="pp-accn"><?=$c['accent'] ? '' : 'celle du club'?></small></span></label>
      <label><input type="color" name="bg" value="<?=$e($c['bg'])?>"><span>Fond</span></label>
      <label><input type="color" name="text" value="<?=$e($c['text'])?>"><span>Texte</span></label>
      <label><input type="color" id="pp-tc" value="<?=$e($c['title_color'] ?: $c['text'])?>"><input type="hidden" name="title_color" value="<?=$e($c['title_color'])?>" id="pp-tch"><span>Titre<small id="pp-tcn"><?=$c['title_color'] ? '' : 'comme le texte'?></small></span></label>
    </div>
    <div class="pp-2">
      <div class="pp-f">Taille du titre<?=$seg('title_size', ['s' => 'Petit', 'm' => 'Moyen', 'l' => 'Grand', 'xl' => 'Très grand'], $c['title_size'])?></div>
      <div class="pp-f">Police du titre<?=$seg('title_font', ['heading' => 'Celle des titres du site', 'body' => 'Normale'], $c['title_font'])?></div>
    </div>
    <div class="pp-2">
      <div class="pp-f">Alignement<?=$seg('align', ['center' => 'Centré', 'left' => 'À gauche'], $c['align'])?></div>
      <div class="pp-f">Majuscules<label class="pp-chk"><input type="checkbox" name="title_upper" value="1"<?=$c['title_upper'] ? ' checked' : ''?>> Titre en MAJUSCULES</label></div>
    </div>
    <?=$sw('band', $c['band'], 'Bandeau coloré en haut', 'Avec le petit texte et la croix pour fermer')?>
  </section>

  <section class="pp-card">
    <h2><?=$I('template')?> Disposition</h2>
    <div class="pp-pos">
      <?php foreach (['center' => 'Au centre', 'bottom' => 'En bas', 'corner' => 'Dans un coin', 'bar' => 'Barre en haut'] as $k => $l): ?>
      <label><input type="radio" name="position" value="<?=$k?>"<?=$c['position'] === $k ? ' checked' : ''?>><span><i class="pp-pi pp-pi-<?=$k?>"><b></b></i><?=$l?></span></label>
      <?php endforeach; ?>
    </div>
    <div class="pp-2">
      <div class="pp-f">Largeur<?=$seg('width', ['s' => 'Étroit', 'm' => 'Normal', 'l' => 'Large'], $c['width'])?></div>
      <div class="pp-f">Apparition<?=$seg('animation', ['zoom' => 'Zoom', 'slide' => 'Glisse', 'fade' => 'Fondu', 'none' => 'Aucune'], $c['animation'])?></div>
    </div>
    <div class="pp-2">
      <label class="pp-f">Arrondi des coins <output><?=(int)$c['radius']?></output><input type="range" name="radius" min="0" max="32" value="<?=(int)$c['radius']?>"></label>
      <label class="pp-f">Fond assombri derrière <output><?=(int)$c['overlay']?> %</output><input type="range" name="overlay" min="0" max="90" step="5" value="<?=(int)$c['overlay']?>"></label>
    </div>
  </section>

  <section class="pp-card">
    <h2><?=$I('users')?> Quand et pour qui</h2>
    <div class="pp-f">Qui le voit<?=$seg('audience', ['all' => 'Tout le monde', 'guests' => 'Visiteurs non connectés', 'members' => 'Membres connectés'], $c['audience'])?></div>
    <div class="pp-f">Sur quelles pages<?=$seg('pages', ['all' => 'Tout le site', 'home' => "Page d'accueil", 'list' => 'Pages choisies'], $c['pages'])?></div>
    <label class="pp-f pp-dep" data-dep="pages=list">Adresses des pages, une par ligne<textarea name="paths" rows="3" placeholder="/boutique&#10;/planning&#10;/forum*  (l'étoile = toutes les pages qui commencent ainsi)"><?=$e($c['paths'])?></textarea></label>
    <div class="pp-f">Quand il s'ouvre<?=$seg('trigger', ['delay' => 'Après quelques secondes', 'scroll' => 'Quand on fait défiler', 'exit' => 'Quand on va quitter la page'], $c['trigger'])?></div>
    <div class="pp-2">
      <label class="pp-f pp-dep" data-dep="trigger=delay">Délai <output><?=(int)$c['delay']?> s</output><input type="range" name="delay" min="0" max="30" value="<?=min(30, (int)$c['delay'])?>"></label>
      <label class="pp-f pp-dep" data-dep="trigger=scroll">Après <output><?=(int)$c['scroll']?> %</output> de la page<input type="range" name="scroll" min="10" max="100" step="5" value="<?=(int)$c['scroll']?>"></label>
    </div>
    <div class="pp-f">Combien de fois<?=$seg('freq', ['session' => 'Une fois par visite', 'day' => 'Une fois par jour', 'week' => 'Une fois par semaine', 'once' => 'Une seule fois', 'always' => 'À chaque page'], $c['freq'])?></div>
    <p class="pp-hint">Quand vous modifiez le pop-up, tout le monde le revoit une fois.</p>
    <?=$sw('overlay_close', $c['overlay_close'], 'Fermer en cliquant à côté')?>
  </section>

  <div class="pp-save"><button type="submit" name="save_popup" value="1" class="btn btn-primary"><?=$I('save')?> Enregistrer</button><button type="button" class="btn btn-ghost pp-seeprev" id="pp-seeprev"><?=$I('eye')?> Aperçu</button></div>
</div>

<aside class="pp-side" id="pp-side">
  <div class="pp-prevhd"><b>Aperçu</b>
    <div class="pp-dev"><button type="button" data-d="desk" class="on">Ordinateur</button><button type="button" data-d="mob">Téléphone</button></div>
    <button type="button" class="pp-prevx" id="pp-prevx" aria-label="Fermer l'aperçu"><?=$I('close')?></button>
  </div>
  <div class="pp-frame" id="pp-frame"><iframe id="pp-if" aria-label="Aperçu du pop-up" sandbox="allow-scripts"></iframe></div>
</aside>
</div>
</form>

<style>
.page-head{display:flex;align-items:center;gap:.75rem;flex-wrap:wrap}
.pp-state{display:inline-flex;align-items:center;gap:.4rem;font-size:.8rem;font-weight:700;padding:.3rem .75rem;border-radius:999px;background:#f1f5f9;color:#64748b}
.pp-state i{width:8px;height:8px;border-radius:50%;background:currentColor}
.pp-state.on{background:#dcfce7;color:#15803d}.pp-state.wait{background:#fef3c7;color:#a16207}
.pp-cols{display:grid;grid-template-columns:minmax(0,1fr) minmax(340px,440px);gap:1.25rem;align-items:start}
.pp-main{display:flex;flex-direction:column;gap:1rem;min-width:0}
.pp-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:1.1rem 1.15rem;display:flex;flex-direction:column;gap:.85rem;min-width:0}
.pp-card h2{display:flex;align-items:center;gap:.5rem;font-size:1rem;margin:0}
.pp-card h2 svg{color:var(--color-primary)}
.pp-2{display:grid;grid-template-columns:1fr 1fr;gap:.75rem}
.pp-f{display:flex;flex-direction:column;gap:.35rem;font-size:.8rem;font-weight:600;color:#475569;text-transform:none;letter-spacing:normal;margin:0;min-width:0}
.pp-f input[type=text],.pp-f input[type=datetime-local],.pp-f textarea{font:inherit;font-weight:400;font-size:.92rem;color:#0f172a;border:1.5px solid #e2e8f0;border-radius:10px;padding:.6rem .75rem;background:#fff;width:100%;box-sizing:border-box;min-width:0}
.pp-f input:focus,.pp-f textarea:focus{outline:none;border-color:var(--color-primary);box-shadow:0 0 0 3px color-mix(in srgb,var(--color-primary) 15%,transparent)}
.pp-f textarea{resize:vertical}
.pp-f output{font-weight:700;color:var(--color-primary)}
.pp-f input[type=range]{accent-color:var(--color-primary);width:100%}
.pp-hint{font-size:.78rem;color:#94a3b8;margin:-.3rem 0 0}
.pp-seg{display:flex;flex-wrap:wrap;gap:.3rem}
.pp-seg label{margin:0;text-transform:none;letter-spacing:normal;position:relative}
.pp-seg input,.pp-pos input{position:absolute;opacity:0;pointer-events:none}
.pp-seg span{display:inline-block;padding:.45rem .8rem;border:1.5px solid #e2e8f0;border-radius:999px;font-size:.82rem;font-weight:600;color:#334155;cursor:pointer;background:#fff;transition:.15s}
.pp-seg span:hover{border-color:#cbd5e1}
.pp-seg input:checked+span{background:var(--color-primary);border-color:var(--color-primary);color:var(--admin-ink,#fff)}
.pp-seg input:focus-visible+span,.pp-pos input:focus-visible+span{outline:2px solid var(--color-primary);outline-offset:2px}
.pp-sw{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.7rem .85rem;background:#f8fafc;border-radius:10px;cursor:pointer;margin:0;text-transform:none;letter-spacing:normal;position:relative}
.pp-sw b{display:block;font-size:.9rem;color:#0f172a}.pp-sw small{display:block;font-size:.76rem;color:#64748b;font-weight:400}
.pp-sw input{position:absolute;opacity:0}
.pp-sw i{flex:none;width:44px;height:26px;border-radius:999px;background:#cbd5e1;position:relative;transition:.2s}
.pp-sw i::after{content:'';position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:.2s}
.pp-sw input:checked+i{background:var(--color-primary)}.pp-sw input:checked+i::after{left:21px}
.pp-sw input:focus-visible+i{outline:2px solid var(--color-primary);outline-offset:2px}
.pp-chk{display:flex;align-items:center;gap:.45rem;font-size:.86rem;font-weight:500;color:#334155;cursor:pointer;text-transform:none;letter-spacing:normal;margin:0}
.pp-chk input{width:18px;height:18px;accent-color:var(--color-primary)}
.pp-img{display:flex;gap:.8rem;align-items:center}
.pp-thumb{width:84px;height:60px;border-radius:10px;background:#f1f5f9 center/cover;display:flex;align-items:center;justify-content:center;color:#94a3b8;flex:none;border:1px solid #e2e8f0}
.pp-img>div{display:flex;flex-direction:column;gap:.35rem;align-items:flex-start}
.pp-file{position:relative;overflow:hidden;cursor:pointer}
.pp-file input{position:absolute;inset:0;opacity:0;cursor:pointer}
.pp-pal{display:grid;grid-template-columns:repeat(auto-fill,minmax(92px,1fr));gap:.45rem}
.pp-pal button{display:flex;flex-direction:column;align-items:center;gap:.35rem;padding:.45rem .3rem;border:1.5px solid #e2e8f0;border-radius:12px;background:#fff;font:600 .72rem/1.2 inherit;color:#334155;cursor:pointer;transition:.15s}
.pp-pal button:hover{transform:translateY(-1px);border-color:#cbd5e1}
.pp-pal button.on{border-color:var(--color-primary);box-shadow:0 0 0 2px color-mix(in srgb,var(--color-primary) 25%,transparent)}
.pp-pal span{display:flex;flex-direction:column;gap:3px;width:100%;height:36px;border-radius:8px;padding:5px;box-sizing:border-box;border:1px solid rgba(0,0,0,.08)}
.pp-pal span i{height:10px;border-radius:4px}.pp-pal span b{height:5px;width:60%;border-radius:3px;opacity:.7}
.pp-colors{display:grid;grid-template-columns:repeat(4,1fr);gap:.5rem}
.pp-colors label{display:flex;align-items:center;gap:.5rem;padding:.45rem;border:1px solid #e2e8f0;border-radius:10px;cursor:pointer;margin:0;text-transform:none;letter-spacing:normal;font-size:.8rem;font-weight:600;color:#334155;min-width:0}
.pp-colors input[type=color]{width:34px;height:34px;border:0;padding:0;background:none;cursor:pointer;flex:none}
.pp-colors small{display:block;font-weight:400;color:#94a3b8;font-size:.7rem}
.pp-pos{display:grid;grid-template-columns:repeat(4,1fr);gap:.5rem}
.pp-pos label{margin:0;text-transform:none;letter-spacing:normal;position:relative}
.pp-pos span{display:flex;flex-direction:column;align-items:center;gap:.4rem;padding:.6rem .3rem;border:1.5px solid #e2e8f0;border-radius:12px;font-size:.78rem;font-weight:600;color:#334155;cursor:pointer;text-align:center;transition:.15s}
.pp-pos input:checked+span{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 7%,#fff)}
.pp-pi{position:relative;display:block;width:64px;height:44px;border-radius:6px;background:#e2e8f0}
.pp-pi b{position:absolute;background:var(--color-primary);border-radius:3px}
.pp-pi-center b{left:18px;top:11px;width:28px;height:22px}
.pp-pi-bottom b{left:8px;right:8px;bottom:0;height:16px;border-radius:3px 3px 0 0}
.pp-pi-corner b{right:4px;bottom:4px;width:24px;height:16px}
.pp-pi-bar b{left:0;right:0;top:0;height:8px;border-radius:6px 6px 0 0}
.pp-save{position:sticky;bottom:0;display:flex;gap:.5rem;padding:.75rem 0;background:linear-gradient(transparent,var(--admin-bg,#f1f5f9) 30%);z-index:5}
.pp-save .btn{flex:1;justify-content:center}
.pp-seeprev{display:none}
.pp-side{position:sticky;top:1rem;background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden}
.pp-prevhd{display:flex;align-items:center;gap:.5rem;padding:.6rem .8rem;border-bottom:1px solid #e2e8f0;font-size:.85rem}
.pp-dev{display:flex;gap:2px;background:#f1f5f9;border-radius:999px;padding:2px;margin-left:auto}
.pp-dev button{border:0;background:none;font:600 .74rem inherit;padding:.3rem .65rem;border-radius:999px;color:#64748b;cursor:pointer}
.pp-dev button.on{background:#fff;color:#0f172a;box-shadow:0 1px 3px rgba(0,0,0,.1)}
.pp-prevx{display:none;border:0;background:#f1f5f9;border-radius:50%;width:32px;height:32px;align-items:center;justify-content:center;cursor:pointer}
.pp-frame{height:min(640px,calc(100vh - 7rem));background:#e2e8f0;display:flex;justify-content:center;transition:opacity .2s}
.pp-frame.busy{opacity:.6}
.pp-frame iframe{width:100%;height:100%;border:0;background:#fff;transition:width .25s}
.pp-frame.mob iframe{width:375px;max-width:100%}
.pp-dep[hidden]{display:none}
@media(max-width:1100px){
  .pp-cols{grid-template-columns:1fr}
  .pp-side{position:fixed;inset:0;z-index:200;border-radius:0;border:0;display:none;flex-direction:column}
  .pp-side.open{display:flex}
  .pp-frame{flex:1;height:auto}
  .pp-prevx{display:flex}
  .pp-seeprev{display:inline-flex}
}
@media(max-width:640px){
  .pp-colors,.pp-pos{grid-template-columns:1fr 1fr}
  .pp-2{grid-template-columns:1fr}
}
</style>

<script>
(function(){
  var f=document.getElementById('pp-form'), ifr=document.getElementById('pp-if'), frame=document.getElementById('pp-frame');
  var url=<?=json_encode(u('/admin/popup'))?>, t=null, seq=0;
  function refresh(){
    clearTimeout(t); t=setTimeout(function(){
      var fd=new FormData(f); fd.delete('image'); fd.delete('save_popup'); fd.append('preview','1');
      var my=++seq; frame.classList.add('busy');
      fetch(url,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.text();}).then(function(h){ if(my!==seq) return; ifr.srcdoc=h; frame.classList.remove('busy'); }).catch(function(){ frame.classList.remove('busy'); });
    },250);
  }
  // champs qui dépendent d'un choix
  function deps(){
    f.querySelectorAll('[data-dep]').forEach(function(el){
      var d=el.getAttribute('data-dep').split('='), v;
      if(d.length===1) v=!!f.querySelector('[name="'+d[0]+'"]:checked');
      else { var c=f.querySelector('[name="'+d[0]+'"]:checked'); v=!!c&&c.value===d[1]; }
      el.hidden=!v;
    });
    f.querySelectorAll('input[type=range]').forEach(function(r){ var o=r.parentNode.querySelector('output'); if(o) o.textContent=r.value+(r.name==='delay'?' s':(r.name==='radius'?'':' %')); });
  }
  f.addEventListener('input',function(e){ if(e.target.type==='file') return; deps(); refresh(); });
  f.addEventListener('change',function(e){ if(e.target.type==='file') return; deps(); refresh(); });
  // palettes
  var acc=document.getElementById('pp-acc'), accH=document.getElementById('pp-accent'), accN=document.getElementById('pp-accn'), pre=document.getElementById('pp-preset'), club=<?=json_encode($club)?>;
  var tc=document.getElementById('pp-tc'), tcH=document.getElementById('pp-tch'), tcN=document.getElementById('pp-tcn');
  document.getElementById('pp-pal').addEventListener('click',function(e){
    var b=e.target.closest('button[data-p]'); if(!b) return;
    this.querySelectorAll('button').forEach(function(x){x.classList.toggle('on',x===b);});
    pre.value=b.dataset.p; accH.value=b.dataset.a; acc.value=b.dataset.a||club; accN.textContent=b.dataset.a?'':'celle du club';
    f.elements.bg.value=b.dataset.bg; f.elements.text.value=b.dataset.tx;
    tcH.value=''; tc.value=b.dataset.tx; tcN.textContent='comme le texte';
    refresh();
  });
  acc.addEventListener('input',function(){ accH.value=acc.value; accN.textContent=''; });
  tc.addEventListener('input',function(){ tcH.value=tc.value; tcN.textContent=''; });
  f.elements.text.addEventListener('input',function(){ if(!tcH.value) tc.value=this.value; });
  // image choisie : aperçu immédiat (réduite pour l'aperçu seulement)
  var file=document.getElementById('pp-file'), data=document.getElementById('pp-imgdata'), th=document.getElementById('pp-thumb');
  file.addEventListener('change',function(){
    var fl=file.files[0]; if(!fl) return;
    var img=new Image(), rd=new FileReader();
    rd.onload=function(){ img.onload=function(){ var s=Math.min(1,900/Math.max(img.width,img.height)), c=document.createElement('canvas'); c.width=Math.round(img.width*s); c.height=Math.round(img.height*s); c.getContext('2d').drawImage(img,0,0,c.width,c.height); data.value=c.toDataURL('image/jpeg',.82); th.style.backgroundImage='url('+data.value+')'; th.innerHTML=''; refresh(); }; img.src=rd.result; };
    rd.readAsDataURL(fl);
  });
  f.addEventListener('submit',function(){ data.value=''; });
  // ordinateur / téléphone
  document.querySelectorAll('.pp-dev button').forEach(function(b){ b.onclick=function(){ document.querySelectorAll('.pp-dev button').forEach(function(x){x.classList.toggle('on',x===b);}); frame.classList.toggle('mob',b.dataset.d==='mob'); }; });
  // aperçu plein écran sur téléphone / tablette
  var side=document.getElementById('pp-side');
  document.getElementById('pp-seeprev').onclick=function(){ side.classList.add('open'); refresh(); };
  document.getElementById('pp-prevx').onclick=function(){ side.classList.remove('open'); };
  deps(); refresh();
})();
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
