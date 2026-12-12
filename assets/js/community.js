/* ClubCMS — Messages entre membres (privés + discussion du club) */
(function () {
  var app = document.getElementById('cm-app'); if (!app) return;
  var URL_ = window.CM_URL, BASE = window.CM_BASE, csrf = document.getElementById('cm-csrf').value;
  var list = document.getElementById('cm-threads'), pane = document.getElementById('cm-thread');
  var cur = null, last = 0, timer = null, busy = false, threads = [];
  var SVG = {
    send: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2L11 13M22 2l-7 20-4-9-9-4z"/></svg>',
    back: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>',
    x: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>',
    users: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6 6 0 0 1 3.5 6"/></svg>'
  };
  function ask(msg, cb) { if (window.confirm_action) window.confirm_action(msg, cb); else if (window.confirm(msg)) cb(); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function q(p) { var u = URL_ + (URL_.indexOf('?') < 0 ? '?' : '&'); return u + Object.keys(p).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(p[k]); }).join('&'); }
  function get(p) { return fetch(q(p), { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }).then(function (r) { return r.json(); }); }
  function post(d) {
    var fd = new FormData(); fd.append('csrf_token', csrf); Object.keys(d).forEach(function (k) { fd.append(k, d[k]); });
    return fetch(URL_, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Erreur réseau.' }; }); });
  }
  function av(p, cls) { var safe = p.av && /^[\w\/.:\-?=&%]+$/.test(p.av); return '<span class="cm-av' + (cls || '') + '">' + (safe ? '<img src="' + esc(p.av) + '" alt="" loading="lazy">' : esc(p.ini || '?')) + '</span>'; }
  function hm(ts) { var d = new Date(ts * 1000); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }
  function ago(ts) {
    var d = new Date(ts * 1000), n = new Date();
    if (d.toDateString() === n.toDateString()) return hm(ts);
    var y = new Date(n); y.setDate(n.getDate() - 1); if (d.toDateString() === y.toDateString()) return 'hier';
    return ('0' + d.getDate()).slice(-2) + '/' + ('0' + (d.getMonth() + 1)).slice(-2);
  }
  function day(ts) {
    var d = new Date(ts * 1000), n = new Date(), y = new Date(n); y.setDate(n.getDate() - 1);
    if (d.toDateString() === n.toDateString()) return "Aujourd'hui";
    if (d.toDateString() === y.toDateString()) return 'Hier';
    return d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' });
  }

  // ── Liste des conversations ──
  function loadThreads() {
    return get({ api: 'threads' }).then(function (j) {
      if (!j.ok) return;
      threads = j.items;
      var cb = app.querySelector('.cm-club .cm-badge');
      if (j.club && cur !== 'club') { cb.hidden = false; cb.textContent = j.club > 99 ? '99+' : j.club; } else cb.hidden = true;
      if (!threads.length) { list.innerHTML = '<p style="padding:1rem;font-size:.85rem;color:#94a3b8;text-align:center">Pas encore de message privé.<br>Choisissez un membre pour lui écrire.</p>'; return; }
      list.innerHTML = threads.map(function (t) {
        return '<button type="button" class="cm-th' + (t.unread ? ' unread' : '') + (String(cur) === String(t.id) ? ' on' : '') + '" data-to="' + esc(t.id) + '">' + (t.group ? '<span class="cm-av cm-av-grp">' + SVG.users + '</span>' : av(t)) +
          '<span class="cm-tb"><b>' + esc(t.name) + (t.group ? ' <small style="display:inline;font-weight:600">· ' + t.n + '</small>' : '') + '</b><small>' + (t.mine ? 'Vous : ' : '') + esc(t.last) + '</small></span>' +
          (t.unread ? '<i class="cm-badge">' + t.unread + '</i>' : '<span class="cm-tm">' + ago(t.ts) + '</span>') + '</button>';
      }).join('');
    });
  }
  app.addEventListener('click', function (e) {
    var b = e.target.closest('.cm-th'); if (!b) return;
    open(norm(b.dataset.to), true);
  });

  function norm(t) { return t === 'club' || /^g\d+$/.test(String(t)) ? String(t) : +t; }
  function isGroup() { return /^g\d+$/.test(String(cur)); }
  // ── Petites fenêtres ──
  function dialog(title, bodyHtml, okTxt, onOk) {
    var o = document.createElement('div'); o.className = 'cm-dlg-ov';
    o.innerHTML = '<div class="cm-dlg" role="dialog" aria-modal="true"><h3>' + esc(title) + '</h3><div class="cm-dlg-b">' + bodyHtml + '<p class="cm-err" hidden style="padding:0;background:none"></p></div><div class="cm-dlg-f"><button type="button" class="no">Annuler</button>' + (okTxt ? '<button type="button" class="ok">' + esc(okTxt) + '</button>' : '') + '</div></div>';
    document.body.appendChild(o);
    var close = function () { o.remove(); document.removeEventListener('keydown', kd); };
    var kd = function (e) { if (e.key === 'Escape') close(); };
    document.addEventListener('keydown', kd);
    o.addEventListener('mousedown', function (e) { if (e.target === o) close(); });
    o.querySelector('.no').onclick = close;
    var ok = o.querySelector('.ok'), er = o.querySelector('.cm-err');
    if (ok) ok.onclick = function () { ok.disabled = true; onOk(o, function (msg) { ok.disabled = false; if (msg) { er.textContent = msg; er.hidden = false; } else close(); }); };
    var first = o.querySelector('input,textarea'); if (first) setTimeout(function () { first.focus(); }, 30);
    return o;
  }
  // choisir des personnes (création de groupe, ajout)
  function picker(o, exclude) {
    var box = o.querySelector('.cm-pick-list'), srch = o.querySelector('input[type=search]'), chosen = {}, t = null, lab = o.querySelector('.cm-chosen');
    function draw(items) {
      items = items.filter(function (p) { return !exclude || exclude.indexOf(p.id) < 0; });
      box.innerHTML = items.length ? items.map(function (p) { return '<label><input type="checkbox" value="' + p.id + '"' + (chosen[p.id] ? ' checked' : '') + '>' + av(p) + esc(p.name) + '</label>'; }).join('') : '<p class="cm-dlg-note">Personne trouvé.</p>';
    }
    function load() { get({ api: 'people', q: srch.value }).then(function (j) { if (j.ok) draw(j.items); }); }
    box.addEventListener('change', function (e) { var i = e.target; if (i.checked) chosen[i.value] = 1; else delete chosen[i.value]; var n = Object.keys(chosen).length; lab.textContent = n ? n + ' personne' + (n > 1 ? 's' : '') + ' choisie' + (n > 1 ? 's' : '') : ''; });
    srch.addEventListener('input', function () { clearTimeout(t); t = setTimeout(load, 250); });
    load();
    return function () { return Object.keys(chosen); };
  }
  var PICK = '<label>Avec qui ?<input type="search" placeholder="Rechercher un membre"></label><div class="cm-pick-list"></div><span class="cm-chosen"></span>';
  function postList(d, key, list) { var fd = {}; Object.keys(d).forEach(function (k) { fd[k] = d[k]; }); return postMulti(fd, key, list); }
  function postMulti(d, key, list) {
    var fd = new FormData(); fd.append('csrf_token', csrf); Object.keys(d).forEach(function (k) { fd.append(k, d[k]); }); list.forEach(function (v) { fd.append(key + '[]', v); });
    return fetch(URL_, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Erreur réseau.' }; }); });
  }
  var ng = document.getElementById('cm-newgroup');
  if (ng) ng.onclick = function () {
    var o = dialog('Créer un groupe', '<label>Nom du groupe<input type="text" maxlength="80" placeholder="Ex : Sortie du dimanche"></label>' + PICK, 'Créer', function (o, done) {
      postList({ 'do': 'group_new', name: o.querySelector('input[type=text]').value }, 'members', sel()).then(function (j) { if (!j.ok) return done(j.error || 'Création impossible.'); done(); loadThreads().then(function () { open(j.id, true); }); });
    });
    var sel = picker(o);
  };
  function report() {
    var kind = cur === 'club' ? 'club' : (isGroup() ? 'group' : 'pm');
    dialog('Signaler cette discussion', '<p class="cm-dlg-note">L\'équipe du club pourra lire toute cette discussion pour vous aider. Sans signalement, personne d\'autre que les participants ne peut la lire.</p><label>Que se passe-t-il ? (facultatif)<textarea rows="3" maxlength="1000" placeholder="Expliquez en quelques mots"></textarea></label>', 'Envoyer le signalement', function (o, done) {
      post({ 'do': 'report', kind: kind, target: cur, reason: o.querySelector('textarea').value }).then(function (j) { if (!j.ok) return done(j.error || 'Signalement impossible.'); done(); toast('Merci, l\'équipe du club a été prévenue.'); });
    });
  }
  function toast(t) { var e = document.createElement('div'); e.textContent = t; e.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#0f172a;color:#fff;padding:.7rem 1.1rem;border-radius:999px;font-size:.88rem;font-weight:600;z-index:600'; document.body.appendChild(e); setTimeout(function () { e.remove(); }, 3000); }

  // ── Une conversation ──
  function open(to, push) {
    cur = to; last = 0; clearTimeout(timer);
    app.classList.add('reading');
    app.querySelectorAll('.cm-th').forEach(function (b) { b.classList.toggle('on', String(b.dataset.to) === String(to)); });
    if (push) try { history.pushState({ to: to }, '', BASE.indexOf('?') < 0 ? BASE + to : BASE + to); } catch (e) {}
    pane.innerHTML = '<div class="cm-skel" style="margin-top:1rem"></div><div class="cm-skel"></div>';
    fetchMsgs(true);
  }
  var grp = null;
  function header(who) {
    var back = '<button type="button" class="cm-back" aria-label="Retour">' + SVG.back + '</button>', rep = '<button type="button" class="cm-more" data-report>Signaler</button>';
    if (cur === 'club') return '<div class="cm-hd">' + back + '<span class="cm-av cm-av-club">' + SVG.users + '</span><div class="cm-sp"><b>Discussion du club</b><small>Visible par tous les membres</small></div><div class="cm-hacts">' + rep + '</div></div>';
    if (isGroup()) return '<div class="cm-hd">' + back + '<span class="cm-av cm-av-grp">' + SVG.users + '</span><div class="cm-sp"><b>' + esc(grp.name) + '</b><small>' + grp.members.length + ' membre' + (grp.members.length > 1 ? 's' : '') + ' · <a href="#" data-members style="color:inherit">voir</a></small></div><div class="cm-hacts"><button type="button" class="cm-more" data-rename>Renommer</button><button type="button" class="cm-more" data-addp>Ajouter</button>' + rep + '<button type="button" class="cm-more" data-leave>Quitter</button></div></div>';
    return '<div class="cm-hd">' + back + av(who) + '<div class="cm-sp"><b>' + esc(who.name) + '</b><small>Message privé</small></div><div class="cm-hacts">' + rep +
      '<button type="button" class="cm-more" data-block="' + (who.blocked ? 0 : 1) + '">' + (who.blocked ? 'Débloquer' : 'Bloquer') + '</button></div></div>';
  }
  function fetchMsgs(first) {
    if (busy && !first) return;
    busy = true;
    var me = cur, p = cur === 'club' ? { api: 'club', since: last } : (isGroup() ? { api: 'group', id: String(cur).slice(1), since: last } : { api: 'thread', 'with': cur, since: last });
    get(p).then(function (j) {
      busy = false;
      if (me !== cur) return;
      if (!j.ok) { pane.innerHTML = '<div class="cm-pick"><p>' + esc(j.error || 'Conversation indisponible.') + '</p></div>'; return; }
      if (j.group) grp = j.group;
      if (first) build(j);
      append(j.items, j);
      if (cur === 'club') { if (j.last) last = Math.max(last, j.last); } else if (j.items.length) last = j.items[j.items.length - 1].id;
      if (cur !== 'club' && !isGroup()) seen(j.seen);
      if (first || j.items.length) loadThreads();
      schedule();
    }).catch(function () { busy = false; schedule(); });
  }
  function schedule() { clearTimeout(timer); timer = setTimeout(function () { if (!document.hidden && cur !== null) fetchMsgs(false); else schedule(); }, 4000); }
  var lastDay = '', lastWho = null, mod = false, stopped = false;
  function build(j) {
    lastDay = ''; lastWho = null; mod = !!j.mod;
    var who = j.who || null; stopped = !!(who && (who.blocked || who.blocked_me || who.closed));
    pane.innerHTML = header(who) + '<div class="cm-msgs" id="cm-msgs" aria-live="polite"></div>' +
      (stopped ? '<div class="cm-stop">' + (who.blocked ? 'Vous avez bloqué cette personne.' : (who.closed && !who.blocked_me ? esc(who.first || who.name) + ' ne reçoit plus de message.' : 'Vous ne pouvez plus écrire à cette personne.')) + '</div>'
        : '<p class="cm-err" hidden></p><form class="cm-form"><textarea rows="1" maxlength="2000" placeholder="' + (cur === 'club' ? 'Écrire à tout le club…' : (isGroup() ? 'Écrire au groupe…' : 'Votre message…')) + '" aria-label="Votre message"></textarea><button class="cm-send" aria-label="Envoyer">' + SVG.send + '</button></form>');
    var rp = pane.querySelector('[data-report]'); if (rp) rp.onclick = report;
    var rn = pane.querySelector('[data-rename]');
    if (rn) rn.onclick = function () {
      var o = dialog('Renommer le groupe', '<label>Nouveau nom<input type="text" maxlength="80"></label>', 'Renommer', function (o, done) {
        post({ 'do': 'group_rename', group: cur, name: o.querySelector('input').value }).then(function (j) { if (!j.ok) return done(j.error || 'Impossible.'); done(); open(cur, false); loadThreads(); });
      });
      o.querySelector('input').value = grp.name;
    };
    var ap = pane.querySelector('[data-addp]');
    if (ap) ap.onclick = function () {
      var o = dialog('Ajouter au groupe', PICK, 'Ajouter', function (o, done) {
        postList({ 'do': 'group_add', group: cur }, 'members', sel()).then(function (j) { if (!j.ok) return done(j.error || 'Impossible.'); done(); open(cur, false); });
      });
      var sel = picker(o, grp.members.map(function (m) { return m.id; }));
    };
    var mb = pane.querySelector('[data-members]');
    if (mb) mb.onclick = function (e) { e.preventDefault(); dialog(grp.name, '<div class="cm-people">' + grp.members.map(function (m) { return '<div>' + av(m) + esc(m.name) + '</div>'; }).join('') + '</div>', '', null); };
    var lv = pane.querySelector('[data-leave]');
    if (lv) lv.onclick = function () { ask('Quitter le groupe « ' + grp.name + ' » ?', function () { post({ 'do': 'group_leave', group: cur }).then(function () { app.classList.remove('reading'); cur = null; pane.innerHTML = '<div class="cm-pick"><p>Vous avez quitté le groupe.</p></div>'; loadThreads(); }); }); };
    pane.querySelector('.cm-back').onclick = function () { app.classList.remove('reading'); cur = null; clearTimeout(timer); app.querySelectorAll('.cm-th').forEach(function (b) { b.classList.remove('on'); }); try { history.pushState({}, '', URL_); } catch (e) {} };
    var blk = pane.querySelector('[data-block]');
    if (blk) blk.onclick = function () {
      var on = blk.dataset.block === '1';
      var go = function () { post({ 'do': 'block', 'with': who.id, on: on ? 1 : '' }).then(function () { open(cur, false); loadThreads(); }); };
      if (on) ask('Bloquer ' + who.name + ' ? Vous ne recevrez plus ses messages.', go); else go();
    };
    var f = pane.querySelector('.cm-form');
    if (f) {
      var ta = f.querySelector('textarea'), bt = f.querySelector('.cm-send'), er = pane.querySelector('.cm-err');
      ta.addEventListener('input', function () { ta.style.height = 'auto'; ta.style.height = Math.min(140, ta.scrollHeight) + 'px'; });
      ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && matchMedia('(hover:hover)').matches) { e.preventDefault(); f.requestSubmit ? f.requestSubmit() : f.dispatchEvent(new Event('submit')); } });
      f.addEventListener('submit', function (e) {
        e.preventDefault();
        var v = ta.value.trim(); if (!v || bt.disabled) return;
        bt.disabled = true; er.hidden = true;
        post({ 'do': 'send', to: cur, body: v }).then(function (j) {
          bt.disabled = false;
          if (!j.ok) { er.textContent = j.error || "Message non envoyé."; er.hidden = false; return; }
          ta.value = ''; ta.style.height = ''; ta.focus(); clearTimeout(timer); busy = false; fetchMsgs(false);
        }).catch(function () { bt.disabled = false; er.textContent = 'Message non envoyé (connexion).'; er.hidden = false; });
      });
      if (matchMedia('(hover:hover)').matches) ta.focus();
    }
  }
  function append(items, j) {
    var box = document.getElementById('cm-msgs'); if (!box) return;
    if (!items.length && !box.children.length) { box.innerHTML = '<div class="cm-pick" id="cm-first"><p>' + (cur === 'club' ? 'Lancez la discussion avec le club !' : (isGroup() ? 'Écrivez le premier message du groupe !' : 'Dites bonjour !')) + '</p></div>'; return; }
    var f = document.getElementById('cm-first'); if (f && items.length) f.remove();
    var stick = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
    items.forEach(function (m) {
      if (document.getElementById('cm-' + m.id)) return;
      var d = day(m.ts); if (d !== lastDay) { lastDay = d; lastWho = null; box.insertAdjacentHTML('beforeend', '<div class="cm-day">' + esc(d) + '</div>'); }
      if (m.sys) { lastWho = null; box.insertAdjacentHTML('beforeend', '<div class="cm-sys" id="cm-' + m.id + '">' + esc(m.body) + '</div>'); return; }
      var multi = cur === 'club' || isGroup();
      var wid = multi ? (m.mine ? 'me' : m.who.id) : (m.mine ? 'me' : 'other');
      var cont = wid === lastWho; lastWho = wid;
      var pic = multi ? (m.mine ? '' : av(m.who)) : (m.mine ? '' : av(j.who || {}));
      var name = multi && !m.mine && !cont ? '<span class="cm-who">' + esc(m.who.name) + '</span>' : '';
      var del = cur === 'club' && (m.mine || mod) ? '<button type="button" class="cm-x" data-del="' + m.id + '" aria-label="Retirer le message">' + SVG.x + '</button>' : '';
      box.insertAdjacentHTML('beforeend', '<div class="cm-m' + (m.mine ? ' me' : '') + (cont ? ' cont' : '') + '" id="cm-' + m.id + '">' + pic + '<div class="cm-b">' + name + esc(m.body) + '<time>' + hm(m.ts) + '</time>' + del + '</div></div>');
    });
    if (stick || items.length) box.scrollTop = box.scrollHeight;
  }
  pane.addEventListener('click', function (e) {
    var b = e.target.closest('[data-del]'); if (!b) return;
    ask('Retirer ce message de la discussion ?', function () {
      post({ 'do': 'del', id: b.dataset.del }).then(function (j) { if (j.ok) { var m = document.getElementById('cm-' + b.dataset.del); if (m) m.remove(); } });
    });
  });
  function seen(id) {
    var box = document.getElementById('cm-msgs'); if (!box) return;
    var old = box.querySelector('.cm-seen'); if (old) old.remove();
    var mine = box.querySelectorAll('.cm-m.me'); if (!mine.length) return;
    var lastMine = mine[mine.length - 1], lid = +lastMine.id.replace('cm-', '');
    if (id && id >= lid && lastMine === box.lastElementChild) lastMine.insertAdjacentHTML('afterend', '<div class="cm-seen">Vu</div>');
  }
  window.addEventListener('popstate', function (e) { var t = e.state && e.state.to; if (t) open(norm(t), false); else { app.classList.remove('reading'); cur = null; } });
  document.addEventListener('visibilitychange', function () { if (!document.hidden && cur !== null) { clearTimeout(timer); fetchMsgs(false); } });
  // liste rafraîchie de temps en temps quand aucune conversation n'est ouverte
  setInterval(function () { if (!document.hidden && cur === null) loadThreads(); }, 20000);

  var o = app.dataset.open;
  loadThreads().then(function () { if (o) open(norm(o), false); });
})();
