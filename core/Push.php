<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Notifications sur le téléphone ou l'ordinateur (Web Push, sans service payant)
 *
 * - Chaque personne l'active sur son appareil (bouton « Activer les notifications ») ;
 *   sur iPhone, il faut d'abord ajouter le site à l'écran d'accueil (iOS 16.4 ou plus récent).
 * - Le site signe ses envois avec sa propre clé (VAPID), créée automatiquement.
 * - Le contenu est chiffré pour l'appareil (RFC 8291) : Google, Apple ou Mozilla ne le lisent pas.
 * - Les envois partent après l'affichage de la page : personne n'attend.
 */
final class Push
{
    private static array $queue = [];
    private static bool $hook = false;

    public static function available(): bool
    {
        return class_exists('Pwa') && Pwa::enabled() && function_exists('openssl_pkey_derive') && function_exists('hash_hkdf') && function_exists('curl_init');
    }

    public static function ensureTable(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            Database::run("CREATE TABLE IF NOT EXISTS cc_push_subs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                endpoint TEXT NOT NULL,
                ep_hash CHAR(64) NOT NULL,
                p256dh VARCHAR(200) NOT NULL,
                auth VARCHAR(100) NOT NULL,
                ua VARCHAR(200) DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_ok DATETIME DEFAULT NULL,
                fails INT NOT NULL DEFAULT 0,
                UNIQUE KEY ep_hash (ep_hash),
                KEY user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {}
    }

    // ── Clés du site (VAPID) ────────────────────────────────────
    public static function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    public static function unb64u(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

    /** ['public' => clé publique brute en base64url, 'pem' => clé privée] */
    public static function keys(): ?array
    {
        $k = json_decode((string)Config::get('push_vapid', ''), true);
        if (is_array($k) && !empty($k['public']) && !empty($k['pem'])) {
            $pem = class_exists('Mailbox') ? Mailbox::open((string)$k['pem']) : (string)$k['pem'];
            if ($pem !== '') return ['public' => $k['public'], 'pem' => $pem];
        }
        if (!function_exists('openssl_pkey_new')) return null;
        $key = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$key) return null;
        openssl_pkey_export($key, $pem);
        $d = openssl_pkey_get_details($key);
        $pub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        Config::set('push_vapid', json_encode(['public' => self::b64u($pub), 'pem' => class_exists('Mailbox') ? Mailbox::seal($pem) : $pem]), 'system');
        return ['public' => self::b64u($pub), 'pem' => $pem];
    }

    // ── Abonnements ─────────────────────────────────────────────
    public static function subscribe(int $uid, string $endpoint, string $p256dh, string $auth, string $ua = ''): bool
    {
        // Seulement les services de notification connus (https), pour ne jamais envoyer de requête ailleurs
        if ($uid <= 0 || !preg_match('~^https://[a-z0-9.-]+\.(googleapis\.com|mozilla\.com|mozaws\.net|push\.apple\.com|notify\.windows\.com|microsoft\.com)/~i', $endpoint) || strlen($endpoint) > 2000) return false;
        if (strlen(self::unb64u($p256dh)) !== 65 || strlen(self::unb64u($auth)) !== 16) return false;
        self::ensureTable();
        Database::run("INSERT INTO cc_push_subs (user_id, endpoint, ep_hash, p256dh, auth, ua, created_at) VALUES (?,?,?,?,?,?,NOW())
                       ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), p256dh=VALUES(p256dh), auth=VALUES(auth), ua=VALUES(ua), fails=0",
            [$uid, $endpoint, hash('sha256', $endpoint), $p256dh, $auth, mb_substr($ua, 0, 200)]);
        return true;
    }

    public static function unsubscribe(int $uid, string $endpoint): void
    {
        self::ensureTable();
        Database::run("DELETE FROM cc_push_subs WHERE ep_hash=? AND user_id=?", [hash('sha256', $endpoint), $uid]);
    }

