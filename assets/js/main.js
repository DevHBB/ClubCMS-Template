/**
 * ClubCMS — JavaScript principal
 * Vanilla JS, zéro dépendance
 */

'use strict';

// Échappe un texte avant de l'insérer dans du HTML (anti-XSS)
function ccEsc(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// ── Notifications toast ────────────────────────────────────────
const Toast = {
  container: null,
  init() {
    this.container = document.createElement('div');
    this.container.id = 'toast-container';
    this.container.style.cssText = 'position:fixed;top:1.25rem;left:1.25rem;z-index:9999;display:flex;flex-direction:column;gap:.5rem;pointer-events:none';
    document.body.appendChild(this.container);
  },
  show(message, type = 'info', duration = 4000) {
    if (!this.container) this.init();
    const colors = { success: '#059669', error: '#dc2626', info: '#1d4ed8', warning: '#d97706' };
    const toast  = document.createElement('div');
    toast.style.cssText = `
      background:#fff;border:1px solid #e2e8f0;border-left:3px solid ${colors[type]};
      border-radius:8px;padding:.75rem 1rem;min-width:260px;max-width:380px;
      box-shadow:0 8px 24px rgba(0,0,0,.12);display:flex;align-items:center;gap:.5rem;
      font-size:.875rem;pointer-events:all;
      animation:slideIn .25s ease;
    `;
    // Texte inséré tel quel (jamais interprété comme du HTML)
    const span = document.createElement('span');
    span.textContent = String(message);
    toast.appendChild(span);
    this.container.appendChild(toast);
    setTimeout(() => {
      toast.style.animation = 'slideOut .25s ease forwards';
      toast.addEventListener('animationend', () => toast.remove());
    }, duration);
  }
};

// ── Requêtes AJAX ─────────────────────────────────────────────
async function apiRequest(url, method = 'GET', data = null) {
  const opts = {
    method,
    headers: { 'X-Requested-With': 'XMLHttpRequest' }
  };
  if (data) {
    opts.headers['Content-Type'] = 'application/json';
    opts.body = JSON.stringify(data);
  }
  const res = await fetch(url, opts);
  if (!res.ok) throw new Error(`HTTP ${res.status}`);
  return res.json();
}

// ── Confirmation (fenêtre du site, à la place de la boîte grise du navigateur) ──
function confirm_action(message, callback) {
  const danger = /supprim|effac|retir|annul|bann|refus|vider|d[ée]connect|d[ée]tach|rembours/i.test(message);
  const modal = document.createElement('div');
  modal.className = 'cc-confirm';
  modal.setAttribute('role', 'dialog');
  modal.setAttribute('aria-modal', 'true');
  modal.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:10050;display:flex;align-items:center;justify-content:center;padding:1rem;animation:ccFade .15s ease';
  const box = document.createElement('div');
  box.style.cssText = 'background:#fff;border-radius:18px;padding:1.6rem 1.5rem 1.3rem;max-width:420px;width:100%;box-shadow:0 24px 60px rgba(0,0,0,.3);font-family:inherit;animation:ccPop .18s ease';
  const p = document.createElement('p');
  p.style.cssText = 'font-size:1.02rem;line-height:1.5;margin:0 0 1.3rem;color:#0f172a;white-space:pre-line';
  p.textContent = message;
  const row = document.createElement('div');
  row.style.cssText = 'display:flex;gap:.6rem;justify-content:flex-end;flex-wrap:wrap';
  const no = document.createElement('button');
  no.type = 'button'; no.textContent = 'Annuler';
  no.style.cssText = 'padding:.7rem 1.3rem;border:1.5px solid #e2e8f0;border-radius:10px;background:#fff;color:#334155;cursor:pointer;font:inherit;font-weight:600;flex:1 1 auto';
  const yes = document.createElement('button');
  yes.type = 'button'; yes.textContent = danger ? 'Oui, confirmer' : 'Confirmer';
  yes.style.cssText = 'padding:.7rem 1.3rem;border:0;border-radius:10px;background:' + (danger ? '#dc2626' : 'var(--accent,var(--color-primary,#1d4ed8))') + ';color:#fff;cursor:pointer;font:inherit;font-weight:700;flex:1 1 auto';
  row.append(no, yes); box.append(p, row); modal.append(box);
  document.body.appendChild(modal);
  const prev = document.activeElement;
  const close = (ok) => { document.removeEventListener('keydown', key, true); modal.remove(); if (prev && prev.focus) try { prev.focus(); } catch (e) {} if (ok) callback(); };
  const key = (e) => { if (e.key === 'Escape') { e.preventDefault(); close(false); } else if (e.key === 'Enter') { e.preventDefault(); close(true); } };
  document.addEventListener('keydown', key, true);
  no.onclick = () => close(false);
  yes.onclick = () => close(true);
  modal.onclick = (e) => { if (e.target === modal) close(false); };
  yes.focus();
}

// Les anciens « return confirm('…') » des boutons et formulaires passent par la fenêtre du site
(function () {
  const RX = /^\s*return\s+confirm\(\s*(['"])((?:\\.|(?!\1)[^\\])*)\1\s*\)\s*;?\s*$/;
  const msgOf = (code) => { const m = RX.exec(code || ''); return m ? m[2].replace(/\\n/g, '\n').replace(/\\(.)/g, '$1') : null; };
  document.addEventListener('submit', (e) => {
    const f = e.target;
    if (!(f instanceof HTMLFormElement)) return;
    const msg = msgOf(f.getAttribute('onsubmit'));
    if (msg === null) return;
    e.preventDefault(); e.stopImmediatePropagation();
    const sub = e.submitter || null;
    confirm_action(msg, () => {
      const code = f.getAttribute('onsubmit');
      f.removeAttribute('onsubmit');
      if (f.requestSubmit) f.requestSubmit(sub && sub.form === f ? sub : undefined); else f.submit();
      f.setAttribute('onsubmit', code);
    });
  }, true);
  document.addEventListener('click', (e) => {
    const el = e.target.closest && e.target.closest('[onclick]');
    if (!el) return;
    const msg = msgOf(el.getAttribute('onclick'));
    if (msg === null) return;
    e.preventDefault(); e.stopImmediatePropagation();
    confirm_action(msg, () => {
      const code = el.getAttribute('onclick');
      el.removeAttribute('onclick');
      el.click();
      el.setAttribute('onclick', code);
    });
  }, true);
})();

// ── Galerie lightbox ──────────────────────────────────────────
function initLightbox() {
  const imgs = document.querySelectorAll('[data-lightbox]');
  if (!imgs.length) return;

  let currentIndex = 0;
  const allSrcs = [...imgs].map(i => ({ src: i.dataset.lightbox, caption: i.dataset.caption || '' }));

  function open(index) {
    currentIndex = index;
    const item = allSrcs[index];
    const lb = document.createElement('div');
    lb.id = 'lightbox';
    lb.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.92);z-index:9999;display:flex;align-items:center;justify-content:center;padding:1rem';
    lb.innerHTML = `
      <button onclick="document.getElementById('lightbox').remove()" style="position:absolute;top:1rem;right:1rem;background:rgba(255,255,255,.15);border:none;color:#fff;width:40px;height:40px;border-radius:50%;font-size:1.2rem;cursor:pointer">✕</button>
      ${index > 0 ? `<button onclick="lbNav(-1)" style="position:absolute;left:1rem;background:rgba(255,255,255,.15);border:none;color:#fff;width:44px;height:44px;border-radius:50%;font-size:1.4rem;cursor:pointer">‹</button>` : ''}
      ${index < allSrcs.length-1 ? `<button onclick="lbNav(1)" style="position:absolute;right:1rem;background:rgba(255,255,255,.15);border:none;color:#fff;width:44px;height:44px;border-radius:50%;font-size:1.4rem;cursor:pointer">›</button>` : ''}
      <div style="text-align:center">
        <img src="${ccEsc(item.src)}" alt="" style="max-width:90vw;max-height:82vh;border-radius:8px;box-shadow:0 20px 60px rgba(0,0,0,.5)">
        ${item.caption ? `<p style="color:rgba(255,255,255,.7);margin-top:.75rem;font-size:.9rem">${ccEsc(item.caption)}</p>` : ''}
      </div>`;
    document.body.appendChild(lb);
    lb.onclick = (e) => { if (e.target === lb) lb.remove(); };
  }

  window.lbNav = (dir) => {
    document.getElementById('lightbox')?.remove();
    open(currentIndex + dir);
  };

  imgs.forEach((img, i) => {
    img.style.cursor = 'pointer';
    img.addEventListener('click', () => open(i));
  });
}

// ── Onglets ───────────────────────────────────────────────────
function initTabs() {
  document.querySelectorAll('[data-tabs]').forEach(container => {
    const tabs    = container.querySelectorAll('[data-tab]');
    const panels  = container.querySelectorAll('[data-panel]');
    tabs.forEach(tab => {
      tab.addEventListener('click', () => {
        const target = tab.dataset.tab;
        tabs.forEach(t  => t.classList.toggle('active', t.dataset.tab === target));
        panels.forEach(p => p.classList.toggle('active', p.dataset.panel === target));
      });
    });
  });
}

// ── Animations au scroll ──────────────────────────────────────
function initScrollReveal() {
  if (!('IntersectionObserver' in window)) return;
  const items = document.querySelectorAll('.reveal');
  const obs = new IntersectionObserver((entries) => {
    entries.forEach(e => { if (e.isIntersecting) { e.target.classList.add('revealed'); obs.unobserve(e.target); } });
  }, { threshold: 0.1 });
  items.forEach(i => obs.observe(i));
}

// ── Init global ───────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
  Toast.init();
  initLightbox();
  initTabs();
  initScrollReveal();

  // Flash messages en session (injectés en data attribute)
  const flashEl = document.getElementById('flash-message');
  if (flashEl) {
    Toast.show(flashEl.dataset.message, flashEl.dataset.type || 'info');
  }
});

// ── CSS animations ────────────────────────────────────────────
const style = document.createElement('style');
style.textContent = `
  @keyframes slideIn { from { transform:translateX(100%);opacity:0; } to { transform:none;opacity:1; } }
  @keyframes slideOut { to { transform:translateX(110%);opacity:0; } }
  @keyframes ccFade { from { opacity:0; } }
  @keyframes ccPop { from { transform:scale(.96);opacity:0; } }
  .reveal { opacity:0; transform:translateY(24px); transition:opacity .5s ease, transform .5s ease; }
  .reveal.revealed { opacity:1; transform:none; }
`;
document.head.appendChild(style);

// Expose globalement
window.Toast = Toast;
window.apiRequest = apiRequest;
window.confirm_action = confirm_action;
