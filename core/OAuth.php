<?php
/**
 * ClubCMS — Connexion avec un autre compte (Google, Facebook, Discord, Microsoft)
 *
 * Sécurité : jeton « state » à usage unique + PKCE, adresses des fournisseurs fixées dans le code,
 * compte relié par l'identifiant du fournisseur (jamais par le seul email, sauf email vérifié par le fournisseur).
 */
class OAuth
{
    public const PROVIDERS = [
        'google' => [
            'label' => 'Google', 'color' => '#ffffff', 'ink' => '#1f2937',
            'auth'  => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'me'    => 'https://openidconnect.googleapis.com/v1/userinfo',
            'scope' => 'openid email profile', 'pkce' => true,
            'console' => 'https://console.cloud.google.com/apis/credentials',
        ],
        'facebook' => [
            'label' => 'Facebook', 'color' => '#1877f2', 'ink' => '#ffffff',
            'auth'  => 'https://www.facebook.com/v21.0/dialog/oauth',
            'token' => 'https://graph.facebook.com/v21.0/oauth/access_token',
            'me'    => 'https://graph.facebook.com/v21.0/me?fields=id,first_name,last_name,email',
            'scope' => 'email,public_profile', 'pkce' => false,
            'console' => 'https://developers.facebook.com/apps/',
        ],
        'discord' => [
            'label' => 'Discord', 'color' => '#5865f2', 'ink' => '#ffffff',
            'auth'  => 'https://discord.com/oauth2/authorize',
            'token' => 'https://discord.com/api/oauth2/token',
            'me'    => 'https://discord.com/api/users/@me',
            'scope' => 'identify email', 'pkce' => true,
            'console' => 'https://discord.com/developers/applications',
        ],
        'microsoft' => [
            'label' => 'Microsoft', 'color' => '#ffffff', 'ink' => '#1f2937',
            'auth'  => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
            'token' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
            'me'    => 'https://graph.microsoft.com/oidc/userinfo',
            'scope' => 'openid email profile', 'pkce' => true,
            'console' => 'https://portal.azure.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade',
        ],
    ];

    public static function configured(string $p): bool
    {
        return isset(self::PROVIDERS[$p])
            && (string)Config::get('oauth_' . $p . '_id', '') !== ''
            && (string)Config::get('oauth_' . $p . '_secret', '') !== '';
    }

    public static function enabled(string $p): bool
    {
        return self::configured($p) && Config::get('oauth_' . $p . '_on', '1') === '1';
    }

    /** Fournisseurs affichés sur la page de connexion */
    public static function active(): array
    {
        return array_values(array_filter(array_keys(self::PROVIDERS), [self::class, 'enabled']));
    }

    public static function redirectUri(string $p): string
    {
        return Seo::origin() . u('/connexion/' . $p . '/retour');
    }

    /** Logo du fournisseur (formes simples, couleurs officielles) */
    public static function logo(string $p, int $s = 20): string
    {
        $svg = match ($p) {
            'google' => '<path fill="#4285F4" d="M23.5 12.3c0-.8-.1-1.6-.2-2.3H12v4.5h6.5a5.6 5.6 0 0 1-2.4 3.6v3h3.9c2.3-2.1 3.5-5.2 3.5-8.8z"/><path fill="#34A853" d="M12 24c3.2 0 6-1.1 8-2.9l-3.9-3c-1.1.7-2.5 1.2-4.1 1.2-3.1 0-5.8-2.1-6.7-5H1.3v3.1A12 12 0 0 0 12 24z"/><path fill="#FBBC05" d="M5.3 14.3a7.2 7.2 0 0 1 0-4.6V6.6H1.3a12 12 0 0 0 0 10.8z"/><path fill="#EA4335" d="M12 4.8c1.8 0 3.3.6 4.6 1.8l3.4-3.4A12 12 0 0 0 1.3 6.6l4 3.1c.9-2.9 3.6-4.9 6.7-4.9z"/>',
            'facebook' => '<path fill="#fff" d="M16.5 12.8l.5-3.4h-3.3V7.2c0-.9.5-1.9 2-1.9H17V2.4s-1.4-.2-2.8-.2c-2.8 0-4.6 1.7-4.6 4.8v2.4H6.6v3.4h3V21h3.9v-8.2z"/>',
            'discord' => '<path fill="#fff" d="M19.6 5.3A17.6 17.6 0 0 0 15.3 4l-.6 1.1a16.3 16.3 0 0 0-5.4 0L8.8 4a17.4 17.4 0 0 0-4.4 1.3C1.6 9.5.9 13.5 1.2 17.5A17.8 17.8 0 0 0 6.6 20l1.1-1.8c-.6-.2-1.2-.5-1.8-.9l.4-.3a12.6 12.6 0 0 0 11.3 0l.4.3c-.6.4-1.2.7-1.8.9l1.1 1.8a17.7 17.7 0 0 0 5.4-2.6c.4-4.6-.8-8.6-3.1-12.2zM8.5 15.1c-1.1 0-2-1-2-2.2s.9-2.2 2-2.2 2 1 2 2.2-.9 2.2-2 2.2zm7 0c-1.1 0-2-1-2-2.2s.9-2.2 2-2.2 2 1 2 2.2-.9 2.2-2 2.2z"/>',
            'microsoft' => '<path fill="#F25022" d="M2 2h9.5v9.5H2z"/><path fill="#7FBA00" d="M12.5 2H22v9.5h-9.5z"/><path fill="#00A4EF" d="M2 12.5h9.5V22H2z"/><path fill="#FFB900" d="M12.5 12.5H22V22h-9.5z"/>',
            default => '',
        };
        return '<svg viewBox="0 0 24 24" width="' . $s . '" height="' . $s . '" aria-hidden="true">' . $svg . '</svg>';
    }

