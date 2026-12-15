<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Agenda du planning (admin) : la semaine en un coup d'œil, ajout en un clic, glisser-déposer, copie de semaine.
 */
$agTypesList = [];
try { $agTypesList = Database::all("SELECT slug, label, color FROM cc_planning_types ORDER BY sort_order, id"); } catch (Throwable $e) {}
$agCoaches = Database::all("SELECT id, firstname, lastname FROM cc_users WHERE role IN ('coach','admin','superadmin') AND status='active' ORDER BY firstname");
$agMode = Config::get('booking_mode', 'auto') === 'manual' ? 'manual' : 'auto';
$agWeek = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['week'] ?? '')) ? date('Y-m-d', strtotime('monday this week', strtotime($_GET['week']))) : date('Y-m-d', strtotime('monday this week'));
?>
<div class="ag" id="ag" data-week="<?=$agWeek?>">
  <div class="ag-bar">
    <div class="ag-nav">
      <button type="button" class="ag-ic" data-go="-7" aria-label="Semaine précédente"><?=Theme::icon('left', 18)?></button>
      <button type="button" class="ag-today" data-go="0">Cette semaine</button>
      <button type="button" class="ag-ic" data-go="7" aria-label="Semaine suivante"><?=Theme::icon('right', 18)?></button>
      <b class="ag-title" id="ag-title"></b>
    </div>
    <div class="ag-acts">
      <button type="button" class="btn btn-ghost btn-sm" id="ag-copy"><?=Theme::icon('refresh', 15)?> Copier cette semaine</button>
      <button type="button" class="btn btn-primary" id="ag-add"><?=Theme::icon('plus', 16)?> Ajouter un créneau</button>
    </div>
  </div>
  <p class="ag-help"><?=Theme::icon('info', 15)?> Touchez un jour pour y ajouter un créneau, touchez un créneau pour le modifier. Sur ordinateur, faites glisser un créneau vers un autre jour pour le déplacer.</p>
  <div class="ag-week" id="ag-week" aria-live="polite"></div>
</div>

