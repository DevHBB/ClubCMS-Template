<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Espace membre : membres du club, messages (privés + discussion du club), notifications
 * Inclus par modules/members/controller.php ($user, $action, $param disponibles)
 */
$me = (int)$user['id'];
$cfg404 = function () { http_response_code(404); include CC_ROOT . '/templates/404.php'; exit; };

// ── Notifications ────────────────────────────────────────────
if ($action === 'notifications') {
    // Notifications sur l'appareil : abonnement / désabonnement (appelé par le bouton)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['push_sub']) || isset($_POST['push_unsub']) || isset($_POST['push_prefs']) || isset($_POST['push_test_now']) || isset($_POST['push_remove']))) {
        $r = ['ok' => false];
        try {
            if (isset($_POST['push_test_now'])) {
                // Test immédiat sur ses appareils (2 par minute au plus)
                if (Security::tooManyAttempts('push_test', (string)$me, 6, 5)) Helpers::json(['ok' => false, 'error' => 'Patientez un peu avant un nouveau test.']);
                Security::recordAttempt('push_test', (string)$me);
                $r = ['ok' => true, 'results' => Push::testNow($me)];
            }
            elseif (isset($_POST['push_remove'])) { Push::ensureTable(); Database::run("DELETE FROM cc_push_subs WHERE id=? AND user_id=?", [(int)$_POST['push_remove'], $me]); $r['ok'] = true; }
            elseif (isset($_POST['push_prefs'])) {
                // Ses propres choix ; le super administrateur peut régler ceux d'un responsable (Administration › Notifications)
                $who = (int)($_POST['push_uid'] ?? $me);
                if ($who !== $me && !Auth::isSuperAdmin()) Helpers::json(['ok' => false, 'error' => 'Accès refusé'], 403);
                $in = json_decode((string)$_POST['push_prefs'], true) ?: [];
                if (isset($in['staff']) && $who === $me && !Perm::anyAccess()) unset($in['staff']);
                Push::setPrefs($who, $in); $r['ok'] = true;
            }
            elseif (isset($_POST['push_unsub'])) { Push::unsubscribe($me, (string)$_POST['push_unsub']); $r['ok'] = true; }
            else {
                $s = json_decode((string)$_POST['push_sub'], true) ?: [];
                $r['ok'] = Push::subscribe($me, (string)($s['endpoint'] ?? ''), (string)($s['keys']['p256dh'] ?? ''), (string)($s['keys']['auth'] ?? ''), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
                if ($r['ok'] && !empty($_POST['push_test'])) Push::toUser($me, (string)Config::get('club_name', 'Le club'), 'Les notifications sont activées sur cet appareil.', '/membre/notifications', 'test');
                if (!$r['ok']) $r['error'] = "Ce service de notification n'est pas accepté.";
            }
        } catch (Throwable $e) { $r['error'] = 'Erreur, réessayez.'; }
        Helpers::json($r);
    }
    $notifs = Community::notifications($me);
    Community::markNotificationsRead($me);
    ob_start(); ?>
<h2 class="page-heading">Notifications</h2>
<?=Push::widget('member')?>
<?php if (Push::available()): ?><details class="cm-pf"><summary>Mes appareils et test</summary><?=Push::devices($me, u('/membre/notifications'))?></details><details class="cm-pf"><summary>Choisir les notifications reçues</summary><?=Push::prefsForm($me, 'member', u('/membre/notifications'))?></details>
<style>.cm-pf{margin:-.5rem 0 1.25rem;border:1.5px solid #e2e8f0;border-radius:14px;padding:.8rem 1rem;background:#fff}.cm-pf summary{cursor:pointer;font-weight:700;font-size:.9rem;color:#0f172a}.cm-pf[open] summary{margin-bottom:.75rem}</style><?php endif; ?>
<?php if (!$notifs): ?>
<div class="cm-empty"><span><?=Theme::icon('bell', 30)?></span><p>Rien de nouveau pour l'instant.</p><small>Vous verrez ici le suivi de vos commandes et les nouvelles du club.</small></div>
<?php else: ?>
<div class="cm-notifs">
  <?php foreach ($notifs as $n): $ic = ['order' => 'box', 'booking' => 'calendar', 'licence' => 'file', 'message' => 'chat'][$n['type']] ?? 'bell';
    $href = ($n['url'] && preg_match('~^/[a-zA-Z0-9/_\-?=&.]*$~', $n['url'])) ? u($n['url']) : ''; ?>
  <<?=$href ? 'a href="' . Helpers::e($href) . '"' : 'div'?> class="cm-notif<?=$n['read_at'] ? '' : ' new'?>">
    <span class="cm-nic"><?=Theme::icon($ic, 18)?></span>
    <span class="cm-nt"><?=Helpers::e($n['title'])?><small><?=Helpers::e(Helpers::timeAgo($n['created_at']))?></small></span>
    <?php if ($href): ?><?=Theme::icon('right', 16)?><?php endif; ?>
  </<?=$href ? 'a' : 'div'?>>
  <?php endforeach; ?>
</div>
<?php endif;
    $communityHtml = ob_get_clean() . Community_css();
    return;
}

if (!Community::enabled()) $cfg404();

// ── Échanges (JSON) ──────────────────────────────────────────
$api = $_GET['api'] ?? '';
if ($action === 'messages' && ($api !== '' || $_SERVER['REQUEST_METHOD'] === 'POST')) {
    @session_write_close();
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $do = (string)($_POST['do'] ?? '');
            if ($do === 'send') {
                $to = (string)($_POST['to'] ?? '');
                $body = (string)($_POST['body'] ?? '');
                $err = $to === 'club' ? Community::clubSend($me, $body) : (preg_match('/^g(\d+)$/', $to, $gm) ? Community::groupSend($me, (int)$gm[1], $body) : Community::send($me, (int)$to, $body));
                Helpers::json($err === '' ? ['ok' => true] : ['ok' => false, 'error' => $err], $err === '' ? 200 : 422);
            }
            if ($do === 'block') {
                $w = (int)($_POST['with'] ?? 0);
                if (!Database::scalar("SELECT 1 FROM cc_users WHERE id=?", [$w])) Helpers::json(['ok' => false], 404);
                Community::block($me, $w, !empty($_POST['on']));
                Helpers::json(['ok' => true]);
            }
            if ($do === 'del') Helpers::json(['ok' => Community::clubDelete($me, (int)($_POST['id'] ?? 0))]);
            if ($do === 'group_new') {
                $r = Community::groupCreate($me, (string)($_POST['name'] ?? ''), (array)($_POST['members'] ?? []));
                Helpers::json(isset($r['id']) ? ['ok' => true, 'id' => 'g' . $r['id']] : ['ok' => false, 'error' => $r['error']], isset($r['id']) ? 200 : 422);
            }
            $gid = (int)preg_replace('/\D/', '', (string)($_POST['group'] ?? ''));
            if ($do === 'group_rename') { $e = Community::groupRename($me, $gid, (string)($_POST['name'] ?? '')); Helpers::json(['ok' => $e === '', 'error' => $e]); }
            if ($do === 'group_add') { $e = Community::groupAdd($me, $gid, (array)($_POST['members'] ?? [])); Helpers::json(['ok' => $e === '', 'error' => $e]); }
            if ($do === 'group_leave') { Community::groupLeave($me, $gid); Helpers::json(['ok' => true]); }
            if ($do === 'report') {
                $k = (string)($_POST['kind'] ?? ''); $t = (string)($_POST['target'] ?? '');
                $e = Community::report($me, $k, (int)preg_replace('/\D/', '', $t), (string)($_POST['reason'] ?? ''));
                Helpers::json(['ok' => $e === '', 'error' => $e]);
            }
            Helpers::json(['ok' => false, 'error' => 'Action inconnue'], 400);
        }
        $since = max(0, (int)($_GET['since'] ?? 0));
        if ($api === 'threads') {
            $c = Community::counts($me);
            $all = array_merge(Community::threads($me), Community::groups($me));
            usort($all, fn($a, $b) => $b['ts'] <=> $a['ts']);
            Helpers::json(['ok' => true, 'items' => $all, 'club' => $c['club']]);
        }
        if ($api === 'thread') {
            $who = Community::contact($me, (int)($_GET['with'] ?? 0));
            if (!$who) Helpers::json(['ok' => false, 'error' => "Conversation indisponible."], 404);
            Helpers::json(['ok' => true, 'who' => $who] + Community::thread($me, (int)$who['id'], $since));
        }
        if ($api === 'club') Helpers::json(['ok' => true, 'mod' => Community::canModerate()] + Community::club($me, $since));
        if ($api === 'group') {
            $g = Community::groupInfo($me, (int)($_GET['id'] ?? 0));
            if (!$g) Helpers::json(['ok' => false, 'error' => 'Groupe introuvable.'], 404);
            Helpers::json(['ok' => true, 'group' => $g, 'items' => Community::groupMsgs($me, $g['id'], $since)]);
        }
        if ($api === 'people') {
            $d = Community::directory($me, (string)($_GET['q'] ?? ''), 0, 30);
            Helpers::json(['ok' => true, 'items' => array_values(array_filter($d['items'], fn($m) => $m['pm']))]);
        }
        Helpers::json(['ok' => false], 400);
    } catch (Throwable $e) {
        error_log('Messages membres : ' . $e->getMessage());
        Helpers::json(['ok' => false, 'error' => 'Une erreur est survenue, réessayez.'], 500);
    }
}

