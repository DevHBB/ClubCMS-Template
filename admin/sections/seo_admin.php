<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Référencement Google (SEO)
 */
Auth::require('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_seo'])) {
    $txt = ['seo_site_name', 'seo_home_title', 'seo_home_description', 'seo_zip', 'seo_lat', 'seo_lng', 'seo_google_verify', 'seo_bing_verify',
            'club_address', 'club_city', 'club_phone', 'club_email', 'social_facebook', 'social_instagram', 'social_youtube', 'social_twitter'];
    foreach (array_keys(Seo::MODULES) as $k) { $txt[] = 'seo_mod_' . $k . '_title'; $txt[] = 'seo_mod_' . $k . '_description'; }
    foreach ($txt as $k) {
        if (!array_key_exists($k, $_POST)) continue;
        $v = trim(Helpers::sanitize((string)$_POST[$k]));
        if (str_starts_with($k, 'social_') && $v !== '' && !preg_match('~^https?://~i', $v)) $v = 'https://' . $v;
        if (in_array($k, ['seo_lat', 'seo_lng'], true) && $v !== '' && !is_numeric(str_replace(',', '.', $v))) $v = '';
        if (in_array($k, ['seo_lat', 'seo_lng'], true)) $v = str_replace(',', '.', $v);
        if (in_array($k, ['seo_google_verify', 'seo_bing_verify'], true)) {
            // On accepte le code seul ou la balise complète copiée depuis Google / Bing
            if (preg_match('/content=["\']([^"\']+)["\']/i', (string)$_POST[$k], $m)) $v = $m[1];
            $v = preg_replace('/[^A-Za-z0-9_\-]/', '', $v);
        }
        Config::set($k, $v, str_starts_with($k, 'seo_') ? 'seo' : 'general');
    }
    $url = trim((string)($_POST['site_url'] ?? ''));
    Config::set('site_url', preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/[^\s?#]*)?$~i', $url) ? rtrim($url, '/') : '', 'seo');
    Config::set('seo_noindex', isset($_POST['seo_noindex']) ? '1' : '0', 'seo');
    Config::set('seo_pretty', isset($_POST['seo_pretty']) ? '1' : '0', 'seo');
    if (!empty($_POST['seo_share_image_remove'])) Config::set('seo_share_image', '', 'seo');
    if (!empty($_FILES['seo_share_image']['tmp_name'])) {
        $up = Helpers::uploadImage($_FILES['seo_share_image'], CC_ROOT . '/assets/uploads/design', 8);
        if (!empty($up['success'])) Config::set('seo_share_image', 'assets/uploads/design/' . $up['filename'], 'seo');
        else { adminFlash('error', 'Image de partage : ' . ($up['error'] ?? 'envoi impossible')); Helpers::redirect(u('/admin/seo')); }
    }
    adminFlash('success', 'Référencement enregistré.');
    Helpers::redirect(u('/admin/seo'));
}

$g = fn($k, $d = '') => Helpers::e((string)Config::get($k, $d));
$site = Seo::siteName();
$homeUrl = Seo::link('/');
$shareImg = (string)Config::get('seo_share_image', '');
$pageTitle = 'Référencement Google';
ob_start(); ?>
<style>
.seo-wrap{max-width:1000px}
.seo-g{border:1px solid #e2e8f0;border-radius:14px;padding:16px 18px;background:#fff;font-family:arial,sans-serif;max-width:640px}
.seo-g .u{display:flex;align-items:center;gap:10px;margin-bottom:6px}
.seo-g .u img,.seo-g .u span.f{width:28px;height:28px;border-radius:50%;background:#f1f3f4;object-fit:contain;padding:3px;flex:none}
.seo-g .u b{display:block;font-size:14px;color:#202124;font-weight:400}
.seo-g .u small{display:block;font-size:12px;color:#4d5156}
.seo-g h3{margin:0 0 4px;font-size:20px;line-height:1.3;color:#1a0dab;font-weight:400;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.seo-g p{margin:0;font-size:14px;line-height:1.58;color:#4d5156;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.seo-cnt{font-size:.72rem;color:#64748b;float:right;font-weight:600}.seo-cnt.bad{color:#dc2626}
.seo-help{font-size:.8rem;color:#64748b;margin:.3rem 0 0}
.seo-mods{display:grid;gap:.6rem}
.seo-mod{border:1.5px solid #e2e8f0;border-radius:12px;padding:.8rem .9rem;background:#fff}
.seo-mod>b{display:block;font-size:.88rem;margin-bottom:.5rem}
.seo-links{display:grid;gap:.5rem}
.seo-links code{display:block;background:#f1f5f9;border-radius:8px;padding:.55rem .75rem;font-size:.82rem;overflow-wrap:anywhere}
.seo-sw{display:flex;align-items:flex-start;gap:.7rem;padding:.8rem .9rem;border:1.5px solid #fde68a;background:#fffbeb;border-radius:12px}
.seo-sw input{width:auto;margin-top:.2rem}
.seo-ol{margin:.5rem 0 0;padding-left:1.2rem;font-size:.86rem;color:#334155;line-height:1.7}
</style>
<div class="page-head"><h1>Référencement Google</h1></div>
<form method="post" enctype="multipart/form-data" class="seo-wrap">
<?=Auth::csrfField()?>
<input type="hidden" name="save_seo" value="1">

<div class="ac">
  <div class="ac-header"><h2>Ce que Google affiche pour votre site</h2></div>
  <div class="ac-body">
    <div class="seo-g" id="seo-prev">
      <div class="u"><?php if (Theme::emblemUrl()): ?><img src="<?=Helpers::e(Theme::emblemUrl())?>" alt=""><?php else: ?><span class="f"></span><?php endif; ?><div><b id="pv-name"><?=Helpers::e($site)?></b><small><?=Helpers::e(preg_replace('~^https?://~', '', $homeUrl))?></small></div></div>
      <h3 id="pv-title"></h3>
      <p id="pv-desc"></p>
    </div>
    <p class="seo-help">Aperçu indicatif : Google peut raccourcir ou reformuler. Les modifications sont prises en compte par Google en quelques jours.</p>
    <div class="form-row" style="margin-top:1rem">
      <div class="fg span2"><label>Nom du club (tel qu'il doit apparaître) <span class="seo-cnt" data-for="seo_site_name" data-max="40"></span></label>
        <input type="text" name="seo_site_name" id="seo_site_name" value="<?=$g('seo_site_name', Config::get('club_name'))?>" placeholder="Motoclub Cabannais"></div>
      <div class="fg span2"><label>Titre de la page d'accueil <span class="seo-cnt" data-for="seo_home_title" data-max="60"></span></label>
        <input type="text" name="seo_home_title" id="seo_home_title" value="<?=$g('seo_home_title')?>" placeholder="Motoclub Cabannais – Club de motocross à Cabannes (13)">
        <p class="seo-help">Idéal : 50 à 60 caractères, avec le nom du club, le sport et la ville.</p></div>
      <div class="fg span2"><label>Description (le petit texte sous le titre) <span class="seo-cnt" data-for="seo_home_description" data-max="160"></span></label>
        <textarea name="seo_home_description" id="seo_home_description" rows="3" placeholder="Club de motocross à Cabannes : terrain, roulages, école de pilotage, inscriptions et réservations en ligne. Rejoignez-nous !"><?=$g('seo_home_description')?></textarea>
        <p class="seo-help">Idéal : 120 à 160 caractères. Donnez envie de cliquer : ce que l'on trouve sur le site et où se trouve le club.</p></div>
    </div>
  </div>
</div>

<div class="ac">
  <div class="ac-header"><h2>Partage sur Facebook, WhatsApp, Messenger…</h2></div>
  <div class="ac-body">
    <div class="form-row">
      <div class="fg span2"><label>Image affichée quand on partage un lien du site</label>
        <div style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
          <?php if ($shareImg): ?><img src="<?=Helpers::e(asset($shareImg))?>" alt="" style="height:90px;border-radius:10px"><label style="display:flex;gap:.35rem;align-items:center;text-transform:none;letter-spacing:0;font-weight:400"><input type="checkbox" name="seo_share_image_remove" value="1" style="width:auto"> Retirer</label><?php endif; ?>
          <input type="file" name="seo_share_image" accept="image/png,image/jpeg,image/webp">
        </div>
        <p class="seo-help">Format conseillé : 1200 × 630 pixels. Sans image : la photo de la bannière d'accueil est utilisée. Les articles et pages utilisent leur propre image de couverture.</p></div>
    </div>
  </div>
</div>

<div class="ac">
  <div class="ac-header"><h2>Pages du site</h2></div>
  <div class="ac-body">
    <p class="seo-help" style="margin:0 0 .8rem">Laissez vide pour un texte automatique (affiché en grisé). Pour vos pages créées et vos articles, le titre et la description se règlent directement dans leur éditeur.</p>
    <div class="seo-mods">
    <?php foreach (Seo::MODULES as $k => [$r, $name, $desc]): ?>
      <div class="seo-mod"><b><?=Helpers::e($name)?> <a href="<?=u('/' . $r)?>" target="_blank" style="font-weight:400;font-size:.78rem">voir</a></b>
        <div class="form-row" style="margin:0">
          <div class="fg"><label>Titre Google <span class="seo-cnt" data-for="seo_mod_<?=$k?>_title" data-max="60"></span></label><input type="text" name="seo_mod_<?=$k?>_title" id="seo_mod_<?=$k?>_title" value="<?=$g('seo_mod_' . $k . '_title')?>" placeholder="<?=Helpers::e($name . ' – ' . $site)?>"></div>
          <div class="fg"><label>Description <span class="seo-cnt" data-for="seo_mod_<?=$k?>_description" data-max="160"></span></label><input type="text" name="seo_mod_<?=$k?>_description" id="seo_mod_<?=$k?>_description" value="<?=$g('seo_mod_' . $k . '_description')?>" placeholder="<?=Helpers::e(str_replace('{club}', $site, $desc))?>"></div>
        </div>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="ac">
  <div class="ac-header"><h2>Le club sur Google (recherches locales, Google Maps)</h2></div>
  <div class="ac-body">
    <p class="seo-help" style="margin:0 0 .8rem">Ces informations aident Google à comprendre qu'il s'agit d'un club de motocross et où il se trouve (« motocross près de chez moi »). Elles sont communes avec Paramètres.</p>
    <div class="form-row">
      <div class="fg span2"><label>Adresse du terrain</label><input type="text" name="club_address" value="<?=$g('club_address')?>" placeholder="Chemin du terrain de cross"></div>
      <div class="fg"><label>Code postal</label><input type="text" name="seo_zip" value="<?=$g('seo_zip')?>" placeholder="13440"></div>
      <div class="fg"><label>Ville</label><input type="text" name="club_city" value="<?=$g('club_city')?>" placeholder="Cabannes"></div>
      <div class="fg"><label>Téléphone</label><input type="text" name="club_phone" value="<?=$g('club_phone')?>"></div>
      <div class="fg"><label>E-mail</label><input type="text" name="club_email" value="<?=$g('club_email')?>"></div>
      <div class="fg"><label>Latitude (facultatif)</label><input type="text" name="seo_lat" value="<?=$g('seo_lat')?>" placeholder="43.8606"></div>
      <div class="fg"><label>Longitude (facultatif)</label><input type="text" name="seo_lng" value="<?=$g('seo_lng')?>" placeholder="4.9533"></div>
      <div class="fg"><label>Facebook</label><input type="text" name="social_facebook" value="<?=$g('social_facebook')?>" placeholder="https://facebook.com/…"></div>
      <div class="fg"><label>Instagram</label><input type="text" name="social_instagram" value="<?=$g('social_instagram')?>" placeholder="https://instagram.com/…"></div>
      <div class="fg"><label>YouTube</label><input type="text" name="social_youtube" value="<?=$g('social_youtube')?>"></div>
      <div class="fg"><label>X / Twitter</label><input type="text" name="social_twitter" value="<?=$g('social_twitter')?>"></div>
    </div>
    <p class="seo-help">Latitude / longitude : clic droit sur le terrain dans Google Maps, puis cliquez sur les chiffres pour les copier.</p>
  </div>
</div>

<div class="ac">
  <div class="ac-header"><h2>Outils Google et Bing</h2></div>
  <div class="ac-body">
    <div class="form-row">
      <div class="fg span2"><label>Adresse du site</label><input type="text" name="site_url" value="<?=$g('site_url')?>" placeholder="<?=Helpers::e(rtrim($homeUrl, '/'))?>"><p class="seo-help">Ex. https://motoclubcabannais.fr — laissée vide, elle est détectée automatiquement.</p></div>
      <div class="fg"><label>Code de validation Google Search Console</label><input type="text" name="seo_google_verify" value="<?=$g('seo_google_verify')?>" placeholder="Collez le code ou la balise meta"></div>
      <div class="fg"><label>Code de validation Bing</label><input type="text" name="seo_bing_verify" value="<?=$g('seo_bing_verify')?>" placeholder="Collez le code ou la balise meta"></div>
    </div>
    <div class="seo-links" style="margin-top:.5rem">
      <div><b style="font-size:.85rem">Plan du site (à donner à Google)</b><code><?=Helpers::e(Seo::abs(u('/sitemap.xml')))?></code></div>
      <div><b style="font-size:.85rem">Fichier robots</b><code><?=Helpers::e(Seo::abs(u('/robots.txt')))?></code></div>
    </div>
    <ol class="seo-ol">
      <li>Ouvrez <a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a> et ajoutez votre site (« Préfixe de l'URL »).</li>
      <li>Choisissez la validation « Balise HTML », copiez-la dans le champ ci-dessus, enregistrez, puis cliquez sur « Valider » chez Google.</li>
      <li>Dans « Sitemaps », ajoutez l'adresse du plan du site ci-dessus.</li>
    </ol>
    <label class="seo-sw" id="pretty-box" style="margin-top:1rem;text-transform:none;letter-spacing:0;font-weight:400;border-color:#bfdbfe;background:#eff6ff"><input type="checkbox" name="seo_pretty" value="1" id="seo_pretty" <?=Config::get('seo_pretty', '0') === '1' ? 'checked' : ''?>>
      <span><b>Adresses courtes</b> : <code>/actualites</code> au lieu de <code>/index.php?route=actualites</code> (plus lisible, mieux référencé)<br>
      <span id="pretty-msg" style="font-size:.82rem;color:#1e40af">Vérification du serveur…</span></span></label>
    <label class="seo-sw" style="margin-top:1rem;text-transform:none;letter-spacing:0;font-weight:400"><input type="checkbox" name="seo_noindex" value="1" <?=Config::get('seo_noindex', '0') === '1' ? 'checked' : ''?>>
      <span><b>Cacher le site des moteurs de recherche</b><br><span style="font-size:.82rem;color:#92400e">Seulement pendant la construction du site. Laissez décoché pour être trouvé sur Google.</span></span></label>
  </div>
</div>

<div style="display:flex;justify-content:flex-end;margin:1rem 0 2rem"><button type="submit" class="btn btn-primary" style="padding:.8rem 2rem">Enregistrer</button></div>
</form>
<script>
(function(){
  function v(id){var e=document.getElementById(id);return e?e.value.trim():''}
  function ph(id){var e=document.getElementById(id);return e?(e.value.trim()||e.placeholder):''}
  function upd(){
    document.getElementById('pv-name').textContent=ph('seo_site_name');
    document.getElementById('pv-title').textContent=ph('seo_home_title');
    document.getElementById('pv-desc').textContent=ph('seo_home_description');
    document.querySelectorAll('.seo-cnt').forEach(function(c){var n=v(c.dataset.for).length,m=+c.dataset.max;c.textContent=n?n+' / '+m:'';c.classList.toggle('bad',n>m);});
  }
  document.addEventListener('input',upd);upd();
  // Les adresses courtes ne sont proposées que si le serveur les accepte vraiment
  var cb=document.getElementById('seo_pretty'),msg=document.getElementById('pretty-msg');
  fetch(<?=json_encode(CC_BASE . '/api/ping')?>,{cache:'no-store'}).then(function(r){return r.ok?r.json():null}).then(function(j){
    if(j&&j.status==='ok'){msg.textContent='Votre serveur est compatible : vous pouvez les activer.';msg.style.color='#166534';}
    else throw 0;
  }).catch(function(){ if(!cb.checked){cb.disabled=true;} msg.textContent='Non disponible sur ce serveur (réécriture d\'adresse désactivée).';msg.style.color='#991b1b';});
})();
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
