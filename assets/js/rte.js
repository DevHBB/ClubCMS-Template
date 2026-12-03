/**
 * ClubCMS — Éditeur de texte enrichi (blocs « Paragraphe »)
 * S'accroche automatiquement à chaque .be-wysiwyg[contenteditable] (blocs existants et nouveaux).
 * La valeur est recopiée dans le champ caché #<id>-val à chaque modification.
 */
(function () {
  'use strict';
  var CFG = window.RTE_CFG || {};

  // ── Icônes SVG ───────────────────────────────────────────────
  var P = {
    undo: '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/>',
    redo: '<path d="m15 14 5-5-5-5"/><path d="M20 9H9a5 5 0 0 0 0 10h3"/>',
    bold: '<path d="M7 5h6a3.5 3.5 0 0 1 0 7H7z"/><path d="M7 12h7a3.5 3.5 0 0 1 0 7H7z"/>',
    italic: '<path d="M14 5h-4M14 19h-4M14.5 5 9.5 19"/>',
    underline: '<path d="M7 4v7a5 5 0 0 0 10 0V4"/><path d="M5 20h14"/>',
    strike: '<path d="M5 12h14"/><path d="M16 6.5A4 4 0 0 0 12 5c-2.5 0-4 1.3-4 3 0 1.2.7 2 2 2.6M8 17.5A4.5 4.5 0 0 0 12 19c2.6 0 4.2-1.3 4.2-3.2 0-.7-.2-1.3-.6-1.8"/>',
    color: '<path d="m6 16 6-12 6 12"/><path d="M8.2 12h7.6"/>',
    hilite: '<path d="m9 11-5 5v4h4l5-5"/><path d="m13 7 4 4"/><path d="M10 10 16 4l4 4-6 6"/>',
    left: '<path d="M4 6h16M4 10h10M4 14h16M4 18h10"/>',
    center: '<path d="M4 6h16M7 10h10M4 14h16M7 18h10"/>',
    right: '<path d="M4 6h16M10 10h10M4 14h16M10 18h10"/>',
    justify: '<path d="M4 6h16M4 10h16M4 14h16M4 18h16"/>',
    ul: '<circle cx="5" cy="7" r="1"/><circle cx="5" cy="12" r="1"/><circle cx="5" cy="17" r="1"/><path d="M9 7h11M9 12h11M9 17h11"/>',
    ol: '<path d="M4 5h1.5v4M4 9h3M4 14.5c0-.8.7-1.5 1.5-1.5S7 13.7 7 14.5c0 1-3 2-3 3.5h3"/><path d="M10 7h10M10 12h10M10 17h10"/>',
    indent: '<path d="M4 6h16M10 10h10M10 14h10M4 18h16"/><path d="m4 9 3 3-3 3"/>',
    outdent: '<path d="M4 6h16M10 10h10M10 14h10M4 18h16"/><path d="m7 9-3 3 3 3"/>',
    quote: '<path d="M7 7H4v5h3v1a3 3 0 0 1-3 3M17 7h-3v5h3v1a3 3 0 0 1-3 3"/>',
    link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
    unlink: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/><path d="M3 3l18 18"/>',
    image: '<rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/>',
    button: '<rect x="3" y="7" width="18" height="10" rx="5"/><path d="M8 12h8"/>',
    hr: '<path d="M3 12h18"/><path d="M8 7h8M8 17h8" opacity=".35"/>',
    table: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M3 15h18M9 4v16M15 4v16"/>',
    clear: '<path d="M6 5h12M12 5 9 19"/><path d="m15 14 5 5M20 14l-5 5"/>',
    code: '<path d="m8 8-4 4 4 4M16 8l4 4-4 4M14 5l-4 14"/>',
    full: '<path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/>',
    trash: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
    upload: '<path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>'
  };
  function ico(n) { return '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + P[n] + '</svg>'; }

  // ── Styles de l'éditeur (injectés une fois) ──────────────────
  var css = ''
    + '.rte{position:relative;border:1.5px solid #e2e8f0;border-radius:12px;background:#fff}'
    + '.rte:focus-within{border-color:var(--accent,var(--color-primary,#e3122d))}'
    + '.rte-bar{display:flex;flex-wrap:wrap;align-items:center;gap:2px;padding:6px;border-bottom:1px solid #eef2f6;background:#f8fafc;border-radius:12px 12px 0 0;position:sticky;top:64px;z-index:5}'
    + '.rte-b{position:relative;display:inline-grid;place-items:center;min-width:32px;height:32px;padding:0 6px;border:0;border-radius:8px;background:none;color:#334155;cursor:pointer;font:600 13px/1 inherit}'
    + '.rte-b:hover{background:#e9eef5}.rte-b.on{background:color-mix(in srgb,var(--accent,#e3122d) 14%,#fff);color:var(--accent,#e3122d)}'
    + '.rte-b .sw{position:absolute;left:8px;right:8px;bottom:4px;height:3px;border-radius:2px}'
    + '.rte-sep{width:1px;height:22px;background:#e2e8f0;margin:0 4px}'
    + '.rte-sel{width:auto!important;flex:none;margin:0!important;height:32px!important;border:1px solid #e2e8f0;border-radius:8px;background:#fff;padding:0 6px;font-size:13px;color:#334155;cursor:pointer}'
    + '.rte [data-tip]:hover::after{content:attr(data-tip);position:absolute;left:50%;top:calc(100% + 6px);transform:translateX(-50%);white-space:nowrap;padding:5px 10px;border-radius:999px;background:var(--accent,#e3122d);color:#fff;font:700 11px/1 inherit;letter-spacing:.02em;pointer-events:none;z-index:30;box-shadow:0 6px 16px rgba(0,0,0,.18)}'
    + '.rte .be-wysiwyg{border:0!important;border-radius:0 0 12px 12px!important;min-height:180px!important;padding:16px 18px!important;font-size:15px!important;line-height:1.75!important;outline:none;display:flow-root}'
    + '.rte .be-wysiwyg img{max-width:100%;height:auto;cursor:pointer}.rte .be-wysiwyg img.rte-pick{outline:3px solid var(--accent,#e3122d);outline-offset:2px}'
    + '.rte .be-wysiwyg blockquote{margin:1rem 0;padding:.6rem 1rem;border-left:4px solid var(--accent,#e3122d);background:#f8fafc;border-radius:0 10px 10px 0}'
    + '.rte .be-wysiwyg h2,.rte .be-wysiwyg h3,.rte .be-wysiwyg h4{margin:1rem 0 .5rem;line-height:1.15}.rte .be-wysiwyg p{margin:0 0 .8rem}'
    + '.rte .be-wysiwyg table{border-collapse:collapse;width:100%}.rte .be-wysiwyg td,.rte .be-wysiwyg th{border:1px solid #e2e8f0;padding:8px}'
    + '.rte .be-wysiwyg:empty::before{content:"Écrivez votre texte ici…";color:#94a3b8}'
    + '.rte-src{display:none;width:100%;min-height:220px;border:0;border-radius:0 0 12px 12px;padding:14px;font:13px/1.6 ui-monospace,Consolas,monospace;background:#0f172a;color:#e2e8f0;resize:vertical}'
    + '.rte.src .rte-src{display:block}.rte.src .be-wysiwyg{display:none}.rte.src .rte-b:not([data-a=code]),.rte.src .rte-sel{opacity:.35;pointer-events:none}'
    + '.rte.full{position:fixed;inset:12px;z-index:9999;display:flex;flex-direction:column;box-shadow:0 30px 80px rgba(0,0,0,.35)}.rte.full .be-wysiwyg,.rte.full .rte-src{flex:1;overflow:auto}.rte.full .rte-bar{position:static}'
    + '.rte-img{display:none;flex-wrap:wrap;align-items:center;gap:4px;padding:6px 8px;border-bottom:1px solid #eef2f6;background:#fff7ed;font-size:12px;color:#9a3412}'
    + '.rte-img.show{display:flex}.rte-img b{margin-right:6px}'
    + '.rte-pop{position:fixed;z-index:10001;left:50%;top:50%;transform:translate(-50%,-50%);width:min(380px,calc(100vw - 24px));max-height:calc(100vh - 24px);overflow:auto;background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 30px 80px rgba(15,23,42,.35);padding:18px;display:none}'
    + '.rte-veil{position:fixed;inset:0;z-index:10000;background:rgba(15,23,42,.45);display:none}.rte-veil.show{display:block}'
    + '.rte-pop.show{display:block}.rte-pop h4{margin:0 0 10px;font-size:13px;color:#0f172a}'
    + '.rte-pop label{display:block;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.05em;margin:8px 0 4px}'
    + '.rte-pop input[type=text],.rte-pop input[type=url]{width:100%;height:36px;border:1.5px solid #e2e8f0;border-radius:9px;padding:0 10px;font-size:14px}'
    + '.rte-pop .ck{display:flex;align-items:center;gap:6px;text-transform:none;letter-spacing:0;font-weight:500;font-size:13px;color:#334155}'
    + '.rte-pop .ck input{width:auto;height:auto;margin:0}'
    + '.rte-seg{display:flex;gap:4px;flex-wrap:wrap}.rte-seg button{flex:1;height:32px;border:1.5px solid #e2e8f0;border-radius:8px;background:#fff;font-size:12px;font-weight:600;color:#334155;cursor:pointer;padding:0 8px}'
    + '.rte-seg button.on{border-color:var(--accent,#e3122d);color:var(--accent,#e3122d);background:color-mix(in srgb,var(--accent,#e3122d) 8%,#fff)}'
    + '.rte-act{display:flex;justify-content:flex-end;gap:6px;margin-top:12px}.rte-act button{height:34px;padding:0 14px;border-radius:9px;border:0;font-weight:700;font-size:13px;cursor:pointer}'
    + '.rte-act .ok{background:var(--accent,#e3122d);color:#fff}.rte-act .no{background:#f1f5f9;color:#334155}'
    + '.rte-sws{display:grid;grid-template-columns:repeat(8,1fr);gap:6px}.rte-sws button{aspect-ratio:1;border-radius:8px;border:1.5px solid rgba(0,0,0,.1);cursor:pointer}'
    + '.rte-sws button.none{background:linear-gradient(135deg,#fff 45%,#ef4444 45% 55%,#fff 55%)}'
    + '.rte-drop{display:flex;flex-direction:column;align-items:center;gap:6px;padding:16px;border:2px dashed #cbd5e1;border-radius:12px;color:#64748b;font-size:13px;cursor:pointer;text-align:center}'
    + '.rte-drop:hover{border-color:var(--accent,#e3122d);color:var(--accent,#e3122d)}.rte-msg{font-size:12px;margin-top:6px;color:#64748b}'
    + '@media(max-width:700px){.rte-bar{top:56px}.rte-b{min-width:30px;height:30px}.rte-sel{max-width:110px}}';
  var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);

  try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) {}

  function accent() {
    var s = getComputedStyle(document.documentElement);
    return (s.getPropertyValue('--accent') || s.getPropertyValue('--color-primary') || '#e3122d').trim() || '#e3122d';
  }
  var COLORS = ['', '#0f172a', '#334155', '#64748b', '#94a3b8', '#e2e8f0', '#ffffff', 'ACC',
                '#e3122d', '#f97316', '#f59e0b', '#16a34a', '#0d9488', '#0ea5e9', '#2563eb', '#7c3aed',
                '#db2777', '#7f1d1d', '#78350f', '#14532d', '#1e3a8a', '#fde68a', '#bbf7d0', '#bfdbfe'];
  var SIZES = [['', 'Taille'], ['.85em', 'Petit'], ['1em', 'Normal'], ['1.25em', 'Grand'], ['1.6em', 'Très grand'], ['2.2em', 'Énorme']];
  var BLOCKS = [['', 'Style'], ['p', 'Texte normal'], ['h2', 'Grand titre'], ['h3', 'Titre moyen'], ['h4', 'Petit titre'], ['blockquote', 'Citation']];

  // ── Sélection mémorisée (les fenêtres d'options prennent le focus) ──
  var saved = null;
  document.addEventListener('selectionchange', function () {
    var s = window.getSelection(); if (!s.rangeCount) return;
    var r = s.getRangeAt(0), n = r.commonAncestorContainer;
    var ed = (n.nodeType === 1 ? n : n.parentNode); ed = ed && ed.closest ? ed.closest('.rte .be-wysiwyg') : null;
    if (ed) { saved = r.cloneRange(); refresh(ed); }
  });
  function restore(ed) {
    ed.focus();
    var s = window.getSelection();
    if (saved && ed.contains(saved.commonAncestorContainer)) { s.removeAllRanges(); s.addRange(saved); }
    else { var r = document.createRange(); r.selectNodeContents(ed); r.collapse(false); s.removeAllRanges(); s.addRange(r); }
  }
  function sync(ed) {
    var v = document.getElementById(ed.id + '-val');
    if (v) v.value = ed.innerHTML.replace(/\s?class="(rte-pick)?"/g, '');
  }
  function exec(ed, cmd, val, css) {
    restore(ed);
    try { document.execCommand('styleWithCSS', false, !!css); } catch (e) {}
    document.execCommand(cmd, false, val == null ? null : val);
    try { document.execCommand('styleWithCSS', false, false); } catch (e) {}
    sync(ed); refresh(ed);
  }
  // Insertion directe dans le DOM (insertHTML réécrit les styles des boutons et images)
  function insert(ed, html) {
    restore(ed);
    var s = window.getSelection(), r = s.getRangeAt(0);
    r.deleteContents();
    var t = document.createElement('template'); t.innerHTML = html;
    var frag = t.content, last = frag.lastChild;
    r.insertNode(frag);
    if (last) { r = document.createRange(); r.setStartAfter(last); r.collapse(true); s.removeAllRanges(); s.addRange(r); saved = r.cloneRange(); }
    ed.dispatchEvent(new Event('input')); sync(ed);
  }
  function esc(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
  function selText() { return saved ? saved.toString() : ''; }

  // État des boutons (gras actif, etc.)
  var STATES = { bold: 'bold', italic: 'italic', underline: 'underline', strike: 'strikeThrough', ul: 'insertUnorderedList', ol: 'insertOrderedList', left: 'justifyLeft', center: 'justifyCenter', right: 'justifyRight', justify: 'justifyFull' };
  function refresh(ed) {
    var w = ed.closest('.rte'); if (!w) return;
    Object.keys(STATES).forEach(function (k) {
      var b = w.querySelector('[data-a="' + k + '"]'); if (!b) return;
      var on = false; try { on = document.queryCommandState(STATES[k]); } catch (e) {}
      b.classList.toggle('on', on);
    });
  }

  // Taille : on passe par fontSize 7 puis on remplace par un vrai style
  function setSize(ed, size) {
    restore(ed);
    document.execCommand('fontSize', false, '7');
    ed.querySelectorAll('font[size="7"]').forEach(function (f) {
      var sp = document.createElement('span');
      if (size && size !== '1em') sp.style.fontSize = size;
      while (f.firstChild) sp.appendChild(f.firstChild);
      f.parentNode.replaceChild(sp, f);
    });
    sync(ed);
  }

  // ── Fenêtres d'options ───────────────────────────────────────
  function pop(w, html, onOpen) {
    var p = w._pop;
    p.innerHTML = html; p.classList.add('show'); w._veil.classList.add('show');
    p.querySelectorAll('.rte-seg').forEach(function (g) {
      g.addEventListener('click', function (e) {
        var b = e.target.closest('button'); if (!b) return;
        g.querySelectorAll('button').forEach(function (x) { x.classList.remove('on'); }); b.classList.add('on');
      });
    });
    var no = p.querySelector('.no'); if (no) no.onclick = function () { closePop(w); };
    if (onOpen) onOpen(p);
    var f = p.querySelector('input[type=text],input[type=url]'); if (f) setTimeout(function () { f.focus(); }, 30);
  }
  function closePop(w) { if (!w._pop) return; w._pop.classList.remove('show'); w._pop.innerHTML = ''; w._veil.classList.remove('show'); }
  function seg(name, opts, cur) {
    return '<div class="rte-seg" data-n="' + name + '">' + opts.map(function (o) { return '<button type="button" data-v="' + o[0] + '"' + (o[0] === cur ? ' class="on"' : '') + '>' + o[1] + '</button>'; }).join('') + '</div>';
  }
  function segVal(p, name) { var b = p.querySelector('.rte-seg[data-n="' + name + '"] .on'); return b ? b.dataset.v : ''; }

  function colorPop(w, ed, cmd) {
    var acc = accent();
    var h = '<h4>' + (cmd === 'foreColor' ? 'Couleur du texte' : 'Surligner le texte') + '</h4><div class="rte-sws">'
      + COLORS.map(function (c) {
          if (c === '') return '<button type="button" class="none" data-c="" aria-label="Aucune"></button>';
          var v = c === 'ACC' ? acc : c;
          return '<button type="button" data-c="' + v + '" style="background:' + v + '" aria-label="' + v + '"></button>';
        }).join('')
      + '</div><label>Autre couleur</label><input type="color" value="' + acc + '" style="width:100%;height:36px;border:0;padding:0;cursor:pointer">'
      + '<div class="rte-act"><button type="button" class="no">Fermer</button></div>';
    pop(w, h, function (p) {
      function apply(c) {
        if (!c) { exec(ed, cmd === 'foreColor' ? 'removeFormat' : 'hiliteColor', cmd === 'foreColor' ? null : 'transparent', true); }
        else exec(ed, cmd, c, true);
        var sw = w.querySelector('[data-a="' + (cmd === 'foreColor' ? 'color' : 'hilite') + '"] .sw'); if (sw) sw.style.background = c || 'transparent';
        closePop(w);
      }
      p.querySelectorAll('.rte-sws button').forEach(function (b) { b.onclick = function () { apply(b.dataset.c); }; });
      p.querySelector('input[type=color]').onchange = function () { apply(this.value); };
    });
  }

  function btnStyle(kind) {
    var a = 'var(--accent,var(--color-primary,#e3122d))';
    if (kind === 'outline') return 'display:inline-block;padding:.75em 1.6em;border-radius:999px;border:2px solid ' + a + ';color:' + a + ';font-weight:700;text-decoration:none';
    return 'display:inline-block;padding:.8em 1.7em;border-radius:999px;background:' + a + ';color:var(--accent-ink,#fff);font-weight:700;text-decoration:none';
  }
  function linkPop(w, ed, asButton) {
    var t = selText();
    var h = '<h4>' + (asButton ? 'Ajouter un bouton' : 'Ajouter un lien') + '</h4>'
      + '<label>Texte affiché</label><input type="text" data-f="txt" value="' + esc(t) + '" placeholder="' + (asButton ? 'Ex : Réserver un roulage' : 'Ex : en savoir plus') + '">'
      + '<label>Adresse (lien)</label><input type="text" data-f="url" placeholder="https://… ou /planning">'
      + '<label>Apparence</label>' + seg('kind', [['link', 'Lien'], ['btn', 'Bouton plein'], ['outline', 'Bouton contour']], asButton ? 'btn' : 'link')
      + '<label class="ck"><input type="checkbox" data-f="blank"> Ouvrir dans un nouvel onglet</label>'
      + '<div class="rte-act"><button type="button" class="no">Annuler</button><button type="button" class="ok">Insérer</button></div>';
    pop(w, h, function (p) {
      p.querySelector('.ok').onclick = function () {
        var url = p.querySelector('[data-f=url]').value.trim(); if (!url) { p.querySelector('[data-f=url]').focus(); return; }
        if (!/^(https?:|mailto:|tel:|\/|#)/i.test(url)) url = (/^[\w.-]+\.[a-z]{2,}/i.test(url) ? 'https://' : '/') + url;
        var txt = p.querySelector('[data-f=txt]').value.trim() || url;
        var kind = segVal(p, 'kind'), blank = p.querySelector('[data-f=blank]').checked;
        var attrs = ' href="' + esc(url) + '"' + (blank ? ' target="_blank" rel="noopener"' : '');
        var html = kind === 'link'
          ? '<a' + attrs + '>' + esc(txt) + '</a>'
          : (t ? '' : '') + '<a' + attrs + ' style="' + btnStyle(kind) + '">' + esc(txt) + '</a>&nbsp;';
        closePop(w); insert(ed, html);
      };
    });
  }

  function imgStyle(size, pos, round) {
    var s = 'max-width:100%;height:auto;';
    var wmap = { s: '33%', m: '50%', l: '100%' };
    s += 'width:' + (wmap[size] || '100%') + ';';
    if (pos === 'left') s += 'float:left;margin:.3rem 1.25rem 1rem 0;';
    else if (pos === 'right') s += 'float:right;margin:.3rem 0 1rem 1.25rem;';
    else s += 'display:block;margin:1.25rem auto;';
    if (round) s += 'border-radius:14px;';
    return s;
  }
  function imgPop(w, ed) {
    var h = '<h4>Ajouter une image</h4>'
      + '<div class="rte-drop" data-f="drop">' + ico('upload') + '<b>Choisir une image sur l\'ordinateur</b><span>ou la glisser ici</span><input type="file" accept="image/png,image/jpeg,image/webp,image/gif" hidden></div>'
      + '<div class="rte-msg" data-f="msg"></div>'
      + '<label>… ou adresse d\'une image</label><input type="text" data-f="url" placeholder="https://…">'
      + '<label>Taille</label>' + seg('size', [['s', 'Petite'], ['m', 'Moyenne'], ['l', 'Pleine largeur']], 'l')
      + '<label>Position</label>' + seg('pos', [['left', 'À gauche du texte'], ['center', 'Centrée'], ['right', 'À droite du texte']], 'center')
      + '<label class="ck"><input type="checkbox" data-f="round" checked> Coins arrondis</label>'
      + '<div class="rte-act"><button type="button" class="no">Annuler</button><button type="button" class="ok">Insérer</button></div>';
    pop(w, h, function (p) {
      var drop = p.querySelector('[data-f=drop]'), file = drop.querySelector('input'), msg = p.querySelector('[data-f=msg]'), url = p.querySelector('[data-f=url]');
      drop.onclick = function () { file.click(); };
      function send(f) {
        if (!f) return;
        if (!CFG.upload) { msg.textContent = 'Envoi indisponible ici : collez l\'adresse de l\'image.'; return; }
        var tok = document.querySelector('input[name=csrf_token]');
        var fd = new FormData(); fd.append('image', f); if (tok) fd.append('csrf_token', tok.value);
        msg.textContent = 'Envoi en cours…';
        fetch(CFG.upload, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
          if (j.ok) { url.value = j.url; msg.textContent = 'Image prête. Choisissez la taille puis « Insérer ».'; }
          else msg.textContent = j.error || 'Envoi impossible.';
        }).catch(function () { msg.textContent = 'Envoi impossible.'; });
      }
      file.onchange = function () { send(file.files[0]); };
      drop.ondragover = function (e) { e.preventDefault(); };
      drop.ondrop = function (e) { e.preventDefault(); send(e.dataTransfer.files[0]); };
      p.querySelector('.ok').onclick = function () {
        if (!url.value.trim()) { msg.textContent = 'Choisissez d\'abord une image.'; return; }
        var html = '<img src="' + esc(url.value.trim()) + '" alt="" style="' + imgStyle(segVal(p, 'size'), segVal(p, 'pos'), p.querySelector('[data-f=round]').checked) + '">';
        closePop(w); insert(ed, html);
      };
    });
  }

  function tablePop(w, ed) {
    var h = '<h4>Ajouter un tableau</h4><label>Colonnes</label>' + seg('c', [['2', '2'], ['3', '3'], ['4', '4']], '2')
      + '<label>Lignes</label>' + seg('r', [['2', '2'], ['3', '3'], ['4', '4'], ['6', '6']], '3')
      + '<label class="ck"><input type="checkbox" data-f="head" checked> Première ligne en titre</label>'
      + '<div class="rte-act"><button type="button" class="no">Annuler</button><button type="button" class="ok">Insérer</button></div>';
    pop(w, h, function (p) {
      p.querySelector('.ok').onclick = function () {
        var c = +segVal(p, 'c'), r = +segVal(p, 'r'), hd = p.querySelector('[data-f=head]').checked;
        var cell = 'border:1px solid #e2e8f0;padding:.6rem .8rem;text-align:left';
        var t = '<table style="width:100%;border-collapse:collapse;margin:1rem 0">';
        for (var i = 0; i < r; i++) {
          t += '<tr>';
          for (var j = 0; j < c; j++) t += (hd && i === 0) ? '<th style="' + cell + ';background:#f1f5f9">Titre</th>' : '<td style="' + cell + '">&nbsp;</td>';
          t += '</tr>';
        }
        closePop(w); insert(ed, t + '</table><p><br></p>');
      };
    });
  }

  // ── Barre « image sélectionnée » ────────────────────────────
  function imgBar(w, ed, img) {
    var bar = w.querySelector('.rte-img');
    w.querySelectorAll('img.rte-pick').forEach(function (i) { i.classList.remove('rte-pick'); });
    if (!img) { bar.classList.remove('show'); return; }
    img.classList.add('rte-pick');
    var st = img.getAttribute('style') || '';
    var size = /width:\s*33%/.test(st) ? 's' : /width:\s*50%/.test(st) ? 'm' : 'l';
    var pos = /float:\s*left/.test(st) ? 'left' : /float:\s*right/.test(st) ? 'right' : 'center';
    var round = /border-radius/.test(st);
    bar.innerHTML = '<b>Image :</b>'
      + [['s', 'Petite'], ['m', 'Moyenne'], ['l', 'Pleine largeur']].map(function (o) { return '<button type="button" class="rte-b' + (o[0] === size ? ' on' : '') + '" data-size="' + o[0] + '">' + o[1] + '</button>'; }).join('')
      + '<span class="rte-sep"></span>'
      + [['left', ico('left'), 'Texte à droite'], ['center', ico('center'), 'Centrée'], ['right', ico('right'), 'Texte à gauche']].map(function (o) { return '<button type="button" class="rte-b' + (o[0] === pos ? ' on' : '') + '" data-pos="' + o[0] + '" data-tip="' + o[2] + '">' + o[1] + '</button>'; }).join('')
      + '<span class="rte-sep"></span><button type="button" class="rte-b' + (round ? ' on' : '') + '" data-round="1">Arrondi</button>'
      + '<button type="button" class="rte-b" data-del="1" data-tip="Supprimer l\'image" style="color:#dc2626">' + ico('trash') + '</button>';
    bar.classList.add('show');
    bar.onclick = function (e) {
      var b = e.target.closest('button'); if (!b) return;
      if (b.dataset.del) { img.remove(); sync(ed); imgBar(w, ed, null); return; }
      if (b.dataset.size) size = b.dataset.size;
      if (b.dataset.pos) pos = b.dataset.pos;
      if (b.dataset.round) round = !round;
      img.setAttribute('style', imgStyle(size, pos, round)); sync(ed); imgBar(w, ed, img);
    };
  }

  // ── Construction de l'éditeur ────────────────────────────────
  var TOOLS = [
    ['undo', 'Annuler'], ['redo', 'Rétablir'], '|',
    'BLOCK', 'SIZE', '|',
    ['bold', 'Gras'], ['italic', 'Italique'], ['underline', 'Souligné'], ['strike', 'Barré'], '|',
    ['color', 'Couleur du texte'], ['hilite', 'Surligner'], '|',
    ['left', 'Aligner à gauche'], ['center', 'Centrer'], ['right', 'Aligner à droite'], ['justify', 'Justifier'], '|',
    ['ul', 'Liste à puces'], ['ol', 'Liste numérotée'], ['outdent', 'Retrait -'], ['indent', 'Retrait +'], ['quote', 'Citation'], '|',
    ['link', 'Lien'], ['unlink', 'Retirer le lien'], ['button', 'Bouton'], ['image', 'Image'], ['table', 'Tableau'], ['hr', 'Ligne de séparation'], '|',
    ['clear', 'Effacer la mise en forme'], ['code', 'Code HTML'], ['full', 'Plein écran']
  ];
  function build(ed) {
    if (ed.dataset.rte) return; ed.dataset.rte = '1';
    if (!ed.id) ed.id = 'rte-' + Math.random().toString(36).slice(2);
    // Ancienne barre d'outils : retirée
    var prev = ed.previousElementSibling;
    if (prev && prev.classList.contains('be-toolbar')) prev.remove();

    var w = document.createElement('div'); w.className = 'rte';
    ed.parentNode.insertBefore(w, ed);
    var bar = document.createElement('div'); bar.className = 'rte-bar';
    var h = '';
    TOOLS.forEach(function (t) {
      if (t === '|') h += '<span class="rte-sep"></span>';
      else if (t === 'BLOCK') h += '<select class="rte-sel" data-s="block" aria-label="Style">' + BLOCKS.map(function (o) { return '<option value="' + o[0] + '">' + o[1] + '</option>'; }).join('') + '</select>';
      else if (t === 'SIZE') h += '<select class="rte-sel" data-s="size" aria-label="Taille">' + SIZES.map(function (o) { return '<option value="' + o[0] + '">' + o[1] + '</option>'; }).join('') + '</select>';
      else h += '<button type="button" class="rte-b" data-a="' + t[0] + '" data-tip="' + t[1] + '" aria-label="' + t[1] + '">' + ico(t[0]) + (t[0] === 'color' || t[0] === 'hilite' ? '<span class="sw" style="background:' + (t[0] === 'color' ? accent() : '#fde68a') + '"></span>' : '') + '</button>';
    });
    bar.innerHTML = h;
    var ib = document.createElement('div'); ib.className = 'rte-img';
    // Fenêtre d'options + voile : attachés à la page pour ne jamais être coupés par le bloc
    var pp = document.createElement('div'); pp.className = 'rte rte-pop-host'; pp.style.cssText = 'border:0;background:none;position:static';
    var pop0 = document.createElement('div'); pop0.className = 'rte-pop';
    var veil = document.createElement('div'); veil.className = 'rte-veil';
    pp.appendChild(veil); pp.appendChild(pop0); document.body.appendChild(pp);
    w._pop = pop0; w._veil = veil;
    veil.addEventListener('click', function () { closePop(w); });
    pop0.addEventListener('keydown', function (e) { if (e.key === 'Escape') closePop(w); });
    var src = document.createElement('textarea'); src.className = 'rte-src'; src.spellcheck = false;
    w.appendChild(bar); w.appendChild(ib); w.appendChild(ed); w.appendChild(src);
    ed.removeAttribute('onfocus'); ed.removeAttribute('onblur');

    // Garde la sélection quand on clique dans la barre
    bar.addEventListener('mousedown', function (e) { if (!e.target.closest('select')) e.preventDefault(); });
    bar.addEventListener('click', function (e) {
      var b = e.target.closest('.rte-b'); if (!b) return;
      var a = b.dataset.a;
      var map = { undo: 'undo', redo: 'redo', bold: 'bold', italic: 'italic', underline: 'underline', strike: 'strikeThrough', left: 'justifyLeft', center: 'justifyCenter', right: 'justifyRight', justify: 'justifyFull', ul: 'insertUnorderedList', ol: 'insertOrderedList', indent: 'indent', outdent: 'outdent', unlink: 'unlink' };
      if (map[a]) return exec(ed, map[a]);
      if (a === 'quote') return exec(ed, 'formatBlock', '<blockquote>');
      if (a === 'hr') return insert(ed, '<hr style="border:0;border-top:2px solid #e2e8f0;margin:1.5rem 0"><p><br></p>');
      if (a === 'clear') { exec(ed, 'removeFormat'); return exec(ed, 'formatBlock', '<p>'); }
      if (a === 'color') return colorPop(w, ed, 'foreColor');
      if (a === 'hilite') return colorPop(w, ed, 'hiliteColor');
      if (a === 'link') return linkPop(w, ed, false);
      if (a === 'button') return linkPop(w, ed, true);
      if (a === 'image') return imgPop(w, ed);
      if (a === 'table') return tablePop(w, ed);
      if (a === 'full') { w.classList.toggle('full'); b.classList.toggle('on'); return; }
      if (a === 'code') {
        if (w.classList.toggle('src')) { src.value = ed.innerHTML; src.focus(); }
        else { ed.innerHTML = src.value; sync(ed); }
        b.classList.toggle('on');
      }
    });
    bar.addEventListener('change', function (e) {
      var s = e.target.closest('.rte-sel'); if (!s || !s.value) return;
      if (s.dataset.s === 'block') exec(ed, 'formatBlock', '<' + s.value + '>');
      else setSize(ed, s.value);
      s.value = '';
    });
    src.addEventListener('input', function () { var v = document.getElementById(ed.id + '-val'); if (v) v.value = src.value; });
    ed.addEventListener('input', function () { sync(ed); });
    ed.addEventListener('click', function (e) { imgBar(w, ed, e.target.tagName === 'IMG' ? e.target : null); });
    ed.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); saved = window.getSelection().rangeCount ? window.getSelection().getRangeAt(0).cloneRange() : saved; linkPop(w, ed, false); }
      if (e.key === 'Escape') { closePop(w); w.classList.remove('full'); }
    });
    // Collage propre : on garde la structure, on retire les styles venus de Word / d'autres sites
    ed.addEventListener('paste', function (e) {
      var d = e.clipboardData; if (!d) return;
      var html = d.getData('text/html'), txt = d.getData('text/plain');
      e.preventDefault();
      if (html) {
        var t = document.createElement('template'); t.innerHTML = html;
        t.content.querySelectorAll('script,style,meta,link,title,xml,o\\:p').forEach(function (n) { n.remove(); });
        t.content.querySelectorAll('*').forEach(function (n) {
          [].slice.call(n.attributes).forEach(function (at) { if (['href', 'src', 'alt', 'target', 'colspan', 'rowspan'].indexOf(at.name) < 0) n.removeAttribute(at.name); });
          if (n.tagName === 'FONT' || n.tagName === 'SPAN') { while (n.firstChild) n.parentNode.insertBefore(n.firstChild, n); n.remove(); }
        });
        document.execCommand('insertHTML', false, t.innerHTML);
      } else {
        document.execCommand('insertHTML', false, esc(txt).replace(/\r?\n\r?\n/g, '</p><p>').replace(/\r?\n/g, '<br>'));
      }
      sync(ed);
    });
    sync(ed);
  }

  function scan(root) { (root || document).querySelectorAll('.be-wysiwyg[contenteditable]').forEach(build); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { scan(); }); else scan();
  new MutationObserver(function (ms) {
    ms.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType === 1) { if (n.matches && n.matches('.be-wysiwyg[contenteditable]')) build(n); else if (n.querySelectorAll) scan(n); } }); });
  }).observe(document.body, { childList: true, subtree: true });
})();
