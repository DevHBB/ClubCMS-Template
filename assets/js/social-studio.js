/**
 * ClubCMS — Studio de publication (Réseaux sociaux)
 * - Éditeur photo plein écran, pensé pour le téléphone : cadrage (glisser / pincer), filtres, textes avec effets
 * - Publication suivie en direct : Facebook, Instagram et le site en même temps
 */
(function () {
  'use strict';
  var root = document.getElementById('st-studio');
  if (!root) return;
  var CFG = JSON.parse(root.dataset.cfg || '{}');
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };

  // ════════════════════════════════════════════════════════════
  //  FILTRES (calculés pixel par pixel : fonctionne sur tous les téléphones)
  // ════════════════════════════════════════════════════════════
  var FILTERS = [
    { id: 'none', name: 'Original' },
    { id: 'eclat', name: 'Éclat', b: 1.06, c: 1.08, s: 1.3 },
    { id: 'contraste', name: 'Contraste', c: 1.35, s: 1.1 },
    { id: 'chaud', name: 'Chaud', warm: 22, s: 1.12, b: 1.03 },
    { id: 'froid', name: 'Froid', warm: -22, s: 1.05 },
    { id: 'nb', name: 'Noir & blanc', gray: 1, c: 1.15 },
    { id: 'vintage', name: 'Vintage', sepia: 0.55, c: 0.9, lift: 22, b: 1.04 },
    { id: 'drame', name: 'Drame', c: 1.45, s: 0.65, b: 0.94 },
    { id: 'pop', name: 'Pop', s: 1.7, c: 1.15 }
  ];
  function applyFilter(canvas, f) {
    if (!f || f.id === 'none') return;
    var ctx = canvas.getContext('2d'), w = canvas.width, h = canvas.height;
    var im = ctx.getImageData(0, 0, w, h), d = im.data;
    var b = f.b || 1, c = f.c || 1, s = f.s == null ? 1 : f.s, warm = f.warm || 0, sep = f.sepia || 0, lift = f.lift || 0, gray = f.gray || 0;
    for (var i = 0; i < d.length; i += 4) {
      var r = d[i] * b, g = d[i + 1] * b, bl = d[i + 2] * b;
      // contraste autour du gris moyen
      r = (r - 128) * c + 128; g = (g - 128) * c + 128; bl = (bl - 128) * c + 128;
      var l = 0.299 * r + 0.587 * g + 0.114 * bl;
      if (gray) { r = g = bl = l; }
      else { r = l + (r - l) * s; g = l + (g - l) * s; bl = l + (bl - l) * s; }
      if (sep) {
        var sr = l * 1.07 + 20, sg = l * 0.95 + 8, sb = l * 0.78;
        r = r * (1 - sep) + sr * sep; g = g * (1 - sep) + sg * sep; bl = bl * (1 - sep) + sb * sep;
      }
      r += warm; bl -= warm;
      if (lift) { r = lift + r * (255 - lift) / 255; g = lift + g * (255 - lift) / 255; bl = lift + bl * (255 - lift) / 255; }
      d[i] = r < 0 ? 0 : r > 255 ? 255 : r; d[i + 1] = g < 0 ? 0 : g > 255 ? 255 : g; d[i + 2] = bl < 0 ? 0 : bl > 255 ? 255 : bl;
    }
    ctx.putImageData(im, 0, 0);
  }

  var FONTS = [
    { id: 'titre', name: 'Titre', css: function (px) { return px + 'px ' + (CFG.fontHeading ? '"' + CFG.fontHeading + '",' : '') + 'Impact, "Arial Black", sans-serif'; } },
    { id: 'moderne', name: 'Moderne', css: function (px) { return '700 ' + px + 'px ' + (CFG.fontBody ? '"' + CFG.fontBody + '",' : '') + 'system-ui, sans-serif'; } },
    { id: 'machine', name: 'Machine', css: function (px) { return '700 ' + px + 'px "Courier New", Courier, monospace'; } },
    { id: 'elegant', name: 'Élégant', css: function (px) { return 'italic 700 ' + px + 'px Georgia, "Times New Roman", serif'; } }
  ];
  var COLORS = ['#ffffff', '#111111', CFG.accent || '#d32f2f', '#facc15', '#22c55e', '#38bdf8', '#a855f7', '#fb7185', '#f97316'];
  var STYLES = [{ id: 'simple', name: 'Simple' }, { id: 'fond', name: 'Fond' }, { id: 'contour', name: 'Contour' }, { id: 'neon', name: 'Néon' }];
  var RATIOS = { story: [1080, 1920], '45': [1080, 1350], '11': [1080, 1080], '169': [1080, 608] };
  var RATIO_NAMES = { story: 'Story 9:16', '45': 'Portrait 4:5', '11': 'Carré', '169': 'Paysage' };

  function fontOf(t, px) { for (var i = 0; i < FONTS.length; i++) if (FONTS[i].id === t.font) return FONTS[i].css(px); return FONTS[0].css(px); }
  function contrast(hex) {
    var n = parseInt(hex.slice(1), 16), r = n >> 16 & 255, g = n >> 8 & 255, b = n & 255;
    return (0.299 * r + 0.587 * g + 0.114 * b) > 150 ? '#111111' : '#ffffff';
  }

  // ════════════════════════════════════════════════════════════
  //  RENDU (aperçu et image finale utilisent le même dessin)
  // ════════════════════════════════════════════════════════════
  function loadImage(file) {
    return new Promise(function (ok, ko) {
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () { ok(img); };
      img.onerror = function () { URL.revokeObjectURL(url); ko(new Error('Photo illisible')); };
      img.src = url;
    });
  }
  /** Source filtrée (côté le plus long : 2160 px), recalculée seulement quand le filtre change */
  function filteredSource(item, filterId) {
    item._fs = item._fs || {};
    if (item._fs[filterId]) return item._fs[filterId];
    var img = item.img, m = Math.min(1, 2160 / Math.max(img.naturalWidth, img.naturalHeight));
    var c = document.createElement('canvas'); c.width = Math.round(img.naturalWidth * m); c.height = Math.round(img.naturalHeight * m);
    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
    var f = FILTERS.filter(function (x) { return x.id === filterId; })[0];
    applyFilter(c, f);
    item._fs[filterId] = c;
    return c;
  }
  function outSize(item, st) {
    if (st.ratio === 'orig') { var m = Math.min(1, 1440 / Math.max(item.img.naturalWidth, item.img.naturalHeight)); return [Math.round(item.img.naturalWidth * m), Math.round(item.img.naturalHeight * m)]; }
    return RATIOS[st.ratio] || RATIOS['45'];
  }
  function textBox(ctx, t, W) {
    var px = t.size * W / 1080, lines = String(t.text || ' ').split('\n');
    ctx.font = fontOf(t, px);
    var wMax = 0; lines.forEach(function (l) { wMax = Math.max(wMax, ctx.measureText(l || ' ').width); });
    var lh = px * 1.18;
    return { px: px, lines: lines, w: wMax, h: lh * lines.length, lh: lh };
  }
  function drawText(ctx, t, W, H) {
    var bx = textBox(ctx, t, W), x = t.x * W, y = t.y * H, pad = bx.px * 0.35;
    ctx.save(); ctx.translate(x, y); ctx.rotate(t.rot || 0);
    ctx.textBaseline = 'middle'; ctx.textAlign = t.align || 'center';
    var ox = t.align === 'left' ? -bx.w / 2 : t.align === 'right' ? bx.w / 2 : 0;
    if (t.style === 'fond') {
      ctx.fillStyle = t.color;
      var r = bx.px * 0.3, x0 = -bx.w / 2 - pad, y0 = -bx.h / 2 - pad * 0.6, w = bx.w + pad * 2, h = bx.h + pad * 1.2;
      ctx.beginPath(); ctx.moveTo(x0 + r, y0); ctx.arcTo(x0 + w, y0, x0 + w, y0 + h, r); ctx.arcTo(x0 + w, y0 + h, x0, y0 + h, r); ctx.arcTo(x0, y0 + h, x0, y0, r); ctx.arcTo(x0, y0, x0 + w, y0, r); ctx.fill();
    }
    bx.lines.forEach(function (l, i) {
      var ly = -bx.h / 2 + bx.lh * (i + 0.5);
      if (t.style === 'contour') { ctx.lineJoin = 'round'; ctx.lineWidth = bx.px * 0.16; ctx.strokeStyle = t.color === '#111111' ? '#ffffff' : '#111111'; ctx.strokeText(l, ox, ly); ctx.fillStyle = t.color; ctx.fillText(l, ox, ly); }
      else if (t.style === 'neon') { ctx.shadowColor = t.color; ctx.shadowBlur = bx.px * 0.55; ctx.fillStyle = '#ffffff'; ctx.fillText(l, ox, ly); ctx.fillText(l, ox, ly); ctx.shadowBlur = bx.px * 0.15; ctx.fillStyle = t.color === '#ffffff' ? '#ffffff' : '#fff8'; ctx.fillText(l, ox, ly); }
      else if (t.style === 'fond') { ctx.fillStyle = contrast(t.color); ctx.fillText(l, ox, ly); }
      else { ctx.shadowColor = 'rgba(0,0,0,.45)'; ctx.shadowBlur = bx.px * 0.12; ctx.shadowOffsetY = bx.px * 0.04; ctx.fillStyle = t.color; ctx.fillText(l, ox, ly); }
      ctx.shadowBlur = 0; ctx.shadowOffsetY = 0;
    });
    ctx.restore();
    return bx;
  }
  /** Dessine la photo cadrée + textes, en coordonnées de l'image finale (W×H) */
  function render(ctx, item, st, W, H, opts) {
    opts = opts || {};
    var src = filteredSource(item, st.filter), iw = src.width, ih = src.height;
    var cover = Math.max(W / iw, H / ih), sc = cover * st.zoom, dw = iw * sc, dh = ih * sc;
    var cx = W / 2 + st.x * W, cy = H / 2 + st.y * H;
    ctx.fillStyle = '#000'; ctx.fillRect(0, 0, W, H);
    if (dw < W - 1 || dh < H - 1) {
      // la photo ne remplit pas tout : fond flou de la même photo (comme sur Instagram)
      var t = document.createElement('canvas'), tw = 24, th = Math.max(8, Math.round(24 * H / W)); t.width = tw; t.height = th;
      var tc = t.getContext('2d'), cs = Math.max(tw / iw, th / ih);
      tc.drawImage(src, (tw - iw * cs) / 2, (th - ih * cs) / 2, iw * cs, ih * cs);
      ctx.save(); ctx.imageSmoothingEnabled = true; ctx.imageSmoothingQuality = 'high'; ctx.drawImage(t, 0, 0, W, H); ctx.fillStyle = 'rgba(0,0,0,.28)'; ctx.fillRect(0, 0, W, H); ctx.restore();
    }
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(src, cx - dw / 2, cy - dh / 2, dw, dh);
    (st.texts || []).forEach(function (tx) {
      var bx = drawText(ctx, tx, W, H);
      if (opts.active === tx) {
        ctx.save(); ctx.translate(tx.x * W, tx.y * H); ctx.rotate(tx.rot || 0);
        ctx.setLineDash([W * 0.012, W * 0.008]); ctx.lineWidth = Math.max(2, W * 0.003); ctx.strokeStyle = 'rgba(255,255,255,.9)';
        ctx.strokeRect(-bx.w / 2 - bx.px * 0.4, -bx.h / 2 - bx.px * 0.3, bx.w + bx.px * 0.8, bx.h + bx.px * 0.6);
        ctx.restore();
      }
    });
  }
  function exportBlob(item, st) {
    var sz = outSize(item, st), c = document.createElement('canvas'); c.width = sz[0]; c.height = sz[1];
    render(c.getContext('2d'), item, st, sz[0], sz[1]);
    return new Promise(function (ok) { c.toBlob(function (b) { ok(b); }, 'image/jpeg', 0.9); });
  }
  function thumbURL(item, st, maxH) {
    var sz = outSize(item, st), k = maxH / sz[1], c = document.createElement('canvas'); c.width = Math.round(sz[0] * k); c.height = Math.round(maxH);
    var ctx = c.getContext('2d'); ctx.scale(k, k); render(ctx, item, st, sz[0], sz[1]);
    return c.toDataURL('image/jpeg', 0.8);
  }
  function defaultState(ratio, item) {
    var st = { ratio: ratio, zoom: 1, x: 0, y: 0, filter: 'none', texts: [] };
    if (ratio === 'story' && item) {
      // story : photo entière visible par défaut (fond flou autour), comme quand on partage depuis le téléphone
      var iw = item.img.naturalWidth, ih = item.img.naturalHeight, W = 1080, H = 1920;
      st.zoom = Math.min(W / iw, H / ih) / Math.max(W / iw, H / ih);
    }
    return st;
  }

  // ════════════════════════════════════════════════════════════
  //  ÉDITEUR PLEIN ÉCRAN
  // ════════════════════════════════════════════════════════════
  var ED = null;
  function openEditor(item, st, opt, done) {
    st = JSON.parse(JSON.stringify(st)); // on travaille sur une copie : « Annuler » ne change rien
    var el = document.createElement('div');
    el.className = 'st-ed';
    el.innerHTML =
      '<div class="st-ed-top"><button type="button" class="st-ed-x">Annuler</button><b>' + esc(opt.title || 'Modifier la photo') + '</b><button type="button" class="st-ed-ok">Terminé</button></div>' +
      '<div class="st-ed-stage"><canvas></canvas><div class="st-ed-tip">Glissez pour déplacer · pincez pour zoomer</div></div>' +
      '<div class="st-ed-panel"></div>' +
      '<div class="st-ed-tools"><button type="button" data-t="cadre" class="on">Cadrer</button><button type="button" data-t="filtres">Filtres</button><button type="button" data-t="texte">Texte</button></div>';
    document.body.appendChild(el);
    document.documentElement.classList.add('st-noscroll');
    var cv = el.querySelector('canvas'), ctx = cv.getContext('2d'), stage = el.querySelector('.st-ed-stage'), panel = el.querySelector('.st-ed-panel');
    var active = null, tool = 'cadre', W, H, k = 1, raf = 0;
    ED = { el: el };

    function layout() {
      var sz = outSize(item, st); W = sz[0]; H = sz[1];
      var aw = stage.clientWidth - 16, ah = stage.clientHeight - 16, s = Math.min(aw / W, ah / H);
      var dpr = Math.min(window.devicePixelRatio || 1, 2);
      cv.style.width = Math.round(W * s) + 'px'; cv.style.height = Math.round(H * s) + 'px';
      cv.width = Math.round(W * s * dpr); cv.height = Math.round(H * s * dpr); k = s * dpr;
      draw();
    }
    function draw() {
      cancelAnimationFrame(raf);
      raf = requestAnimationFrame(function () { ctx.setTransform(k, 0, 0, k, 0, 0); render(ctx, item, st, W, H, { active: active }); });
    }
    function minZoom() { var iw = item.img.naturalWidth, ih = item.img.naturalHeight; return Math.min(W / iw, H / ih) / Math.max(W / iw, H / ih) * 0.8; }

    // ── Panneaux d'outils ──
    function showPanel() {
      el.querySelectorAll('.st-ed-tools button').forEach(function (b) { b.classList.toggle('on', b.dataset.t === tool); });
      if (tool === 'cadre') {
        var r = opt.lockRatio ? '' : '<div class="st-chips">' + Object.keys(RATIO_NAMES).filter(function (x) { return x !== 'story' || opt.allowStory; }).concat(['orig']).map(function (x) {
          return '<button type="button" data-r="' + x + '" class="' + (st.ratio === x ? 'on' : '') + '">' + (x === 'orig' ? 'Original' : RATIO_NAMES[x]) + '</button>'; }).join('') + '</div>';
        panel.innerHTML = r + '<div class="st-row"><span>Zoom</span><input type="range" min="0" max="1000" class="st-zoom"></div>' +
          '<div class="st-chips"><button type="button" data-fit="cover">Remplir</button><button type="button" data-fit="contain">Photo entière</button><button type="button" data-fit="center">Centrer</button></div>';
        var z = panel.querySelector('.st-zoom'), zmin = minZoom(), zmax = 4;
        var toR = function (v) { return Math.round(Math.log(v / zmin) / Math.log(zmax / zmin) * 1000); };
        z.value = toR(st.zoom);
        z.oninput = function () { st.zoom = zmin * Math.pow(zmax / zmin, z.value / 1000); draw(); };
        panel.querySelectorAll('[data-r]').forEach(function (b) { b.onclick = function () { st.ratio = b.dataset.r; layout(); showPanel(); }; });
        panel.querySelectorAll('[data-fit]').forEach(function (b) { b.onclick = function () {
          if (b.dataset.fit === 'cover') st.zoom = 1; else if (b.dataset.fit === 'contain') st.zoom = minZoom() / 0.8;
          st.x = 0; st.y = 0; z.value = toR(st.zoom); draw(); }; });
      } else if (tool === 'filtres') {
        panel.innerHTML = '<div class="st-filters">' + FILTERS.map(function (f) { return '<button type="button" data-f="' + f.id + '" class="' + (st.filter === f.id ? 'on' : '') + '"><canvas width="64" height="64"></canvas><span>' + esc(f.name) + '</span></button>'; }).join('') + '</div>';
        // vignettes de chaque filtre
        var tiny = document.createElement('canvas'); tiny.width = 64; tiny.height = 64;
        var iw = item.img.naturalWidth, ih = item.img.naturalHeight, s = Math.max(64 / iw, 64 / ih);
        panel.querySelectorAll('[data-f]').forEach(function (b) {
          var c = b.querySelector('canvas'), cx = c.getContext('2d');
          cx.drawImage(item.img, (64 - iw * s) / 2, (64 - ih * s) / 2, iw * s, ih * s);
          applyFilter(c, FILTERS.filter(function (x) { return x.id === b.dataset.f; })[0]);
          b.onclick = function () {
            panel.querySelectorAll('[data-f]').forEach(function (x) { x.classList.toggle('on', x === b); });
            st.filter = b.dataset.f; draw();
          };
        });
      } else if (tool === 'texte') {
        if (!active) {
          panel.innerHTML = '<div class="st-row st-center"><button type="button" class="st-big st-add">+ Ajouter un texte</button></div>' +
            (st.texts.length ? '<p class="st-note">Touchez un texte sur la photo pour le modifier. Déplacez-le avec un doigt, pincez pour l\'agrandir ou le tourner.</p>' : '<p class="st-note">Les liens ne sont pas cliquables dans une story publiée depuis un site (limite de Meta) : écrivez-les en texte si besoin.</p>');
          panel.querySelector('.st-add').onclick = function () {
            var t = { text: '', x: 0.5, y: 0.42, size: st.ratio === 'story' ? 92 : 80, rot: 0, color: '#ffffff', style: 'simple', font: 'titre', align: 'center' };
            st.texts.push(t); active = t; showPanel(); draw();
            var ta = panel.querySelector('textarea'); if (ta) ta.focus();
          };
          return;
        }
        var t = active;
        panel.innerHTML = '<textarea class="st-ta" rows="2" maxlength="200" placeholder="Votre texte…"></textarea>' +
          '<div class="st-chips st-sw">' + COLORS.map(function (c) { return '<button type="button" data-c="' + c + '" style="--c:' + c + '" class="' + (t.color === c ? 'on' : '') + '"></button>'; }).join('') + '</div>' +
          '<div class="st-chips">' + STYLES.map(function (x) { return '<button type="button" data-s="' + x.id + '" class="' + (t.style === x.id ? 'on' : '') + '">' + x.name + '</button>'; }).join('') + '</div>' +
          '<div class="st-chips">' + FONTS.map(function (x) { return '<button type="button" data-ft="' + x.id + '" class="' + (t.font === x.id ? 'on' : '') + '">' + x.name + '</button>'; }).join('') +
          '<button type="button" data-al="1">Aligner : ' + ({ center: 'centre', left: 'gauche', right: 'droite' })[t.align || 'center'] + '</button></div>' +
          '<div class="st-row"><span>Taille</span><input type="range" min="28" max="240" class="st-size"></div>' +
          '<div class="st-row st-center"><button type="button" class="st-del">Supprimer ce texte</button><button type="button" class="st-big st-done">OK</button></div>';
        var ta = panel.querySelector('.st-ta'); ta.value = t.text;
        ta.oninput = function () { t.text = ta.value; draw(); };
        panel.querySelectorAll('[data-c]').forEach(function (b) { b.onclick = function () { t.color = b.dataset.c; panel.querySelectorAll('[data-c]').forEach(function (x) { x.classList.toggle('on', x === b); }); draw(); }; });
        panel.querySelectorAll('[data-s]').forEach(function (b) { b.onclick = function () { t.style = b.dataset.s; panel.querySelectorAll('[data-s]').forEach(function (x) { x.classList.toggle('on', x === b); }); draw(); }; });
        panel.querySelectorAll('[data-ft]').forEach(function (b) { b.onclick = function () { t.font = b.dataset.ft; panel.querySelectorAll('[data-ft]').forEach(function (x) { x.classList.toggle('on', x === b); }); draw(); }; });
        panel.querySelector('[data-al]').onclick = function () { t.align = { center: 'left', left: 'right', right: 'center' }[t.align || 'center']; showPanel(); draw(); };
        var sz = panel.querySelector('.st-size'); sz.value = t.size; sz.oninput = function () { t.size = +sz.value; draw(); };
        panel.querySelector('.st-del').onclick = function () { st.texts.splice(st.texts.indexOf(t), 1); active = null; showPanel(); draw(); };
        panel.querySelector('.st-done').onclick = function () { if (!t.text.trim()) st.texts.splice(st.texts.indexOf(t), 1); active = null; showPanel(); draw(); };
      }
    }
    el.querySelectorAll('.st-ed-tools button').forEach(function (b) { b.onclick = function () {
      if (active && !active.text.trim()) st.texts.splice(st.texts.indexOf(active), 1);
      tool = b.dataset.t; active = null; showPanel(); draw(); }; });

    // ── Gestes : un doigt déplace, deux doigts zooment (et tournent un texte) ──
    var pts = {}, g = null, tip = el.querySelector('.st-ed-tip');
    function pos(e) { var r = cv.getBoundingClientRect(); return { x: (e.clientX - r.left) / r.width, y: (e.clientY - r.top) / r.height }; }
    function hitText(p) {
      for (var i = st.texts.length - 1; i >= 0; i--) {
        var t = st.texts[i], bx = textBox(ctx, t, W);
        var dx = (p.x - t.x) * W, dy = (p.y - t.y) * H, a = -(t.rot || 0);
        var rx = dx * Math.cos(a) - dy * Math.sin(a), ry = dx * Math.sin(a) + dy * Math.cos(a);
        if (Math.abs(rx) < bx.w / 2 + bx.px * 0.6 && Math.abs(ry) < bx.h / 2 + bx.px * 0.6) return t;
      }
      return null;
    }
    function snapshot() {
      var ids = Object.keys(pts), p1 = pts[ids[0]], p2 = pts[ids[1]];
      g = { target: g ? g.target : null, moved: g ? g.moved : false, n: ids.length };
      if (ids.length === 1) { g.sx = p1.x; g.sy = p1.y; }
      else { g.sx = (p1.x + p2.x) / 2; g.sy = (p1.y + p2.y) / 2; g.d = Math.hypot((p1.x - p2.x) * W, (p1.y - p2.y) * H); g.a = Math.atan2((p2.y - p1.y) * H, (p2.x - p1.x) * W); }
      var t = g.target;
      if (t && t !== 'photo') { g.ox = t.x; g.oy = t.y; g.os = t.size; g.or = t.rot || 0; }
      else { g.ox = st.x; g.oy = st.y; g.oz = st.zoom; }
    }
    cv.addEventListener('pointerdown', function (e) {
      cv.setPointerCapture(e.pointerId); pts[e.pointerId] = pos(e);
      if (Object.keys(pts).length === 1) {
        var t = hitText(pts[e.pointerId]);
        g = { target: t || 'photo', moved: false };
        if (t && active !== t) { active = t; tool = 'texte'; showPanel(); draw(); }
      }
      snapshot(); if (tip) { tip.remove(); tip = null; }
    });
    cv.addEventListener('pointermove', function (e) {
      if (!pts[e.pointerId] || !g) return;
      pts[e.pointerId] = pos(e);
      var ids = Object.keys(pts), p1 = pts[ids[0]], p2 = pts[ids[1]], t = g.target;
      var mx = ids.length > 1 ? (p1.x + p2.x) / 2 : p1.x, my = ids.length > 1 ? (p1.y + p2.y) / 2 : p1.y;
      if (Math.abs(mx - g.sx) * W > 6 || Math.abs(my - g.sy) * H > 6) g.moved = true;
      if (t && t !== 'photo') {
        t.x = Math.min(1, Math.max(0, g.ox + mx - g.sx)); t.y = Math.min(1, Math.max(0, g.oy + my - g.sy));
        if (ids.length > 1) {
          var d = Math.hypot((p1.x - p2.x) * W, (p1.y - p2.y) * H), a = Math.atan2((p2.y - p1.y) * H, (p2.x - p1.x) * W);
          t.size = Math.min(360, Math.max(20, g.os * d / g.d)); t.rot = g.or + a - g.a;
          if (Math.abs(t.rot % (Math.PI / 2)) < 0.05) t.rot = Math.round(t.rot / (Math.PI / 2)) * (Math.PI / 2); // aimanté droit
        }
      } else {
        st.x = g.ox + mx - g.sx; st.y = g.oy + my - g.sy;
        if (ids.length > 1) { var d2 = Math.hypot((p1.x - p2.x) * W, (p1.y - p2.y) * H); st.zoom = Math.min(4, Math.max(minZoom(), g.oz * d2 / g.d)); }
        // aimanté au centre
        if (Math.abs(st.x) < 0.012) st.x = 0; if (Math.abs(st.y) < 0.012) st.y = 0;
      }
      draw();
    });
    function up(e) {
      if (!pts[e.pointerId]) return;
      delete pts[e.pointerId];
      if (Object.keys(pts).length) { snapshot(); return; }
      if (g && !g.moved && g.target === 'photo' && active) { if (!active.text.trim()) st.texts.splice(st.texts.indexOf(active), 1); active = null; showPanel(); draw(); }
      else if (g && !g.moved && g.target && g.target !== 'photo') { var ta = panel.querySelector('.st-ta'); if (ta) ta.focus(); }
      g = null;
      if (tool === 'cadre') showPanel(); // met à jour le curseur de zoom
    }
    cv.addEventListener('pointerup', up); cv.addEventListener('pointercancel', up);
    cv.addEventListener('wheel', function (e) { e.preventDefault(); st.zoom = Math.min(4, Math.max(minZoom(), st.zoom * (e.deltaY < 0 ? 1.06 : 0.94))); draw(); }, { passive: false });

    function close() { if (ro) ro.disconnect(); window.removeEventListener('resize', layout); document.documentElement.classList.remove('st-noscroll'); el.remove(); ED = null; }
    el.querySelector('.st-ed-x').onclick = close;
    el.querySelector('.st-ed-ok').onclick = function () {
      st.texts = st.texts.filter(function (t) { return t.text.trim(); });
      var b = this; b.disabled = true; b.textContent = '…';
      exportBlob(item, st).then(function (blob) { close(); done(st, blob); });
    };
    window.addEventListener('resize', layout);
    // la zone de la photo change de taille quand le panneau d'outils change (texte, filtres…) : on redimensionne
    var ro = window.ResizeObserver ? new ResizeObserver(function () { layout(); }) : null;
    if (ro) ro.observe(stage);
    if (document.fonts && document.fonts.load) Promise.all(FONTS.map(function (f) { return document.fonts.load(f.css(40)).catch(function () {}); })).then(draw);
    showPanel(); layout();
  }

  // ════════════════════════════════════════════════════════════
  //  COMPOSEUR
  // ════════════════════════════════════════════════════════════
  var S = { photos: [], video: null, story: null, storyIdx: 0 };
  var form = document.getElementById('so-comp');
  var $ = function (sel) { return form.querySelector(sel); };
  var thumbs = $('#st-thumbs'), storyBox = $('#st-story'), vidBox = $('#st-vid');

  function formats() { return [].map.call(form.querySelectorAll('input[name="formats[]"]:checked'), function (x) { return x.value; }); }
  function refresh() {
    var f = formats();
    form.classList.toggle('st-has-story', f.indexOf('story') >= 0);
    form.classList.toggle('st-has-reel', f.indexOf('reel') >= 0);
    // photos
    thumbs.innerHTML = S.photos.map(function (p, i) {
      return '<div class="st-th"><img src="' + p.thumb + '" alt=""><button type="button" class="st-th-ed" data-i="' + i + '">Modifier</button><button type="button" class="st-th-rm" data-i="' + i + '" aria-label="Retirer">&times;</button>' + (p.edited ? '<i>Modifiée</i>' : '') + '</div>';
    }).join('') + (S.photos.length < 10 ? '<label class="st-add-ph"><input type="file" accept="image/jpeg,image/png,image/webp" multiple class="st-in-ph"><b>+</b><span>' + (S.photos.length ? 'Ajouter' : 'Ajouter des photos') + '</span></label>' : '');
    thumbs.querySelector('.st-in-ph') && (thumbs.querySelector('.st-in-ph').onchange = function () { addPhotos(this.files); this.value = ''; });
    thumbs.querySelectorAll('.st-th-ed').forEach(function (b) { b.onclick = function () { editPhoto(+b.dataset.i); }; });
    thumbs.querySelectorAll('.st-th-rm').forEach(function (b) { b.onclick = function () { S.photos.splice(+b.dataset.i, 1); if (S.storyIdx >= S.photos.length) { S.storyIdx = 0; S.story = null; } refresh(); }; });
    // vidéo
    vidBox.innerHTML = S.video ? '<div class="st-vid-on"><video src="' + S.video.url + '" muted playsinline preload="metadata"></video><span>' + esc(S.video.file.name) + '<small>' + (S.video.file.size / 1048576).toFixed(1) + ' Mo' + (S.video.dur ? ' · ' + Math.round(S.video.dur) + ' s' : '') + '</small></span><button type="button" class="st-vid-rm">Retirer</button></div>'
      : '<label class="st-add-vid"><input type="file" accept="video/mp4,video/quicktime" class="st-in-vid"><b>+</b><span>Ajouter une vidéo</span><small>MP4 ou MOV, vertical, 3 à 90 s</small></label>';
    vidBox.querySelector('.st-in-vid') && (vidBox.querySelector('.st-in-vid').onchange = function () { if (this.files[0]) setVideo(this.files[0]); });
    vidBox.querySelector('.st-vid-rm') && (vidBox.querySelector('.st-vid-rm').onclick = function () { URL.revokeObjectURL(S.video.url); S.video = null; refresh(); });
    // story
    if (f.indexOf('story') >= 0) {
      if (S.video) storyBox.innerHTML = '<p class="st-note">La story utilisera la vidéo.</p>';
      else if (!S.photos.length) storyBox.innerHTML = '<p class="st-note">Ajoutez une photo pour créer la story.</p>';
      else {
        var p = S.photos[S.storyIdx];
        if (!S.story) S.story = { st: defaultState('story', p), thumb: null, blob: null };
        if (!S.story.thumb) S.story.thumb = thumbURL(p, S.story.st, 320);
        storyBox.innerHTML = '<div class="st-story"><img src="' + S.story.thumb + '" alt=""><div><b>Votre story</b><span>' + (S.story.blob ? 'Personnalisée' : 'Photo entière sur fond flou') + '</span>' +
          '<button type="button" class="btn btn-primary btn-sm st-story-ed">Modifier la story</button>' +
          (S.photos.length > 1 ? '<label class="st-mini">Photo utilisée <select class="st-story-src">' + S.photos.map(function (_, i) { return '<option value="' + i + '"' + (i === S.storyIdx ? ' selected' : '') + '>Photo ' + (i + 1) + '</option>'; }).join('') + '</select></label>' : '') +
          '</div></div>';
        storyBox.querySelector('.st-story-ed').onclick = editStory;
        var sel = storyBox.querySelector('.st-story-src');
        if (sel) sel.onchange = function () { S.storyIdx = +sel.value; S.story = null; refresh(); };
      }
    } else storyBox.innerHTML = '';
    // destinations : le site n'a pas de story
    var site = form.querySelector('input[name="targets[]"][value="site"]');
    if (site) { var noSite = f.length && f.indexOf('post') < 0 && f.indexOf('reel') < 0; site.closest('label').classList.toggle('dis', !!noSite); }
    summary();
  }
  function summary() {
    var f = formats(), t = [].map.call(form.querySelectorAll('input[name="targets[]"]:checked:not(:disabled)'), function (x) { return x.value; });
    var names = { fb: 'Facebook', ig: 'Instagram', site: 'le site' }, out = [];
    f.forEach(function (k) {
      var where = t.filter(function (n) { return n !== 'site' || k !== 'story'; }).map(function (n) { return names[n]; });
      if (where.length) out.push(({ post: 'Publication', story: 'Story', reel: 'Reel' })[k] + ' sur ' + where.join(', ').replace(/, ([^,]*)$/, ' et $1'));
    });
    $('#st-sum').textContent = out.length ? out.join(' · ') : 'Choisissez quoi publier et où.';
  }
  function addPhotos(files) {
    var list = [].slice.call(files || []).slice(0, 10 - S.photos.length);
    Promise.all(list.map(function (file) {
      return loadImage(file).then(function (img) {
        var p = { file: file, img: img, st: null, edited: null };
        var r = img.naturalWidth / img.naturalHeight; // proposition : 4:5 pour les photos en hauteur, sinon original
        p.st = defaultState(r < 0.8 ? '45' : 'orig', p);
        p.thumb = thumbURL(p, p.st, 160);
        return p;
      }).catch(function () { return null; });
    })).then(function (ps) { ps.forEach(function (p) { if (p) S.photos.push(p); }); if (S.story && !S.story.blob) S.story = null; refresh(); });
  }
  function setVideo(file) {
    if (S.video) URL.revokeObjectURL(S.video.url);
    S.video = { file: file, url: URL.createObjectURL(file), dur: 0 };
    var v = document.createElement('video'); v.preload = 'metadata'; v.src = S.video.url;
    v.onloadedmetadata = function () { if (S.video && S.video.file === file) { S.video.dur = v.duration; refresh(); } };
    if (formats().indexOf('reel') < 0 && formats().indexOf('story') < 0) { var r = form.querySelector('input[name="formats[]"][value="reel"]'); if (r) r.checked = true; }
    refresh();
  }
  function editPhoto(i) {
    var p = S.photos[i];
    openEditor(p, p.st, { title: 'Photo ' + (i + 1), allowStory: false }, function (st, blob) {
      p.st = st; p.edited = blob; p.thumb = thumbURL(p, st, 160);
      if (S.storyIdx === i && S.story && !S.story.blob) S.story = null;
      refresh();
    });
  }
  function editStory() {
    var p = S.photos[S.storyIdx];
    openEditor(p, S.story.st, { title: 'Story', lockRatio: true }, function (st, blob) { S.story = { st: st, blob: blob, thumb: thumbURL(p, st, 320) }; refresh(); });
  }
  form.querySelectorAll('input[name="formats[]"], input[name="targets[]"]').forEach(function (x) { x.addEventListener('change', refresh); });
  var art = $('#so-art'), txt = $('#so-text'), n = $('#so-n');
  if (txt && n) txt.addEventListener('input', function () { n.textContent = txt.value.length; });
  if (art) art.addEventListener('change', function () { var o = art.selectedOptions[0]; if (o && o.dataset.t && !txt.value.trim()) { txt.value = o.dataset.t; n.textContent = txt.value.length; } });
  // glisser-déposer sur ordinateur
  form.addEventListener('dragover', function (e) { e.preventDefault(); });
  form.addEventListener('drop', function (e) {
    e.preventDefault(); var fs = [].slice.call(e.dataTransfer.files || []);
    var im = fs.filter(function (f) { return /^image\//.test(f.type); }), vd = fs.filter(function (f) { return /^video\//.test(f.type); })[0];
    if (im.length) addPhotos(im); if (vd) setVideo(vd);
  });

  // ── Envoi + suivi en direct ──
  var live = document.getElementById('st-live');
  function stepRow(s) {
    var st = { wait: 'En attente', run: 'En cours…', ok: 'Fait', ko: 'Échec' }[s.state] || s.state;
    return '<li class="st-' + s.state + '" data-step="' + esc(s.step) + '"><i></i><div><b>' + esc(s.label) + '</b><span>' + esc(s.msg || st) + '</span></div></li>';
  }
  function runJob(id, steps) {
    live.hidden = false; form.hidden = true;
    live.innerHTML = '<div class="so-card st-live"><h2>Publication en cours</h2><p class="st-note">Vous pouvez quitter cette page : la publication continue toute seule.</p><ul class="st-steps">' + steps.map(stepRow).join('') + '</ul>' +
      '<div class="st-live-end" hidden><a href="' + esc(CFG.base) + '" class="btn btn-primary">Nouvelle publication</a> <a href="' + esc(CFG.pubs) + '" class="btn btn-ghost">Voir les publications</a></div></div>';
    var left = steps.filter(function (s) { return s.state === 'wait' || s.state === 'run'; }).length;
    // étapes déjà lancées (page rouverte) : on suit leur avancement
    var watching = steps.filter(function (s) { return s.state === 'run'; }).map(function (s) { return s.step; });
    if (watching.length) {
      var poll = setInterval(function () {
        fetch(CFG.base + '&job_status=' + id).then(function (r) { return r.json(); }).then(function (j) {
          (j.steps || []).forEach(function (x) {
            var k = watching.indexOf(x.step); if (k < 0 || x.state === 'run' || x.state === 'wait') return;
            watching.splice(k, 1);
            var li = live.querySelector('[data-step="' + x.step + '"]'); li.className = 'st-' + x.state; li.querySelector('span').textContent = x.msg || x.state;
            if (--left === 0) finish();
          });
          if (!watching.length) clearInterval(poll);
        }).catch(function () {});
      }, 3000);
    }
    function finish() { live.querySelector('.st-live-end').hidden = false; var ko = live.querySelectorAll('.st-ko').length; live.querySelector('h2').textContent = ko ? (ko === steps.length ? 'La publication a échoué' : 'Publication terminée (avec des erreurs)') : 'Publication terminée'; live.querySelector('.st-note').hidden = true; }
    if (!left) return finish();
    steps.forEach(function (s) {
      if (s.state !== 'wait') return;
      var li = live.querySelector('[data-step="' + s.step + '"]'); li.className = 'st-run'; li.querySelector('span').textContent = s.step.indexOf('ig') === 0 && (s.step.indexOf('reel') > 0 || S.video) ? 'En cours… (une vidéo peut prendre 1 à 2 minutes)' : 'En cours…';
      var fd = new FormData(); fd.append('csrf_token', CFG.csrf); fd.append('job_run', id); fd.append('step', s.step);
      fetch(CFG.base, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .catch(function () { return fetch(CFG.base + '&job_status=' + id).then(function (r) { return r.json(); }).then(function (j) { var x = (j.steps || []).filter(function (y) { return y.step === s.step; })[0] || {}; return { state: x.state || 'ko', msg: x.msg || 'Connexion interrompue' }; }); })
        .then(function (j) {
          li.className = 'st-' + (j.state || 'ko'); li.querySelector('span').textContent = j.msg || (j.state === 'ok' ? 'Fait' : 'Échec');
          if (--left === 0) finish();
        });
    });
  }
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var err = $('#st-err'); err.hidden = true;
    var f = formats();
    if (!f.length) { err.textContent = 'Choisissez au moins : publication, story ou reel.'; err.hidden = false; return; }
    var fd = new FormData(form);
    fd.delete('photos[]'); fd.delete('video'); fd.delete('publish');
    fd.append('job_create', '1');
    var go = $('#so-go'); go.disabled = true; var lbl = go.innerHTML;
    var bar = $('#st-up'), barIn = bar.querySelector('i'); bar.hidden = false; barIn.style.width = '0%';
    Promise.all(S.photos.map(function (p) { return p.edited ? Promise.resolve(p.edited) : (p.st && (p.st.ratio !== 'orig' || p.st.filter !== 'none') ? exportBlob(p, p.st) : Promise.resolve(p.file)); }))
      .then(function (blobs) {
        blobs.forEach(function (b, i) { fd.append('photos[]', b, 'photo' + (i + 1) + '.jpg'); });
        if (f.indexOf('story') >= 0 && !S.video && S.photos.length) {
          var sp = S.photos[S.storyIdx];
          return (S.story && S.story.blob ? Promise.resolve(S.story.blob) : exportBlob(sp, (S.story && S.story.st) || defaultState('story', sp))).then(function (b) { fd.append('story_photo', b, 'story.jpg'); });
        }
      })
      .then(function () {
        if (S.video) fd.append('video', S.video.file, S.video.file.name);
        // envoi avec barre de progression (utile pour les vidéos)
        var x = new XMLHttpRequest();
        x.open('POST', CFG.base); x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        x.upload.onprogress = function (ev) { if (ev.lengthComputable) { barIn.style.width = Math.round(ev.loaded / ev.total * 100) + '%'; go.textContent = 'Envoi des fichiers… ' + Math.round(ev.loaded / ev.total * 100) + ' %'; } };
        x.onload = function () {
          var j = null; try { j = JSON.parse(x.responseText); } catch (e2) {}
          if (j && j.ok) { runJob(j.id, j.steps); return; }
          go.disabled = false; go.innerHTML = lbl; bar.hidden = true;
          err.textContent = (j && j.error) || (x.status === 413 ? 'Fichiers trop lourds pour le serveur.' : 'Erreur pendant l\'envoi (' + x.status + ').'); err.hidden = false;
        };
        x.onerror = function () { go.disabled = false; go.innerHTML = lbl; bar.hidden = true; err.textContent = 'Connexion interrompue. Réessayez.'; err.hidden = false; };
        x.send(fd);
      });
  });
  // reprendre l'affichage d'une publication en cours (retour sur la page)
  document.querySelectorAll('[data-job]').forEach(function (b) {
    b.addEventListener('click', function () {
      fetch(CFG.base + '&job_status=' + b.dataset.job).then(function (r) { return r.json(); }).then(function (j) { runJob(+b.dataset.job, j.steps || []); });
    });
  });
  refresh();
})();
