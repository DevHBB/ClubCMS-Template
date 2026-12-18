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

    /** Notifications des responsables : type => [titre, explication, partie de l'administration, activé par défaut] */
    public const STAFF = [
        'booking_pending' => ['Réservation à valider', 'Une demande attend votre accord.', 'planning', true],
        'booking'         => ['Chaque nouvelle réservation', 'Même celles validées toutes seules.', 'planning', false],
        'order'           => ['Nouvelle commande', 'Boutique.', 'shop', true],
        'paid'            => ['Commande payée en ligne', 'Paiement confirmé.', 'shop', true],
        'stock'           => ['Stock bas', 'Un article ou une taille presque épuisé.', 'shop', true],
        'register'        => ['Nouvelle inscription', 'Un compte vient d\'être créé.', 'users', true],
        'contact'         => ['Message du formulaire de contact', '', 'contact', true],
        'mailbox'         => ['Email reçu dans la boîte du club', 'contact@ et les autres boîtes reliées.', 'contact', true],
        'whatsapp'        => ['Message WhatsApp', '', 'whatsapp', true],
        'social'          => ['Message Messenger ou Instagram', '', 'social', true],
        'comments'        => ['Commentaire Facebook ou Instagram', 'Sur les publications du club.', 'social', false],
        'gallery'         => ['Photos proposées par un membre', '', 'gallery', true],
    ];

    /** Notifications des membres : type => [titre, activé par défaut] */
    public const MEMBER = [
        'booking' => ['Mes réservations (confirmée, validée, annulée, place libérée, rappel la veille)', true],
        'order'   => ['Mes commandes (payée, prête, expédiée…)', true],
        'message' => ['Réponses sur le forum et messages', true],
        'licence' => ['Ma licence (bientôt expirée, expirée)', true],
        'info'    => ['Nouvelles du club (photos, tombola, bénévolat…)', true],
    ];

    /** Choix de la personne (valeurs par défaut si elle n'a rien changé) */
    public static function prefs(int $uid): array
    {
        $out = [];
        foreach (self::STAFF as $k => $d) $out['staff'][$k] = $d[3];
        foreach (self::MEMBER as $k => $d) $out['member'][$k] = $d[1];
        try {
            $saved = json_decode((string)Database::scalar("SELECT prefs FROM cc_push_prefs WHERE user_id=?", [$uid]), true);
            if (is_array($saved)) foreach (['staff', 'member'] as $g) foreach ((array)($saved[$g] ?? []) as $k => $v) if (isset($out[$g][$k])) $out[$g][$k] = (bool)$v;
        } catch (Throwable $e) {}
        return $out;
    }

    public static function setPrefs(int $uid, array $in): void
    {
        self::ensureTable();
        $p = self::prefs($uid);
        foreach (['staff', 'member'] as $g) foreach ($p[$g] as $k => $_) if (is_array($in[$g] ?? null) && array_key_exists($k, $in[$g])) $p[$g][$k] = !empty($in[$g][$k]);
        Database::run("INSERT INTO cc_push_prefs (user_id, prefs) VALUES (?,?) ON DUPLICATE KEY UPDATE prefs=VALUES(prefs)", [$uid, json_encode($p)]);
    }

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
            Database::run("CREATE TABLE IF NOT EXISTS cc_push_prefs (user_id INT PRIMARY KEY, prefs TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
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
            // Suivi des envois (diagnostic « Mes appareils »)
            Database::run("ALTER TABLE cc_push_subs ADD COLUMN IF NOT EXISTS last_try DATETIME DEFAULT NULL, ADD COLUMN IF NOT EXISTS last_code INT DEFAULT NULL, ADD COLUMN IF NOT EXISTS last_error VARCHAR(255) DEFAULT NULL");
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
            $pem = str_starts_with((string)$k['pem'], 'v1:') ? (class_exists('Mailbox') ? Mailbox::open((string)$k['pem']) : '') : (string)$k['pem'];
            if ($pem !== '') return ['public' => $k['public'], 'pem' => $pem];
            // Clé enregistrée illisible : surtout ne pas en créer une autre (tous les appareils abonnés seraient perdus)
            error_log('Notifications : clé du site illisible (push_vapid)');
            return null;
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
        // Type coupé par la personne (le test d'activation passe toujours)
        if (isset(self::MEMBER[$tag]) && empty(self::prefs($uid)['member'][$tag])) return;
        try { $subs = Database::all("SELECT * FROM cc_push_subs WHERE user_id=?", [$uid]); } catch (Throwable $e) { return; }
        foreach ($subs as $s) self::queue($s, $title, $body, $url, $tag);
    }

    /** Notification aux responsables qui ont accès à cette partie de l'administration et qui ont gardé ce type activé */
    public static function toStaff(string $kind, string $title, string $body = '', string $url = '/admin', string $tag = ''): void
    {
        if (!self::available() || !isset(self::STAFF[$kind])) return;
        $section = self::STAFF[$kind][2];
        self::ensureTable();
        try {
            $rows = Database::all("SELECT p.*, u.role, u.admin_perms FROM cc_push_subs p JOIN cc_users u ON u.id=p.user_id
                                   WHERE u.status='active' AND u.role IN ('superadmin','admin','coach','benevole')");
        } catch (Throwable $e) { return; }
        foreach ($rows as $s) {
            $ok = $s['role'] === 'superadmin' || in_array($section, Perm::forUser($s), true);
            if ($ok && !empty(self::prefs((int)$s['user_id'])['staff'][$kind])) self::queue($s, $title, $body, $url, $tag ?: $kind);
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
            $out[] = self::deliver($sub, $payload, $keys)['code'];
        }
        try { Database::run("DELETE FROM cc_push_subs WHERE fails>=15"); } catch (Throwable $e) {}
        self::$queue = [];
        return $out;
    }

    /** Un envoi + suivi en base : ['code' => code HTTP (0 = injoignable), 'error' => cause] */
    private static function deliver(array $sub, string $payload, array $keys): array
    {
        try { [$code, $resp] = self::send($sub, $payload, $keys); }
        catch (Throwable $e) { $code = 0; $resp = $e->getMessage(); error_log('Notification : ' . $resp); }
        $ok = $code >= 200 && $code < 300;
        $err = $ok ? null : mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string)$resp))), 0, 250);
        try {
            if ($ok) Database::run("UPDATE cc_push_subs SET last_ok=NOW(), last_try=NOW(), last_code=?, last_error=NULL, fails=0 WHERE id=?", [$code, (int)$sub['id']]);
            elseif ($code === 404 || $code === 410) Database::run("DELETE FROM cc_push_subs WHERE id=?", [(int)$sub['id']]); // appareil désabonné
            else Database::run("UPDATE cc_push_subs SET fails=fails+1, last_try=NOW(), last_code=?, last_error=? WHERE id=?", [$code, $err, (int)$sub['id']]);
        } catch (Throwable $e) {}
        return ['code' => $code, 'error' => $err];
    }

    /** Envoi de test immédiat sur tous les appareils d'une personne, avec le résultat de chacun */
    public static function testNow(int $uid): array
    {
        self::ensureTable();
        $keys = self::keys();
        $res = [];
        if (!$keys || !self::available()) return $res;
        $payload = json_encode(['title' => (string)Config::get('club_name', 'Le club'), 'body' => 'Notification de test : tout fonctionne sur cet appareil.',
            'url' => u('/membre/notifications'), 'tag' => 'test', 'icon' => asset('assets/img/favicon/icon-192.png')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (Database::all("SELECT * FROM cc_push_subs WHERE user_id=? ORDER BY id", [$uid]) as $s) {
            $r = self::deliver($s, $payload, $keys);
            $res[] = ['id' => (int)$s['id'], 'device' => self::deviceName((string)$s['ua'], (string)$s['endpoint']), 'code' => $r['code'], 'ok' => $r['code'] >= 200 && $r['code'] < 300, 'msg' => self::explain($r['code'], (string)$r['error'])];
        }
        return $res;
    }

    /** Nom lisible d'un appareil */
    public static function deviceName(string $ua, string $endpoint = ''): string
    {
        $os = preg_match('/iPhone/i', $ua) ? 'iPhone' : (preg_match('/iPad/i', $ua) ? 'iPad' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Windows/i', $ua) ? 'Windows' : (preg_match('/Mac OS X|Macintosh/i', $ua) ? (str_contains($endpoint, 'push.apple.com') ? 'iPhone / Mac' : 'Mac') : (preg_match('/Linux/i', $ua) ? 'Linux' : 'Appareil')))));
        $br = preg_match('/EdgA?\//', $ua) ? 'Edge' : (preg_match('/SamsungBrowser/', $ua) ? 'Samsung Internet' : (preg_match('/Firefox|FxiOS/', $ua) ? 'Firefox' : (preg_match('/Chrome|CriOS/', $ua) ? 'Chrome' : (preg_match('/Safari/', $ua) ? 'Safari' : ''))));
        if (str_contains($endpoint, 'push.apple.com') && in_array($os, ['iPhone', 'iPad', 'iPhone / Mac'], true)) $br = 'application';
        return $os . ($br !== '' ? ' · ' . $br : '');
    }

    /** Résultat d'envoi expliqué simplement */
    public static function explain(?int $code, string $err = ''): string
    {
        if ($code === null) return "Pas encore de notification envoyée.";
        if ($code >= 200 && $code < 300) return 'Reçue par le service de notification.';
        $m = match (true) {
            $code === 0 => "Le serveur du site n'arrive pas à joindre le service de notification (pare-feu de l'hébergeur ?)",
            $code === 400 => "Message refusé par le service de notification",
            $code === 401 || $code === 403 => "Clé du site refusée par le service de notification",
            $code === 404 || $code === 410 => "Cet appareil s'est désabonné : réactivez-le sur l'appareil",
            $code === 413 => "Notification trop longue",
            $code === 429 => "Trop de notifications d'un coup : réessai plus tard",
            default => "Erreur du service de notification",
        };
        return $m . ' (code ' . $code . ($err !== '' ? ' : ' . mb_substr($err, 0, 140) : '') . ').';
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

    /** [code HTTP, réponse ou erreur réseau] */
    private static function send(array $sub, string $payload, array $keys): array
    {
        [$body, $headers] = self::build($sub, $payload, $keys);
        $ch = curl_init((string)$sub['endpoint']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_FOLLOWLOCATION => false]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$code, $code === 0 ? $err : (string)$resp];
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

    // ── Interface ───────────────────────────────────────────────
    /** Script commun (fin de page, personne connectée) : activation automatique si déjà autorisé, sinon proposition */
    public static function boot(bool $prompt = true): string
    {
        if (!self::available() || !Auth::check()) return '';
        $keys = self::keys();
        if (!$keys) return '';
        $staff = Perm::anyAccess();
        $cfg = ['sw' => u('/sw.js'), 'scope' => CC_BASE . '/', 'key' => $keys['public'], 'api' => u('/membre/notifications'), 'csrf' => Auth::csrfToken(), 'prompt' => $prompt,
            'bell' => Theme::icon('bell', 20), 'title' => 'Recevoir les notifications ?',
            'text' => $staff ? 'Réservations à valider, commandes, messages… directement sur cet appareil.' : 'Réservation validée, commande prête, nouvelles du club… directement sur cet appareil.'];
        $js = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $src = Helpers::e(asset('assets/js/push.js') . '?v=' . (is_file(CC_ROOT . '/assets/js/push.js') ? filemtime(CC_ROOT . '/assets/js/push.js') : 1));
        return '<script>window.CC_PUSH=' . $js . ';</script><script src="' . $src . '" defer></script>';
    }

    /** Carte « Notifications sur cet appareil » (bouton Activer / Désactiver) */
    public static function widget(string $context = 'member'): string
    {
        if (!self::available() || !Auth::check()) return '';
        $bell = Theme::icon('bell', 20);
        $txt = $context === 'admin'
            ? 'Les notifications choisies ci-dessous arrivent sur cet appareil, comme un SMS. À activer sur chaque appareil (téléphone, ordinateur).'
            : 'Réservation validée, commande prête, réponse sur le forum… : une notification arrive sur cet appareil, comme un SMS.';
        return <<<HTML
<div class="cc-push" id="cc-push">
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
document.addEventListener('DOMContentLoaded',function(){
  var P=window.ccPush, btn=document.getElementById('cc-push-b'), st=document.getElementById('cc-push-st');
  function say(t,c){ st.textContent=t; st.className=c||''; }
  if(!P){ say("Les notifications ne sont pas disponibles sur ce site.",'warn'); return; }
  if(!P.ok){ say(P.ios&&!P.app?"Sur iPhone, Apple n'envoie les notifications que pour un site installé : 1. bouton Partager de Safari › « Sur l'écran d'accueil » ; 2. ouvrez le site depuis la nouvelle icône et connectez-vous ; 3. revenez sur cette page et touchez « Activer » (iOS 16.4 ou plus récent).":"Ce navigateur ne permet pas les notifications.",'warn'); return; }
  var cur=null;
  function show(){
    btn.hidden=false; btn.disabled=false;
    if(Notification.permission==='denied'){ btn.hidden=true; say("Les notifications sont bloquées pour ce site : autorisez-les dans les réglages du navigateur (ou du téléphone), puis rechargez la page.",'warn'); return; }
    if(cur){ btn.textContent='Désactiver'; btn.className='cc-push-b off'; say('Activées sur cet appareil.','ok'); }
    else { btn.textContent='Activer'; btn.className='cc-push-b'; say('Désactivées sur cet appareil.'); }
  }
  P.current().then(function(s){ cur=s; show(); }).catch(function(){ show(); });
  btn.addEventListener('click',function(){
    btn.disabled=true;
    if(cur){ P.disable().finally(function(){ cur=null; show(); }); return; }
    P.enable(true).then(function(r){ cur=r.sub; show(); if(r.res&&r.res.ok) say('Activées : une notification de test arrive.','ok'); else say((r.res&&r.res.error)||"Ce service de notification n'est pas accepté.",'warn'); })
      .catch(function(){ show(); if(Notification.permission!=='denied') say("Notifications non autorisées sur cet appareil.",'warn'); });
  });
});
</script>
HTML;
    }

    /** Carte « Mes appareils » : appareils abonnés, dernier envoi, test immédiat avec le résultat de chacun */
    public static function devices(int $uid, string $api): string
    {
        if (!self::available()) return '';
        self::ensureTable();
        $rows = Database::all("SELECT * FROM cc_push_subs WHERE user_id=? ORDER BY COALESCE(last_ok, created_at) DESC", [$uid]);
        $list = '';
        foreach ($rows as $r) {
            $st = $r['last_code'] === null ? ($r['last_ok'] ? 'ok' : 'wait') : (((int)$r['last_code'] >= 200 && (int)$r['last_code'] < 300) ? 'ok' : 'bad');
            $line = $st === 'bad' ? self::explain((int)$r['last_code'], (string)$r['last_error'])
                : ($r['last_ok'] ? 'Dernière notification reçue le ' . date('d/m/Y à H\hi', strtotime((string)$r['last_ok'])) : 'Pas encore de notification envoyée.');
            $list .= '<div class="cc-dv-r" data-id="' . (int)$r['id'] . '"><span class="cc-dv-dot ' . $st . '"></span><span class="cc-dv-t"><b>' . Helpers::e(self::deviceName((string)$r['ua'], (string)$r['endpoint'])) . '</b>'
                . '<small>Activé le ' . date('d/m/Y', strtotime((string)$r['created_at'])) . '</small><small class="cc-dv-l">' . Helpers::e($line) . '</small></span>'
                . '<button type="button" class="cc-dv-x" data-rm="' . (int)$r['id'] . '">Retirer</button></div>';
        }
        $n = count($rows);
        $empty = $n ? '' : '<div class="cc-dv-empty"><b>Aucun appareil n\'est activé.</b> Sur le téléphone qui doit recevoir les notifications, ouvrez cette page et touchez « Activer ».'
            . '<br><b>iPhone / iPad :</b> Apple n\'envoie les notifications d\'un site que s\'il est installé : dans Safari, bouton Partager › « Sur l\'écran d\'accueil », ouvrez le site depuis la nouvelle icône, connectez-vous, puis touchez « Activer » ici (iOS 16.4 ou plus récent).</div>';
        $csrf = Helpers::e(Auth::csrfToken());
        $api = Helpers::e($api);
        $btn = $n ? '<button type="button" class="cc-dv-test">Envoyer une notification de test</button>' : '';
        return <<<HTML
<div class="cc-dv" data-api="{$api}" data-csrf="{$csrf}">
  <div class="cc-dv-h"><b>Mes appareils ({$n})</b>{$btn}</div>
  {$empty}{$list}
  <div class="cc-dv-res" aria-live="polite"></div>
</div>
<style>
.cc-dv{border:1.5px solid #e2e8f0;border-radius:14px;background:#fff;padding:1rem 1.1rem;margin:0 0 1.25rem;display:grid;gap:.55rem}
.cc-dv-h{display:flex;align-items:center;justify-content:space-between;gap:.6rem;flex-wrap:wrap}.cc-dv-h b{font-size:.95rem;color:#0f172a}
.cc-dv-test{border:0;border-radius:999px;background:#0f172a;color:#fff;font:700 .82rem/1 inherit;padding:.65rem 1rem;cursor:pointer;min-height:40px}
.cc-dv-test:disabled{opacity:.6}
.cc-dv-r{display:flex;align-items:flex-start;gap:.7rem;padding:.65rem .8rem;background:#f8fafc;border-radius:12px}
.cc-dv-dot{flex:none;width:10px;height:10px;border-radius:50%;margin-top:.35rem;background:#cbd5e1}.cc-dv-dot.ok{background:#16a34a}.cc-dv-dot.bad{background:#dc2626}
.cc-dv-t{flex:1;min-width:0;display:flex;flex-direction:column;gap:.1rem}.cc-dv-t b{font-size:.88rem;color:#0f172a}.cc-dv-t small{font-size:.76rem;color:#64748b;overflow-wrap:anywhere}
.cc-dv-r.bad .cc-dv-l{color:#b91c1c;font-weight:600}.cc-dv-r.ok .cc-dv-l{color:#15803d;font-weight:600}
.cc-dv-x{flex:none;border:1.5px solid #e2e8f0;background:#fff;border-radius:999px;font:600 .75rem/1 inherit;padding:.45rem .7rem;color:#475569;cursor:pointer}
.cc-dv-empty{font-size:.84rem;color:#475569;line-height:1.55;background:#fffbeb;border:1px solid #fde68a;border-radius:12px;padding:.75rem .9rem}
.cc-dv-res{font-size:.82rem;color:#334155}
</style>
<script>
(function(){
  var box=document.currentScript.previousElementSibling.previousElementSibling; if(!box||!box.classList.contains('cc-dv')) return;
  function post(d){ var f=new FormData(); f.append('csrf_token',box.dataset.csrf); for(var k in d) f.append(k,d[k]);
    return fetch(box.dataset.api,{method:'POST',body:f,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json();}); }
  var t=box.querySelector('.cc-dv-test'), res=box.querySelector('.cc-dv-res');
  if(t) t.addEventListener('click',function(){
    t.disabled=true; res.textContent='Envoi en cours…';
    post({push_test_now:1}).then(function(j){
      t.disabled=false; var ok=0;
      (j.results||[]).forEach(function(r){ var row=box.querySelector('.cc-dv-r[data-id="'+r.id+'"]'); if(!row) return;
        row.classList.remove('ok','bad'); row.classList.add(r.ok?'ok':'bad'); row.querySelector('.cc-dv-dot').className='cc-dv-dot '+(r.ok?'ok':'bad'); row.querySelector('.cc-dv-l').textContent=r.msg; if(r.ok) ok++; });
      res.textContent=ok?('Envoyée à '+ok+' appareil'+(ok>1?'s':'')+'. Si rien n\'apparaît sur le téléphone, regardez ses réglages : Notifications › '+document.title.split(' — ').pop()+' (autorisées, mode Concentration).'):'Aucun appareil n\'a accepté la notification : voir le détail ci-dessus.';
    }).catch(function(){ t.disabled=false; res.textContent='Erreur, réessayez.'; });
  });
  box.addEventListener('click',function(e){ var b=e.target.closest('[data-rm]'); if(!b) return; b.disabled=true;
    post({push_remove:b.dataset.rm}).then(function(){ var r=b.closest('.cc-dv-r'); r.remove(); }); });
})();
</script>
HTML;
    }

    /** Choix des notifications (cases), enregistrés tout de suite. $group : 'staff' ou 'member' ; $forUid : personne réglée */
    public static function prefsForm(int $forUid, string $group, string $api): string
    {
        $p = self::prefs($forUid)[$group] ?? [];
        $list = $group === 'staff' ? self::STAFF : self::MEMBER;
        $u = $group === 'staff' ? (Database::one("SELECT role, admin_perms FROM cc_users WHERE id=?", [$forUid]) ?: []) : [];
        $perm = $group === 'staff' ? (($u['role'] ?? '') === 'superadmin' ? null : Perm::forUser($u)) : null;
        $rows = '';
        foreach ($list as $k => $d) {
            if ($group === 'staff' && $perm !== null && !in_array($d[2], $perm, true)) continue; // pas d'accès à cette partie : pas de notification possible
            $help = $group === 'staff' && $d[1] !== '' ? '<small>' . Helpers::e($d[1]) . '</small>' : '';
            $rows .= '<label class="cc-pf-r"><span><b>' . Helpers::e($d[0]) . '</b>' . $help . '</span><input type="checkbox" data-k="' . $k . '"' . (!empty($p[$k]) ? ' checked' : '') . '><i></i></label>';
        }
        if ($rows === '') return '<p class="cc-pf-none">Aucune notification possible avec les accès de cette personne.</p>';
        $csrf = Helpers::e(Auth::csrfToken());
        $api = Helpers::e($api);
        return <<<HTML
<div class="cc-pf" data-group="{$group}" data-uid="{$forUid}" data-api="{$api}" data-csrf="{$csrf}">{$rows}<span class="cc-pf-ok" aria-live="polite"></span></div>
<style>
.cc-pf{display:grid;gap:.45rem;position:relative}
.cc-pf-r{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.7rem .9rem;background:#f8fafc;border-radius:12px;cursor:pointer;margin:0;position:relative;text-transform:none;letter-spacing:normal;font-weight:400}
.cc-pf-r b{display:block;font-size:.9rem;color:#0f172a;font-weight:600}.cc-pf-r small{display:block;font-size:.76rem;color:#64748b;margin-top:.1rem}
.cc-pf-r input{position:absolute;opacity:0}
.cc-pf-r i{flex:none;width:44px;height:26px;border-radius:999px;background:#cbd5e1;position:relative;transition:.2s}
.cc-pf-r i::after{content:'';position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:.2s}
.cc-pf-r input:checked+i{background:var(--color-primary,#e3122d)}.cc-pf-r input:checked+i::after{left:21px}
.cc-pf-r input:focus-visible+i{outline:2px solid var(--color-primary,#e3122d);outline-offset:2px}
.cc-pf-ok{font-size:.78rem;color:#15803d;font-weight:600;min-height:1em}
.cc-pf-none{color:#64748b;font-size:.85rem}
</style>
<script>
(function(){
  var box=document.currentScript.previousElementSibling.previousElementSibling; if(!box||!box.classList.contains('cc-pf')) return;
  var ok=box.querySelector('.cc-pf-ok'), t=null;
  box.addEventListener('change',function(){
    var d={}; d[box.dataset.group]={}; box.querySelectorAll('input[data-k]').forEach(function(c){ d[box.dataset.group][c.dataset.k]=c.checked?1:0; });
    var f=new FormData(); f.append('csrf_token',box.dataset.csrf); f.append('push_prefs',JSON.stringify(d)); f.append('push_uid',box.dataset.uid);
    fetch(box.dataset.api,{method:'POST',body:f,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json()}).then(function(j){
      ok.style.color=j.ok?'':'#b91c1c'; ok.textContent=j.ok?'Enregistré':(j.error||'Erreur'); clearTimeout(t); t=setTimeout(function(){ok.textContent='';},2000);
    });
  });
})();
</script>
HTML;
    }
}