    /** Boutons « Continuer avec… » (page de connexion et d'inscription) */
    public static function buttons(string $return = ''): string
    {
        $act = self::active();
        if (!$act) return '';
        $h = '<div class="oa-wrap"><div class="oa-sep"><span>ou</span></div>';
        foreach ($act as $p) {
            $c = self::PROVIDERS[$p];
            $h .= '<a class="oa-btn" href="' . Helpers::e(u('/connexion/' . $p . ($return !== '' ? '?return=' . rawurlencode($return) : ''))) . '" style="background:' . $c['color'] . ';color:' . $c['ink'] . '">'
                . self::logo($p) . '<span>Continuer avec ' . Helpers::e($c['label']) . '</span></a>';
        }
        return $h . '</div><style>.oa-wrap{margin-top:1.1rem;display:grid;gap:.55rem}.oa-sep{display:flex;align-items:center;gap:.75rem;color:var(--color-muted,#64748b);font-size:.82rem;margin-bottom:.2rem}.oa-sep:before,.oa-sep:after{content:"";flex:1;height:1px;background:var(--color-border,#e2e8f0)}'
            . '.oa-btn{display:flex;align-items:center;justify-content:center;gap:.65rem;padding:.8rem 1rem;border-radius:12px;border:1.5px solid rgba(15,23,42,.14);font-weight:700;font-size:.95rem;text-decoration:none;transition:transform .15s,box-shadow .15s}'
            . '.oa-btn:hover{transform:translateY(-1px);box-shadow:0 6px 16px rgba(15,23,42,.14)}</style>';
    }

