<?php
/**
 * ClubCMS — Application installable (PWA)
 *  - manifeste (nom, couleurs, icônes du club)
 *  - service worker : fichiers du site en cache pour aller vite, page « hors connexion »
 *    Les pages elles-mêmes ne sont jamais mises en cache (aucune donnée personnelle stockée sur le téléphone).
 *  - bouton « Installer l'application » (Android / ordinateur) et aide pour iPhone
 */
class Pwa
{
    public static function enabled(): bool
    {
        try { return Config::get('pwa_enabled', '1') === '1'; } catch (Throwable $e) { return false; }
    }

    private static function ver(): string
    {
        return defined('CC_VERSION') ? CC_VERSION : '1';
    }

    public static function manifest(): void
    {
        if (!self::enabled()) { http_response_code(404); exit; }
        $name  = (string)Config::get('club_name', 'Mon club');
        $short = (string)Config::get('pwa_short_name', '') ?: (mb_strlen($name) > 14 ? mb_substr(preg_replace('/^(moto[ -]?club|mc)\s+/i', '', $name), 0, 14) : $name);
        $base  = (string)(Theme::get('base') ?: '#1b2f44');
        $v = '?v=' . self::ver();
        $m = [
            'id'               => CC_BASE . '/',
            'name'             => $name,
            'short_name'       => $short,
            'description'      => mb_substr(strip_tags((string)(Config::get('seo_home_description', '') ?: Config::get('club_description', ''))), 0, 300),
            'lang'             => 'fr',
            'start_url'        => u('/') . (str_contains(u('/'), '?') ? '&' : '?') . 'source=app',
            'scope'            => CC_BASE . '/',
            'display'          => 'standalone',
            'orientation'      => 'portrait-primary',
            'background_color' => $base,
            'theme_color'      => $base,
            'icons' => [
                ['src' => asset('assets/img/favicon/icon-192.png') . $v, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('assets/img/favicon/icon-512.png') . $v, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('assets/img/favicon/icon-maskable-512.png') . $v, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
            'shortcuts' => array_values(array_filter([
                ['name' => 'Planning', 'url' => u('/planning')],
                ['name' => 'Actualités', 'url' => u('/actualites')],
                ['name' => 'Mon espace', 'url' => u('/membre')],
            ])),
        ];
        header('Content-Type: application/manifest+json; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    public static function serviceWorker(): void
    {
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-cache');
        header('Service-Worker-Allowed: ' . (CC_BASE . '/'));
        if (!self::enabled()) {
            // Désactivé dans l'admin : le service worker se retire tout seul des appareils
            echo "self.addEventListener('install',e=>self.skipWaiting());self.addEventListener('activate',e=>{e.waitUntil(caches.keys().then(k=>Promise.all(k.filter(n=>n.startsWith('cc-')).map(n=>caches.delete(n)))).then(()=>self.registration.unregister()))});";
            exit;
        }
        $cache   = 'cc-' . preg_replace('/[^0-9a-z.]/i', '', self::ver()) . '-' . substr(md5((string)Config::get('th_updated', '')), 0, 6);
        $offline = u('/hors-ligne');
        $pre = [$offline, asset('assets/img/favicon/icon-192.png') . '?v=' . self::ver()];
        ?>
'use strict';
const CACHE = <?= json_encode($cache) ?>;
const OFFLINE = <?= json_encode($offline) ?>;
const PRECACHE = <?= json_encode($pre, JSON_UNESCAPED_SLASHES) ?>;
// Jamais en cache : pages privées, administration, paiement, fichiers protégés
const NEVER = /[?&]route=(admin|api|benevole|membre|login|logout|register|boutique\/(panier|commande|payer|paiement)|paiement|taches-auto|document-licence)|\/(admin|api|benevole|membre|login|logout|document-licence)(\/|$)|\/uploads\/(backups|benevoles|gallery_pending)|\/licenses\//;
const STATIC = /\.(css|js|woff2?|ttf|png|jpe?g|webp|gif|svg|ico)(\?|$)/i;

self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(k => k.startsWith('cc-') && k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
// Notifications (envoyées par le site : réservation validée, commande, message…)
self.addEventListener('push', e => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (x) { d = { title: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.registration.showNotification(d.title || 'Nouvelle notification', {
    body: d.body || '', icon: d.icon || PRECACHE[1], badge: d.icon || PRECACHE[1], tag: d.tag || undefined, renotify: !!d.tag, data: { url: d.url || './' }
  }));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = new URL((e.notification.data && e.notification.data.url) || './', self.location.href).href;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const c of list) if (c.url === url && 'focus' in c) return c.focus();
    for (const c of list) if ('navigate' in c && 'focus' in c) return c.navigate(url).then(w => (w || c).focus());
    return self.clients.openWindow(url);
  }));
});
self.addEventListener('fetch', e => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  const sameOrigin = url.origin === location.origin;
  const fonts = /^https:\/\/fonts\.(googleapis|gstatic)\.com$/.test(url.origin);
  if (!sameOrigin && !fonts) return;
  if (sameOrigin && NEVER.test(url.pathname + url.search)) return;
  // Pages : toujours le réseau ; page « hors connexion » si pas de réseau
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match(OFFLINE)));
    return;
  }
  // Fichiers du site (styles, scripts, images, polices) : cache puis mise à jour en arrière-plan
  if (fonts || STATIC.test(url.pathname)) {
    e.respondWith(caches.open(CACHE).then(c => c.match(req).then(hit => {
      const net = fetch(req).then(res => { if (res && res.ok && (res.type === 'basic' || res.type === 'cors')) c.put(req, res.clone()); return res; }).catch(() => hit);
      return hit || net;
    })));
  }
});
<?php
        exit;
    }

    /** Page affichée quand le téléphone n'a pas de réseau (mise en cache à l'installation) */
    public static function offlinePage(): void
    {
        $name = Helpers::e((string)Config::get('club_name', ''));
        $base = Helpers::e((string)(Theme::get('base') ?: '#1b2f44'));
        $acc  = Helpers::e((string)Config::get('primary_color', '#e3122d'));
        $img  = Helpers::e(asset('assets/img/favicon/icon-192.png') . '?v=' . self::ver());
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Hors connexion - ' . $name . '</title>'
           . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:' . $base . ';color:#fff;font:16px/1.6 system-ui,-apple-system,Segoe UI,sans-serif;padding:24px;text-align:center}'
           . 'img{width:110px;height:110px;object-fit:contain;filter:drop-shadow(0 10px 20px rgba(0,0,0,.35))}h1{font-size:1.4rem;margin:18px 0 6px}p{opacity:.8;margin:0 0 22px;max-width:340px}'
           . 'button{border:0;border-radius:999px;background:' . $acc . ';color:#fff;font:700 1rem system-ui,sans-serif;padding:12px 26px;cursor:pointer}</style></head><body><main>'
           . '<img src="' . $img . '" alt=""><h1>Pas de connexion internet</h1><p>Vérifiez le réseau de votre téléphone, puis réessayez.</p>'
           . '<button onclick="location.reload()">Réessayer</button></main></body></html>';
        exit;
    }

    /** Balises de l'en-tête */
    public static function headTags(): string
    {
        if (!self::enabled()) return '';
        $base = Helpers::e((string)(Theme::get('base') ?: '#1b2f44'));
        return '<link rel="manifest" href="' . Helpers::e(u('/manifest.webmanifest')) . '">'
            . '<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes">'
            . '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">'
            . '<meta name="apple-mobile-web-app-title" content="' . Helpers::e((string)Config::get('pwa_short_name', '') ?: (string)Config::get('club_name', '')) . '">';
    }

    /** Enregistrement du service worker + bouton d'installation (fin de page) */
    public static function footer(): string
    {
        $sw = json_encode(u('/sw.js'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (!self::enabled()) {
            // Retire un ancien service worker si l'option vient d'être coupée
            return '<script>if("serviceWorker" in navigator)navigator.serviceWorker.getRegistrations().then(function(r){r.forEach(function(x){x.unregister()})});</script>';
        }
        $name = Helpers::e((string)Config::get('club_name', ''));
        $dl = Theme::icon('download', 18);
        $x = Theme::icon('close', 16);
        $icon = Helpers::e(asset('assets/img/favicon/icon-192.png') . '?v=' . self::ver());
        return <<<HTML
<div id="cc-pwa" hidden>
  <div class="cc-pwa-in">
    <img src="{$icon}" alt="">
    <div class="cc-pwa-t"><b>Installer l'application</b><span id="cc-pwa-msg">Accédez au site {$name} en un geste depuis votre écran d'accueil.</span></div>
    <button type="button" id="cc-pwa-go" class="cc-pwa-go">{$dl}<span>Installer</span></button>
    <button type="button" id="cc-pwa-x" class="cc-pwa-x" aria-label="Fermer">{$x}</button>
  </div>
</div>
<style>
#cc-pwa{position:fixed;left:12px;right:12px;bottom:12px;z-index:9990;display:flex;justify-content:center;pointer-events:none}
#cc-pwa[hidden]{display:none}
.cc-pwa-in{pointer-events:auto;display:flex;align-items:center;gap:12px;max-width:520px;width:100%;background:#0f1f30;color:#fff;border:1px solid rgba(255,255,255,.12);border-radius:18px;padding:12px 12px 12px 14px;box-shadow:0 18px 50px rgba(0,0,0,.35);animation:ccPwaIn .35s cubic-bezier(.2,1.2,.4,1)}
.cc-pwa-in img{width:44px;height:44px;border-radius:10px;object-fit:contain;flex:none}
.cc-pwa-t{flex:1;min-width:0;display:flex;flex-direction:column;line-height:1.3}.cc-pwa-t b{font-size:.95rem}.cc-pwa-t span{font-size:.8rem;opacity:.75}
.cc-pwa-go{display:inline-flex;align-items:center;gap:6px;border:0;border-radius:999px;background:var(--color-primary,#e3122d);color:#fff;font:700 .85rem/1 inherit;padding:10px 14px;cursor:pointer;flex:none}
.cc-pwa-x{border:0;background:transparent;color:#fff;opacity:.6;cursor:pointer;padding:6px;flex:none;display:grid;place-items:center}
.cc-pwa-x:hover{opacity:1}
@keyframes ccPwaIn{from{transform:translateY(30px);opacity:0}}
@media (max-width:420px){.cc-pwa-go span{display:none}}
</style>
<script>
(function(){
  if(!('serviceWorker' in navigator))return;
  window.addEventListener('load',function(){navigator.serviceWorker.register({$sw},{scope:'./'}).catch(function(){});});
  var box=document.getElementById('cc-pwa'),go=document.getElementById('cc-pwa-go'),x=document.getElementById('cc-pwa-x'),msg=document.getElementById('cc-pwa-msg'),ev=null;
  var standalone=matchMedia('(display-mode: standalone)').matches||navigator.standalone;
  function seen(){try{return +localStorage.getItem('cc_pwa_later')>Date.now()}catch(e){return false}}
  function later(){try{localStorage.setItem('cc_pwa_later',Date.now()+30*864e5)}catch(e){}box.hidden=true}
  if(standalone||seen())return;
  // N'apparaît pas par-dessus le bandeau cookies : attend qu'il soit fermé
  function show(){var c=document.getElementById('cookie-banner');if(c&&c.getClientRects().length&&getComputedStyle(c).visibility!=="hidden"&&!c.hidden){setTimeout(show,2000);return}box.hidden=false}
  window.addEventListener('beforeinstallprompt',function(e){e.preventDefault();ev=e;setTimeout(show,2500);});
  var ios=/iphone|ipad|ipod/i.test(navigator.userAgent)&&!window.MSStream;
  if(ios&&/safari/i.test(navigator.userAgent)&&!/crios|fxios/i.test(navigator.userAgent)){
    msg.textContent="Touchez le bouton Partager en bas de Safari, puis « Sur l'écran d'accueil ».";
    go.style.display='none';
    setTimeout(show,4000);
  }
  go.addEventListener('click',function(){if(!ev)return;ev.prompt();ev.userChoice.finally(function(){ev=null;later();});});
  x.addEventListener('click',later);
  window.addEventListener('appinstalled',function(){box.hidden=true});
})();
</script>
HTML;
    }
}