    public static function count(int $uid): int
    {
        self::ensureTable();
        try { return (int)Database::scalar("SELECT COUNT(*) FROM cc_push_subs WHERE user_id=?", [$uid]); } catch (Throwable $e) { return 0; }
    }

    // ── Envois ──────────────────────────────────────────────────
    /** Notification à une personne (sur tous ses appareils) */
    public static function toUser(int $uid, string $title, string $body = '', string $url = '/', string $tag = ''): void
    {
        if ($uid <= 0 || !self::available()) return;
        self::ensureTable();
        try { $subs = Database::all("SELECT * FROM cc_push_subs WHERE user_id=?", [$uid]); } catch (Throwable $e) { return; }
        foreach ($subs as $s) self::queue($s, $title, $body, $url, $tag);
    }

    /** Notification aux responsables qui ont accès à cette partie de l'administration */
    public static function toStaff(string $section, string $title, string $body = '', string $url = '/admin', string $tag = ''): void
    {
        if (!self::available()) return;
        self::ensureTable();
        try {
            $rows = Database::all("SELECT p.*, u.role, u.admin_perms FROM cc_push_subs p JOIN cc_users u ON u.id=p.user_id
                                   WHERE u.status='active' AND u.role IN ('superadmin','admin','coach','benevole')");
        } catch (Throwable $e) { return; }
        foreach ($rows as $s) {
            $ok = $s['role'] === 'superadmin' || in_array($section, Perm::forUser($s), true);
            if ($ok) self::queue($s, $title, $body, $url, $tag);
        }
    }

    private static function queue(array $sub, string $title, string $body, string $url, string $tag): void
    {
        $url = preg_match('~^/[^\s]*$~', $url) ? u($url) : u('/');
        self::$queue[] = [$sub, json_encode([
            'title' => mb_substr(trim($title), 0, 120), 'body' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($body))), 0, 240),
            'url' => $url, 'tag' => mb_substr($tag, 0, 60), 'icon' => asset('assets/img/favicon/icon-192.png'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        if (self::$hook) return;
        self::$hook = true;
        register_shutdown_function(function () {
            if (class_exists('Helpers') && method_exists('Helpers', 'afterResponse')) Helpers::afterResponse();
            elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            Push::flush();
        });
    }

    /** Envoie la file d'attente (appelé après la réponse ; public pour les tests) */
    public static function flush(): array
    {
        $out = [];
        $keys = self::keys();
        if (!$keys) return $out;
        foreach (self::$queue as [$sub, $payload]) {
            try { $code = self::send($sub, $payload, $keys); } catch (Throwable $e) { $code = 0; error_log('Notification : ' . $e->getMessage()); }
            $out[] = $code;
            try {
                if ($code >= 200 && $code < 300) Database::run("UPDATE cc_push_subs SET last_ok=NOW(), fails=0 WHERE id=?", [(int)$sub['id']]);
                elseif ($code === 404 || $code === 410) Database::run("DELETE FROM cc_push_subs WHERE id=?", [(int)$sub['id']]); // appareil désabonné
                else Database::run("UPDATE cc_push_subs SET fails=fails+1 WHERE id=?", [(int)$sub['id']]);
            } catch (Throwable $e) {}
        }
        try { Database::run("DELETE FROM cc_push_subs WHERE fails>=15"); } catch (Throwable $e) {}
        self::$queue = [];
        return $out;
    }

    /** Message chiffré prêt à envoyer : [corps, en-têtes] (séparé pour être vérifiable) */
    public static function build(array $sub, string $payload, array $keys): array
    {
        $uaPub = self::unb64u((string)$sub['p256dh']);
        $authSecret = self::unb64u((string)$sub['auth']);
        if (strlen($uaPub) !== 65 || strlen($authSecret) !== 16) throw new RuntimeException('Abonnement invalide');

        // Clé éphémère + secret partagé (ECDH P-256)
        $eph = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($eph);
        $asPub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $peer = openssl_pkey_get_public(self::pemFromRaw($uaPub));
        $shared = openssl_pkey_derive($peer, $eph, 32);
        if ($shared === false || strlen($shared) !== 32) throw new RuntimeException('Échange de clés impossible');

        // RFC 8291 : clés de chiffrement
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPub . $asPub, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        $body = $salt . pack('N', 4096) . chr(65) . $asPub . $cipher . $tag;

        // Signature du site (VAPID, JWT ES256)
        $p = parse_url((string)$sub['endpoint']);
        $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        $mail = (string)(Config::get('club_email', '') ?: '');
        $claims = ['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $mail !== '' ? 'mailto:' . $mail : (class_exists('Seo') ? Seo::origin() : 'mailto:contact@example.org')];
        $jwt = self::b64u('{"typ":"JWT","alg":"ES256"}') . '.' . self::b64u(json_encode($claims, JSON_UNESCAPED_SLASHES));
        $pk = openssl_pkey_get_private($keys['pem']);
        if (!$pk || !openssl_sign($jwt, $der, $pk, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signature impossible');
        $jwt .= '.' . self::b64u(self::derToRaw($der));

        return [$body, [
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'TTL: 86400',
            'Urgency: high',
            'Authorization: vapid t=' . $jwt . ', k=' . $keys['public'],
        ]];
    }

    private static function send(array $sub, string $payload, array $keys): int
    {
        [$body, $headers] = self::build($sub, $payload, $keys);
        $ch = curl_init((string)$sub['endpoint']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_FOLLOWLOCATION => false]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code;
    }

    /** Clé publique brute (65 octets) → PEM */
    private static function pemFromRaw(string $raw): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Signature DER (ECDSA) → r||s de 64 octets (format JWT) */
    private static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $pos++; // 0x02
            $len = ord($der[$pos]); $pos++;
            $int = substr($der, $pos, $len); $pos += $len;
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
        }
        return $out;
    }

    // ── Bouton d'activation (page « Notifications » de l'espace membre et administration) ──
    public static function widget(string $context = 'member'): string
    {
        if (!self::available() || !Auth::check()) return '';
        $keys = self::keys();
        if (!$keys) return '';
        $cfg = json_encode(['sw' => u('/sw.js'), 'scope' => CC_BASE . '/', 'key' => $keys['public'], 'api' => u('/membre/notifications'), 'csrf' => Auth::csrfToken()], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $bell = Theme::icon('bell', 20);
        $txt = $context === 'admin'
            ? 'Réservations à valider, commandes, messages du site, emails et WhatsApp du club : une notification arrive sur cet appareil, comme un SMS.'
            : 'Réservation validée, commande prête, réponse sur le forum… : une notification arrive sur cet appareil, comme un SMS.';
        return <<<HTML
<div class="cc-push" id="cc-push" data-cfg='{$cfg}'>
  <span class="cc-push-ic">{$bell}</span>
  <div class="cc-push-t"><b>Notifications sur cet appareil</b><span>{$txt}</span><small id="cc-push-st"></small></div>
  <button type="button" class="cc-push-b" id="cc-push-b" hidden></button>
</div>
<style>
.cc-push{display:flex;align-items:center;gap:.9rem;flex-wrap:wrap;padding:1rem 1.1rem;border:1.5px solid #e2e8f0;border-radius:14px;background:#fff;margin:0 0 1.25rem}
.cc-push-ic{flex:none;width:42px;height:42px;border-radius:12px;display:grid;place-items:center;background:color-mix(in srgb,var(--color-primary,#e3122d) 12%,transparent);color:var(--color-primary,#e3122d)}
.cc-push-t{flex:1 1 220px;min-width:0;display:flex;flex-direction:column;gap:.15rem;line-height:1.45}
.cc-push-t b{font-size:.95rem;color:#0f172a}.cc-push-t span{font-size:.82rem;color:#64748b}
.cc-push-t small{font-size:.78rem;font-weight:600;color:#334155}.cc-push-t small.ok{color:#15803d}.cc-push-t small.warn{color:#b45309}
.cc-push-b{flex:none;border:0;border-radius:999px;background:var(--color-primary,#e3122d);color:#fff;font:700 .88rem/1 inherit;padding:.75rem 1.15rem;cursor:pointer;min-height:44px}
.cc-push-b.off{background:#f1f5f9;color:#334155}
.cc-push-b[hidden]{display:none}
</style>
<script>
(function(){
  var box=document.getElementById('cc-push'); if(!box) return;
  var c=JSON.parse(box.dataset.cfg), btn=document.getElementById('cc-push-b'), st=document.getElementById('cc-push-st');
  function say(t,cls){ st.textContent=t; st.className=cls||''; }
  var ios=/iphone|ipad|ipod/i.test(navigator.userAgent), app=matchMedia('(display-mode: standalone)').matches||navigator.standalone;
  if(!('serviceWorker' in navigator)||!('PushManager' in window)||!('Notification' in window)){
    say(ios&&!app?"Sur iPhone : ajoutez d'abord le site à l'écran d'accueil (bouton Partager › « Sur l'écran d'accueil »), puis ouvrez-le depuis l'icône et revenez ici.":"Ce navigateur ne permet pas les notifications.",'warn'); return;
  }
  function key(){ var s=c.key.replace(/-/g,'+').replace(/_/g,'/'); s+='===='.slice((s.length%4)||4); var r=atob(s),a=new Uint8Array(r.length); for(var i=0;i<r.length;i++)a[i]=r.charCodeAt(i); return a; }
  function post(d){ var f=new FormData(); f.append('csrf_token',c.csrf); for(var k in d) f.append(k,d[k]); return fetch(c.api,{method:'POST',body:f,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json()}); }
  function reg(){ return navigator.serviceWorker.register(c.sw,{scope:c.scope}).then(function(){ return navigator.serviceWorker.ready; }); }
  function show(sub){
    btn.hidden=false;
    if(Notification.permission==='denied'){ btn.hidden=true; say("Les notifications sont bloquées pour ce site : autorisez-les dans les réglages du navigateur (ou du téléphone), puis rechargez la page.",'warn'); return; }
    if(sub){ btn.textContent='Désactiver'; btn.className='cc-push-b off'; say('Activées sur cet appareil.','ok'); }
    else { btn.textContent='Activer'; btn.className='cc-push-b'; say(''); }
  }
  var cur=null;
  reg().then(function(r){ return r.pushManager.getSubscription(); }).then(function(s){ cur=s; if(s) post({push_sub:JSON.stringify(s)}); show(s); }).catch(function(){ show(null); });
  btn.addEventListener('click',function(){
    btn.disabled=true;
    if(cur){
      var ep=cur.endpoint;
      cur.unsubscribe().then(function(){ return post({push_unsub:ep}); }).finally(function(){ cur=null; btn.disabled=false; show(null); });
      return;
    }
    Notification.requestPermission().then(function(p){
      if(p!=='granted'){ btn.disabled=false; show(null); if(p==='denied') show(null); else say("Notifications non autorisées.",'warn'); return; }
      return reg().then(function(r){ return r.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key()}); }).then(function(s){
        return post({push_sub:JSON.stringify(s),push_test:1}).then(function(j){ cur=s; btn.disabled=false; show(s); if(j&&j.ok) say('Activées : une notification de test arrive.','ok'); else say((j&&j.error)||"Ce service de notification n'est pas accepté.",'warn'); });
      });
    }).catch(function(){ btn.disabled=false; say("Impossible d'activer les notifications sur cet appareil.",'warn'); });
  });
})();
</script>
HTML;
    }
}
