/* ClubCMS — animations du design « Holeshot » / « Night Race » */
(function () {
  'use strict';
  var calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return [].slice.call((r || document).querySelectorAll(s)); };

  // ── Menu : un seul indicateur qui glisse (plus de double soulignement) ──
  var links = $('.th-nav .nav-links');
  if (links) {
    var ind = $('.th-ind', links);
    var items = $$('.nav-item', links);
    var current = null;
    items.forEach(function (it) { if ($('.nav-link.active', it)) current = it; });
    var go = function (it) {
      items.forEach(function (x) { x.classList.toggle('th-hot', x === it); });
      if (!ind) return;
      if (!it) { ind.style.opacity = 0; return; }
      var a = $('.nav-link', it);
      ind.style.left = (it.offsetLeft + a.offsetLeft) + 'px';
      ind.style.width = a.offsetWidth + 'px';
      ind.style.opacity = 1;
    };
    var big = function () { return innerWidth > 980; };
    if (big()) go(current);
    items.forEach(function (it) { it.addEventListener('mouseenter', function () { if (big()) go(it); }); });
    links.addEventListener('mouseleave', function () { if (big()) go(current); });
    addEventListener('resize', function () { if (big()) go(current); });
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { if (big()) go(current); });
  }
  // menu mobile : bloque le défilement de la page derrière
  var burger = $('#nav-hamburger');
  if (burger) burger.addEventListener('click', function () {
    setTimeout(function () { document.documentElement.style.overflow = $('#nav-links').classList.contains('open') ? 'hidden' : ''; }, 0);
  });

  // ── Inclinaison vers la souris (plaque, image, logo) + reflet ──
  var tilts = $$('[data-tilt]');
  if (tilts.length && !calm) {
    var tx = 0, ty = 0, cx = 0, cy = 0;
    addEventListener('pointermove', function (e) { tx = e.clientX / innerWidth - .5; ty = e.clientY / innerHeight - .5; });
    (function loop() {
      cx += (tx - cx) * .08; cy += (ty - cy) * .08;
      tilts.forEach(function (t) {
        var el = t.firstElementChild;
        if (el) el.style.transform = 'rotateY(' + (cx * 30) + 'deg) rotateX(' + (-cy * 22) + 'deg)';
        var g = $('.th-gloss', t);
        if (g) g.setAttribute('x', -200 + cx * 700);
      });
      requestAnimationFrame(loop);
    })();
  }

  // ── Roue : crampons, rayons, rotation qui accélère au défilement ──
  $$('.th-wheel').forEach(function (w) {
    var NS = 'http://www.w3.org/2000/svg', k = $('.th-knobs', w), s = $('.th-spokes', w), sp = $('.th-spin', w);
    for (var i = 0; i < 44; i++) {
      var r = document.createElementNS(NS, 'rect');
      r.setAttribute('x', 288); r.setAttribute('y', 30); r.setAttribute('width', i % 2 ? 20 : 26); r.setAttribute('height', i % 2 ? 22 : 28);
      r.setAttribute('rx', 4); r.setAttribute('transform', 'rotate(' + (i * 360 / 44) + ' 300 300)'); k.appendChild(r);
    }
    for (var j = 0; j < 36; j++) {
      var a = j * Math.PI * 2 / 36, b = a + (j % 2 ? .5 : -.5), l = document.createElementNS(NS, 'line');
      l.setAttribute('x1', 300 + Math.cos(b) * 30); l.setAttribute('y1', 300 + Math.sin(b) * 30);
      l.setAttribute('x2', 300 + Math.cos(a) * 206); l.setAttribute('y2', 300 + Math.sin(a) * 206); s.appendChild(l);
    }
    if (calm) return;
    var ang = 0, boost = 0, last = scrollY;
    addEventListener('scroll', function () { boost += Math.abs(scrollY - last) * .4; last = scrollY; }, { passive: true });
    (function f() { boost *= .94; ang += .25 + boost * .05; sp.setAttribute('transform', 'rotate(' + ang + ' 300 300)'); requestAnimationFrame(f); })();
  });

  // ── Poussière qui monte ──
  $$('canvas.th-dust').forEach(function (c) {
    if (calm) return;
    var x = c.getContext('2d'), P = [];
    var rs = function () { c.width = c.offsetWidth; c.height = c.offsetHeight; };
    rs(); addEventListener('resize', rs);
    for (var i = 0; i < 70; i++) P.push({ x: Math.random(), y: Math.random(), r: Math.random() * 2.4 + .6, s: Math.random() * .0009 + .0003, d: Math.random() * 6.28 });
    (function f() {
      x.clearRect(0, 0, c.width, c.height);
      P.forEach(function (p) {
        p.y -= p.s; p.d += .01; if (p.y < -.02) p.y = 1.02;
        x.beginPath(); x.arc((p.x + Math.sin(p.d) * .01) * c.width, p.y * c.height, p.r, 0, 7);
        x.fillStyle = 'rgba(255,255,255,' + (.08 + p.r / 14) + ')'; x.fill();
      });
      requestAnimationFrame(f);
    })();
  });

  // ── Compte à rebours ──
  $$('[data-cd]').forEach(function (cd) {
    var t = +cd.getAttribute('data-cd'), el = {};
    $$('[data-k]', cd).forEach(function (b) { el[b.getAttribute('data-k')] = b; });
    var p = function (n) { return String(n).padStart(2, '0'); };
    (function f() {
      var d = Math.max(0, t - Date.now()) / 1000;
      el.d.textContent = p(Math.floor(d / 86400)); el.h.textContent = p(Math.floor(d % 86400 / 3600));
      el.m.textContent = p(Math.floor(d % 3600 / 60)); el.s.textContent = p(Math.floor(d % 60));
      setTimeout(f, 1000);
    })();
  });

  // ── Cartes « prochains créneaux » : flèches ──
  $$('.th-events').forEach(function (ev) {
    var tr = $('.th-ev-track', ev);
    $$('[data-ev]', ev).forEach(function (b) {
      b.addEventListener('click', function () {
        var card = $('.th-ev', tr); var w = card ? card.offsetWidth + 14 : 170;
        tr.scrollBy({ left: w * +b.getAttribute('data-ev'), behavior: 'smooth' });
      });
    });
  });

  // ── Compteurs animés + apparition au défilement ──
  var io = 'IntersectionObserver' in window ? new IntersectionObserver(function (es) {
    es.forEach(function (e) {
      if (!e.isIntersecting) return;
      var el = e.target;
      el.classList.add('in');
      if (el.hasAttribute('data-count')) {
        var n = +el.getAttribute('data-count'), s0 = performance.now();
        (function step(now) {
          var k = Math.min(1, (now - s0) / 1400);
          el.textContent = Math.round(n * (1 - Math.pow(1 - k, 3))).toLocaleString('fr-FR');
          if (k < 1) requestAnimationFrame(step);
        })(s0);
      }
      io.unobserve(el);
    });
  }, { threshold: .15 }) : null;
  $$('.th-stats [data-count]').forEach(function (el) { if (io && !calm) io.observe(el); else el.textContent = el.getAttribute('data-count'); });
  if (document.body.classList.contains('th-reveal') && io && !calm) {
    $$('.th-stat, .th-home article, .th-home-grid > div > div, .th-blocks > *').forEach(function (el) { el.classList.add('th-rv'); io.observe(el); });
  }
})();
