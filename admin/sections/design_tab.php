<?php
/**
 * ClubCMS — Onglet « Design du site » (inclus par modules_admin.php, section config)
 * Pensé pour être utilisé sans connaissances techniques : on clique, on enregistre, l'aperçu se met à jour.
 */
$T   = fn($k) => Helpers::e(Theme::get($k));
$on  = fn($k) => Theme::get($k) === '1' ? 'checked' : '';
$sty = Theme::style();
$cen = Theme::get('center') ?: ($sty === 'nightrace' ? 'wheel' : 'plate');
$acc = Config::get('primary_color', '#1d4ed8');
$types = [];
try { $types = Database::all("SELECT slug,label FROM cc_planning_types ORDER BY sort_order"); } catch (Throwable $e) {}
$thumb = fn($n) => asset('assets/img/design/' . $n . '.jpg');
$ok = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.5"><path d="M5 13l4 4L19 7"/></svg>';
$sw = function (string $name, array $list, string $cur) {
    $h = '<div class="ds-sw">'; $found = false;
    foreach ($list as $hex => $lbl) {
        $sel = strtolower($hex) === strtolower($cur); $found = $found || $sel;
        $h .= '<label class="ds-c' . ($sel ? ' on' : '') . '"><input type="radio" name="' . $name . '_pick" value="' . $hex . '"' . ($sel ? ' checked' : '') . '><span style="background:' . $hex . '"></span>' . $lbl . '</label>';
    }
    $h .= '<label class="ds-c ds-free' . (!$found ? ' on' : '') . '"><input type="color" value="' . Helpers::e($cur) . '"><span style="background:conic-gradient(red,yellow,lime,cyan,blue,magenta,red)"></span>Autre</label>';
    $h .= '<input type="hidden" name="' . $name . '" value="' . Helpers::e($cur) . '"></div>';
    return $h;
};
?>
<style>
.ds label,.ds label *{text-transform:none!important;letter-spacing:normal}
.ds label.ds-card,.ds label.ds-c{font-weight:500;margin:0}
.ds{display:grid;grid-template-columns:minmax(0,1fr) 420px;gap:22px;align-items:start}
.ds-step{background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:22px;margin-bottom:18px}
.ds-step h2{display:flex;align-items:center;gap:12px;font-size:17px;font-weight:700;margin:0}
.ds-step h2 i{display:grid;place-items:center;width:30px;height:30px;border-radius:50%;background:#0f172a;color:#fff;font-style:normal;font-size:13px;flex:none}
.ds-hint{color:#64748b;font-size:13.5px;margin:6px 0 16px 42px}
.ds-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:14px}
.ds-card{position:relative;border:2px solid #e2e8f0;border-radius:14px;overflow:hidden;cursor:pointer;background:#fff;transition:border-color .2s,transform .2s;display:block}
.ds-card:hover{transform:translateY(-3px)}
.ds-card input{position:absolute;opacity:0;pointer-events:none}
.ds-card img,.ds-card .ds-ph{display:block;width:100%;aspect-ratio:16/10;object-fit:cover;background:#0f172a}
.ds-card .ds-ph{display:grid;place-items:center;color:#94a3b8}
.ds-card div{padding:10px 12px}
.ds-card b{display:block;font-size:14px}
.ds-card small{color:#64748b;font-size:12px;line-height:1.35;display:block}
.ds-card .ds-ok{position:absolute;top:10px;right:10px;width:26px;height:26px;border-radius:50%;background:<?=Helpers::e($acc)?>;display:none;place-items:center}
.ds-card.on{border-color:<?=Helpers::e($acc)?>;box-shadow:0 0 0 4px color-mix(in srgb,<?=Helpers::e($acc)?> 18%,transparent)}
.ds-card.on .ds-ok{display:grid}
.ds-mini .ds-card div{padding:12px}
.ds-mini .ds-card .ds-ph{aspect-ratio:auto;height:74px;background:#f8fafc;color:#0f172a}
.ds-sw{display:flex;flex-wrap:wrap;gap:12px}
.ds-c{display:flex;flex-direction:column;align-items:center;gap:6px;cursor:pointer;font-size:12px;color:#475569;position:relative}
.ds-c input{position:absolute;opacity:0;width:44px;height:44px;cursor:pointer}
.ds-c span{width:44px;height:44px;border-radius:50%;border:3px solid #fff;box-shadow:0 0 0 1px #e2e8f0;transition:transform .15s}
.ds-c.on span{box-shadow:0 0 0 3px #0f172a}
.ds-c:hover span{transform:scale(1.08)}
.ds-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.ds-grid .full{grid-column:1/-1}
.ds label.ds-f{display:block;font-size:12px;font-weight:700;color:#475569;margin-bottom:6px;text-transform:none;letter-spacing:0}
.ds input.ds-t,.ds textarea.ds-t,.ds select.ds-t{width:100%;border:1.5px solid #e2e8f0;border-radius:10px;padding:10px 12px;font:500 14px inherit;font-family:inherit;outline:none;background:#fff}
.ds .ds-t:focus{border-color:#0f172a}
.ds small.ds-s{display:block;color:#94a3b8;font-size:12px;margin-top:5px}
.ds-drop{display:flex;align-items:center;gap:14px;border:2px dashed #cbd5e1;border-radius:14px;padding:14px;color:#475569;font-size:13.5px;position:relative}
.ds-drop input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer}
.ds-drop img{width:64px;height:64px;object-fit:contain;border-radius:8px;background:repeating-conic-gradient(#f1f5f9 0 25%,#fff 0 50%) 0 0/14px 14px;flex:none}
.ds-drop .ds-pi{width:64px;height:64px;display:grid;place-items:center;border-radius:8px;background:#f8fafc;flex:none}
.ds-rm{display:inline-flex;align-items:center;gap:6px;font-size:12px;color:#dc2626;margin-top:6px;cursor:pointer}
.ds-tg{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:13px 0;border-top:1px solid #f1f5f9}
.ds-tg:first-of-type{border-top:0}
.ds-tg b{font-size:14px}.ds-tg p{font-size:12.5px;color:#64748b;margin:2px 0 0}
.ds-sx{position:relative;width:46px;height:26px;flex:none;cursor:pointer}
.ds-sx input{position:absolute;opacity:0}
.ds-sx i{position:absolute;inset:0;border-radius:99px;background:#cbd5e1;transition:.2s}
.ds-sx i::after{content:"";position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;transition:.2s}
.ds-sx input:checked+i{background:#16a34a}.ds-sx input:checked+i::after{left:23px}
.ds-only{display:none}
.ds[data-style=holeshot] .only-hs,.ds[data-style=nightrace] .only-nr{display:block}
.ds[data-center=plate] .only-plate,.ds[data-center=image] .only-image{display:block}
.ds-prev{position:sticky;top:16px;background:#0f172a;border-radius:18px;padding:14px;color:#fff}
.ds-prev-bar{display:flex;align-items:center;justify-content:space-between;font-size:13px;font-weight:600;margin-bottom:10px}
.ds-frame{position:relative;width:100%;aspect-ratio:16/11;overflow:hidden;border-radius:10px;background:#000}
.ds-frame iframe{position:absolute;top:0;left:0;width:1440px;height:990px;border:0;transform-origin:0 0}
.ds-prev.mob .ds-frame{aspect-ratio:9/16;width:62%;margin:0 auto}
.ds-prev.mob .ds-frame iframe{width:390px;height:693px}
.ds-dev{display:flex;gap:6px;margin-top:12px}
.ds-dev button{flex:1;border:1px solid #334155;background:transparent;color:#cbd5e1;border-radius:9px;padding:8px;font:600 12px inherit;font-family:inherit;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px}
.ds-dev button.on{background:#fff;color:#0f172a}
.ds-prev a{display:block;text-align:center;margin-top:12px;font-size:12.5px;color:#94a3b8}
.ds-save{position:sticky;bottom:12px;z-index:5;display:flex;justify-content:flex-end;margin-top:6px}
.ds-save button{display:inline-flex;align-items:center;gap:8px;background:#0f172a;color:#fff;border:0;border-radius:12px;padding:14px 26px;font:700 15px inherit;font-family:inherit;cursor:pointer;box-shadow:0 10px 30px rgba(15,23,42,.25)}
@media(max-width:1200px){.ds{grid-template-columns:1fr}.ds-prev{position:static}}
@media(max-width:640px){.ds-grid{grid-template-columns:1fr}.ds-hint{margin-left:0}.ds-step{padding:16px}}
</style>

<form method="post" enctype="multipart/form-data" class="ds" id="ds" data-style="<?=$sty?>" data-center="<?=$cen?>">
  <?=Auth::csrfField()?>
  <input type="hidden" name="save_design" value="1">
  <div>
    <!-- 1. Style -->
    <section class="ds-step">
      <h2><i>1</i>Choisissez un style</h2>
      <p class="ds-hint">L'ambiance générale : menu, page d'accueil, en-têtes des pages et bas de page. Toutes les pages du site suivent.</p>
      <div class="ds-cards">
        <?php foreach (['holeshot'=>['Holeshot','Verre dépoli, plaque flottante, cartes du planning'],
                        'nightrace'=>['Night Race','Contrasté, roue qui tourne, compte à rebours'],
                        'classic'=>['Classique','L\'ancien style du site, sans animations']] as $k=>[$n,$d]): ?>
        <label class="ds-card<?=$sty===$k?' on':''?>"><input type="radio" name="th_style" value="<?=$k?>" <?=$sty===$k?'checked':''?>>
          <span class="ds-ok"><?=$ok?></span><img src="<?=$thumb($k)?>" alt="" loading="lazy">
          <div><b><?=$n?></b><small><?=$d?></small></div></label>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- 2. Couleurs -->
    <section class="ds-step">
      <h2><i>2</i>Couleurs du club</h2>
      <p class="ds-hint">La couleur principale sert pour les boutons, le menu, les bandeaux. Le texte posé dessus devient automatiquement noir ou blanc pour rester lisible.</p>
      <?=$sw('primary_color', ['#e3122d'=>'Rouge','#ff5a1f'=>'Orange','#ffcc00'=>'Jaune','#c6ff00'=>'Fluo','#16c172'=>'Vert','#2f7bff'=>'Bleu','#8b5cf6'=>'Violet','#ff2d8a'=>'Rose'], $acc)?>
      <div class="ds-only only-hs" style="margin-top:20px">
        <label class="ds-f">Couleur du fond (style Holeshot)</label>
        <?=$sw('th_base', ['#0e2a3f'=>'Marine','#1d1f2b'=>'Nuit','#2b0f18'=>'Bordeaux','#10261a'=>'Forêt','#232323'=>'Anthracite','#1a1033'=>'Prune'], Theme::get('base'))?>
      </div>
    </section>

    <!-- 3. Accueil -->
    <section class="ds-step">
      <h2><i>3</i>Textes de l'accueil</h2>
      <p class="ds-hint">Le grand titre : une ligne par ligne. La dernière ligne peut s'afficher en contour.</p>
      <div class="ds-grid">
        <div><label class="ds-f">Grand titre</label><textarea class="ds-t" name="th_title" rows="3" placeholder="<?=$sty==='nightrace'?"Le club\nqui fait\ndu bruit.":"Plein\nGaz"?>"><?=Helpers::e(Config::get('th_title',''))?></textarea>
          <label class="ds-f" style="display:flex;align-items:center;gap:8px;margin-top:8px;font-weight:500"><input type="checkbox" name="th_outline_last" value="1" <?=$on('outline_last')?>> Dernière ligne en contour</label></div>
        <div><label class="ds-f">Petit texte au-dessus du titre</label><input class="ds-t" name="th_kicker" value="<?=Helpers::e(Config::get('th_kicker',''))?>" placeholder="<?=Helpers::e(Config::get('club_name',''))?>">
          <div class="ds-only only-nr" style="margin-top:10px"><label class="ds-f">Étiquette colorée</label><input class="ds-t" name="th_tag" value="<?=$T('tag')?>" maxlength="12"></div></div>
        <div class="full"><label class="ds-f">Phrase de présentation</label><textarea class="ds-t" name="hero_subtitle" rows="2"><?=Helpers::e(Config::get('hero_subtitle',''))?></textarea></div>
        <div><label class="ds-f">Bouton principal — texte</label><input class="ds-t" name="hero_btn1_label" value="<?=Helpers::e(Config::get('hero_btn1_label','Mon espace'))?>" placeholder="Ex. Rejoindre le club"><small class="ds-s">Vide = pas de bouton.</small></div>
        <div><label class="ds-f">Bouton principal — lien</label><input class="ds-t" name="hero_btn1_url" value="<?=Helpers::e(Config::get('hero_btn1_url','/membre'))?>"></div>
        <div><label class="ds-f">Deuxième bouton — texte</label><input class="ds-t" name="hero_btn2_label" value="<?=Helpers::e(Config::get('hero_btn2_label','Planning'))?>"><small class="ds-s">Laissez vide pour le masquer.</small></div>
        <div><label class="ds-f">Deuxième bouton — lien</label><input class="ds-t" name="hero_btn2_url" value="<?=Helpers::e(Config::get('hero_btn2_url','/planning'))?>"></div>
        <div class="ds-only only-hs"><label class="ds-f">Grand texte en bas à droite</label><textarea class="ds-t" name="th_big" rows="2" placeholder="Terrain&#10;<?=Helpers::e(Config::get('club_city','Ma ville'))?>"><?=$T('big')?></textarea><small class="ds-s">1 ou 2 lignes. Vide = rien.</small></div>
        <div class="ds-only only-hs"><label class="ds-f">Badge en bas à gauche</label><input class="ds-t" name="th_badge_small" value="<?=$T('badge_small')?>" style="margin-bottom:8px"><input class="ds-t" name="th_badge_big" value="<?=Helpers::e(Config::get('th_badge_big','Inscriptions ouvertes'))?>"><small class="ds-s">Vide = pas de badge.</small></div>
        <div class="ds-only only-nr"><label class="ds-f">Texte géant qui défile en fond</label><input class="ds-t" name="th_ghost_text" value="<?=Helpers::e(Config::get('th_ghost_text',''))?>" placeholder="<?=Helpers::e(Config::get('club_sport','') ?: Config::get('club_name',''))?>"></div>
        <div class="ds-only only-nr"><label class="ds-f">Étiquette sur l'élément central (ex. pilote du mois)</label><input class="ds-t" name="th_tag_small" value="<?=Helpers::e(Config::get('th_tag_small',''))?>" placeholder="Pilote du mois" style="margin-bottom:8px"><input class="ds-t" name="th_tag_big" value="<?=Helpers::e(Config::get('th_tag_big',''))?>" placeholder="#25 · Lucas M."></div>
      </div>
    </section>

    <!-- 4. Élément central -->
    <section class="ds-step">
      <h2><i>4</i>Élément central de l'accueil</h2>
      <p class="ds-hint">Ce qui flotte au milieu de la bannière et réagit à la souris.</p>
      <div class="ds-cards ds-mini">
        <?php foreach (['plate'=>['Plaque','Avec votre logo ou un numéro','<svg width="40" height="46" viewBox="0 0 400 460"><path d="M60 40 Q200 -6 340 40 L376 300 Q380 380 300 420 Q200 470 100 420 Q20 380 24 300Z" fill="#e2e8f0" stroke="#0f172a" stroke-width="16"/></svg>'],
                        'wheel'=>['Roue','Une roue à crampons qui tourne','<svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="#0f172a" stroke-width="1.6"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="7"/><circle cx="12" cy="12" r="2"/><path d="M12 5v5M12 14v5M5 12h5M14 12h5"/></svg>'],
                        'image'=>['Votre image','Une photo ou un visuel détouré','<svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#0f172a" stroke-width="1.6"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-9 9"/></svg>'],
                        'logo'=>['Logo seul','Le logo du club en grand','<svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#0f172a" stroke-width="1.6"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/></svg>'],
                        'none'=>['Rien','Le titre prend toute la place','<svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#0f172a" stroke-width="1.6"><circle cx="12" cy="12" r="9"/><path d="M6 18L18 6"/></svg>']] as $k=>[$n,$d,$ic]): ?>
        <label class="ds-card<?=$cen===$k?' on':''?>"><input type="radio" name="th_center" value="<?=$k?>" <?=$cen===$k?'checked':''?>>
          <span class="ds-ok"><?=$ok?></span><span class="ds-ph"><?=$ic?></span><div><b><?=$n?></b><small><?=$d?></small></div></label>
        <?php endforeach; ?>
      </div>

      <div class="ds-only only-plate" style="margin-top:18px">
        <div class="ds-grid">
          <div class="full"><label class="ds-f">Sur la plaque</label>
            <select class="ds-t" name="th_plate_mode">
              <option value="emblem" <?=Theme::get('plate_mode')==='emblem'?'selected':''?>>Le logo / emblème du club</option>
              <option value="text" <?=Theme::get('plate_mode')==='text'?'selected':''?>>Un numéro (ou un texte court)</option>
            </select></div>
          <div><label class="ds-f">Numéro</label><input class="ds-t" name="th_plate_text" value="<?=$T('plate_text')?>" maxlength="4"></div>
          <div><label class="ds-f">Texte du bandeau bas de la plaque</label><input class="ds-t" name="th_plate_sub" value="<?=Helpers::e(Config::get('th_plate_sub',''))?>" maxlength="20" placeholder="CABANNAIS"><small class="ds-s">Vide = bandeau sans texte.</small></div>
          <div><label class="ds-f">Couleur des bandeaux de la plaque</label><div style="display:flex;gap:8px;align-items:center"><input type="color" value="<?=Helpers::e(Theme::get('plate_band') ?: $acc)?>" oninput="this.nextElementSibling.value=this.value" style="width:46px;height:40px;border:1.5px solid #e2e8f0;border-radius:10px;padding:2px"><input class="ds-t" name="th_plate_band" value="<?=Helpers::e(Theme::get('plate_band'))?>" placeholder="Couleur du club"></div><small class="ds-s">Vide = couleur du club.</small></div>
          <div><label class="ds-f">Couleur du fond de la plaque</label><div style="display:flex;gap:8px;align-items:center"><input type="color" value="<?=Helpers::e(Theme::get('plate_bg'))?>" oninput="this.nextElementSibling.value=this.value" style="width:46px;height:40px;border:1.5px solid #e2e8f0;border-radius:10px;padding:2px"><input class="ds-t" name="th_plate_bg" value="<?=Helpers::e(Theme::get('plate_bg'))?>"></div></div>
        </div>
      </div>

      <div class="ds-grid" style="margin-top:18px">
        <div>
          <label class="ds-f">Emblème HD (plaque et « logo seul »)</label>
          <label class="ds-drop"><input type="file" name="th_emblem" accept=".svg,image/svg+xml,image/png,image/webp,image/jpeg">
            <?php if (Theme::get('emblem')): ?><img src="<?=asset(Theme::get('emblem'))?>" alt=""><?php else: ?><span class="ds-pi"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="1.8"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/></svg></span><?php endif; ?>
            <span><b>Choisir un fichier</b><br>SVG conseillé, ou PNG transparent d'au moins 1200 px. Idéal : un blason plutôt haut que large. Sans fichier : le logo du club.</span></label>
          <?php if (Theme::get('emblem')): ?><label class="ds-rm"><input type="checkbox" name="th_emblem_remove" value="1"> Retirer l'emblème</label><?php endif; ?>
        </div>
        <div>
          <label class="ds-f">Logo du menu (en haut à gauche)</label>
          <label class="ds-drop"><input type="file" name="th_nav_logo" accept=".svg,image/svg+xml,image/png,image/webp,image/jpeg">
            <?php if (Theme::get('nav_logo')): ?><img src="<?=asset(Theme::get('nav_logo'))?>" alt=""><?php else: ?><span class="ds-pi"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="1.8"><rect x="3" y="6" width="18" height="12" rx="3"/><path d="M7 12h10"/></svg></span><?php endif; ?>
            <span><b>Choisir un fichier</b><br>SVG ou PNG transparent. Sans fichier : le logo de l'onglet Apparence.</span></label>
          <?php if (Theme::get('nav_logo')): ?><label class="ds-rm"><input type="checkbox" name="th_nav_logo_remove" value="1"> Retirer ce logo</label><?php endif; ?>
        </div>
        <div class="ds-only only-image">
          <label class="ds-f">Votre image</label>
          <label class="ds-drop"><input type="file" name="th_center_image" accept="image/png,image/webp,image/jpeg,image/gif">
            <?php if (Theme::get('center_image')): ?><img src="<?=asset(Theme::get('center_image'))?>" alt=""><?php else: ?><span class="ds-pi"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="1.8"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-9 9"/></svg></span><?php endif; ?>
            <span><b>Choisir une image</b><br>Idéal : un pilote ou une moto détourée (PNG transparent).</span></label>
          <?php if (Theme::get('center_image')): ?><label class="ds-rm"><input type="checkbox" name="th_center_image_remove" value="1"> Retirer l'image</label><?php endif; ?>
        </div>
        <div>
          <label class="ds-f">Photo de fond de la bannière (facultatif)</label>
          <label class="ds-drop"><input type="file" name="th_hero_bg" accept="image/png,image/webp,image/jpeg">
            <?php if (Theme::get('hero_bg')): ?><img src="<?=asset(Theme::get('hero_bg'))?>" alt="" style="object-fit:cover"><?php else: ?><span class="ds-pi"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="1.8"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 16l5-5 4 4 3-3 6 6"/></svg></span><?php endif; ?>
            <span><b>Choisir une photo</b><br>Elle se fond dans les couleurs du style.</span></label>
          <?php if (Theme::get('hero_bg')): ?><label class="ds-rm"><input type="checkbox" name="th_hero_bg_remove" value="1"> Retirer la photo</label><?php endif; ?>
          <label class="ds-f" style="margin-top:10px">Visibilité de la photo : <span id="ds-op"><?=$T('hero_bg_opacity')?></span> %</label>
          <input type="range" name="th_hero_bg_opacity" min="5" max="100" value="<?=$T('hero_bg_opacity')?>" oninput="document.getElementById('ds-op').textContent=this.value" style="width:100%">
        </div>
      </div>
    </section>

    <!-- 5. Planning -->
    <section class="ds-step">
      <h2><i>5</i>Planning sur l'accueil</h2>
      <p class="ds-hint">Ces informations viennent toutes seules du module Planning.</p>
      <div class="ds-tg"><div><b>Cartes « prochains créneaux »</b><p>Date, nom et places restantes, avec flèches pour faire défiler.</p></div><label class="ds-sx"><input type="checkbox" name="th_events" value="1" <?=$on('events')?>><i></i></label></div>
      <div class="ds-grid" style="margin-bottom:6px;grid-template-columns:1fr 2fr"><div><label class="ds-f">Nombre de cartes</label><select class="ds-t" name="th_events_count"><?php for($i=1;$i<=6;$i++): ?><option <?=Theme::get('events_count')==$i?'selected':''?>><?=$i?></option><?php endfor; ?></select></div>
        <div><label class="ds-f">Cartes affichées quand le planning n'a rien à venir</label><textarea class="ds-t" name="th_cards" rows="3"><?=$T('cards')?></textarea>
        <small class="ds-s">Une carte par ligne : grand texte | petit texte | phrase | lien. Exemple : 2027 | Saison | Inscriptions ouvertes | /register</small></div></div>
      <div class="ds-tg"><div><b>Compte à rebours</b><p>Jusqu'au prochain rendez-vous (course, stage…).</p></div><label class="ds-sx"><input type="checkbox" name="th_countdown" value="1" <?=$on('countdown')?>><i></i></label></div>
      <div class="ds-grid">
        <div><label class="ds-f">Rendez-vous</label><select class="ds-t" name="th_cd_source" id="ds-cds">
          <option value="auto" <?=Theme::get('cd_source')==='auto'?'selected':''?>>Automatique (planning)</option>
          <option value="manual" <?=Theme::get('cd_source')==='manual'?'selected':''?>>Je choisis la date</option></select></div>
        <div class="cd-auto"><label class="ds-f">Type de créneau suivi</label><select class="ds-t" name="th_cd_type"><option value="">Tous les créneaux</option>
          <?php foreach($types as $ty): ?><option value="<?=Helpers::e($ty['slug'])?>" <?=Theme::get('cd_type')===$ty['slug']?'selected':''?>><?=Helpers::e($ty['label'])?></option><?php endforeach; ?></select></div>
        <div><label class="ds-f">Titre du compte à rebours</label><input class="ds-t" name="th_cd_label" value="<?=$T('cd_label')?>"></div>
        <div class="cd-man"><label class="ds-f">Date et heure</label><input class="ds-t" type="datetime-local" name="th_cd_date" value="<?=Helpers::e(Config::get('th_cd_date',''))?>"></div>
        <div class="cd-man"><label class="ds-f">Lieu / nom</label><input class="ds-t" name="th_cd_place" value="<?=Helpers::e(Config::get('th_cd_place',''))?>" placeholder="Lapalud · Championnat"></div>
      </div>
    </section>

    <!-- 6. Effets -->
    <section class="ds-step">
      <h2><i>6</i>Effets et animations</h2>
      <p class="ds-hint">Allumez ou éteignez. Les animations sont coupées automatiquement pour les visiteurs qui l'ont demandé à leur appareil.</p>
      <div class="ds-tg"><div><b>Bandeau défilant</b><p>Les mots qui défilent sous la bannière.</p></div><label class="ds-sx"><input type="checkbox" name="th_marquee" value="1" <?=$on('marquee')?>><i></i></label></div>
      <textarea class="ds-t" name="th_marquee_text" rows="3" style="margin-bottom:6px"><?=$T('marquee_text')?></textarea><small class="ds-s" style="margin:-2px 0 6px">Un mot ou une expression par ligne.</small>
      <div class="ds-tg"><div><b>Poussière qui flotte</b><p>Petites particules lumineuses (Holeshot).</p></div><label class="ds-sx"><input type="checkbox" name="th_dust" value="1" <?=$on('dust')?>><i></i></label></div>
      <div class="ds-tg"><div><b>Traces de pneus en fond</b><p>Holeshot.</p></div><label class="ds-sx"><input type="checkbox" name="th_tracks" value="1" <?=$on('tracks')?>><i></i></label></div>
      <div class="ds-tg"><div><b>Bandes diagonales</b><p>Night Race.</p></div><label class="ds-sx"><input type="checkbox" name="th_hazard" value="1" <?=$on('hazard')?>><i></i></label></div>
      <div class="ds-tg"><div><b>Texte géant en fond</b><p>Night Race.</p></div><label class="ds-sx"><input type="checkbox" name="th_ghost" value="1" <?=$on('ghost')?>><i></i></label></div>
      <div class="ds-tg"><div><b>Nom du club à côté du logo</b><p>Dans le menu, en haut à gauche.</p></div><label class="ds-sx"><input type="checkbox" name="th_nav_name" value="1" <?=$on('nav_name')?>><i></i></label></div>
      <div class="ds-tg"><div><b>Numéros devant les liens du menu</b><p>« 01 Accueil, 02 Le club… » (Night Race).</p></div><label class="ds-sx"><input type="checkbox" name="th_nav_numbers" value="1" <?=$on('nav_numbers')?>><i></i></label></div>
      <div class="ds-tg"><div><b>Apparition en douceur au défilement</b><p>Les blocs glissent en place quand on descend.</p></div><label class="ds-sx"><input type="checkbox" name="th_reveal" value="1" <?=$on('reveal')?>><i></i></label></div>
      <div class="ds-tg"><div><b>Masquer les emoji du site</b><p>Retire les pictogrammes colorés des pages (titres, boutons…). L'administration n'est pas touchée.</p></div><label class="ds-sx"><input type="checkbox" name="th_strip_emoji" value="1" <?=$on('strip_emoji')?>><i></i></label></div>
      <div class="ds-grid" style="margin-top:10px"><div><label class="ds-f">Polices</label><select class="ds-t" name="th_fonts">
        <option value="theme" <?=Theme::get('fonts')==='theme'?'selected':''?>>Celles du style (conseillé)</option>
        <option value="custom" <?=Theme::get('fonts')==='custom'?'selected':''?>>Les miennes (onglet Apparence)</option></select></div></div>
    </section>

    <div class="ds-save"><button type="submit"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 13l4 4L19 7"/></svg>Enregistrer le design</button></div>
  </div>

  <aside>
    <div class="ds-prev" id="ds-prev">
      <div class="ds-prev-bar"><span>Aperçu de l'accueil</span><span style="font-weight:400;color:#94a3b8">mis à jour à l'enregistrement</span></div>
      <div class="ds-frame"><iframe id="ds-if" src="<?=u('/')?>" title="Aperçu" loading="lazy"></iframe></div>
      <div class="ds-dev">
        <button type="button" class="on" data-dev="pc"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="13" rx="2"/><path d="M8 21h8M12 17v4"/></svg>Ordinateur</button>
        <button type="button" data-dev="mob"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/></svg>Téléphone</button>
      </div>
      <a href="<?=u('/')?>" target="_blank" rel="noopener">Ouvrir le site dans un nouvel onglet</a>
    </div>
  </aside>
</form>

<script>
(function(){
  var f=document.getElementById('ds'), fr=document.getElementById('ds-if'), prev=document.getElementById('ds-prev');
  // cartes cliquables
  f.querySelectorAll('.ds-cards').forEach(function(g){
    g.addEventListener('change',function(e){
      g.querySelectorAll('.ds-card').forEach(function(c){c.classList.toggle('on',c.querySelector('input').checked)});
      if(e.target.name==='th_style') f.dataset.style=e.target.value;
      if(e.target.name==='th_center') f.dataset.center=e.target.value;
    });
  });
  // pastilles de couleur (+ couleur libre) avec aperçu immédiat
  function live(name,val){
    try{var d=fr.contentDocument; if(!d) return;
      if(name==='primary_color'){d.documentElement.style.setProperty('--accent',val);d.documentElement.style.setProperty('--color-primary',val);}
      if(name==='th_base'){d.documentElement.style.setProperty('--base',val);}
    }catch(e){}
  }
  f.querySelectorAll('.ds-sw').forEach(function(sw){
    var hid=sw.querySelector('input[type=hidden]');
    function set(v,lab){hid.value=v;sw.querySelectorAll('.ds-c').forEach(function(c){c.classList.toggle('on',c===lab)});live(hid.name,v);}
    sw.querySelectorAll('input[type=radio]').forEach(function(r){r.addEventListener('change',function(){set(r.value,r.parentNode)})});
    var free=sw.querySelector('.ds-free input');
    free.addEventListener('input',function(){set(free.value,free.parentNode)});
  });
  // compte à rebours : champs selon le mode
  var cds=document.getElementById('ds-cds');
  function cd(){var m=cds.value==='manual';f.querySelectorAll('.cd-man').forEach(function(e){e.style.display=m?'':'none'});f.querySelectorAll('.cd-auto').forEach(function(e){e.style.display=m?'none':''});}
  cds.addEventListener('change',cd);cd();
  // aperçu : mise à l'échelle + ordinateur / téléphone
  function fit(){var box=fr.parentNode, w=prev.classList.contains('mob')?390:1440; fr.style.transform='scale('+(box.clientWidth/w)+')';}
  addEventListener('resize',fit); fit();
  prev.querySelectorAll('[data-dev]').forEach(function(b){b.addEventListener('click',function(){
    prev.querySelectorAll('[data-dev]').forEach(function(x){x.classList.toggle('on',x===b)});
    prev.classList.toggle('mob',b.dataset.dev==='mob'); fit();
  })});
  // aperçu sans le bandeau cookies
  fr.addEventListener('load',function(){try{var c=fr.contentDocument.getElementById('cookie-banner');if(c)c.remove();}catch(e){}});
})();
</script>