    // ── 1) Départ vers le fournisseur ─────────────────────────────
    public static function start(string $p): void
    {
        if (!self::enabled($p)) { self::fail('Cette connexion n\'est pas disponible.'); }
        $c = self::PROVIDERS[$p];
        $state = bin2hex(random_bytes(24));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $_SESSION['oauth'] = [
            'p' => $p, 'state' => $state, 'v' => $verifier, 't' => time(),
            'return' => Helpers::safeReturn((string)($_GET['return'] ?? ''), '/membre'),
            'link' => Auth::check() ? (int)Auth::id() : 0,
        ];
        $q = [
            'client_id' => Config::get('oauth_' . $p . '_id'),
            'redirect_uri' => self::redirectUri($p),
            'response_type' => 'code',
            'scope' => $c['scope'],
            'state' => $state,
        ];
        if ($c['pkce']) { $q['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='); $q['code_challenge_method'] = 'S256'; }
        if ($p === 'google') $q['prompt'] = 'select_account';
        if ($p === 'discord') $q['prompt'] = 'none';
        header('Location: ' . $c['auth'] . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986), true, 302);
        exit;
    }

    // ── 2) Retour du fournisseur ──────────────────────────────────
    public static function callback(string $p): void
    {
        $st = $_SESSION['oauth'] ?? null;
        unset($_SESSION['oauth']);
        if (isset($_GET['error'])) self::fail('Connexion annulée.');
        if (!$st || $st['p'] !== $p || time() - (int)$st['t'] > 600 || !hash_equals((string)$st['state'], (string)($_GET['state'] ?? ''))) {
            self::fail('La connexion a expiré ou a été interrompue. Réessayez.');
        }
        if (Security::tooManyAttempts('oauth', '', 30, 15)) self::fail('Trop de tentatives. Réessayez dans quelques minutes.');
        Security::recordAttempt('oauth');
        $code = (string)($_GET['code'] ?? '');
        if ($code === '' || strlen($code) > 2048) self::fail('Réponse invalide du fournisseur.');

        try {
            $prof = self::profile($p, $code, (string)$st['v']);
        } catch (Throwable $e) {
            error_log('Connexion ' . $p . ' : ' . $e->getMessage());
            self::fail('Impossible de joindre ' . self::PROVIDERS[$p]['label'] . '. Réessayez.');
        }
        if ($prof['uid'] === '') self::fail('Compte ' . self::PROVIDERS[$p]['label'] . ' non reconnu.');

        $idRow = Database::one("SELECT user_id FROM cc_user_identities WHERE provider=? AND provider_uid=?", [$p, $prof['uid']]);

        // Relier à un compte déjà connecté (depuis « Mon profil »)
        if (!empty($st['link'])) {
            if ($idRow && (int)$idRow['user_id'] !== (int)$st['link']) self::fail('Ce compte ' . self::PROVIDERS[$p]['label'] . ' est déjà relié à un autre membre.', '/membre/profil');
            if (!$idRow) Database::run("INSERT INTO cc_user_identities (user_id, provider, provider_uid, email, created_at) VALUES (?,?,?,?,NOW())", [(int)$st['link'], $p, $prof['uid'], $prof['email']]);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Compte ' . self::PROVIDERS[$p]['label'] . ' relié : vous pourrez vous connecter avec lui.'];
            Helpers::redirect(u('/membre/profil'));
        }

        $user = $idRow ? Database::one("SELECT * FROM cc_users WHERE id=?", [$idRow['user_id']]) : null;

        // Compte existant avec la même adresse, vérifiée par le fournisseur : on relie
        if (!$user && $prof['email'] !== '' && $prof['verified']) {
            $user = Database::one("SELECT * FROM cc_users WHERE email=?", [$prof['email']]);
            if ($user) Database::run("INSERT IGNORE INTO cc_user_identities (user_id, provider, provider_uid, email, created_at) VALUES (?,?,?,?,NOW())", [$user['id'], $p, $prof['uid'], $prof['email']]);
        }

        // Nouveau membre
        if (!$user) {
            if (!Helpers::registerOpen()) self::fail('Les inscriptions sont fermées : aucun compte n\'est relié à ce compte ' . self::PROVIDERS[$p]['label'] . '.');
            if ($prof['email'] === '') self::fail('Votre compte ' . self::PROVIDERS[$p]['label'] . ' ne partage pas d\'adresse email : inscrivez-vous avec le formulaire.', '/register');
            if (!$prof['verified']) self::fail('L\'adresse email de ce compte ' . self::PROVIDERS[$p]['label'] . ' n\'est pas vérifiée : inscrivez-vous avec le formulaire.', '/register');
            if (Database::scalar("SELECT COUNT(*) FROM cc_users WHERE email=?", [$prof['email']])) self::fail('Un compte existe déjà avec cette adresse : connectez-vous avec votre mot de passe.');
            $mode = Auth::registerMode();
            // L'email est déjà vérifié par le fournisseur : seule la validation par le club reste possible
            $status = $mode === 'admin' ? 'pending' : 'active';
            $id = (int)Database::insert("INSERT INTO cc_users (email, password, firstname, lastname, status, email_verified, created_at) VALUES (?,?,?,?,?,1,NOW())", [
                $prof['email'], password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT, ['cost' => 12]),
                mb_substr(Helpers::sanitize($prof['first']), 0, 100), mb_substr(Helpers::sanitize($prof['last']), 0, 100), $status,
            ]);
            Database::run("INSERT INTO cc_user_identities (user_id, provider, provider_uid, email, created_at) VALUES (?,?,?,?,NOW())", [$id, $p, $prof['uid'], $prof['email']]);
            Auth::afterRegister($id, $prof['email'], $prof['first'], $prof['last'], '', $mode === 'admin' ? 'admin' : 'instant', self::PROVIDERS[$p]['label']);
            if ($status === 'pending') {
                $_SESSION['oauth_msg'] = 'Merci ! Votre demande de compte a été envoyée. Le club va la vérifier : vous recevrez un email dès que votre compte sera activé.';
                Helpers::redirect(u('/login'));
            }
            $user = Database::one("SELECT * FROM cc_users WHERE id=?", [$id]);
            $st['return'] = u('/membre/profil?bienvenue=1');
        }

        $_SESSION['login_method'] = 'compte ' . (self::PROVIDERS[$p]['label'] ?? $p);
        $r = Auth::loginWith($user);
        if (!empty($r['twofa'])) Helpers::redirect(u('/login?return=' . rawurlencode(self::relReturn((string)$st['return']))));
        if (empty($r['success'])) self::fail($r['error'] ?? 'Connexion impossible.');
        Helpers::redirect((string)$st['return']);
    }

    private static function relReturn(string $url): string
    {
        $p = parse_url($url);
        return ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    private static function fail(string $msg, string $to = '/login'): void
    {
        $_SESSION['oauth_error'] = $msg;
        Helpers::redirect(u($to));
    }

    /** Échange le code contre un jeton puis lit le profil (uid, email, vérifié, prénom, nom) */
    private static function profile(string $p, string $code, string $verifier): array
    {
        $c = self::PROVIDERS[$p];
        $post = [
            'client_id' => Config::get('oauth_' . $p . '_id'),
            'client_secret' => Config::get('oauth_' . $p . '_secret'),
            'code' => $code,
            'redirect_uri' => self::redirectUri($p),
            'grant_type' => 'authorization_code',
        ];
        if ($c['pkce']) $post['code_verifier'] = $verifier;
        $tok = self::http('POST', $c['token'], ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query($post));
        $at = (string)($tok['access_token'] ?? '');
        if ($at === '') throw new RuntimeException('Pas de jeton');
        $me = self::http('GET', $c['me'], ['Authorization: Bearer ' . $at, 'Accept: application/json']);
        $out = ['uid' => '', 'email' => '', 'verified' => false, 'first' => '', 'last' => ''];
        switch ($p) {
            case 'google':
                $out = ['uid' => (string)($me['sub'] ?? ''), 'email' => strtolower((string)($me['email'] ?? '')), 'verified' => !empty($me['email_verified']),
                        'first' => (string)($me['given_name'] ?? ''), 'last' => (string)($me['family_name'] ?? '')];
                break;
            case 'facebook':
                // Facebook ne transmet que des adresses confirmées par l'utilisateur
                $out = ['uid' => (string)($me['id'] ?? ''), 'email' => strtolower((string)($me['email'] ?? '')), 'verified' => !empty($me['email']),
                        'first' => (string)($me['first_name'] ?? ''), 'last' => (string)($me['last_name'] ?? '')];
                break;
            case 'discord':
                $out = ['uid' => (string)($me['id'] ?? ''), 'email' => strtolower((string)($me['email'] ?? '')), 'verified' => !empty($me['verified']),
                        'first' => (string)($me['global_name'] ?? $me['username'] ?? ''), 'last' => ''];
                break;
            case 'microsoft':
                // Adresse non garantie vérifiée chez Microsoft : pas de rattachement automatique par email
                $out = ['uid' => (string)($me['sub'] ?? ''), 'email' => strtolower((string)($me['email'] ?? '')), 'verified' => false,
                        'first' => (string)($me['given_name'] ?? ''), 'last' => (string)($me['family_name'] ?? '')];
                break;
        }
        if ($out['email'] !== '' && !filter_var($out['email'], FILTER_VALIDATE_EMAIL)) $out['email'] = '';
        return $out;
    }

    private static function http(string $method, string $url, array $headers, ?string $body = null): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'ClubCMS',
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($out === false) throw new RuntimeException('Réseau : ' . $err);
        if ($code >= 400) throw new RuntimeException('HTTP ' . $code . ' : ' . mb_substr((string)$out, 0, 200));
        $j = json_decode((string)$out, true);
        return is_array($j) ? $j : [];
    }
}
