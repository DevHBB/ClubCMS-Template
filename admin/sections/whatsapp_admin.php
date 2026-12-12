<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Messages WhatsApp (facultatif)
 * Reçus par l'adresse « meta-webhook », réponse possible pendant 24 h après le dernier message reçu.
 */
Auth::require('admin');

// ── Réglages ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['wa_save'])) {
    Config::set('wa_phone_id', preg_replace('/[^0-9]/', '', (string)($_POST['wa_phone_id'] ?? '')), 'whatsapp');
    if (($t = trim((string)($_POST['wa_token'] ?? ''))) !== '') WhatsApp::setToken(preg_replace('/[^A-Za-z0-9_\-]/', '', $t));
    Config::set('wa_on', isset($_POST['wa_on']) ? '1' : '0', 'whatsapp');
    try {
        if (WhatsApp::phoneId() === '' || WhatsApp::token() === '') throw new RuntimeException('Indiquez l\'identifiant du numéro et le jeton d\'accès.');
        $who = WhatsApp::check();
        Config::set('wa_display', mb_substr($who, 0, 120), 'whatsapp');
        adminFlash('success', 'WhatsApp relié : ' . $who . '.');
    } catch (Throwable $e) { Config::set('wa_on', '0', 'whatsapp'); adminFlash('error', 'WhatsApp : ' . $e->getMessage()); }
    Helpers::redirect(u('/admin/whatsapp' . (WhatsApp::on() ? '' : '?reglages=1')));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['wa_off'])) {
    Config::set('wa_on', '0', 'whatsapp'); WhatsApp::setToken('');
    adminFlash('success', 'WhatsApp déconnecté (les messages déjà reçus restent ici).');
    Helpers::redirect(u('/admin/whatsapp?reglages=1'));
}

// ── Appels de la page ─────────────────────────────────────────
if (isset($_GET['thread'])) {
    $wa = preg_replace('/[^0-9]/', '', (string)$_GET['thread']);
    $since = (int)($_GET['since'] ?? 0);
    if (WhatsApp::on()) WhatsApp::markRead($wa);
    $rows = Database::all("SELECT id, direction, type, text, media_id, media_mime, status, UNIX_TIMESTAMP(created_at) ts FROM cc_wa_messages WHERE wa_id=? AND id>? ORDER BY id ASC LIMIT 300", [$wa, $since]);
    Helpers::json(['ok' => true, 'can' => WhatsApp::canReply($wa), 'items' => array_map(fn($r) => [
        'id' => (int)$r['id'], 'me' => $r['direction'] === 'out', 'type' => $r['type'], 'text' => (string)$r['text'], 'media' => $r['media_id'] ? (int)$r['id'] : 0,
        'img' => $r['media_id'] && in_array($r['type'], ['image', 'sticker'], true), 'status' => (string)$r['status'],
        'time' => date('d/m H:i', (int)$r['ts'])], $rows)]);
}
if (isset($_GET['convs'])) {
    Helpers::json(['ok' => true, 'items' => array_map(fn($c) => ['wa' => $c['wa_id'], 'name' => $c['name'] ?: '+' . $c['wa_id'], 'last' => $c['last_text'] !== '' && $c['last_text'] !== null ? $c['last_text'] : ucfirst((string)$c['last_type']),
        'unread' => (int)$c['unread'], 'date' => Helpers::dateTimeFormat($c['last_at'])], WhatsApp::conversations())]);
}
if (isset($_GET['media'])) {
    $m = Database::one("SELECT * FROM cc_wa_messages WHERE id=?", [(int)$_GET['media']]);
    if (!$m) { http_response_code(404); exit; }
    @session_write_close();
    try { $f = WhatsApp::mediaFile($m); } catch (Throwable $e) { http_response_code(502); exit('Fichier indisponible : ' . Helpers::e($e->getMessage())); }
    if (!$f) { http_response_code(404); exit; }
    while (ob_get_level()) ob_end_clean();
    $isImg = in_array($m['type'], ['image', 'sticker'], true) && @getimagesize($f['path']);
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox; default-src \'none\'');
    header('Cache-Control: private, max-age=86400');
    if ($isImg) header('Content-Type: ' . ((@getimagesize($f['path']) ?: [])['mime'] ?? 'image/jpeg'));
    else { header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="whatsapp-' . (int)$m['id'] . '"'); }
    header('Content-Length: ' . filesize($f['path']));
    readfile($f['path']); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['wa_send'])) {
    $wa = preg_replace('/[^0-9]/', '', (string)($_POST['wa'] ?? ''));
    $text = trim(mb_substr((string)($_POST['text'] ?? ''), 0, 4000));
    if ($wa === '' || $text === '') Helpers::json(['ok' => false, 'error' => 'Message vide.']);
    try { WhatsApp::send($wa, $text); Helpers::json(['ok' => true]); }
    catch (Throwable $e) { Helpers::json(['ok' => false, 'error' => $e->getMessage()]); }
}