// ── Membres du club (annuaire) ───────────────────────────────
if ($action === 'annuaire' && ($_GET['api'] ?? '') === 'card') {
    @session_write_close();
    $c = Community::card($me, (int)($_GET['id'] ?? 0));
    Helpers::json($c ? ['ok' => true, 'card' => $c] : ['ok' => false], $c ? 200 : 404);
}
if ($action === 'annuaire') {
    $q = trim((string)($_GET['q'] ?? ''));
    $pg = max(0, (int)($_GET['p'] ?? 0));
    $dir = Community::directory($me, $q, $pg);
    $isPublic = (int)($user['public_profile'] ?? 1);
    $roleLbl = ['superadmin' => 'Bureau', 'admin' => 'Bureau', 'coach' => 'Coach', 'benevole' => 'Bénévole'];
    ob_start(); ?>
<div class="cm-head">
  <h2 class="page-heading">Membres du club <small><?=$dir['total']?></small></h2>
  <form class="cm-search" method="get" action="<?=Helpers::e(u('/membre/annuaire'))?>" role="search">
    <?php $rp = parse_url(u('/membre/annuaire')); parse_str($rp['query'] ?? '', $rq); foreach ($rq as $k => $v): ?><input type="hidden" name="<?=Helpers::e($k)?>" value="<?=Helpers::e($v)?>"><?php endforeach; ?>
    <?=Theme::icon('search', 16)?><input type="search" name="q" value="<?=Helpers::e($q)?>" placeholder="Rechercher un membre" aria-label="Rechercher un membre">
  </form>
</div>
<?php if (!$isPublic): ?>
<div class="cm-note"><?=Theme::icon('eye-off', 16)?> Votre profil est privé : les autres membres ne vous voient pas dans cette liste. <a href="<?=u('/membre/profil')?>">Le rendre public</a></div>
<?php endif; ?>
<?php if (!$dir['items']): ?>
<div class="cm-empty"><span><?=Theme::icon('users', 30)?></span><p><?=$q !== '' ? 'Aucun membre ne correspond à « ' . Helpers::e($q) . ' ».' : 'Aucun autre membre pour le moment.'?></p></div>
<?php else: ?>
<div class="cm-grid">
  <?php foreach ($dir['items'] as $m): ?>
  <<?=$m['pm'] ? 'a href="' . Helpers::e(u('/membre/messages/' . $m['id'])) . '"' : 'div tabindex="0"'?> class="cm-card<?=$m['pm'] ? '' : ' nopm'?>" data-card="<?=(int)$m['id']?>">
    <span class="cm-av cm-av-lg"><?=$m['av'] ? '<img src="' . Helpers::e($m['av']) . '" alt="" loading="lazy">' : Helpers::e($m['ini'])?></span>
    <b><?=Helpers::e($m['name'])?></b>
    <small><?=isset($roleLbl[$m['role']]) ? '<em>' . $roleLbl[$m['role']] . '</em> · ' : ''?>Membre depuis <?=Helpers::e($m['since'])?></small>
    <?php if ($m['pm']): ?><span class="cm-msg"><?=Theme::icon('chat', 15)?> Écrire</span><?php else: ?><span class="cm-nomsg">Ne reçoit pas de message</span><?php endif; ?>
  </<?=$m['pm'] ? 'a' : 'div'?>>
  <?php endforeach; ?>
</div>
<?php if ($dir['pages'] > 1): ?>
<div class="cm-pager">
  <?php if ($pg > 0): ?><a class="btn" href="<?=u('/membre/annuaire?p=' . ($pg - 1) . ($q !== '' ? '&q=' . rawurlencode($q) : ''))?>">Précédents</a><?php endif; ?>
  <span><?=$pg + 1?> / <?=$dir['pages']?></span>
  <?php if ($pg + 1 < $dir['pages']): ?><a class="btn" href="<?=u('/membre/annuaire?p=' . ($pg + 1) . ($q !== '' ? '&q=' . rawurlencode($q) : ''))?>">Suivants</a><?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
<div class="cm-pop" id="cm-pop" role="dialog" aria-live="polite" hidden></div>
<script>
(function(){
  var pop=document.getElementById('cm-pop'), cache={}, timer=null, curId=null, hov=matchMedia('(hover:hover) and (pointer:fine)').matches;
  var API=<?=json_encode(u('/membre/annuaire'))?>, MSG=<?=json_encode(u('/membre/messages/'))?>;
  function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
  function get(id){ if(cache[id]) return Promise.resolve(cache[id]); return fetch(API+(API.indexOf('?')<0?'?':'&')+'api=card&id='+id,{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){ if(j.ok) cache[id]=j.card; return j.ok?j.card:null; }); }
  function html(c){
    var a=c.av&&/^[\w\/.:\-?=&%]+$/.test(c.av)?'<img src="'+esc(c.av)+'" alt="">':esc(c.ini);
    return '<div class="cp-h"><span class="cm-av cm-av-lg">'+a+'</span><div><b>'+esc(c.name)+'</b><small>'+esc(c.roleLabel)+' · depuis '+esc(c.since)+'</small></div></div>'+
      (c.bio?'<p class="cp-bio">'+esc(c.bio)+'</p>':'')+
      (c.fields.length?'<dl class="cp-f">'+c.fields.map(function(f){return '<div><dt>'+esc(f.label)+'</dt><dd'+(f.color&&/^#[0-9a-fA-F]{6}$/.test(f.color)?' style="color:'+f.color+'"':'')+'>'+esc(f.value)+'</dd></div>';}).join('')+'</dl>':(!c.bio?'<p class="cp-none">Ce membre n\'a rien choisi de montrer.</p>':''))+
      (c.pm?'<a class="cp-btn" href="'+esc(MSG+c.id)+'">Écrire à '+esc(c.first)+'</a>':'')+(hov?'':'<button type="button" class="cp-x">Fermer</button>');
  }
  function place(card){
    if(!hov){ pop.classList.add('sheet'); return; }
    pop.classList.remove('sheet');
    var r=card.getBoundingClientRect(), w=pop.offsetWidth, h=pop.offsetHeight, x=r.right+10, y=r.top;
    if(x+w>innerWidth-10) x=r.left-w-10;
    if(x<10) x=Math.max(10,Math.min(innerWidth-w-10,r.left));
    if(y+h>innerHeight-10) y=Math.max(10,innerHeight-h-10);
    pop.style.left=x+'px'; pop.style.top=y+'px';
  }
  function show(card){
    var id=card.dataset.card; curId=id;
    get(id).then(function(c){ if(!c||curId!==id) return; pop.innerHTML=html(c); pop.hidden=false; place(card); var x=pop.querySelector('.cp-x'); if(x) x.onclick=hide; });
  }
  function hide(){ curId=null; pop.hidden=true; }
  document.querySelectorAll('[data-card]').forEach(function(card){
    if(hov){
      card.addEventListener('mouseenter',function(){ clearTimeout(timer); timer=setTimeout(function(){show(card);},220); });
      card.addEventListener('mouseleave',function(){ clearTimeout(timer); timer=setTimeout(function(){ if(!pop.matches(':hover')) hide(); },180); });
      card.addEventListener('focus',function(){ show(card); });
    } else {
      card.addEventListener('click',function(e){ e.preventDefault(); show(card); });
    }
  });
  pop.addEventListener('mouseleave',function(){ if(hov) hide(); });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape') hide(); });
  document.addEventListener('click',function(e){ if(!hov&&!pop.hidden&&!pop.contains(e.target)&&!e.target.closest('[data-card]')) hide(); });
  window.addEventListener('scroll',function(){ if(hov) hide(); },{passive:true});
})();
</script>
<?php
    $communityHtml = ob_get_clean() . Community_css();
    return;
}

// ── Messages ─────────────────────────────────────────────────
$open = $param === 'club' ? 'club' : (ctype_digit((string)$param) ? (int)$param : (preg_match('/^g\d+$/', (string)$param) ? (string)$param : ''));
if (is_int($open) && !Community::contact($me, $open)) $open = '';
if (is_string($open) && $open !== 'club' && $open !== '' && !Community::isGroupMember((int)substr($open, 1), $me)) $open = '';
ob_start(); ?>
<div class="cm-app<?=$open !== '' ? ' reading' : ''?>" id="cm-app" data-open="<?=Helpers::e((string)$open)?>" data-me="<?=$me?>">
  <aside class="cm-list">
    <div class="cm-lh"><h2>Messages</h2><div class="cm-lb"><a href="<?=u('/membre/annuaire')?>" class="cm-new"><?=Theme::icon('plus', 15)?> Écrire à un membre</a><button type="button" class="cm-new cm-new2" id="cm-newgroup"><?=Theme::icon('users', 15)?> Créer un groupe</button></div></div>
    <button type="button" class="cm-th cm-club" data-to="club">
      <span class="cm-av cm-av-club"><?=Theme::icon('users', 20)?></span>
      <span class="cm-tb"><b>Discussion du club</b><small>Tous les membres</small></span>
      <i class="cm-badge" hidden></i>
    </button>
    <div id="cm-threads"><div class="cm-skel"></div><div class="cm-skel"></div></div>
  </aside>
  <section class="cm-thread" id="cm-thread">
    <div class="cm-pick"><?=Theme::icon('chat', 34)?><p>Choisissez une conversation<br>ou écrivez à un membre du club.</p></div>
  </section>
</div>
<input type="hidden" id="cm-csrf" value="<?=Helpers::e(Auth::csrfToken())?>">
<script>window.CM_URL=<?=json_encode(u('/membre/messages'))?>;window.CM_BASE=<?=json_encode(u('/membre/messages/'))?>;window.CM_DIR=<?=json_encode(u('/membre/annuaire'))?>;</script>
<script src="<?=asset('assets/js/community.js')?>?v=<?=filemtime(CC_ROOT . '/assets/js/community.js')?>" defer></script>
<?php
$communityHtml = ob_get_clean() . Community_css();

/** Styles communs (une seule fois) */
function Community_css(): string
{
    return <<<'CSS'
<style>
.cm-empty{text-align:center;padding:3.5rem 1rem;color:var(--color-muted);background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md)}
.cm-empty span{display:inline-flex;width:64px;height:64px;border-radius:50%;align-items:center;justify-content:center;background:color-mix(in srgb,var(--color-primary) 10%,#fff);color:var(--color-primary);margin-bottom:.75rem}
.cm-empty p{font-weight:700;color:var(--color-text,#0f172a);margin:0 0 .25rem}.cm-empty small{font-size:.85rem}
.cm-notifs{display:flex;flex-direction:column;background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md);overflow:hidden}
.cm-notif{display:flex;align-items:center;gap:.85rem;padding:.9rem 1.1rem;border-bottom:1px solid var(--color-border);color:inherit;text-decoration:none;transition:background .15s}
.cm-notif:last-child{border-bottom:0}.cm-notif:hover{background:#f8fafc;text-decoration:none}
.cm-notif.new{background:color-mix(in srgb,var(--color-primary) 5%,#fff)}
.cm-notif.new .cm-nt{font-weight:700}
.cm-nic{flex:none;width:38px;height:38px;border-radius:50%;display:flex;align-items:center;justify-content:center;background:#f1f5f9;color:#475569}
.cm-notif.new .cm-nic{background:var(--color-primary);color:#fff}
.cm-nt{flex:1;min-width:0;font-size:.92rem}.cm-nt small{display:block;font-weight:400;color:var(--color-muted);font-size:.76rem;margin-top:.1rem}
.cm-notif>svg{color:#94a3b8;flex:none}
.cm-head{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-bottom:1rem}
.cm-head .page-heading{margin:0}.cm-head .page-heading small{font-size:.9rem;color:var(--color-muted);font-weight:600;margin-left:.3rem}
.cm-search{display:flex;align-items:center;gap:.5rem;background:#fff;border:1.5px solid var(--color-border);border-radius:999px;padding:.1rem .9rem;color:#94a3b8;min-width:min(280px,100%)}
.cm-search:focus-within{border-color:var(--color-primary)}
.cm-search input{border:0;outline:0;background:none;padding:.55rem 0;font:inherit;font-size:.9rem;flex:1;min-width:0;color:inherit}
.cm-note{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;font-size:.85rem;padding:.7rem 1rem;border-radius:var(--radius-sm);background:#fef3c7;color:#92400e;margin-bottom:1rem}
.cm-note a{font-weight:700;color:inherit}
.cm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:.85rem}
.cm-card{display:flex;flex-direction:column;align-items:center;text-align:center;gap:.25rem;padding:1.25rem .75rem 1rem;background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md);color:inherit;text-decoration:none;transition:transform .15s,box-shadow .15s,border-color .15s}
.cm-card:hover{transform:translateY(-3px);box-shadow:0 10px 24px rgba(15,23,42,.08);border-color:color-mix(in srgb,var(--color-primary) 40%,var(--color-border));text-decoration:none}
.cm-card b{font-size:.95rem;margin-top:.35rem;overflow:hidden;text-overflow:ellipsis;max-width:100%;white-space:nowrap}
.cm-card small{font-size:.75rem;color:var(--color-muted)}.cm-card em{font-style:normal;color:var(--color-primary);font-weight:700}
.cm-msg{display:inline-flex;align-items:center;gap:.3rem;margin-top:.6rem;font-size:.8rem;font-weight:700;color:var(--color-primary);padding:.35rem .8rem;border-radius:999px;background:color-mix(in srgb,var(--color-primary) 9%,#fff);transition:background .15s}
.cm-card:hover .cm-msg{background:var(--color-primary);color:#fff}
.cm-card.nopm:hover{transform:none;box-shadow:none;border-color:var(--color-border)}
.cm-nomsg{margin-top:.6rem;font-size:.75rem;color:var(--color-muted)}
.cm-pop{position:fixed;z-index:400;width:290px;background:#fff;color:#0f172a;border:1px solid var(--color-border);border-radius:18px;box-shadow:0 24px 60px rgba(15,23,42,.22);padding:1rem;display:flex;flex-direction:column;gap:.7rem;animation:cpIn .16s ease-out}
.cm-pop[hidden]{display:none}
.cm-pop.sheet{z-index:100000;left:0 !important;right:0;bottom:0;top:auto !important;width:auto;border-radius:20px 20px 0 0;padding:1.2rem 1.2rem calc(1rem + env(safe-area-inset-bottom));box-shadow:0 -20px 60px rgba(15,23,42,.3)}
@keyframes cpIn{from{opacity:0;transform:translateY(6px)}}
.cp-h{display:flex;align-items:center;gap:.8rem}.cp-h .cm-av-lg{width:60px;height:60px;font-size:1.1rem}
.cp-h b{display:block;font-size:1.02rem}.cp-h small{color:var(--color-muted);font-size:.8rem}
.cp-bio{margin:0;font-size:.9rem;line-height:1.45;background:#f8fafc;border-radius:12px;padding:.6rem .75rem}
.cp-f{margin:0;display:flex;flex-direction:column;gap:.35rem}
.cp-f div{display:flex;justify-content:space-between;gap:.75rem;font-size:.86rem;border-bottom:1px dashed #e2e8f0;padding-bottom:.3rem}
.cp-f dt{color:var(--color-muted)}.cp-f dd{margin:0;font-weight:700;text-align:right}
.cp-none{margin:0;font-size:.82rem;color:var(--color-muted)}
.cp-btn{display:flex;justify-content:center;padding:.65rem;border-radius:999px;background:var(--color-primary);color:#fff;font-weight:700;font-size:.9rem;text-decoration:none}
.cp-btn:hover{text-decoration:none;filter:brightness(1.07)}
.cp-x{border:0;background:#f1f5f9;border-radius:999px;padding:.6rem;font:700 .88rem inherit;color:#334155;cursor:pointer}
.cm-av{flex:none;width:42px;height:42px;border-radius:50%;background:var(--color-primary);color:#fff;font-weight:800;font-size:.85rem;display:flex;align-items:center;justify-content:center;overflow:hidden}
.cm-av img{width:100%;height:100%;object-fit:cover;display:block}
.cm-av-lg{width:72px;height:72px;font-size:1.3rem;box-shadow:0 0 0 3px #fff,0 0 0 5px color-mix(in srgb,var(--color-primary) 25%,transparent)}
.cm-av-club{background:#0f172a}
.cm-pager{display:flex;align-items:center;justify-content:center;gap:1rem;margin-top:1.25rem;font-size:.85rem;color:var(--color-muted)}
.cm-pager .btn{border:1.5px solid var(--color-border);background:#fff;color:inherit}
/* Messagerie */
.cm-app{display:grid;grid-template-columns:300px 1fr;height:min(720px,calc(100dvh - 140px));min-height:460px;background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md);overflow:hidden}
.cm-list{display:flex;flex-direction:column;border-right:1px solid var(--color-border);min-height:0}
.cm-lh{padding:1rem 1rem .6rem;display:flex;flex-direction:column;gap:.55rem}
.cm-lh h2{margin:0;font-size:1.15rem}
.cm-new{display:inline-flex;align-items:center;justify-content:center;gap:.35rem;padding:.5rem .8rem;border-radius:999px;background:var(--color-primary);color:#fff;font-size:.82rem;font-weight:700;text-decoration:none}
.cm-new:hover{text-decoration:none;filter:brightness(1.08)}
.cm-lb{display:flex;flex-direction:column;gap:.4rem}.cm-lb .cm-new{flex:1;border:0;cursor:pointer;font-family:inherit}
.cm-new2{background:#0f172a}
.cm-av-grp{background:#475569}
.cm-sys{align-self:center;font-size:.75rem;color:#64748b;background:#eef2f7;border-radius:999px;padding:.25rem .75rem;margin:.35rem 0;text-align:center;max-width:90%}
.cm-hacts{display:flex;gap:.15rem;flex-wrap:wrap;justify-content:flex-end}
.cm-dlg-ov{position:fixed;inset:0;z-index:500;background:rgba(15,23,42,.5);display:flex;align-items:center;justify-content:center;padding:16px}
.cm-dlg{background:#fff;border-radius:18px;width:100%;max-width:440px;max-height:calc(100dvh - 32px);display:flex;flex-direction:column;box-shadow:0 30px 80px rgba(0,0,0,.3);color:#0f172a}
.cm-dlg h3{margin:0;padding:1rem 1.1rem .5rem;font-size:1.1rem}
.cm-dlg-b{padding:.25rem 1.1rem .9rem;overflow-y:auto;display:flex;flex-direction:column;gap:.7rem}
.cm-dlg-b label{display:flex;flex-direction:column;gap:.3rem;font-size:.82rem;font-weight:600;color:#475569}
.cm-dlg-b input[type=text],.cm-dlg-b input[type=search],.cm-dlg-b textarea{font:inherit;font-size:.95rem;border:1.5px solid #e2e8f0;border-radius:10px;padding:.6rem .75rem;outline:0;color:#0f172a}
.cm-dlg-b input:focus,.cm-dlg-b textarea:focus{border-color:var(--color-primary)}
.cm-dlg-f{display:flex;justify-content:flex-end;gap:.5rem;padding:.75rem 1.1rem;border-top:1px solid #e2e8f0}
.cm-dlg-f button{border:0;border-radius:999px;padding:.6rem 1.1rem;font:700 .88rem inherit;cursor:pointer}
.cm-dlg-f .ok{background:var(--color-primary);color:#fff}.cm-dlg-f .no{background:#f1f5f9;color:#334155}
.cm-pick-list{display:flex;flex-direction:column;gap:.2rem;max-height:260px;overflow-y:auto}
.cm-pick-list label{flex-direction:row;align-items:center;gap:.6rem;padding:.4rem .5rem;border-radius:10px;cursor:pointer;color:#0f172a;font-weight:600}
.cm-pick-list label:hover{background:#f8fafc}
.cm-pick-list input{width:18px;height:18px;accent-color:var(--color-primary)}
.cm-pick-list .cm-av{width:32px;height:32px;font-size:.7rem}
.cm-chosen{font-size:.8rem;color:#64748b}
.cm-people{display:flex;flex-direction:column;gap:.35rem}
.cm-people div{display:flex;align-items:center;gap:.55rem;font-size:.9rem;font-weight:600}
.cm-people .cm-av{width:30px;height:30px;font-size:.68rem}
.cm-dlg-note{font-size:.8rem;color:#64748b;margin:0}
#cm-threads{overflow-y:auto;flex:1;min-height:0}
.cm-th{display:flex;align-items:center;gap:.7rem;width:100%;padding:.7rem 1rem;border:0;background:none;text-align:left;cursor:pointer;font:inherit;color:inherit;border-left:3px solid transparent;transition:background .15s}
.cm-th:hover{background:#f8fafc}.cm-th.on{background:color-mix(in srgb,var(--color-primary) 7%,#fff);border-left-color:var(--color-primary)}
.cm-club{border-bottom:1px solid var(--color-border)}
.cm-tb{flex:1;min-width:0;display:flex;flex-direction:column}
.cm-tb b{font-size:.9rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.cm-tb small{font-size:.78rem;color:var(--color-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.cm-th.unread .cm-tb b,.cm-th.unread .cm-tb small{color:var(--color-text,#0f172a);font-weight:700}
.cm-tm{font-size:.7rem;color:#94a3b8;flex:none;align-self:flex-start;margin-top:.2rem}
.cm-badge{flex:none;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:var(--color-primary);color:#fff;font-size:.7rem;font-weight:800;font-style:normal;display:inline-flex;align-items:center;justify-content:center}
.cm-badge[hidden]{display:none}
.cm-thread{display:flex;flex-direction:column;min-width:0;min-height:0;background:#f8fafc}
.cm-pick{margin:auto;text-align:center;color:#94a3b8;font-size:.9rem}.cm-pick p{margin:.5rem 0 0}
.cm-hd{display:flex;align-items:center;gap:.7rem;padding:.75rem 1rem;background:#fff;border-bottom:1px solid var(--color-border)}
.cm-hd b{display:block;font-size:.95rem}.cm-hd small{font-size:.75rem;color:var(--color-muted)}
.cm-hd .cm-sp{flex:1;min-width:0}
.cm-back{display:none;border:0;background:#f1f5f9;border-radius:50%;width:34px;height:34px;align-items:center;justify-content:center;cursor:pointer;color:inherit;flex:none}
.cm-more{border:0;background:none;color:var(--color-muted);font:600 .78rem inherit;cursor:pointer;padding:.4rem .6rem;border-radius:999px}
.cm-more:hover{background:#f1f5f9;color:#dc2626}
.cm-msgs{flex:1;overflow-y:auto;padding:1rem;display:flex;flex-direction:column;gap:.15rem;min-height:0}
.cm-day{align-self:center;font-size:.7rem;font-weight:700;color:#94a3b8;margin:.75rem 0 .35rem;text-transform:uppercase;letter-spacing:.05em}
.cm-m{display:flex;gap:.5rem;align-items:flex-end;max-width:min(78%,560px)}
.cm-m.me{align-self:flex-end;flex-direction:row-reverse}
.cm-m .cm-av{width:28px;height:28px;font-size:.65rem}
.cm-m.cont .cm-av{visibility:hidden}
.cm-b{background:#fff;border:1px solid var(--color-border);border-radius:16px 16px 16px 4px;padding:.5rem .8rem;font-size:.9rem;line-height:1.45;white-space:pre-wrap;overflow-wrap:anywhere;position:relative}
.cm-m.me .cm-b{background:var(--color-primary);border-color:var(--color-primary);color:#fff;border-radius:16px 16px 4px 16px}
.cm-b .cm-who{display:block;font-size:.72rem;font-weight:800;color:var(--color-primary);margin-bottom:.1rem}
.cm-b time{display:block;font-size:.66rem;opacity:.6;margin-top:.15rem;text-align:right}
.cm-x{position:absolute;top:-8px;right:-8px;width:22px;height:22px;border-radius:50%;border:1px solid var(--color-border);background:#fff;color:#dc2626;display:none;align-items:center;justify-content:center;cursor:pointer;padding:0}
.cm-m:hover .cm-x,.cm-m:focus-within .cm-x{display:flex}
.cm-seen{align-self:flex-end;font-size:.7rem;color:#94a3b8;margin:.1rem .2rem 0}
.cm-form{display:flex;gap:.5rem;align-items:flex-end;padding:.7rem;background:#fff;border-top:1px solid var(--color-border)}
.cm-form textarea{flex:1;resize:none;border:1.5px solid var(--color-border);border-radius:20px;padding:.6rem .95rem;font:inherit;font-size:.92rem;max-height:140px;min-height:42px;line-height:1.4;outline:0;background:#fff;color:inherit}
.cm-form textarea:focus{border-color:var(--color-primary)}
.cm-send{flex:none;width:42px;height:42px;border-radius:50%;border:0;background:var(--color-primary);color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;transition:transform .15s}
.cm-send:hover{transform:scale(1.06)}.cm-send:disabled{opacity:.5;transform:none}
.cm-stop{padding:.9rem;text-align:center;font-size:.85rem;color:var(--color-muted);background:#fff;border-top:1px solid var(--color-border)}
.cm-err{color:#dc2626;font-size:.8rem;padding:0 .8rem .5rem;background:#fff}
.cm-skel{height:54px;margin:.4rem 1rem;border-radius:10px;background:linear-gradient(90deg,#f1f5f9,#e9eef5,#f1f5f9);background-size:200% 100%;animation:cmSk 1.2s infinite}
@keyframes cmSk{to{background-position:-200% 0}}
@media(max-width:760px){
  .cm-app{grid-template-columns:1fr;height:calc(100dvh - 175px);min-height:380px}
  .cm-app .cm-thread{display:none}.cm-app.reading .cm-list{display:none}.cm-app.reading .cm-thread{display:flex}
  .cm-back{display:flex}
  .cm-m{max-width:88%}
}
</style>
CSS;
}