<!-- Fenêtre créneau -->
<div class="ag-ov" id="ag-ov" hidden>
  <form class="ag-dlg" id="ag-form" role="dialog" aria-modal="true" aria-labelledby="ag-dt">
    <div class="ag-dh"><b id="ag-dt">Nouveau créneau</b><button type="button" class="ag-x" data-close aria-label="Fermer"><?=Theme::icon('close', 18)?></button></div>
    <div class="ag-db">
      <input type="hidden" name="id" value="0">
      <div class="ag-f"><span>Type</span>
        <div class="ag-types" id="ag-types">
          <?php foreach ($agTypesList as $t): ?><label><input type="radio" name="type" value="<?=Helpers::e($t['slug'])?>" data-label="<?=Helpers::e($t['label'])?>"><span><i style="background:<?=Helpers::e($t['color'])?>"></i><?=Helpers::e($t['label'])?></span></label><?php endforeach; ?>
        </div>
      </div>
      <label class="ag-f"><span>Titre</span><input type="text" name="title" maxlength="255" placeholder="Ex : Roulage libre"></label>
      <div class="ag-3">
        <label class="ag-f"><span>Jour</span><input type="date" name="day" required></label>
        <label class="ag-f"><span>Début</span><input type="time" name="start" required step="300"></label>
        <label class="ag-f"><span>Fin</span><input type="time" name="end" required step="300"></label>
      </div>
      <label class="ag-sw"><span><b>Inscription sur le site</b><small>Les membres réservent leur place en ligne.</small></span><input type="checkbox" name="booking" value="1"><i></i></label>
      <div class="ag-2 ag-dep">
        <label class="ag-f"><span>Places (vide = sans limite)</span><input type="number" name="max" min="0" max="100000" inputmode="numeric" placeholder="Sans limite"></label>
        <div class="ag-f"><span>Les inscriptions sont</span>
          <div class="ag-seg"><label><input type="radio" name="mode" value="auto"><span>Validées tout de suite</span></label><label><input type="radio" name="mode" value="manual"><span>Validées par moi</span></label></div>
        </div>
      </div>
      <details class="ag-more"><summary>Plus de réglages</summary>
        <?php if ($agCoaches): ?>
        <label class="ag-f"><span>Encadrant</span><select name="coach"><option value="0">Personne</option><?php foreach ($agCoaches as $c): ?><option value="<?=(int)$c['id']?>"><?=Helpers::e(trim($c['firstname'] . ' ' . $c['lastname']))?></option><?php endforeach; ?></select></label>
        <?php endif; ?>
        <label class="ag-f"><span>Description</span><textarea name="desc" rows="2" maxlength="2000" placeholder="Infos utiles (matériel, niveau…)"></textarea></label>
        <label class="ag-sw"><span><b>Visible sur le site</b><small>Décochez pour le préparer sans le montrer.</small></span><input type="checkbox" name="published" value="1"><i></i></label>
        <div class="ag-f ag-newonly"><span>Répéter chaque semaine <em style="font-weight:400;color:#94a3b8">(autre rythme ou dates au choix : tous les réglages)</em></span>
          <select name="repeat"><option value="0">Non, une seule fois</option><?php foreach ([1, 2, 3, 4, 6, 8, 10, 12, 16, 20, 26] as $w): ?><option value="<?=$w?>">Oui, encore <?=$w?> semaine<?=$w > 1 ? 's' : ''?></option><?php endforeach; ?></select>
        </div>
        <a class="ag-full" id="ag-full" href="#"><?=Theme::icon('settings', 14)?> Tous les réglages (critères, formulaire, membres seulement…)</a>
      </details>
      <label class="ag-sw ag-notif" hidden><span><b>Prévenir les inscrits du changement</b><small id="ag-notif-t"></small></span><input type="checkbox" name="notify" value="1" checked><i></i></label>
      <p class="ag-err" id="ag-err" hidden></p>
    </div>
    <div class="ag-df">
      <div class="ag-dl">
        <button type="button" class="ag-lnk danger" id="ag-del"><?=Theme::icon('trash', 15)?> Supprimer</button>
        <button type="button" class="ag-lnk" id="ag-dup"><?=Theme::icon('plus', 15)?> Copier vers…</button>
        <a class="ag-lnk" id="ag-ppl" href="#"><?=Theme::icon('users', 15)?> Inscrits</a>
      </div>
      <button type="submit" class="btn btn-primary" id="ag-save"><?=Theme::icon('save', 16)?> Enregistrer</button>
    </div>
  </form>
</div>

<!-- Petite fenêtre de choix (copie, confirmation) -->
<div class="ag-ov" id="ag-ask" hidden>
  <div class="ag-dlg ag-small" role="dialog" aria-modal="true" aria-labelledby="ag-ask-t">
    <div class="ag-dh"><b id="ag-ask-t"></b><button type="button" class="ag-x" data-close aria-label="Fermer"><?=Theme::icon('close', 18)?></button></div>
    <div class="ag-db" id="ag-ask-b"></div>
    <div class="ag-df"><span></span><div style="display:flex;gap:.5rem"><button type="button" class="btn btn-ghost" data-close>Annuler</button><button type="button" class="btn btn-primary" id="ag-ask-ok">OK</button></div></div>
  </div>
</div>