$on = WhatsApp::on();
$showSet = !$on || isset($_GET['reglages']);
$pageTitle = 'WhatsApp';
ob_start();
?>
<div class="page-head"><h1><?=Theme::icon('chat', 18)?> WhatsApp</h1>
  <?php if ($on): ?><a href="<?=u('/admin/whatsapp' . ($showSet ? '' : '?reglages=1'))?>" class="btn btn-ghost btn-sm"><?=$showSet ? 'Retour aux messages' : 'Réglages'?></a><?php endif; ?></div>

<?php if ($showSet): ?>
<div class="wa-card">
  <h2>Recevoir les messages WhatsApp du club ici <span class="wa-opt">facultatif</span></h2>
  <p class="wa-sub">Les messages envoyés au numéro WhatsApp du club arrivent dans l'administration, et vous pouvez y répondre (jusqu'à 24 h après le dernier message reçu, c'est la règle de WhatsApp). Répondre à quelqu'un qui vous a écrit est gratuit.</p>
  <div class="wa-warn"><b>Important avant de commencer :</b> le numéro utilisé ici ne peut plus servir dans l'appli WhatsApp d'un téléphone (Meta ne permet de garder les deux que via certains prestataires agréés). Le plus simple : un numéro réservé au club (une carte SIM à quelques euros, ou une ligne fixe qui peut recevoir un code par appel). Si vous n'êtes pas sûr, gardez WhatsApp sur le téléphone : rien ne vous oblige à activer cette partie.</div>
  <ol class="wa-steps">
    <li>Dans votre appli Meta (<a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener">developers.facebook.com</a>, la même que pour Facebook et Instagram), ajoutez le cas d'utilisation <b>« Se connecter avec les clients via WhatsApp »</b> et suivez les étapes pour <b>ajouter le numéro du club</b> (vérification par SMS ou appel).</li>
    <li>Dans <b>WhatsApp › Configuration de l'API</b>, copiez l'<b>identifiant du numéro de téléphone</b> (Phone number ID).</li>
    <li>Créez un <b>jeton permanent</b> : <a href="https://business.facebook.com/latest/settings/system_users" target="_blank" rel="noopener">Paramètres de l'entreprise › Utilisateurs système</a> › Ajouter (rôle Administrateur) › <b>Générer un jeton</b> pour votre appli, avec les autorisations <i>whatsapp_business_messaging</i> et <i>whatsapp_business_management</i>.</li>
    <li>Dans <b>WhatsApp › Configuration › Webhook</b>, indiquez l'adresse <code class="ess-copy"><?=Helpers::e(Meta::webhookUrl())?></code> et le code <code class="ess-copy"><?=Helpers::e(Meta::verifyToken())?></code>, puis abonnez-vous au champ <b>messages</b>.</li>
  </ol>
  <form method="post" class="wa-form" autocomplete="off"><?=Auth::csrfField()?>
    <label>Identifiant du numéro (Phone number ID)<input name="wa_phone_id" inputmode="numeric" value="<?=Helpers::e(WhatsApp::phoneId())?>" placeholder="123456789012345"></label>
    <label>Jeton d'accès permanent<input name="wa_token" type="password" placeholder="<?=WhatsApp::token() !== '' ? '•••••••• (inchangé si vide)' : 'EAA…'?>"></label>
    <label class="wa-chk"><input type="checkbox" name="wa_on" <?=Config::get('wa_on', '0') === '1' || !WhatsApp::token() ? 'checked' : ''?>> Afficher les messages WhatsApp dans l'administration</label>
    <div class="wa-row"><button class="btn btn-primary" name="wa_save" value="1">Vérifier et enregistrer</button>
      <?php if (WhatsApp::token() !== ''): ?><button class="btn btn-ghost" name="wa_off" value="1" formnovalidate>Déconnecter</button><?php endif; ?></div>
    <?php if (Config::get('wa_display')): ?><p class="wa-sub">Numéro relié : <b><?=Helpers::e(Config::get('wa_display'))?></b></p><?php endif; ?>
  </form>
  <?php if (!Meta::appReady()): ?><p class="wa-warn">L'appli Meta n'est pas encore enregistrée (Réseaux sociaux › Connexion) : sans elle, le site ne peut pas vérifier que les messages viennent bien de WhatsApp.</p><?php endif; ?>
</div>
<?php else: ?>
<div class="wa" id="wa" data-base="<?=Helpers::e(u('/admin/whatsapp'))?>" data-csrf="<?=Helpers::e(Auth::csrfToken())?>">
  <div class="wa-list" id="wa-list"><div class="wa-skel"></div><div class="wa-skel"></div></div>
  <div class="wa-thread" id="wa-thread"><p class="wa-pick">Choisissez une conversation.<br><small><?=Helpers::e(Config::get('wa_display', ''))?></small></p></div>
</div>
<script>
(function(){
  var app=document.getElementById('wa'),base=app.dataset.base,cur=null,lastId=0,poll=0;
  var esc=function(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})};
  function q(k,v){return base+(base.indexOf('?')<0?'?':'&')+k+'='+encodeURIComponent(v)}
  var list=document.getElementById('wa-list'),th=document.getElementById('wa-thread');
  function loadList(){return fetch(q('convs',1)).then(function(r){return r.json()}).then(function(j){
    list.innerHTML=j.items.length?j.items.map(function(c){return '<button type="button" class="wa-c'+(c.unread?' new':'')+(cur===c.wa?' on':'')+'" data-wa="'+esc(c.wa)+'" data-n="'+esc(c.name)+'"><span class="wa-av">'+esc(c.name.replace('+','').charAt(0).toUpperCase())+'</span><span class="wa-cb"><b>'+esc(c.name)+(c.unread?'<i>'+c.unread+'</i>':'')+'</b><span>'+esc(c.last)+'</span><small>'+esc(c.date)+'</small></span></button>'}).join(''):'<p class="wa-pick">Aucun message pour l\'instant.</p>';
    list.querySelectorAll('[data-wa]').forEach(function(b){b.onclick=function(){open(b.dataset.wa,b.dataset.n)}});
  })}
  function bubble(m){var md=m.media?(m.img?'<a href="'+esc(q('media',m.media))+'" target="_blank" rel="noopener"><img src="'+esc(q('media',m.media))+'" alt="" loading="lazy"></a>':'<a class="wa-file" href="'+esc(q('media',m.media))+'">Ouvrir le fichier ('+esc(m.type)+')</a>'):'';
    return '<div class="wa-m'+(m.me?' me':'')+'">'+md+(m.text?'<span>'+esc(m.text)+'</span>':'')+'<small>'+esc(m.time)+(m.me&&m.status?' · '+({sent:'envoyé',delivered:'distribué',read:'lu',failed:'échec'}[m.status]||esc(m.status)):'')+'</small></div>'}
  function open(wa,name){cur=wa;lastId=0;app.classList.add('reading');
    th.innerHTML='<div class="wa-head"><button type="button" class="wa-back">Retour</button><b>'+esc(name)+'</b><small>+'+esc(wa)+'</small></div><div class="wa-msgs"></div><form class="wa-reply"><textarea rows="2" maxlength="4000" placeholder="Votre réponse…"></textarea><button class="btn btn-primary">Envoyer</button></form><p class="wa-err" hidden></p>';
    th.querySelector('.wa-back').onclick=function(){app.classList.remove('reading');cur=null;loadList()};
    var f=th.querySelector('form');
    f.onsubmit=function(e){e.preventDefault();var t=f.querySelector('textarea');if(!t.value.trim())return;var fd=new FormData();fd.append('csrf_token',app.dataset.csrf);fd.append('wa_send',1);fd.append('wa',wa);fd.append('text',t.value);
      var b=f.querySelector('button');b.disabled=true;
      fetch(base,{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json()}).then(function(j){b.disabled=false;var er=th.querySelector('.wa-err');
        if(j.ok){t.value='';er.hidden=true;more()}else{er.textContent=j.error;er.hidden=false}})};
    more().then(loadList);
  }
  function more(){var w=cur;return fetch(q('thread',w)+'&since='+lastId).then(function(r){return r.json()}).then(function(j){if(w!==cur)return;var box=th.querySelector('.wa-msgs');
    j.items.forEach(function(m){box.insertAdjacentHTML('beforeend',bubble(m));lastId=Math.max(lastId,m.id)});
    if(j.items.length)box.scrollTop=box.scrollHeight;
    var f=th.querySelector('form');f.hidden=!j.can;var er=th.querySelector('.wa-err');if(!j.can){er.textContent='Plus de 24 h depuis le dernier message de cette personne : WhatsApp ne permet de lui répondre que si elle vous réécrit (ou depuis le téléphone).';er.hidden=false}})}
  loadList();
  poll=setInterval(function(){if(document.hidden)return;if(cur)more();loadList()},15000);
})();
</script>
<?php endif; ?>
<style>
.wa-card{background:#fff;border:1px solid #e5e9f0;border-radius:18px;padding:1.3rem;max-width:860px}
.wa-card h2{font-size:1.15rem;margin:0 0 .4rem}.wa-opt{font-size:.7rem;font-weight:800;background:#f1f5f9;color:#475569;border-radius:999px;padding:.15rem .5rem;vertical-align:middle;text-transform:uppercase}
.wa-sub{color:#64748b;font-size:.9rem}
.wa-warn{background:#fffbeb;border:1px solid #fde68a;border-radius:12px;padding:.8rem 1rem;font-size:.88rem;color:#78350f;margin:.8rem 0}
.wa-steps{padding-left:1.2rem;line-height:1.6;font-size:.92rem}.wa-steps li{margin-bottom:.5rem}
.wa-steps code{background:#f1f5f9;border-radius:6px;padding:.1rem .4rem;font-size:.82rem;word-break:break-all;cursor:copy}
.wa-form{display:grid;gap:.7rem;margin-top:1rem}.wa-form label{display:flex;flex-direction:column;gap:.3rem;font-size:.82rem;font-weight:700;color:#475569;text-transform:none;letter-spacing:normal}
.wa-form input:not([type=checkbox]){font:inherit;font-weight:400;padding:.6rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px}
.wa-chk{flex-direction:row!important;align-items:center;font-weight:600!important}.wa-row{display:flex;gap:.6rem;flex-wrap:wrap}
.wa{background:#fff;border:1px solid #e5e9f0;border-radius:18px;display:grid;grid-template-columns:320px 1fr;height:calc(100dvh - 200px);min-height:480px;overflow:hidden}
.wa-list{border-right:1px solid #eef1f6;overflow-y:auto}
.wa-c{display:flex;gap:.6rem;width:100%;border:0;border-bottom:1px solid #f1f5f9;background:none;padding:.75rem .9rem;text-align:left;font:inherit;cursor:pointer}
.wa-c:hover{background:#f8fafc}.wa-c.on{background:#f0fdf4}
.wa-av{width:40px;height:40px;border-radius:50%;background:#dcfce7;color:#166534;font-weight:800;display:grid;place-items:center;flex:none}
.wa-cb{flex:1;min-width:0;display:flex;flex-direction:column}.wa-cb b{display:flex;justify-content:space-between;font-weight:600}.wa-cb b i{font-style:normal;font-size:.7rem;background:#16a34a;color:#fff;border-radius:999px;padding:.05rem .45rem}
.wa-cb span{font-size:.85rem;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.wa-cb small{font-size:.72rem;color:#94a3b8}
.wa-c.new .wa-cb span{color:#0f172a;font-weight:700}
.wa-thread{display:flex;flex-direction:column;min-height:0;background:#f7f5f0}
.wa-head{display:flex;gap:.6rem;align-items:baseline;padding:.8rem 1rem;background:#fff;border-bottom:1px solid #eef1f6}.wa-head small{color:#94a3b8}
.wa-back{display:none;border:1.5px solid #e2e8f0;background:#fff;border-radius:10px;padding:.35rem .7rem;font:inherit;font-weight:600;cursor:pointer}
.wa-msgs{flex:1;overflow-y:auto;padding:1rem;display:flex;flex-direction:column;gap:.45rem}
.wa-m{max-width:75%;background:#fff;border-radius:12px 12px 12px 4px;padding:.5rem .7rem;box-shadow:0 1px 1px rgba(0,0,0,.06);display:flex;flex-direction:column;gap:.25rem;white-space:pre-wrap;word-wrap:break-word}
.wa-m.me{align-self:flex-end;background:#dcf8c6;border-radius:12px 12px 4px 12px}
.wa-m img{max-width:240px;max-height:240px;border-radius:8px;display:block}.wa-m small{font-size:.7rem;color:#64748b;align-self:flex-end}
.wa-file{font-weight:700;color:#166534}
.wa-reply{display:flex;gap:.5rem;padding:.7rem;background:#fff;border-top:1px solid #eef1f6}.wa-reply textarea{flex:1;font:inherit;padding:.55rem .7rem;border:1.5px solid #e2e8f0;border-radius:12px;resize:none}
.wa-err{color:#92400e;background:#fffbeb;margin:0;padding:.6rem 1rem;font-size:.85rem}
.wa-pick{color:#94a3b8;text-align:center;padding:2rem 1rem}
.wa-skel{height:60px;margin:.5rem;border-radius:12px;background:#f1f5f9}
@media (max-width:820px){.wa{grid-template-columns:1fr;height:calc(100dvh - 170px)}.wa-thread{display:none}.wa.reading .wa-list{display:none}.wa.reading .wa-thread{display:flex}.wa-back{display:inline-block}}
</style>
<script>document.querySelectorAll('.ess-copy').forEach(function(c){c.addEventListener('click',function(){navigator.clipboard&&navigator.clipboard.writeText(c.textContent)})});</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
