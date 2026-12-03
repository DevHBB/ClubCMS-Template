<?php defined('CC_ROOT') || exit; // accès direct interdit
/** Champs « Référencement Google » d'une page ou d'un article. Variables : $seoVals (array), $seoSlug (string|null) */
$seoVals = $seoVals ?? [];
$seoSite = Seo::siteName();
?>
<div class="seo-box" style="border:1.5px solid #e2e8f0;border-radius:14px;padding:1.1rem 1.2rem;margin:1.1rem 0;background:#fff">
  <h3 style="margin:0 0 .3rem;font-size:.8rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#64748b">Référencement Google</h3>
  <p style="margin:0 0 .8rem;font-size:.8rem;color:#64748b">Facultatif : sans rien remplir, Google affiche le titre et le début du texte.</p>
  <div class="seo-g" style="border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px;font-family:arial,sans-serif;max-width:600px;margin-bottom:.9rem">
    <div style="font-size:12px;color:#4d5156;margin-bottom:4px"><?=Helpers::e($seoSite)?> › <?=Helpers::e($seoSlug ?: 'nouvelle-page')?></div>
    <div class="sp-t" style="font-size:19px;color:#1a0dab;line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"></div>
    <div class="sp-d" style="font-size:14px;color:#4d5156;line-height:1.55;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden"></div>
  </div>
  <div class="form-row" style="margin:0">
    <div class="fg span2"><label>Titre sur Google <span class="sp-c" data-max="60" style="float:right;font-weight:600;color:#64748b"></span></label>
      <input type="text" name="meta_title" class="sp-it" value="<?=Helpers::e($seoVals['meta_title'] ?? '')?>" placeholder="Laissez vide : titre de la page – <?=Helpers::e($seoSite)?>"></div>
    <div class="fg span2"><label>Description sur Google <span class="sp-c" data-max="160" style="float:right;font-weight:600;color:#64748b"></span></label>
      <textarea name="meta_description" class="sp-id" rows="2" placeholder="Une ou deux phrases qui donnent envie de cliquer (120 à 160 caractères)"><?=Helpers::e($seoVals['meta_description'] ?? '')?></textarea></div>
  </div>
</div>
<script>
(function(){
  var box=document.currentScript.previousElementSibling,f=box.closest('form'),it=box.querySelector('.sp-it'),id=box.querySelector('.sp-id');
  function upd(){
    var t=f.querySelector('[name=title]'),ex=f.querySelector('[name=excerpt]');
    box.querySelector('.sp-t').textContent=it.value.trim()||((t&&t.value.trim()?t.value.trim():'Titre de la page')+' – '+<?=json_encode($seoSite, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>);
    box.querySelector('.sp-d').textContent=id.value.trim()||(ex&&ex.value.trim()?ex.value.trim():'Début du texte de la page…');
    box.querySelectorAll('.sp-c').forEach(function(c){var el=c.parentNode.nextElementSibling,n=el.value.trim().length,m=+c.dataset.max;c.textContent=n?n+' / '+m:'';c.style.color=n>m?'#dc2626':'#64748b';});
  }
  f.addEventListener('input',upd);upd();
})();
</script>