<style>
.ag-bar{display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;margin-bottom:.6rem}
.ag-nav,.ag-acts{display:flex;align-items:center;gap:.4rem;flex-wrap:wrap}
.ag-ic{width:38px;height:38px;border-radius:50%;border:1.5px solid #e2e8f0;background:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;color:#334155}
.ag-today{border:1.5px solid #e2e8f0;background:#fff;border-radius:999px;padding:.5rem .9rem;font:600 .85rem inherit;cursor:pointer;color:#334155}
.ag-ic:hover,.ag-today:hover{border-color:var(--color-primary);color:var(--color-primary)}
.ag-title{font-size:1.05rem;margin-left:.35rem}
.ag-help{display:flex;align-items:flex-start;gap:.45rem;font-size:.8rem;color:#64748b;margin:0 0 .9rem}
.ag-help svg{flex:none;margin-top:.1rem}
.ag-week{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:.5rem}
.ag-day{background:#fff;border:1px solid #e2e8f0;border-radius:14px;display:flex;flex-direction:column;min-height:240px;transition:border-color .15s,background .15s}
.ag-day.past{background:#f8fafc}
.ag-day.today{border-color:var(--color-primary);box-shadow:0 0 0 1px var(--color-primary)}
.ag-day.over{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 6%,#fff)}
.ag-dhd{display:flex;align-items:baseline;gap:.35rem;padding:.6rem .7rem .4rem;font-size:.78rem;color:#64748b;text-transform:capitalize}
.ag-dhd b{font-size:1.25rem;color:#0f172a}
.ag-day.today .ag-dhd b{color:var(--color-primary)}
.ag-list{display:flex;flex-direction:column;gap:.4rem;padding:0 .45rem;flex:1}
.ag-card{position:relative;text-align:left;border:0;border-left:4px solid var(--c);background:color-mix(in srgb,var(--c) 10%,#fff);border-radius:10px;padding:.45rem .55rem;cursor:pointer;font:inherit;color:#0f172a;touch-action:manipulation;user-select:none;-webkit-user-select:none;transition:transform .12s,box-shadow .12s}
.ag-card:hover{box-shadow:0 4px 14px rgba(15,23,42,.1)}
.ag-card.drag{opacity:.4}
.ag-card.hiddenslot{opacity:.6;background:repeating-linear-gradient(-45deg,#fff 0 6px,#f1f5f9 6px 12px)}
.ag-card b{display:block;font-size:.8rem;font-weight:800}
.ag-card span{display:block;font-size:.82rem;line-height:1.25;overflow:hidden;text-overflow:ellipsis}
.ag-card small{display:flex;gap:.35rem;flex-wrap:wrap;font-size:.7rem;color:#475569;margin-top:.15rem}
.ag-card em{font-style:normal;background:#fef3c7;color:#92400e;border-radius:999px;padding:0 .4rem;font-weight:700}
.ag-card .full{background:#fee2e2;color:#b91c1c}
.ag-plus{margin:.45rem;border:1.5px dashed #cbd5e1;background:none;border-radius:10px;padding:.45rem;color:#64748b;font:600 .8rem inherit;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:.3rem}
.ag-plus:hover{border-color:var(--color-primary);color:var(--color-primary)}
.ag-ghost{position:fixed;z-index:1000;pointer-events:none;transform:rotate(-2deg);box-shadow:0 14px 30px rgba(15,23,42,.25);width:160px}
.ag-ov{position:fixed;inset:0;z-index:300;background:rgba(15,23,42,.5);display:flex;align-items:center;justify-content:center;padding:16px}
.ag-ov[hidden]{display:none}
.ag-dlg{background:#fff;border-radius:18px;width:100%;max-width:560px;max-height:calc(100dvh - 32px);display:flex;flex-direction:column;box-shadow:0 30px 80px rgba(0,0,0,.3)}
.ag-small{max-width:420px}
.ag-dh{display:flex;align-items:center;justify-content:space-between;padding:1rem 1.15rem .6rem}
.ag-dh b{font-size:1.1rem}
.ag-x{border:0;background:#f1f5f9;border-radius:50%;width:36px;height:36px;display:flex;align-items:center;justify-content:center;cursor:pointer;color:#334155}
.ag-db{padding:.2rem 1.15rem 1rem;overflow-y:auto;display:flex;flex-direction:column;gap:.8rem}
.ag-df{display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.8rem 1.15rem;border-top:1px solid #e2e8f0;flex-wrap:wrap}
.ag-dl{display:flex;gap:.2rem;flex-wrap:wrap}
.ag-lnk{display:inline-flex;align-items:center;gap:.3rem;border:0;background:none;color:#475569;font:600 .82rem inherit;padding:.45rem .55rem;border-radius:8px;cursor:pointer;text-decoration:none}
.ag-lnk:hover{background:#f1f5f9;text-decoration:none}.ag-lnk.danger{color:#dc2626}
.ag-lnk[hidden]{display:none}
.ag-f{display:flex;flex-direction:column;gap:.3rem;margin:0;text-transform:none;letter-spacing:normal;font-size:.8rem;font-weight:600;color:#475569;min-width:0}
.ag-f input,.ag-f select,.ag-f textarea{font:inherit;font-size:.95rem;font-weight:400;color:#0f172a;border:1.5px solid #e2e8f0;border-radius:10px;padding:.6rem .7rem;background:#fff;width:100%;box-sizing:border-box;min-width:0}
.ag-f input:focus,.ag-f select:focus,.ag-f textarea:focus{outline:none;border-color:var(--color-primary)}
.ag-2{display:grid;grid-template-columns:1fr 1fr;gap:.7rem}
.ag-3{display:grid;grid-template-columns:1.4fr 1fr 1fr;gap:.6rem}
.ag-types{display:flex;flex-wrap:wrap;gap:.35rem}
.ag-types label,.ag-seg label{position:relative;margin:0;text-transform:none;letter-spacing:normal}
.ag-types input,.ag-seg input{position:absolute;opacity:0}
.ag-types span{display:inline-flex;align-items:center;gap:.35rem;padding:.45rem .8rem;border:1.5px solid #e2e8f0;border-radius:999px;font-size:.85rem;font-weight:600;color:#334155;cursor:pointer}
.ag-types i{width:10px;height:10px;border-radius:50%}
.ag-types input:checked+span{border-color:#0f172a;background:#0f172a;color:#fff}
.ag-seg{display:flex;flex-direction:column;gap:.3rem}
.ag-seg span{display:block;padding:.45rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px;font-size:.83rem;font-weight:600;color:#334155;cursor:pointer}
.ag-seg input:checked+span{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 8%,#fff);color:#0f172a}
.ag-types input:focus-visible+span,.ag-seg input:focus-visible+span{outline:2px solid var(--color-primary);outline-offset:2px}
.ag-sw{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.65rem .8rem;background:#f8fafc;border-radius:10px;cursor:pointer;margin:0;position:relative;text-transform:none;letter-spacing:normal}
.ag-sw[hidden]{display:none}
.ag-sw b{display:block;font-size:.88rem;color:#0f172a}.ag-sw small{display:block;font-size:.76rem;color:#64748b;font-weight:400}
.ag-sw input{position:absolute;opacity:0}
.ag-sw i{flex:none;width:44px;height:26px;border-radius:999px;background:#cbd5e1;position:relative;transition:.2s}
.ag-sw i::after{content:'';position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:.2s}
.ag-sw input:checked+i{background:var(--color-primary)}.ag-sw input:checked+i::after{left:21px}
.ag-sw input:focus-visible+i{outline:2px solid var(--color-primary);outline-offset:2px}
.ag-more{border:1px solid #e2e8f0;border-radius:12px;padding:.2rem .8rem}
.ag-more[open]{padding-bottom:.8rem}.ag-more>*+*{margin-top:.7rem}
.ag-more summary{cursor:pointer;font-weight:700;font-size:.85rem;padding:.5rem 0;color:#334155}
.ag-full{display:inline-flex;align-items:center;gap:.35rem;font-size:.8rem;font-weight:600}
.ag-err{color:#dc2626;font-size:.85rem;margin:0}
.ag-dep[hidden],.ag-newonly[hidden]{display:none}
.ag-toast{position:fixed;left:50%;bottom:22px;transform:translateX(-50%);background:#0f172a;color:#fff;padding:.7rem 1.1rem;border-radius:999px;font-size:.88rem;font-weight:600;z-index:400;box-shadow:0 10px 30px rgba(0,0,0,.25)}
@media(max-width:1000px){
  .ag-week{grid-template-columns:1fr;gap:.45rem}
  .ag-day{min-height:0;flex-direction:row;flex-wrap:wrap;align-items:flex-start}
  .ag-dhd{width:64px;flex-direction:column;align-items:center;gap:0;padding:.6rem .3rem}
  .ag-list{flex:1;min-width:0;padding:.45rem .45rem .45rem 0}
  .ag-plus{margin:.45rem .45rem .45rem 0;width:44px;height:44px;padding:0;align-self:center}
  .ag-plus span{display:none}
  .ag-day:not(:has(.ag-card)) .ag-list::before{content:'Rien de prévu';font-size:.8rem;color:#94a3b8;padding:.55rem 0}
  .ag-acts{width:100%}.ag-acts .btn{flex:1;justify-content:center}
}
@media(max-width:520px){
  .ag-ov{padding:0;align-items:flex-end}
  .ag-dlg{border-radius:18px 18px 0 0;max-height:94dvh}
  .ag-3{grid-template-columns:1fr 1fr}.ag-3 .ag-f:first-child{grid-column:1/-1}
  .ag-2{grid-template-columns:1fr}
  .ag-df .btn{flex:1;justify-content:center}
  .ag-dl{width:100%;justify-content:space-between}
}
</style>
<script>
(function(){
  var URL_=<?=json_encode(u('/admin/planning'))?>, FULL=<?=json_encode(u('/admin/planning?edit='))?>, PPL=<?=json_encode(u('/admin/planning?view_slot='))?>, CSRF=<?=json_encode(Auth::csrfToken())?>;
  var TYPES=<?=json_encode(array_column($agTypesList, null, 'slug'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>, MODE=<?=json_encode($agMode)?>;
  var root=document.getElementById('ag'), weekEl=document.getElementById('ag-week'), titleEl=document.getElementById('ag-title');
  var ov=document.getElementById('ag-ov'), f=document.getElementById('ag-form'), err=document.getElementById('ag-err');
  var monday=root.dataset.week, items=[], cur=null;
  var J=['dim.','lun.','mar.','mer.','jeu.','ven.','sam.'], M=['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
  function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
  function d2s(d){return d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+('0'+d.getDate()).slice(-2);}
  function s2d(s){var p=s.split('-');return new Date(+p[0],+p[1]-1,+p[2],12);}
  function add(s,n){var d=s2d(s);d.setDate(d.getDate()+n);return d2s(d);}
  function hh(t){var p=t.split(':');return (+p[0])+'h'+(p[1]!=='00'?p[1]:'');}
  function q(p){var u=URL_+(URL_.indexOf('?')<0?'?':'&');return u+Object.keys(p).map(function(k){return encodeURIComponent(k)+'='+encodeURIComponent(p[k]);}).join('&');}
  function post(d){var fd=new FormData();fd.append('csrf_token',CSRF);Object.keys(d).forEach(function(k){fd.append(k,d[k]);});return fetch(URL_,{method:'POST',body:fd,credentials:'same-origin',headers:{'X-Requested-With':'fetch'}}).then(function(r){return r.json().catch(function(){return{ok:false,error:'Erreur du serveur.'};});});}
  function toast(t){var e=document.createElement('div');e.className='ag-toast';e.textContent=t;document.body.appendChild(e);setTimeout(function(){e.remove();},2600);}
  var store={get:function(k){try{return JSON.parse(localStorage.getItem('ag_'+k)||'null');}catch(e){return null;}},set:function(k,v){try{localStorage.setItem('ag_'+k,JSON.stringify(v));}catch(e){}}};

  // ── Semaine ──
  function load(){
    var to=add(monday,6), a=s2d(monday), b=s2d(to);
    titleEl.textContent=a.getMonth()===b.getMonth()?('Du '+a.getDate()+' au '+b.getDate()+' '+M[b.getMonth()]+' '+b.getFullYear()):('Du '+a.getDate()+' '+M[a.getMonth()]+' au '+b.getDate()+' '+M[b.getMonth()]);
    try{history.replaceState(null,'',q({week:monday}).replace(/&?ag=[^&]*/,''));}catch(e){}
    return fetch(q({ag:'list',from:monday,to:to}),{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){ if(!j.ok) return; items=j.items; draw(); });
  }
  function draw(){
    var today=d2s(new Date()), h='';
    for(var i=0;i<7;i++){
      var day=add(monday,i), d=s2d(day), list=items.filter(function(s){return s.day===day;});
      h+='<div class="ag-day'+(day===today?' today':'')+(day<today?' past':'')+'" data-day="'+day+'"><div class="ag-dhd">'+J[d.getDay()]+' <b>'+d.getDate()+'</b></div><div class="ag-list">';
      list.forEach(function(s){
        var t=TYPES[s.type]||{color:'#94a3b8',label:s.type}, full=s.max&&s.booked>=s.max;
        h+='<button type="button" class="ag-card'+(s.published?'':' hiddenslot')+'" data-id="'+s.id+'" style="--c:'+esc(t.color)+'"><b>'+hh(s.start)+' – '+hh(s.end)+'</b><span>'+esc(s.title)+'</span><small>'+
          (s.booking?('<span class="'+(full?'full':'')+'">'+s.booked+(s.max?'/'+s.max:'')+' inscrit'+(s.booked>1?'s':'')+'</span>'):'<span>Sans inscription</span>')+
          (s.waiting?'<em>'+s.waiting+' à valider</em>':'')+(s.published?'':'<em>Masqué</em>')+'</small></button>';
      });
      h+='</div><button type="button" class="ag-plus" data-new="'+day+'" aria-label="Ajouter un créneau le '+d.getDate()+' '+M[d.getMonth()]+'">'+'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg><span>Ajouter</span></button></div>';
    }
    weekEl.innerHTML=h;
  }
  root.querySelectorAll('[data-go]').forEach(function(b){b.onclick=function(){var g=+b.dataset.go;monday=g?add(monday,g):d2s(function(){var d=new Date();d.setDate(d.getDate()-((d.getDay()+6)%7));return d;}());load();};});
  document.getElementById('ag-add').onclick=function(){ var t=d2s(new Date()); openForm(null, t>=monday&&t<=add(monday,6)?t:monday); };

  // ── Fenêtre ──
  function setType(slug){ var r=f.querySelector('input[name=type][value="'+slug+'"]')||f.querySelector('input[name=type]'); if(r) r.checked=true; }
  function deps(){ f.querySelector('.ag-dep').hidden=!f.booking.checked; }
  f.booking.addEventListener('change',deps);
  f.addEventListener('change',function(e){
    if(e.target.name!=='type') return;
    var lbls=Object.keys(TYPES).map(function(k){return TYPES[k].label;});
    if(!f.title.value||lbls.indexOf(f.title.value)>=0) f.title.value=e.target.dataset.label;
    if(!cur){ var m=store.get('t_'+e.target.value); if(m){ f.start.value=m.start; f.end.value=m.end; f.max.value=m.max||''; f.booking.checked=!!m.booking; deps(); } }
  });
  function openForm(s, day){
    cur=s; err.hidden=true; f.reset();
    document.getElementById('ag-dt').textContent=s?'Modifier le créneau':'Nouveau créneau';
    f.id.value=s?s.id:0;
    var type=s?s.type:(store.get('lastType')||Object.keys(TYPES)[0]); setType(type);
    var mem=s?null:store.get('t_'+type);
    f.title.value=s?s.title:((TYPES[type]||{}).label||'');
    f.day.value=s?s.day:day; f.start.value=s?s.start:(mem?mem.start:'14:00'); f.end.value=s?s.end:(mem?mem.end:'17:00');
    f.booking.checked=s?!!s.booking:(mem?!!mem.booking:true);
    f.max.value=s?(s.max||''):(mem&&mem.max?mem.max:'');
    (f.querySelector('input[name=mode][value="'+(s?s.mode:MODE)+'"]')||{}).checked=true;
    f.published.checked=s?!!s.published:true; f.desc.value=s?s.desc:'';
    if(f.coach) f.coach.value=s&&s.coach?s.coach:0;
    f.querySelector('.ag-newonly').hidden=!!s;
    var nt=f.querySelector('.ag-notif'); nt.hidden=!(s&&(s.booked||s.waiting)); document.getElementById('ag-notif-t').textContent=s?((s.booked+s.waiting)+' personne'+((s.booked+s.waiting)>1?'s':'')+' recevront un email si le jour ou l\'heure change.'):'';
    ['ag-del','ag-dup','ag-ppl'].forEach(function(id){document.getElementById(id).hidden=!s;});
    document.getElementById('ag-full').href=s?FULL+s.id:FULL+'0';
    // Nouveau créneau : « Tous les réglages » reprend ce qui est déjà saisi
    if(!s){ document.getElementById('ag-full').onclick=function(){ var t=f.querySelector('input[name=type]:checked'), m=f.querySelector('input[name=mode]:checked');
      this.href=FULL+'0&'+[['title',f.title.value],['day',f.day.value],['start',f.start.value],['end',f.end.value],['type',t?t.value:''],['max',f.max.value],['booking',f.booking.checked?1:0],['mode',m?m.value:'']].map(function(p){return p[0]+'='+encodeURIComponent(p[1]);}).join('&'); }; }
    else document.getElementById('ag-full').onclick=null;
    document.getElementById('ag-ppl').href=s?PPL+s.id:'#';
    deps(); ov.hidden=false;
    setTimeout(function(){ (s?f.title:f.start).focus(); },50);
  }
  function closeAll(){ ov.hidden=true; ask.hidden=true; cur=null; }
  document.querySelectorAll('[data-close]').forEach(function(b){b.onclick=closeAll;});
  [ov,document.getElementById('ag-ask')].forEach(function(o){o.addEventListener('mousedown',function(e){if(e.target===o) closeAll();});});
  document.addEventListener('keydown',function(e){ if(e.key==='Escape'&&(!ov.hidden||!ask.hidden)) closeAll(); });
  f.addEventListener('submit',function(e){
    e.preventDefault(); err.hidden=true;
    var d={ag:'save',id:f.id.value,type:(f.querySelector('input[name=type]:checked')||{}).value||'',title:f.title.value,day:f.day.value,start:f.start.value,end:f.end.value,
      booking:f.booking.checked?1:'',max:f.max.value,mode:(f.querySelector('input[name=mode]:checked')||{}).value||'auto',published:f.published.checked?1:'',desc:f.desc.value,
      coach:f.coach?f.coach.value:0,repeat:f.repeat.value,notify:f.notify.checked?1:''};
    var btn=document.getElementById('ag-save'); btn.disabled=true;
    post(d).then(function(j){
      btn.disabled=false;
      if(!j.ok){ err.textContent=j.error||'Enregistrement impossible.'; err.hidden=false; return; }
      store.set('t_'+d.type,{start:d.start,end:d.end,max:d.max,booking:d.booking}); store.set('lastType',d.type);
      closeAll(); load(); toast(j.copies?('Créneau enregistré et répété '+j.copies+' fois'):(j.warned?('Enregistré. '+j.warned+' inscrit'+(j.warned>1?'s':'')+' prévenu'+(j.warned>1?'s':'')):'Créneau enregistré'));
    }).catch(function(){ btn.disabled=false; err.textContent='Connexion perdue, réessayez.'; err.hidden=false; });
  });
  // ── Petite fenêtre ──
  var ask=document.getElementById('ag-ask'), askOk=document.getElementById('ag-ask-ok'), askCb=null;
  function askBox(title,html,okTxt,cb){ document.getElementById('ag-ask-t').textContent=title; document.getElementById('ag-ask-b').innerHTML=html; askOk.textContent=okTxt; askCb=cb; ask.hidden=false; }
  askOk.onclick=function(){ if(askCb) askCb(ask); };
  document.getElementById('ag-del').onclick=function(){
    var s=cur; if(!s) return;
    var n=s.booked+s.waiting;
    askBox('Supprimer ce créneau ?', '<p style="margin:0">'+esc(s.title)+' — '+esc(s.day.split('-').reverse().join('/'))+' '+hh(s.start)+'</p>'+(n?'<label class="ag-sw" style="margin-top:.6rem"><span><b>Prévenir les '+n+' inscrit'+(n>1?'s':'')+'</b><small>Un email leur dit que c\'est annulé.</small></span><input type="checkbox" id="ag-dn" checked><i></i></label>':''), 'Supprimer', function(){
      var nn=document.getElementById('ag-dn'); post({ag:'del',id:s.id,notify:nn&&nn.checked?1:''}).then(function(j){ closeAll(); load(); toast(j.ok?'Créneau supprimé':'Suppression impossible'); });
    });
  };
  document.getElementById('ag-dup').onclick=function(){
    var s=cur; if(!s) return;
    askBox('Copier ce créneau', '<label class="ag-f"><span>Vers quel jour ?</span><input type="date" id="ag-dd" value="'+add(s.day,7)+'"></label>', 'Copier', function(){
      var v=document.getElementById('ag-dd').value; if(!v) return;
      post({ag:'dup',id:s.id,day:v}).then(function(j){ closeAll(); if(j.ok){ if(v<monday||v>add(monday,6)) toast('Copié au '+v.split('-').reverse().join('/')); else toast('Créneau copié'); load(); } else toast(j.error||'Copie impossible'); });
    });
  };
  document.getElementById('ag-copy').onclick=function(){
    var n=items.length;
    if(!n){ toast('Rien à copier cette semaine'); return; }
    askBox('Copier cette semaine', '<p style="margin:0 0 .6rem">Les '+n+' créneau'+(n>1?'x':'')+' de cette semaine seront recopiés à l\'identique.</p><label class="ag-f"><span>Sur</span><select id="ag-cw"><option value="1">la semaine suivante</option><option value="2">les 2 semaines suivantes</option><option value="3">les 3 semaines suivantes</option><option value="4">les 4 semaines suivantes</option><option value="8">les 8 semaines suivantes</option></select></label>', 'Copier', function(){
      post({ag:'copyweek',from:monday,weeks:document.getElementById('ag-cw').value}).then(function(j){ closeAll(); toast(j.ok?(j.copies+' créneau'+(j.copies>1?'x':'')+' ajouté'+(j.copies>1?'s':'')):'Copie impossible'); });
    });
  };

  // ── Clics et glisser-déposer ──
  var drag=null, ghost=null, sx=0, sy=0, moved=false, overDay=null;
  weekEl.addEventListener('click',function(e){
    if(moved){ moved=false; return; }
    var c=e.target.closest('.ag-card'); if(c){ openForm(items.filter(function(s){return s.id===+c.dataset.id;})[0]); return; }
    var p=e.target.closest('[data-new]'); if(p){ openForm(null,p.dataset.new); return; }
    var d=e.target.closest('.ag-day'); if(d&&!e.target.closest('.ag-list .ag-card')&&matchMedia('(max-width:1000px)').matches===false&&e.target.closest('.ag-list')&&!e.target.closest('.ag-card')) openForm(null,d.dataset.day);
  });
  weekEl.addEventListener('pointerdown',function(e){
    var c=e.target.closest('.ag-card'); if(!c||e.button>0||e.pointerType==='touch') return; // au doigt : on ouvre la fenêtre (champ « Jour »)
    drag=c; sx=e.clientX; sy=e.clientY; moved=false;
  });
  document.addEventListener('pointermove',function(e){
    if(!drag) return;
    if(!moved&&Math.abs(e.clientX-sx)+Math.abs(e.clientY-sy)<8) return;
    if(!moved){ moved=true; ghost=drag.cloneNode(true); ghost.classList.add('ag-ghost'); document.body.appendChild(ghost); drag.classList.add('drag'); }
    ghost.style.left=(e.clientX-80)+'px'; ghost.style.top=(e.clientY-20)+'px';
    var el=document.elementFromPoint(e.clientX,e.clientY), d=el&&el.closest('.ag-day');
    if(overDay&&overDay!==d) overDay.classList.remove('over');
    overDay=d; if(d) d.classList.add('over');
  });
  document.addEventListener('pointerup',function(){
    if(!drag) return;
    var c=drag; drag=null;
    if(ghost){ ghost.remove(); ghost=null; }
    c.classList.remove('drag');
    if(overDay) overDay.classList.remove('over');
    if(!moved||!overDay) return;
    var s=items.filter(function(x){return x.id===+c.dataset.id;})[0], to=overDay.dataset.day; overDay=null;
    if(!s||to===s.day) return;
    var go=function(notify){ post({ag:'move',id:s.id,day:to,notify:notify?1:''}).then(function(j){ closeAll(); load(); toast(j.ok?('Déplacé'+(j.warned?(' — '+j.warned+' inscrit'+(j.warned>1?'s':'')+' prévenu'+(j.warned>1?'s':'')):'')):(j.error||'Déplacement impossible')); }); };
    var n=s.booked+s.waiting;
    if(n) askBox('Déplacer ce créneau ?', '<p style="margin:0">'+n+' personne'+(n>1?'s sont inscrites':' est inscrite')+'.</p><label class="ag-sw" style="margin-top:.6rem"><span><b>Les prévenir par email</b><small>Avec le nouveau jour.</small></span><input type="checkbox" id="ag-mn" checked><i></i></label>', 'Déplacer', function(){ go(document.getElementById('ag-mn').checked); });
    else go(false);
  });
  load();
})();
</script>
