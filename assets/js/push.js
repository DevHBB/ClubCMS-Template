/* ClubCMS — Notifications sur l'appareil (Web Push)
 * - Si l'appareil a déjà autorisé les notifications : abonnement automatique, sans rien demander.
 * - Sinon : petite proposition « Activer / Plus tard » (une fois, puis tous les 14 jours au plus).
 * - « Désactiver » (Mon espace › Notifications) : plus rien n'est proposé sur cet appareil.
 * Le navigateur impose que la personne accepte elle-même : le site ne peut pas l'activer à sa place.
 */
(function () {
  var C = window.CC_PUSH; if (!C) return;
  var ls = {
    get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} },
    del: function (k) { try { localStorage.removeItem(k); } catch (e) {} }
  };
  var ok = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  var ios = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var app = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

  function key() {
    var s = C.key.replace(/-/g, '+').replace(/_/g, '/'); s += '===='.slice((s.length % 4) || 4);
    var r = atob(s), a = new Uint8Array(r.length); for (var i = 0; i < r.length; i++) a[i] = r.charCodeAt(i); return a;
  }
  function post(d) {
    var f = new FormData(); f.append('csrf_token', C.csrf);
    for (var k in d) f.append(k, d[k]);
    return fetch(C.api, { method: 'POST', body: f, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) { return r.json(); });
  }
  function reg() { return navigator.serviceWorker.register(C.sw, { scope: C.scope }).then(function () { return navigator.serviceWorker.ready; }); }
  function current() { return reg().then(function (r) { return r.pushManager.getSubscription(); }); }
  /* Abonnement fait avec une ancienne clé du site : il ne recevrait plus rien, on le refait */
  function sameKey(s) {
    var k = s && s.options && s.options.applicationServerKey; if (!k) return true;
    var a = new Uint8Array(k), b = key(); if (a.length !== b.length) return false;
    for (var i = 0; i < a.length; i++) if (a[i] !== b[i]) return false; return true;
  }
  function fresh(r) {
    return r.pushManager.getSubscription().then(function (s) {
      if (s && sameKey(s)) return s;
      return (s ? s.unsubscribe() : Promise.resolve()).then(function () { return r.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key() }); });
    });
  }
  function enable(test) {
    return Notification.requestPermission().then(function (p) {
      if (p !== 'granted') throw new Error(p);
      return reg().then(fresh);
    }).then(function (s) {
      ls.del('cc_push_off'); ls.set('cc_push_sync', Date.now());
      return post({ push_sub: JSON.stringify(s), push_test: test ? 1 : '' }).then(function (j) { return { sub: s, res: j }; });
    });
  }
  function disable() {
    ls.set('cc_push_off', '1');
    return current().then(function (s) { if (!s) return; var ep = s.endpoint; return s.unsubscribe().then(function () { return post({ push_unsub: ep }); }); });
  }
  window.ccPush = { ok: ok, ios: ios, app: app, enable: enable, disable: disable, current: current, post: post };

  if (!ok || ls.get('cc_push_off')) return;
  // Déjà autorisé sur cet appareil : activé d'office (et resynchronisé une fois par jour)
  if (Notification.permission === 'granted') {
    current().then(function (s) {
      if (!s || !sameKey(s)) return enable(false);
      // Le site reçoit l'abonnement à jour (au plus une fois par heure)
      if (+(ls.get('cc_push_sync') || 0) < Date.now() - 36e5) { ls.set('cc_push_sync', Date.now()); post({ push_sub: JSON.stringify(s) }); }
    }).catch(function () {});
    return;
  }
  if (Notification.permission !== 'default' || !C.prompt || document.getElementById('cc-push')) return;
  if (+(ls.get('cc_push_later') || 0) > Date.now()) return;
  if (ios && !app) return; // iPhone : seulement depuis l'application installée

  function banner() {
    // Pas par-dessus le bandeau cookies ni la proposition d'installation
    var busy = ['cookie-banner', 'cc-pwa'].some(function (id) { var e = document.getElementById(id); return e && !e.hidden && e.getClientRects().length && getComputedStyle(e).display !== 'none'; });
    if (busy) { setTimeout(banner, 4000); return; }
    var b = document.createElement('div');
    b.className = 'cc-pp'; b.setAttribute('role', 'dialog'); b.setAttribute('aria-label', 'Notifications');
    b.innerHTML = '<div class="cc-pp-in"><span class="cc-pp-ic">' + C.bell + '</span><div class="cc-pp-t"><b>' + C.title + '</b><span>' + C.text + '</span></div>' +
      '<div class="cc-pp-a"><button type="button" class="cc-pp-go">Activer</button><button type="button" class="cc-pp-no">Plus tard</button></div></div>';
    var st = document.createElement('style');
    st.textContent = '.cc-pp{position:fixed;left:12px;right:12px;bottom:12px;z-index:9991;display:flex;justify-content:center;pointer-events:none}' +
      '.cc-pp-in{pointer-events:auto;display:flex;align-items:center;gap:12px;flex-wrap:wrap;max-width:560px;width:100%;background:#0f1f30;color:#fff;border:1px solid rgba(255,255,255,.12);border-radius:18px;padding:14px;box-shadow:0 18px 50px rgba(0,0,0,.35);animation:ccPpIn .35s cubic-bezier(.2,1.2,.4,1);font-family:inherit}' +
      '.cc-pp-ic{flex:none;width:42px;height:42px;border-radius:12px;display:grid;place-items:center;background:rgba(255,255,255,.1)}' +
      '.cc-pp-t{flex:1 1 220px;min-width:0;display:flex;flex-direction:column;line-height:1.35}.cc-pp-t b{font-size:.95rem}.cc-pp-t span{font-size:.8rem;opacity:.75}' +
      '.cc-pp-a{display:flex;gap:8px;margin-left:auto}.cc-pp-a button{border:0;border-radius:999px;font:700 .85rem/1 inherit;padding:11px 16px;cursor:pointer;min-height:42px}' +
      '.cc-pp-go{background:var(--color-primary,#e3122d);color:#fff}.cc-pp-no{background:transparent;color:#fff;opacity:.75}' +
      '@keyframes ccPpIn{from{transform:translateY(30px);opacity:0}}';
    document.head.appendChild(st); document.body.appendChild(b);
    b.querySelector('.cc-pp-no').onclick = function () { ls.set('cc_push_later', Date.now() + 14 * 864e5); b.remove(); };
    b.querySelector('.cc-pp-go').onclick = function () {
      this.disabled = true;
      enable(true).then(function () { b.querySelector('.cc-pp-t').innerHTML = '<b>Notifications activées</b><span>Vous pouvez choisir lesquelles dans « Notifications ».</span>'; b.querySelector('.cc-pp-a').remove(); setTimeout(function () { b.remove(); }, 4000); })
        .catch(function () { ls.set('cc_push_later', Date.now() + 14 * 864e5); b.remove(); });
    };
  }
  setTimeout(banner, 5000);
})();
