/**
 * ClubCMS — Boîte mail du club (admin > Contact)
 * Dossiers, liste, lecture (dans un cadre isolé), réponse, transfert, corbeille. Pensé aussi pour le téléphone.
 */
(function () {
  'use strict';
  var app = document.getElementById('mbx');
  if (!app) return;
  var CFG = JSON.parse(app.dataset.cfg || '{}');
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var $ = function (s) { return app.querySelector(s); };
  var S = { acc: CFG.accounts[0] ? CFG.accounts[0].id : '', folder: 'INBOX', folders: [], page: 0, pages: 0, q: '', items: [], cur: null };
  try { var saved = localStorage.getItem('mbx_acc'); if (saved && CFG.accounts.some(function (a) { return a.id === saved; })) S.acc = saved; } catch (e) {}

  function url(params) { var u = CFG.base; for (var k in params) u += '&' + k + '=' + encodeURIComponent(params[k]); return u; }
  function get(params) { return fetch(url(params), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Connexion interrompue.' }; }); }
  function post(data, files) {
    var fd = new FormData(); fd.append('csrf_token', CFG.csrf); fd.append('acc', S.acc);
    for (var k in data) fd.append(k, data[k]);
    (files || []).forEach(function (f) { fd.append('files[]', f, f.name); });
    return fetch(CFG.base, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Connexion interrompue.' }; });
  }
  function toast(msg, bad) { if (window.Toast) Toast.show(msg, bad ? 'error' : 'success'); }
  function size(n) { return n > 1048576 ? (n / 1048576).toFixed(1) + ' Mo' : Math.max(1, Math.round(n / 1024)) + ' Ko'; }
  function who(a) { return a ? (a.name || a.email) : ''; }
  function view(v) { app.dataset.view = v; } // téléphone : un seul panneau à la fois

  // ── Dossiers ──
  function loadFolders() {
    $('#mbx-folders').innerHTML = '<div class="mbx-skel"></div><div class="mbx-skel"></div>';
    return get({ mbx: 'folders', acc: S.acc }).then(function (j) {
      if (!j.ok) { $('#mbx-folders').innerHTML = '<p class="mbx-err">' + esc(j.error) + '</p>'; return; }
      S.folders = j.folders;
      if (!S.folders.some(function (f) { return f.name === S.folder; })) S.folder = (S.folders[0] || {}).name || 'INBOX';
      renderFolders();
    });
  }
  function renderFolders() {
    $('#mbx-folders').innerHTML = S.folders.map(function (f) {
      return '<button type="button" data-f="' + esc(f.name) + '" class="' + (f.name === S.folder ? 'on' : '') + '"><span>' + esc(f.label) + '</span>' + (f.unseen ? '<i>' + f.unseen + '</i>' : '') + '</button>';
    }).join('');
    app.querySelectorAll('#mbx-folders [data-f]').forEach(function (b) { b.onclick = function () { S.folder = b.dataset.f; S.page = 0; renderFolders(); loadList(); view('list'); }; });
    var cur = S.folders.filter(function (f) { return f.name === S.folder; })[0];
    $('#mbx-ftitle').textContent = cur ? cur.label : '';
  }

  // ── Liste ──
  function loadList(more) {
    var box = $('#mbx-list');
    if (!more) { S.page = 0; box.innerHTML = '<div class="mbx-skel"></div><div class="mbx-skel"></div><div class="mbx-skel"></div>'; }
    return get({ mbx: 'list', acc: S.acc, f: S.folder, page: S.page, q: S.q }).then(function (j) {
      if (!j.ok) { box.innerHTML = '<p class="mbx-err">' + esc(j.error) + '</p>'; return; }
      S.items = more ? S.items.concat(j.items) : j.items; S.pages = j.pages;
      renderList();
    });
  }
  function renderList() {
    var box = $('#mbx-list');
    if (!S.items.length) { box.innerHTML = '<p class="mbx-empty">' + (S.q ? 'Aucun message trouvé.' : 'Aucun message.') + '</p>'; return; }
    var sent = (S.folders.filter(function (f) { return f.name === S.folder; })[0] || {}).role === 'sent';
    box.innerHTML = S.items.map(function (m) {
      var p = sent ? (m.to[0] ? 'À : ' + who(m.to[0]) : '') : who(m.from);
      return '<button type="button" class="mbx-it' + (m.seen ? '' : ' new') + (S.cur && S.cur.uid === m.uid ? ' on' : '') + '" data-uid="' + m.uid + '">' +
        '<span class="mbx-av">' + esc((p || '?').replace(/^À : /, '').charAt(0).toUpperCase()) + '</span>' +
        '<span class="mbx-itb"><span class="mbx-l1"><b>' + esc(p) + '</b><small>' + esc(m.date) + '</small></span>' +
        '<span class="mbx-l2">' + (m.answered ? '<em>Répondu</em> ' : '') + (m.att ? '<em>PJ</em> ' : '') + esc(m.subject || '(sans objet)') + '</span></span></button>';
    }).join('') + (S.page + 1 < S.pages ? '<button type="button" class="mbx-more">Messages plus anciens</button>' : '');
    box.querySelectorAll('[data-uid]').forEach(function (b) { b.onclick = function () { openMsg(+b.dataset.uid); }; });
    var more = box.querySelector('.mbx-more'); if (more) more.onclick = function () { more.textContent = 'Chargement…'; S.page++; loadList(true); };
  }

  // ── Lecture ──
  function openMsg(uid, img) {
    var rd = $('#mbx-read'); view('read');
    rd.innerHTML = '<div class="mbx-skel big"></div>';
    var it = S.items.filter(function (m) { return m.uid === uid; })[0];
    if (it && !it.seen) { it.seen = true; var f = S.folders.filter(function (x) { return x.name === S.folder; })[0]; if (f && f.unseen) { f.unseen--; renderFolders(); } }
    S.cur = { uid: uid }; renderList();
    get({ mbx: 'read', acc: S.acc, f: S.folder, uid: uid, img: img ? 1 : '' }).then(function (j) {
      if (!j.ok) { rd.innerHTML = '<p class="mbx-err">' + esc(j.error) + '</p>'; return; }
      S.cur = j;
      var others = S.folders.filter(function (f) { return f.name !== S.folder; });
      rd.innerHTML =
        '<div class="mbx-rbar"><button type="button" class="mbx-back">Retour</button>' +
        '<button type="button" data-a="reply">Répondre</button><button type="button" data-a="all">Répondre à tous</button><button type="button" data-a="fwd">Transférer</button>' +
        '<button type="button" data-a="unseen">Non lu</button><button type="button" data-a="delete" class="mbx-danger">Supprimer</button>' +
        (others.length ? '<select class="mbx-move"><option value="">Déplacer vers…</option>' + others.map(function (f) { return '<option value="' + esc(f.name) + '">' + esc(f.label) + '</option>'; }).join('') + '</select>' : '') + '</div>' +
        '<h2 class="mbx-subj">' + esc(j.subject || '(sans objet)') + '</h2>' +
        '<div class="mbx-meta"><span class="mbx-av big">' + esc(who(j.from[0]).charAt(0).toUpperCase() || '?') + '</span><div><b>' + esc(who(j.from[0])) + '</b> <small>&lt;' + esc(j.from[0] ? j.from[0].email : '') + '&gt;</small>' +
        '<small>À : ' + esc(j.to.map(who).join(', ')) + (j.cc.length ? ' · Cc : ' + esc(j.cc.map(who).join(', ')) : '') + '</small><small>' + esc(j.date) + '</small></div></div>' +
        (j.remote && !img ? '<div class="mbx-img">Les images extérieures sont masquées (protection contre le pistage). <button type="button" class="mbx-showimg">Afficher les images</button></div>' : '') +
        (j.attachments.length ? '<div class="mbx-atts">' + j.attachments.map(function (a) { return '<a href="' + esc(url({ mbx: 'att', acc: S.acc, f: S.folder, uid: j.uid, i: a.i })) + '" download><b>' + esc(a.name) + '</b><small>' + size(a.size) + '</small></a>'; }).join('') + '</div>' : '') +
        '<iframe class="mbx-frame" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" aria-label="Contenu du message"></iframe>';
      var fr = rd.querySelector('iframe');
      fr.srcdoc = j.doc;
      fr.onload = function () { try { var h = fr.contentDocument.documentElement.scrollHeight; fr.style.height = Math.max(240, h + 20) + 'px'; } catch (e) { fr.style.height = '70vh'; } };
      rd.querySelector('.mbx-back').onclick = function () { view('list'); };
      var si = rd.querySelector('.mbx-showimg'); if (si) si.onclick = function () { openMsg(uid, true); };
      rd.querySelectorAll('[data-a]').forEach(function (b) { b.onclick = function () { action(b.dataset.a); }; });
      var mv = rd.querySelector('.mbx-move'); if (mv) mv.onchange = function () { if (mv.value) act('move', { to: mv.value }); };
    });
  }
  function act(a, extra) {
    var uid = S.cur.uid, data = { mbx_act: a, f: S.folder, uids: uid };
    for (var k in extra || {}) data[k] = extra[k];
    return post(data).then(function (j) {
      if (!j.ok) { toast(j.error, true); return; }
      if (a === 'delete' || a === 'move') {
        S.items = S.items.filter(function (m) { return m.uid !== uid; }); S.cur = null;
        $('#mbx-read').innerHTML = '<p class="mbx-pick">' + (a === 'delete' ? 'Message mis à la corbeille.' : 'Message déplacé.') + '</p>'; renderList(); view('list');
      } else if (a === 'unseen') {
        S.items.forEach(function (m) { if (m.uid === uid) m.seen = false; }); renderList(); toast('Marqué comme non lu'); view('list');
      }
    });
  }
  function action(a) {
    var j = S.cur; if (!j) return;
    if (a === 'unseen' || a === 'delete') return act(a);
    var me = (CFG.accounts.filter(function (x) { return x.id === S.acc; })[0] || {}).email || '';
    var rt = (j.reply_to.length ? j.reply_to : j.from).map(function (x) { return x.email; });
    var cc = a === 'all' ? j.to.concat(j.cc).map(function (x) { return x.email; }).filter(function (e) { return e && e.toLowerCase() !== me.toLowerCase() && rt.indexOf(e) < 0; }) : [];
    var subj = j.subject || '';
    var head = 'Le ' + j.date + ', ' + who(j.from[0]) + ' a écrit :\n';
    if (a === 'fwd') compose({ mode: 'forward', subject: /^(tr|fwd?)\s*:/i.test(subj) ? subj : 'Tr : ' + subj, quote: '---------- Message transféré ----------\nDe : ' + who(j.from[0]) + ' <' + (j.from[0] || {}).email + '>\nDate : ' + j.date + '\nObjet : ' + subj + '\n\n' + j.quote, origUid: j.uid, atts: j.attachments.length });
    else compose({ mode: 'reply', to: rt.join(', '), cc: cc.join(', '), subject: /^re\s*:/i.test(subj) ? subj : 'Re : ' + subj, quote: head + j.quote, origUid: j.uid });
  }

  // ── Écrire ──
  function compose(o) {
    o = o || {};
    var files = [];
    var w = document.createElement('div'); w.className = 'mbx-comp';
    w.innerHTML = '<form><div class="mbx-chead"><b>' + (o.mode === 'reply' ? 'Répondre' : o.mode === 'forward' ? 'Transférer' : 'Nouveau message') + '</b><button type="button" class="mbx-x">Fermer</button></div>' +
      (CFG.accounts.length > 1 ? '<label>De<select name="acc">' + CFG.accounts.map(function (a) { return '<option value="' + esc(a.id) + '"' + (a.id === S.acc ? ' selected' : '') + '>' + esc(a.email) + '</option>'; }).join('') + '</select></label>' : '') +
      '<label>À<input name="to" type="text" inputmode="email" autocomplete="email" required placeholder="adresse@exemple.fr (plusieurs : séparez par une virgule)"></label>' +
      '<label class="mbx-cc"' + (o.cc ? '' : ' hidden') + '>Cc<input name="cc" type="text" inputmode="email"></label>' + (o.cc ? '' : '<button type="button" class="mbx-addcc">+ Ajouter Cc</button>') +
      '<label>Objet<input name="subject" maxlength="250"></label>' +
      '<textarea name="body" rows="9" placeholder="Votre message…"></textarea>' +
      (o.quote ? '<details class="mbx-q"><summary>Message d\'origine inclus' + (o.atts ? ' (avec ' + o.atts + ' pièce' + (o.atts > 1 ? 's' : '') + ' jointe' + (o.atts > 1 ? 's' : '') + ')' : '') + '</summary><pre></pre></details>' : '') +
      '<div class="mbx-files"></div>' +
      '<div class="mbx-cfoot"><label class="mbx-attach">Joindre un fichier<input type="file" multiple hidden></label><p class="mbx-err" hidden></p><button type="submit" class="btn btn-primary">Envoyer</button></div></form>';
    document.body.appendChild(w); document.documentElement.classList.add('mbx-noscroll');
    var f = w.querySelector('form');
    f.to.value = o.to || ''; f.subject.value = o.subject || ''; if (o.cc) f.cc.value = o.cc;
    if (o.quote) w.querySelector('pre').textContent = o.quote;
    (o.to ? f.body : f.to).focus();
    var addcc = w.querySelector('.mbx-addcc'); if (addcc) addcc.onclick = function () { w.querySelector('.mbx-cc').hidden = false; addcc.remove(); f.cc.focus(); };
    function close() { w.remove(); document.documentElement.classList.remove('mbx-noscroll'); }
    w.querySelector('.mbx-x').onclick = function () { if (!f.body.value.trim() || w.dataset.sure) close(); else { w.dataset.sure = 1; this.textContent = 'Fermer sans envoyer'; } };
    var fin = w.querySelector('.mbx-attach input');
    fin.onchange = function () { [].forEach.call(fin.files, function (x) { files.push(x); }); fin.value = ''; showFiles(); };
    function showFiles() {
      w.querySelector('.mbx-files').innerHTML = files.map(function (x, i) { return '<span>' + esc(x.name) + ' <small>' + size(x.size) + '</small><button type="button" data-i="' + i + '">&times;</button></span>'; }).join('');
      w.querySelectorAll('.mbx-files [data-i]').forEach(function (b) { b.onclick = function () { files.splice(+b.dataset.i, 1); showFiles(); }; });
    }
    f.onsubmit = function (e) {
      e.preventDefault();
      var err = w.querySelector('.mbx-err'); err.hidden = true;
      var btn = f.querySelector('[type=submit]');
      // Sans objet (ou presque vide), les messageries rangent souvent l'email dans les indésirables
      if (!f.subject.value.trim() && !w.dataset.nosubj) {
        w.dataset.nosubj = 1;
        err.textContent = 'Ajoutez un objet : sans objet, le message arrive souvent dans les indésirables. Cliquez encore sur « Envoyer » pour l\'envoyer quand même.';
        err.hidden = false; f.subject.focus(); return;
      }
      btn.disabled = true; btn.textContent = 'Envoi…';
      if (f.acc) S.acc = f.acc.value;
      post({ mbx_send: 1, to: f.to.value, cc: f.cc ? f.cc.value : '', subject: f.subject.value, body: f.body.value, quote: o.quote || '', mode: o.mode || 'new', orig_uid: o.origUid || '', orig_f: S.folder }, files).then(function (j) {
        if (j.ok) { close(); toast('Message envoyé'); if (o.mode === 'reply') S.items.forEach(function (m) { if (m.uid === o.origUid) m.answered = true; }); renderList(); }
        else { btn.disabled = false; btn.textContent = 'Envoyer'; err.textContent = j.error || 'Échec de l\'envoi'; err.hidden = false; }
      });
    };
  }

  // ── Barre du haut ──
  var accSel = $('#mbx-acc');
  if (accSel) { accSel.value = S.acc; accSel.onchange = function () { S.acc = accSel.value; try { localStorage.setItem('mbx_acc', S.acc); } catch (e) {} S.folder = 'INBOX'; S.cur = null; $('#mbx-read').innerHTML = '<p class="mbx-pick">Choisissez un message.</p>'; loadFolders().then(function () { loadList(); }); }; }
  $('#mbx-new').onclick = function () { compose({}); };
  $('#mbx-refresh').onclick = function () { loadFolders(); loadList(); };
  var sq = $('#mbx-q'), t = 0;
  sq.oninput = function () { clearTimeout(t); t = setTimeout(function () { S.q = sq.value.trim(); loadList(); }, 450); };
  $('#mbx-fbtn').onclick = function () { view(app.dataset.view === 'folders' ? 'list' : 'folders'); };
  view('list');
  loadFolders().then(function () { loadList(); });
})();
