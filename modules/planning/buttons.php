<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Planning « simple » : un gros bouton par date, rangés par catégorie, avec un petit calendrier facultatif.
 * Les boutons mènent à la réservation habituelle (validation auto/manuelle, liste d'attente… inchangées).
 */
$btnDays = max(7, min(120, (int)Config::get('planning_btn_days', 60)));
$withMini = Config::get('planning_mini_cal', '1') === '1';
$upcoming = Database::all(
    "SELECT s.*, u.firstname AS coach_firstname, u.lastname AS coach_lastname,
       (SELECT COUNT(*) FROM cc_planning_bookings b WHERE b.slot_id=s.id AND b.status='confirmed') AS taken
     FROM cc_planning_slots s LEFT JOIN cc_users u ON s.coach_id = u.id
     WHERE s.published = 1 AND s.date_end >= NOW() AND s.date_start <= ? $membersOnlyClause
     ORDER BY s.date_start ASC LIMIT 300",
    [date('Y-m-d 23:59:59', strtotime("+$btnDays days"))]
);
$mine = [];
if (Auth::id() && $upcoming) {
    $ids = implode(',', array_map(fn($s) => (int)$s['id'], $upcoming));
    foreach (Database::all("SELECT slot_id, status, is_waitlist FROM cc_planning_bookings WHERE user_id=? AND slot_id IN ($ids) AND status<>'cancelled'", [Auth::id()]) as $b) $mine[(int)$b['slot_id']] = $b;
}
$waitOn = (int)Config::get('booking_waitlist', 0) === 1;

// Texte des boutons par catégorie
$btnText = function (string $slug) use ($planningTypes): string {
    $t = trim((string)($planningTypes[$slug]['button_text'] ?? ''));
    if ($t !== '') return $t;
    return ['open' => "S'inscrire au roulage", 'training' => 'Réserver un cours de pilotage', 'competition' => "S'inscrire à la compétition", 'event' => 'Participer'][$slug] ?? "S'inscrire";
};
$jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
$mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$mCourt = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
$hh = fn(string $dt) => (int)date('H', strtotime($dt)) . 'h' . (date('i', strtotime($dt)) !== '00' ? date('i', strtotime($dt)) : '');

// Rangement par catégorie (dans l'ordre des types)
$groups = [];
foreach ($upcoming as $s) $groups[$s['type']][] = $s;
uksort($groups, fn($a, $b) => array_search($a, array_keys($planningTypes)) <=> array_search($b, array_keys($planningTypes)));
$days = [];
foreach ($upcoming as $s) $days[substr($s['date_start'], 0, 10)][$s['type']] = $planningTypes[$s['type']]['color'] ?? '#94a3b8';
?>
<div class="pb-wrap<?=$withMini && $upcoming ? ' with-mini' : ''?>">
  <div class="pb-main">
    <?php if (count($groups) > 1): ?>
    <div class="pb-chips" role="group" aria-label="Catégories">
      <button type="button" class="on" data-cat="">Tout</button>
      <?php foreach ($groups as $slug => $_): $pt = $planningTypes[$slug] ?? ['label' => $slug, 'color' => '#94a3b8']; ?>
      <button type="button" data-cat="<?=Helpers::e($slug)?>"><i style="background:<?=Helpers::e($pt['color'])?>"></i><?=Helpers::e($pt['label'])?></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="pb-filter" id="pb-filter" hidden><span></span><button type="button" id="pb-all">Voir toutes les dates</button></div>

    <?php if (!$upcoming): ?>
    <div class="pb-empty"><?=Theme::icon('calendar', 30)?><p>Pas de date prévue pour le moment.</p><small>Revenez bientôt : les prochaines dates apparaîtront ici.</small></div>
    <?php endif; ?>

    <?php foreach ($groups as $slug => $list): $pt = $planningTypes[$slug] ?? ['label' => $slug, 'color' => '#94a3b8']; ?>
    <section class="pb-cat" data-cat="<?=Helpers::e($slug)?>" style="--pb-c:<?=Helpers::e($pt['color'])?>">
      <h2 class="pb-h"><i></i><?=Helpers::e($pt['label'])?><small><?=count($list)?> date<?=count($list) > 1 ? 's' : ''?></small></h2>
      <div class="pb-grid">
      <?php foreach ($list as $s):
        $ts = strtotime($s['date_start']); $te = strtotime($s['date_end']);
        $dayTxt = $jours[(int)date('w', $ts)] . ' ' . (int)date('j', $ts) . ' ' . $mois[(int)date('n', $ts) - 1];
        $timeTxt = 'de ' . $hh($s['date_start']) . ' à ' . $hh($s['date_end']);
        $max = (int)$s['max_participants']; $left = $max ? max(0, $max - (int)$s['taken']) : null;
        $full = $max && $left === 0;
        $b = $mine[(int)$s['id']] ?? null;
        $guestBlocked = !$isLoggedIn && !empty($s['members_message']);
        $ext = $s['booking_form'] === 'external' && $s['external_url'] && preg_match('~^https?://~i', $s['external_url']);
        // ce que fait le bouton
        if ($b) { $state = ($b['status'] === 'pending' ? 'pending' : ((int)$b['is_waitlist'] || $b['status'] === 'waitlist' ? 'wait' : 'booked')); $href = ''; }
        elseif (!$s['require_booking']) { $state = 'free'; $href = ''; }
        elseif ($guestBlocked) { $state = 'members'; $href = u('/login?return=' . rawurlencode('/planning/reserver/' . $s['id'])); }
        elseif ($full && !$waitOn) { $state = 'full'; $href = ''; }
        else { $state = $full ? 'waitlist' : 'go'; $href = $ext ? $s['external_url'] : u('/planning/reserver/' . $s['id']); }
        $label = $state === 'free' ? (trim($s['title']) !== '' ? $s['title'] : $pt['label']) : $btnText($slug);
        $tag = $href ? 'a' : 'div';
      ?>
        <<?=$tag?> class="pb-btn st-<?=$state?>" data-day="<?=date('Y-m-d', $ts)?>"<?=$href ? ' href="' . Helpers::e($href) . '"' . ($ext ? ' target="_blank" rel="noopener"' : '') : ''?>>
          <span class="pb-date"><small><?=mb_substr($jours[(int)date('w', $ts)], 0, 3)?></small><b><?=date('j', $ts)?></b><small><?=$mCourt[(int)date('n', $ts) - 1]?></small></span>
          <span class="pb-txt">
            <b><?=Helpers::e($label)?></b>
            <span class="pb-when">le <?=$dayTxt?> <?=$timeTxt?></span>
            <span class="pb-meta">
              <?php if ($state !== 'free' && trim($s['title']) !== '' && mb_strtolower(trim($s['title'])) !== mb_strtolower((string)$pt['label'])): ?><span><?=Helpers::e($s['title'])?></span><?php endif; ?>
              <?php if (!empty($s['coach_firstname'])): ?><span><?=Theme::icon('user', 13)?> <?=Helpers::e($s['coach_firstname'] . ' ' . $s['coach_lastname'])?></span><?php endif; ?>
              <?php if ($max && !$full && $state === 'go'): ?><span class="<?=$left <= 3 ? 'pb-few' : ''?>"><?=$left?> place<?=$left > 1 ? 's' : ''?></span><?php endif; ?>
            </span>
          </span>
          <span class="pb-end">
            <?php if ($state === 'go'): ?><span class="pb-go"><?=Theme::icon('right', 20)?></span>
            <?php elseif ($state === 'booked'): ?><span class="pb-chip ok"><?=Theme::icon('check', 13)?> Inscrit</span>
            <?php elseif ($state === 'pending'): ?><span class="pb-chip wait">En attente</span>
            <?php elseif ($state === 'wait'): ?><span class="pb-chip wait">Liste d'attente</span>
            <?php elseif ($state === 'waitlist'): ?><span class="pb-chip wait">Complet · liste d'attente</span>
            <?php elseif ($state === 'full'): ?><span class="pb-chip off">Complet</span>
            <?php elseif ($state === 'members'): ?><span class="pb-chip mem"><?=Theme::icon('lock', 13)?> Membres</span>
            <?php elseif ($state === 'free'): ?><span class="pb-chip off"><?=$slug === 'maintenance' ? 'Fermé' : 'Sans inscription'?></span>
            <?php endif; ?>
          </span>
        </<?=$tag?>>
      <?php endforeach; ?>
      </div>
    </section>
    <?php endforeach; ?>
  </div>

  <?php if ($withMini && $upcoming): ?>
  <aside class="pb-mini" id="pb-mini" data-days="<?=Helpers::e(json_encode($days))?>" data-first="<?=Helpers::e(substr($upcoming[0]['date_start'], 0, 7))?>">
    <button type="button" class="pbm-open" onclick="this.parentNode.classList.toggle('open');this.lastChild.textContent=this.parentNode.classList.contains('open')?'Masquer le calendrier':'Choisir une date dans le calendrier'"><?=Theme::icon('calendar', 18)?><span>Choisir une date dans le calendrier</span></button>
    <div class="pbm-h"><button type="button" class="pbm-nav" data-d="-1" aria-label="Mois précédent"><?=Theme::icon('left', 16)?></button><b id="pbm-t"></b><button type="button" class="pbm-nav" data-d="1" aria-label="Mois suivant"><?=Theme::icon('right', 16)?></button></div>
    <div class="pbm-g" id="pbm-g"></div>
    <p class="pbm-help">Touchez une date pour ne voir qu'elle.</p>
  </aside>
  <?php endif; ?>
</div>

<style>
.pb-wrap{display:grid;grid-template-columns:1fr;gap:1.5rem;align-items:start;margin-top:.5rem}
.pb-wrap.with-mini{grid-template-columns:minmax(0,1fr) 290px}
.pb-main{min-width:0}
.pb-filter[hidden]{display:none !important}
.pb-chips{display:flex;gap:.4rem;flex-wrap:wrap;margin-bottom:1rem}
.pb-chips button{display:inline-flex;align-items:center;gap:.4rem;padding:.55rem 1rem;border-radius:999px;border:1.5px solid var(--color-border,#e2e8f0);background:#fff;font:600 .88rem inherit;color:#334155;cursor:pointer;transition:.15s}
.pb-chips button i{width:10px;height:10px;border-radius:50%}
.pb-chips button.on{background:#0f172a;border-color:#0f172a;color:#fff}
.pb-filter{display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;padding:.7rem 1rem;border-radius:12px;background:color-mix(in srgb,var(--color-primary) 8%,#fff);margin-bottom:1rem;font-weight:700;font-size:.9rem}
.pb-filter button{border:0;background:var(--color-primary);color:#fff;border-radius:999px;padding:.45rem .9rem;font:700 .8rem inherit;cursor:pointer}
.pb-cat{margin-bottom:1.75rem}.pb-cat[hidden]{display:none}
.pb-h{display:flex;align-items:center;gap:.6rem;font-size:1.25rem;margin:0 0 .75rem}
.pb-h i{width:14px;height:14px;border-radius:4px;background:var(--pb-c)}
.pb-h small{font-size:.8rem;font-weight:600;color:var(--color-muted,#64748b)}
.pb-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:.7rem}
.pb-btn{display:flex;align-items:center;gap:.9rem;padding:.85rem 1rem .85rem .85rem;background:#fff;border:1.5px solid var(--color-border,#e2e8f0);border-left:5px solid var(--pb-c);border-radius:16px;color:inherit;text-decoration:none;transition:transform .15s,box-shadow .15s,border-color .15s;min-height:86px}
.pb-btn[hidden]{display:none}
a.pb-btn:hover{transform:translateY(-2px);box-shadow:0 12px 28px rgba(15,23,42,.1);text-decoration:none;border-color:color-mix(in srgb,var(--pb-c) 55%,#e2e8f0)}
a.pb-btn:active{transform:scale(.99)}
a.pb-btn:focus-visible{outline:3px solid var(--pb-c);outline-offset:2px}
.pb-date{flex:none;width:58px;border-radius:12px;background:color-mix(in srgb,var(--pb-c) 12%,#fff);color:#0f172a;display:flex;flex-direction:column;align-items:center;padding:.4rem 0;line-height:1.1}
.pb-date b{font-size:1.55rem;font-weight:900}.pb-date small{font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#475569}
.pb-txt{flex:1;min-width:0;display:flex;flex-direction:column;gap:.15rem}
.pb-txt>b{font-size:1.02rem;line-height:1.25;color:#0f172a}
.pb-when{font-size:.9rem;color:#334155}
.pb-meta{display:flex;flex-wrap:wrap;gap:.25rem .75rem;font-size:.78rem;color:#64748b}
.pb-meta span{display:inline-flex;align-items:center;gap:.25rem}
.pb-few{color:#c2410c;font-weight:700}
.pb-end{flex:none}
.pb-go{display:flex;width:40px;height:40px;border-radius:50%;align-items:center;justify-content:center;background:var(--pb-c);color:#fff;transition:transform .15s}
a.pb-btn:hover .pb-go{transform:translateX(3px)}
.pb-chip{display:inline-flex;align-items:center;gap:.25rem;font-size:.75rem;font-weight:800;padding:.35rem .65rem;border-radius:999px;white-space:nowrap}
.pb-chip.ok{background:#dcfce7;color:#15803d}.pb-chip.wait{background:#fef3c7;color:#a16207}.pb-chip.off{background:#f1f5f9;color:#64748b}.pb-chip.mem{background:#eef2ff;color:#4338ca}
.pb-btn.st-full,.pb-btn.st-free{opacity:.8}
.pb-btn.st-free .pb-txt>b{color:#475569;font-weight:700}
.pb-btn.st-booked{background:#f0fdf4}
.pb-empty{text-align:center;padding:3rem 1rem;color:var(--color-muted,#64748b);background:#fff;border:1px solid var(--color-border,#e2e8f0);border-radius:16px}
.pb-empty p{font-weight:700;color:#0f172a;margin:.5rem 0 .2rem}
.pb-mini{position:sticky;top:90px;background:#fff;border:1px solid var(--color-border,#e2e8f0);border-radius:18px;padding:1rem}
.pbm-h{display:flex;align-items:center;justify-content:space-between;margin-bottom:.6rem}
.pbm-h b{text-transform:capitalize;font-size:.95rem}
.pbm-nav{border:0;background:#f1f5f9;width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;cursor:pointer;color:#334155}
.pbm-nav:disabled{opacity:.35;cursor:default}
.pbm-g{display:grid;grid-template-columns:repeat(7,1fr);gap:3px;text-align:center}
.pbm-g span{font-size:.68rem;font-weight:700;color:#94a3b8;padding:.2rem 0}
.pbm-g button{position:relative;aspect-ratio:1;border:0;border-radius:10px;background:none;font:600 .85rem inherit;color:#cbd5e1;cursor:default;padding:0}
.pbm-g button.has{color:#0f172a;cursor:pointer;background:#f8fafc}
.pbm-g button.has:hover{background:color-mix(in srgb,var(--color-primary) 12%,#fff)}
.pbm-g button.today{box-shadow:inset 0 0 0 1.5px #0f172a}
.pbm-g button.sel{background:var(--color-primary);color:#fff}
.pbm-g button i{position:absolute;left:50%;bottom:4px;transform:translateX(-50%);display:flex;gap:2px}
.pbm-g button i em{width:5px;height:5px;border-radius:50%}
.pbm-g button.sel i em{background:#fff !important}
.pbm-help{font-size:.75rem;color:#94a3b8;margin:.6rem 0 0;text-align:center}
.pbm-open{display:none;width:100%;align-items:center;justify-content:center;gap:.5rem;border:0;background:none;font:700 .9rem inherit;color:#0f172a;cursor:pointer;padding:.25rem}
.pb-mini.open .pbm-open{margin-bottom:.5rem;color:var(--color-muted,#64748b);font-weight:600}
@media(max-width:900px){
  .pb-wrap.with-mini{grid-template-columns:minmax(0,1fr)}
  .pb-mini{position:static;order:-1;padding:.75rem}
  .pb-mini:not(.open) .pbm-h,.pb-mini:not(.open) .pbm-g,.pb-mini:not(.open) .pbm-help{display:none}
  .pbm-open{display:flex !important}
  .pbm-g button{aspect-ratio:auto;height:38px}
}
@media(max-width:560px){
  .pb-grid{grid-template-columns:1fr}
  .pb-btn{padding:.75rem .8rem .75rem .7rem;gap:.7rem}
  .pb-date{width:52px}.pb-date b{font-size:1.35rem}
  .pb-txt>b{font-size:.98rem}
  .pb-chips{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none;margin-left:-16px;margin-right:-16px;padding:0 16px}
  .pb-chips::-webkit-scrollbar{display:none}
  .pb-chips button{flex:none}
}
</style>
<script>
(function(){
  var cats=document.querySelectorAll('.pb-cat'), btns=document.querySelectorAll('.pb-btn'), filt=document.getElementById('pb-filter');
  var cat='', day='';
  var J=['dimanche','lundi','mardi','mercredi','jeudi','vendredi','samedi'], M=['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
  function apply(){
    cats.forEach(function(c){
      var any=false;
      c.querySelectorAll('.pb-btn').forEach(function(b){ var v=(!day||b.dataset.day===day); b.hidden=!v; if(v) any=true; });
      c.hidden=!any||(cat&&c.dataset.cat!==cat);
    });
    if(filt){ filt.hidden=!day; if(day){ var d=new Date(day+'T12:00:00'); filt.querySelector('span').textContent='Le '+J[d.getDay()]+' '+d.getDate()+' '+M[d.getMonth()]; } }
    if(mini) draw();
  }
  document.querySelectorAll('.pb-chips button').forEach(function(b){ b.onclick=function(){ cat=b.dataset.cat; document.querySelectorAll('.pb-chips button').forEach(function(x){x.classList.toggle('on',x===b);}); apply(); }; });
  var all=document.getElementById('pb-all'); if(all) all.onclick=function(){ day=''; apply(); };
  // petit calendrier
  var mini=document.getElementById('pb-mini'), g, t, days, cur, first, lastM;
  if(mini){
    days=JSON.parse(mini.dataset.days||'{}'); g=document.getElementById('pbm-g'); t=document.getElementById('pbm-t');
    var ks=Object.keys(days).sort(); first=ks[0].slice(0,7); lastM=ks[ks.length-1].slice(0,7); cur=first;
    mini.querySelectorAll('.pbm-nav').forEach(function(b){ b.onclick=function(){ var p=cur.split('-'), d=new Date(+p[0], +p[1]-1+(+b.dataset.d), 1); cur=d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2); draw(); }; });
    g.addEventListener('click',function(e){ var b=e.target.closest('button.has'); if(!b) return; day=(day===b.dataset.d)?'':b.dataset.d; apply(); var m=document.querySelector('.pb-main'); if(m&&innerWidth<900) m.scrollIntoView({behavior:'smooth',block:'start'}); });
  }
  function draw(){
    var p=cur.split('-'), y=+p[0], m=+p[1]-1, d1=new Date(y,m,1), n=new Date(y,m+1,0).getDate(), off=(d1.getDay()+6)%7, tod=new Date(), ts=tod.getFullYear()+'-'+('0'+(tod.getMonth()+1)).slice(-2)+'-'+('0'+tod.getDate()).slice(-2);
    t.textContent=M[m]+' '+y;
    var h=['L','M','M','J','V','S','D'].map(function(x){return '<span>'+x+'</span>';}).join('');
    for(var i=0;i<off;i++) h+='<span></span>';
    for(var d=1;d<=n;d++){
      var k=y+'-'+('0'+(m+1)).slice(-2)+'-'+('0'+d).slice(-2), has=days[k];
      var visible=has&&(!cat||has[cat]);
      h+='<button type="button" data-d="'+k+'" class="'+(visible?'has':'')+(k===ts?' today':'')+(k===day?' sel':'')+'"'+(visible?' aria-label="Voir le '+d+' '+M[m]+'"':' tabindex="-1" aria-hidden="true"')+'>'+d+(visible?'<i>'+Object.keys(has).filter(function(c){return !cat||c===cat;}).slice(0,3).map(function(c){return '<em style="background:'+has[c]+'"></em>';}).join('')+'</i>':'')+'</button>';
    }
    g.innerHTML=h;
    mini.querySelector('[data-d="-1"]').disabled=cur<=first; mini.querySelector('[data-d="1"]').disabled=cur>=lastM;
  }
  if(mini) draw();
})();
</script>
