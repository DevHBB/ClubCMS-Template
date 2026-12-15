<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Modèles d'emails : le texte et la mise en forme de chaque email envoyé par le site,
 * et la mise en page commune (bandeau, contenu, bas de page).
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) { adminFlash('error', 'Session expirée, réessayez.'); Helpers::redirect(u('/admin/mails')); }

$all = Mails::all();
$key = (string)($_POST['mail_key'] ?? $_GET['tab'] ?? '');
if ($key !== '_layout' && !isset($all[$key])) $key = '_layout';
$back = fn() => Helpers::redirect(u('/admin/mails?tab=' . $key));
$cleanSubject = fn($s) => mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', strip_tags((string)$s))), 0, 250);

/* ── Aperçu en direct (texte pas encore enregistré) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mail_preview'])) {
    header('Content-Type: text/html; charset=UTF-8');
    if ($key === '_layout') {
        [$sj, $bd] = Mails::build('order', Mails::sample('order'));
        echo Mailer::template($sj, $bd, ['layout' => (string)($_POST['layout'] ?? '')]);
        exit;
    }
    $d = $all[$key];
    $subject = $cleanSubject($_POST['subject'] ?? '') ?: $d['subject'];
    $body = trim((string)($_POST['body'] ?? '')) ?: $d['body'];
    [$sj, $bd] = Mails::render($key, $subject, $body, Mails::sample($key), !Mails::sameText($body, $d['body']));
    echo '<!--subject:' . htmlspecialchars($sj, ENT_QUOTES, 'UTF-8') . '-->' . Mailer::template($sj, $bd);
    exit;
}

/* ── Enregistrer ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_mail'])) {
    if ($key === '_layout') {
        $layout = trim((string)($_POST['layout'] ?? ''));
        if ($layout !== '' && !str_contains($layout, '{contenu}')) { adminFlash('error', 'La mise en page doit contenir {contenu} : c\'est là que se place le texte de chaque email.'); $back(); }
        Config::set('email_layout', $layout === '' || Mails::sameText($layout, Mailer::DEFAULT_LAYOUT) ? '' : Mailer::safeLayout($layout), 'mails');
        adminFlash('success', 'Mise en page enregistrée : elle s\'applique à tous les emails.');
        $back();
    }
    $d = $all[$key];
    $subject = $cleanSubject($_POST['subject'] ?? '');
    $body = trim((string)($_POST['body'] ?? ''));
    // Texte identique à l'original : rien à garder (l'email suivra les améliorations futures)
    Config::set('mail_tpl_subject_' . $key, $subject === '' || $subject === $d['subject'] ? '' : $subject, 'mails');
    Config::set('mail_tpl_body_' . $key, $body === '' || Mails::sameText($body, $d['body']) ? '' : $body, 'mails');
    if (class_exists('ActivityLog')) ActivityLog::log('mail_template_saved', 'config', 0, ['key' => $key]);
    adminFlash('success', 'Email « ' . $d['label'] . ' » enregistré.');
    $back();
}

/* ── Revenir au texte d'origine ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_mail'])) {
    if ($key === '_layout') Config::set('email_layout', '', 'mails');
    else { Config::set('mail_tpl_subject_' . $key, '', 'mails'); Config::set('mail_tpl_body_' . $key, '', 'mails'); }
    adminFlash('success', 'Texte d\'origine remis.');
    $back();
}

/* ── Email de test (texte enregistré, valeurs d'exemple) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_test'])) {
    $to = trim((string)($_POST['test_email'] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { adminFlash('error', 'Adresse email invalide.'); $back(); }
    $k = $key === '_layout' ? 'order' : $key;
    [$sj, $bd] = Mails::build($k, Mails::sample($k));
    Mailer::$keepCopy = false;
    $ok = Mailer::send($to, (string)(Auth::user()['firstname'] ?? ''), '[Test] ' . $sj, Mailer::template($sj, $bd));
    Mailer::$keepCopy = true;
    adminFlash($ok ? 'success' : 'error', $ok ? 'Email de test envoyé à ' . $to . ' (avec des valeurs d\'exemple).' : 'L\'email n\'a pas pu partir. Vérifiez Paramètres › Emails.');
    $back();
}

$pageTitle = 'Modèles d\'emails';
$isLayout = $key === '_layout';
$cur = $isLayout ? null : $all[$key];
if ($isLayout) {
    $modified = trim((string)Config::get('email_layout', '')) !== '';
    $layoutVal = $modified ? (string)Config::get('email_layout', '') : Mailer::DEFAULT_LAYOUT;
} else {
    [$cs, $cb] = Mails::custom($key);
    $subjectVal = $cs !== '' ? $cs : $cur['subject'];
    $bodyVal = $cb !== '' ? $cb : $cur['body'];
    $modified = $cs !== '' || $cb !== '';
}
$isMod = function (string $k): bool { [$s, $b] = Mails::custom($k); return $s !== '' || $b !== ''; };
$groups = [];
foreach ($all as $k => $m) $groups[$m['group']][$k] = $m;
$me = Auth::user();
ob_start();
?>
<div class="page-head"><h1><?=Theme::icon('template',18)?> Modèles d'emails</h1></div>
<p class="mt-intro">Tous les emails que le site envoie tout seul. Changez l'objet, le texte et la mise en forme de chacun ; la <b>mise en page commune</b> (bandeau, bas de page) habille tous les emails. Logo, couleur et texte du bas de page : <a href="<?=u('/admin/config?tab=email#apparence')?>">Paramètres › Emails</a>.</p>

<div class="mt-wrap">
  <nav class="mt-nav ac" aria-label="Emails">
    <label class="mt-pick"><span>Email à modifier</span>
      <select onchange="location.href=this.value">
        <option value="<?=u('/admin/mails?tab=_layout')?>" <?=$isLayout ? 'selected' : ''?>>Mise en page commune</option>
        <?php foreach ($groups as $g => $list): ?><optgroup label="<?=Helpers::e(Mails::GROUPS[$g])?>">
          <?php foreach ($list as $k => $m): ?><option value="<?=u('/admin/mails?tab=' . $k)?>" <?=$k === $key ? 'selected' : ''?>><?=Helpers::e($m['label'])?><?=$isMod($k) ? ' (modifié)' : ''?></option><?php endforeach; ?>
        </optgroup><?php endforeach; ?>
      </select></label>
    <div class="mt-list">
      <a href="<?=u('/admin/mails?tab=_layout')?>" class="mt-it mt-lay <?=$isLayout ? 'on' : ''?>"><?=Theme::icon('palette',16)?><span>Mise en page commune</span><?=trim((string)Config::get('email_layout', '')) !== '' ? '<i>modifiée</i>' : ''?></a>
      <?php foreach ($groups as $g => $list): ?>
        <div class="mt-g"><?=Helpers::e(Mails::GROUPS[$g])?></div>
        <?php foreach ($list as $k => $m): ?><a href="<?=u('/admin/mails?tab=' . $k)?>" class="mt-it <?=$k === $key ? 'on' : ''?>"><span><?=Helpers::e($m['label'])?></span><?=$isMod($k) ? '<i>modifié</i>' : ''?></a><?php endforeach; ?>
      <?php endforeach; ?>
    </div>
  </nav>

  <div class="mt-main">
    <form method="post" class="ac mt-ed" id="mt-form">
      <div class="ac-body">
        <?=Auth::csrfField()?><input type="hidden" name="mail_key" value="<?=Helpers::e($key)?>">
        <h2 class="mt-h"><?=$isLayout ? 'Mise en page commune' : Helpers::e($cur['label'])?> <?=$modified ? '<span class="mt-badge">modifié</span>' : ''?></h2>
        <p class="mt-when"><?=Theme::icon('clock',14)?> <span><?=$isLayout ? 'Habille tous les emails du site : le texte de chaque email se place à l\'endroit de {contenu}.' : Helpers::e($cur['when'])?></span></p>

        <?php if ($isLayout): ?>
          <div class="fg"><label for="mt-body">Code de la mise en page (HTML)</label>
            <textarea name="layout" id="mt-body" rows="22" class="mt-code" spellcheck="false"><?=Helpers::e($layoutVal)?></textarea></div>
          <div class="mt-vars"><span>Repères à placer (cliquez pour insérer) :</span>
            <?php foreach (['contenu' => 'Texte de l\'email (obligatoire)', 'logo' => 'Logo du club', 'couleur' => 'Couleur du bandeau', 'bas_de_page' => 'Bas de page', 'titre' => 'Objet de l\'email', 'club_name' => 'Nom du club', 'site_url' => 'Adresse du site', 'annee' => 'Année'] as $v => $lbl): ?>
              <button type="button" class="mt-var" data-v="{<?=$v?>}"><b>{<?=$v?>}</b> <?=Helpers::e($lbl)?></button>
            <?php endforeach; ?>
          </div>
          <p class="mt-help">Pour les connaisseurs : les tableaux et les styles écrits dans les balises (<code>style="…"</code>) passent le mieux dans toutes les messageries. Une erreur ? « Revenir à l'origine » remet la mise en page de départ.</p>
        <?php else: ?>
          <div class="fg"><label for="mt-subject">Objet</label>
            <input type="text" name="subject" id="mt-subject" value="<?=Helpers::e($subjectVal)?>" maxlength="250"></div>
          <div class="fg"><label for="mt-body">Contenu</label>
            <div class="mt-tools" role="toolbar" aria-label="Mise en forme">
              <button type="button" data-w="<strong>|</strong>"><b>G</b> Gras</button>
              <button type="button" data-w="<em>|</em>"><i>I</i> Italique</button>
              <button type="button" data-w="<h2>|</h2>">Titre</button>
              <button type="button" data-w="<p>|</p>">Paragraphe</button>
              <button type="button" data-w="<br>">Retour à la ligne</button>
              <button type="button" data-w='<a href="https://">|</a>'><?=Theme::icon('link',14)?> Lien</button>
              <button type="button" data-w='<p style="text-align:center;margin:26px 0"><a href="{site_url}" style="display:inline-block;background:{accent};color:#ffffff;padding:13px 26px;border-radius:999px;text-decoration:none;font-weight:bold">|Texte du bouton</a></p>'>Bouton</button>
              <button type="button" data-w='<p style="background:#f8fafc;border-left:4px solid {accent};padding:12px 16px;border-radius:6px">|</p>'>Encadré</button>
            </div>
            <textarea name="body" id="mt-body" rows="14" class="mt-code" spellcheck="false"><?=Helpers::e($bodyVal)?></textarea></div>
          <div class="mt-vars"><span>Variables (cliquez pour insérer, dans l'objet ou le contenu) :</span>
            <?php foreach ($cur['vars'] as $v => $lbl): ?>
              <button type="button" class="mt-var" data-v="{<?=$v?>}"><b>{<?=$v?>}</b> <?=Helpers::e($lbl)?></button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div class="mt-acts">
          <button type="submit" name="save_mail" value="1" class="btn btn-primary"><?=Theme::icon('save',16)?> Enregistrer</button>
          <?php if ($modified): ?><button type="submit" name="reset_mail" value="1" class="btn btn-ghost" formnovalidate onclick="return confirm('Remettre le texte d\'origine ? Vos modifications de cet email seront perdues.')"><?=Theme::icon('refresh',16)?> Revenir à l'origine</button><?php endif; ?>
        </div>
      </div>
    </form>

    <div class="ac mt-pv">
      <div class="mt-pv-bar"><span><?=Theme::icon('eye',16)?> Aperçu</span><small>valeurs d'exemple, mis à jour pendant que vous écrivez</small></div>
      <div class="mt-pv-subj" id="mt-pv-subj"></div>
      <iframe id="mt-pv" title="Aperçu de l'email" sandbox="allow-popups"></iframe>
      <form method="post" class="mt-test"><?=Auth::csrfField()?><input type="hidden" name="mail_key" value="<?=Helpers::e($key)?>">
        <input type="email" name="test_email" value="<?=Helpers::e($me['email'] ?? '')?>" required aria-label="Adresse pour le test">
        <button type="submit" name="send_test" value="1" class="btn btn-ghost"><?=Theme::icon('send',16)?> M'envoyer un test</button>
        <small>Le test part avec le texte enregistré.</small>
      </form>
    </div>
  </div>
</div>

<style>
.mt-intro{color:#64748b;font-size:.9rem;margin:-.25rem 0 1.1rem;max-width:860px;line-height:1.55}
.mt-wrap{display:grid;grid-template-columns:270px minmax(0,1fr);gap:1.25rem;align-items:start}
.mt-nav{padding:.45rem;position:sticky;top:1rem;max-height:calc(100vh - 2rem);overflow:auto}
.mt-pick{display:none}
.mt-g{font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;padding:.85rem .7rem .3rem}
.mt-it{display:flex;align-items:center;gap:.5rem;padding:.5rem .7rem;border-radius:8px;font-size:.86rem;color:#334155;text-decoration:none;line-height:1.3}
.mt-it:hover{background:#f1f5f9}
.mt-it.on{background:color-mix(in srgb,var(--color-primary,#1d4ed8) 10%,transparent);color:var(--color-primary,#1d4ed8);font-weight:700}
.mt-it span{flex:1}
.mt-it i{font-style:normal;font-size:.68rem;font-weight:700;background:#fef3c7;color:#92400e;border-radius:999px;padding:.1rem .45rem}
.mt-lay{font-weight:600}
.mt-main{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:1.25rem;align-items:start}
.mt-h{margin:0;font-size:1.15rem;display:flex;align-items:center;gap:.5rem;flex-wrap:wrap}
.mt-badge{font-size:.7rem;font-weight:700;background:#fef3c7;color:#92400e;border-radius:999px;padding:.15rem .55rem}
.mt-when{display:flex;gap:.4rem;align-items:flex-start;color:#64748b;font-size:.85rem;margin:.35rem 0 1.1rem;line-height:1.45}
.mt-when svg{flex-shrink:0;margin-top:.15rem}
.mt-code{width:100%;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:.82rem;line-height:1.6;tab-size:2}
.mt-tools{display:flex;flex-wrap:wrap;gap:.35rem;margin-bottom:.45rem}
.mt-tools button,.mt-var{border:1px solid #e2e8f0;background:#fff;border-radius:8px;padding:.35rem .6rem;font-size:.8rem;cursor:pointer;color:#334155;display:inline-flex;align-items:center;gap:.3rem;min-height:34px}
.mt-tools button:hover,.mt-var:hover{border-color:var(--color-primary,#1d4ed8);color:var(--color-primary,#1d4ed8)}
.mt-vars{display:flex;flex-wrap:wrap;gap:.35rem;align-items:center;margin:.2rem 0 1rem}
.mt-vars>span{font-size:.8rem;color:#64748b;width:100%;margin-bottom:.1rem}
.mt-var{background:#f8fafc;text-align:left}
.mt-var b{font-family:ui-monospace,Menlo,monospace;font-size:.76rem;color:var(--color-primary,#1d4ed8)}
.mt-help{font-size:.78rem;color:#64748b;line-height:1.5}
.mt-acts{display:flex;gap:.6rem;flex-wrap:wrap;margin-top:.5rem}
.mt-pv{overflow:hidden;position:sticky;top:1rem}
.mt-pv-bar{display:flex;align-items:center;justify-content:space-between;gap:.5rem;flex-wrap:wrap;padding:.7rem 1rem;border-bottom:1px solid #e2e8f0;font-weight:700;font-size:.9rem}
.mt-pv-bar span{display:flex;align-items:center;gap:.4rem}
.mt-pv-bar small{font-weight:400;color:#94a3b8;font-size:.75rem}
.mt-pv-subj{padding:.6rem 1rem;font-size:.85rem;border-bottom:1px solid #f1f5f9;color:#0f172a;word-break:break-word}
.mt-pv-subj:empty{display:none}
.mt-pv iframe{display:block;width:100%;height:620px;border:0;background:#f1f5f9}
.mt-test{display:flex;gap:.5rem;flex-wrap:wrap;align-items:center;padding:.8rem 1rem;border-top:1px solid #e2e8f0}
.mt-test input{flex:1;min-width:180px}
.mt-test small{width:100%;color:#94a3b8;font-size:.74rem}
@media (max-width:1250px){.mt-main{grid-template-columns:1fr}.mt-pv{position:static}}
@media (max-width:860px){
  .mt-wrap{grid-template-columns:1fr}
  .mt-nav{position:static;max-height:none;padding:.8rem}
  .mt-list{display:none}
  .mt-pick{display:block}.mt-pick span{display:block;font-size:.8rem;font-weight:600;color:#475569;margin-bottom:.3rem}
  .mt-pick select{width:100%;font-size:16px;min-height:44px}
  .mt-pv iframe{height:520px}
  .mt-tools button,.mt-var{min-height:40px}
}
</style>
<script>
(function(){
  var form = document.getElementById('mt-form'), body = document.getElementById('mt-body'), subj = document.getElementById('mt-subject');
  var frame = document.getElementById('mt-pv'), subjOut = document.getElementById('mt-pv-subj');
  var last = body, timer = null, dirty = false;
  [body, subj].forEach(function(el){ if (el) el.addEventListener('focus', function(){ last = el; }); });
  function insert(txt, el){
    el = el || last || body;
    var s = el.selectionStart || 0, e = el.selectionEnd || 0, v = el.value, sel = v.slice(s, e);
    var i = txt.indexOf('|'), out = i < 0 ? txt : txt.slice(0, i) + sel + txt.slice(i + 1);
    el.value = v.slice(0, s) + out + v.slice(e);
    var pos = i < 0 ? s + out.length : s + i + sel.length;
    el.focus(); el.setSelectionRange(pos, pos);
    dirty = true; refresh();
  }
  document.querySelectorAll('.mt-var').forEach(function(b){ b.addEventListener('click', function(){ insert(b.dataset.v); }); });
  document.querySelectorAll('.mt-tools button').forEach(function(b){ b.addEventListener('click', function(){ insert(b.dataset.w, body); }); });
  function refresh(){ clearTimeout(timer); timer = setTimeout(load, 400); }
  function load(){
    var fd = new FormData(form); fd.append('mail_preview', '1');
    fetch(location.pathname + location.search, {method:'POST', body:fd, credentials:'same-origin'}).then(function(r){ return r.text(); }).then(function(h){
      var m = h.match(/^<!--subject:([\s\S]*?)-->/);
      if (subjOut) subjOut.innerHTML = m ? '<b>Objet :</b> ' + m[1] : '';
      frame.srcdoc = h;
    }).catch(function(){});
  }
  form.addEventListener('input', function(){ dirty = true; refresh(); });
  form.addEventListener('submit', function(){ dirty = false; });
  window.addEventListener('beforeunload', function(e){ if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  load();
})();
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
