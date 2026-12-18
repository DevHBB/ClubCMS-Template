<?php
/**
 * ClubCMS — Système d'authentification
 * Gestion : sessions, rôles, reCAPTCHA v3
 */

class Auth {

    // Hiérarchie des rôles (du moins au plus privilégié)
    public const ROLES = ['member', 'benevole', 'coach', 'admin', 'superadmin'];
    public const ROLE_LABELS = [
        'member'     => 'Membre',
        'benevole'   => 'Bénévole',
        'coach'      => 'Coach',
        'admin'      => 'Administrateur',
        'superadmin' => 'Super Administrateur',
    ];

    // ── Session ──────────────────────────────────────────────────
    public static function startSession(): void {
        // Après l'envoi de la page (tâches lancées en fin de requête), la session déjà lue reste utilisable telle quelle
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.use_only_cookies', '1');
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'secure'   => $https,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }

    public static function check(): bool {
        self::startSession();
        if (!isset($_SESSION['user_id']) && !self::fromRemember()) return false;
        // Une fois par requête : le compte existe-t-il encore, est-il actif, quel est son rôle réel ?
        // (un membre suspendu, supprimé ou rétrogradé perd immédiatement ses droits)
        static $checked = null;
        if ($checked !== $_SESSION['user_id']) {
            $checked = $_SESSION['user_id'];
            try {
                $r = Database::one("SELECT role, status FROM cc_users WHERE id = ?", [(int)$_SESSION['user_id']]);
                if (!$r || $r['status'] !== 'active') {
                    unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['user_email']);
                    $checked = null;
                    return false;
                }
                $_SESSION['user_role'] = $r['role'];
            } catch (Throwable $e) {}
        }
        return true;
    }

    public static function user(): ?array {
        if (!self::check()) return null;
        static $user = null;
        static $cachedId = null;
        // Réinitialiser si l'ID de session a changé (login/logout)
        $currentId = $_SESSION['user_id'] ?? null;
        if ($cachedId !== $currentId) { $user = null; $cachedId = $currentId; }
        if ($user === null) {
            try {
                $fetched = Database::one(
                    "SELECT * FROM cc_users WHERE id = ? AND status = 'active'",
                    [$currentId]
                );
            } catch(Exception $e) { return null; }
            if (!$fetched) { return null; }
            $user = $fetched;
            // Sync rôle BDD → session
            if (isset($user['role']) && $user['role'] !== ($_SESSION['user_role'] ?? '')) {
                $_SESSION['user_role'] = $user['role'];
            }
        }
        return $user;
    }

    public static function id(): ?int {
        return self::check() ? (int)$_SESSION['user_id'] : null;
    }

    public static function role(): ?string {
        return $_SESSION['user_role'] ?? null;
    }

    // ── Vérification des rôles ───────────────────────────────────
    /**
     * Vérifie si l'utilisateur a au moins le rôle requis
     */
    public static function hasRole(string $minRole): bool {
        $userRole = self::role();
        if (!$userRole) return false;
        $userIdx = array_search($userRole, self::ROLES);
        $minIdx  = array_search($minRole,  self::ROLES);
        // Si le rôle n'est pas reconnu (ex: ancien cache session), refuser
        if ($userIdx === false || $minIdx === false) return false;
        return $userIdx >= $minIdx;
    }

    public static function isMember(): bool     { return self::hasRole('member'); }
    public static function isCoach(): bool       { return self::hasRole('coach'); }
    public static function isAdmin(): bool       { return in_array(self::role() ?? '', ['admin','superadmin']); }
    public static function isSuperAdmin(): bool  { return self::hasRole('superadmin'); }

    public static function isBenevole(): bool {
        return in_array(self::role() ?? '', ['benevole','coach','admin','superadmin']);
    }

    public static function canAccessBenevole(): bool {
        if (!self::check()) return false;
        $role = self::role() ?? '';
        if (in_array($role, ['admin','superadmin','benevole'])) return true;
        if ($role === 'coach') {
            try {
                $a = Database::one("SELECT can_access FROM cc_benv_coach_access WHERE coach_id=?", [self::id()]);
                return $a && (int)$a['can_access'] === 1;
            } catch(Exception $e) { return false; }
        }
        return false;
    }

    /**
     * Redirige si pas connecté ou pas le bon rôle
     */
    public static function require(string $minRole = 'member', string $redirect = '/login'): void {
        if (!self::check()) {
            self::redirectWithReturn($redirect);
        }
        // Administration : l'accès à la section en cours a déjà été vérifié (Rôles et accès)
        if (in_array($minRole, ['coach', 'admin'], true) && class_exists('Perm') && Perm::$granted) return;
        if (!self::hasRole($minRole)) {
            http_response_code(403);
            include CC_ROOT . '/templates/403.php';
            exit;
        }
    }

    private static function redirectWithReturn(string $url): void {
        $return = urlencode($_SERVER['REQUEST_URI'] ?? '/');
        header('Location: ' . (function_exists('u') ? u($url . '?return=' . $return) : $url . '?return=' . $return));
        exit;
    }

    /** Contrôle d'un changement rapide de rôle / statut d'un membre. Retourne un message d'erreur ou null. */
    public static function canChangeUser(int $uid, string $field, string $val): ?string {
        if (!self::isAdmin()) return 'Accès refusé.';
        if ($field === 'role' && !in_array($val, self::ROLES, true)) return 'Rôle inconnu.';
        if ($field === 'status' && !in_array($val, ['pending', 'active', 'suspended', 'banned'], true)) return 'Statut inconnu.';
        if ($uid === self::id()) return 'Vous ne pouvez pas modifier votre propre rôle ou statut.';
        $target = Database::one("SELECT role FROM cc_users WHERE id=?", [$uid]);
        if (!$target) return 'Utilisateur introuvable.';
        if (!self::isSuperAdmin()) {
            if (in_array($target['role'], ['admin', 'superadmin'], true)) return 'Seul un super-administrateur peut modifier ce compte.';
            if ($field === 'role' && in_array($val, ['admin', 'superadmin'], true)) return 'Seul un super-administrateur peut nommer un administrateur.';
        }
        return null;
    }

    // ── Connexion ────────────────────────────────────────────────
    public static function login(string $email, string $password): array {
        $email = strtolower(trim($email));
        // Anti-force brute : 8 essais ratés par compte (16 par connexion internet) toutes les 15 minutes
        if (class_exists('Security') && Security::tooManyAttempts('login', $email)) {
            if (class_exists('ActivityLog')) ActivityLog::log('auth_login_blocked', 'user', 0, ['email' => mb_substr($email, 0, 120)], 0);
            return ['success' => false, 'error' => 'Trop de tentatives. Réessayez dans 15 minutes ou utilisez « Mot de passe oublié ».'];
        }
        $user = Database::one("SELECT * FROM cc_users WHERE email = ?", [$email]);

        if (!$user || !password_verify($password, (string)$user['password'])) {
            if (!$user) password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]); // même durée de réponse qu'un compte existant
            if (class_exists('Security')) Security::recordAttempt('login', $email);
            if (class_exists('ActivityLog')) ActivityLog::log('auth_login_failed', 'user', (int)($user['id'] ?? 0), ['email' => mb_substr($email, 0, 120)], $user ? (int)$user['id'] : 0);
            return ['success' => false, 'error' => 'Email ou mot de passe incorrect.'];
        }
        if (class_exists('Security')) Security::clearAttempts('login', $email);
        return self::loginWith($user);
    }

    /** Ouvre la session d'un utilisateur déjà identifié (mot de passe ou compte Google/Facebook...) : statut + double authentification */
    public static function loginWith(array $user): array {
        if ($user['status'] === 'pending') {
            return ['success' => false, 'error' => empty($user['email_verified'])
                ? "Votre compte n'est pas encore activé : cliquez sur le lien reçu par email pour confirmer votre adresse."
                : "Votre compte attend la validation du club. Vous recevrez un email dès qu'il sera activé."];
        }

        if (in_array($user['status'], ['suspended', 'banned'])) {
            return ['success' => false, 'error' => 'Votre compte a été suspendu. Contactez l\'administration.'];
        }

        // Double authentification (facultative, activée par l'utilisateur) : code envoyé par email
        if (!empty($user['twofa_enabled']) && !self::isTrustedDevice((int)$user['id'])) {
            if (!self::sendTwoFaCode($user, true)) {
                return ['success' => false, 'error' => "Impossible d'envoyer le code de connexion. Réessayez dans un instant."];
            }
            return ['success' => false, 'twofa' => true];
        }

        self::completeLogin($user);
        return ['success' => true, 'user' => $user];
    }

    private static function completeLogin(array $user): void {
        // Régénère l'ID de session pour éviter la fixation de session
        session_regenerate_id(true);
        unset($_SESSION['twofa']);

        if (class_exists('ActivityLog')) ActivityLog::log('auth_login', 'user', (int)$user['id'], ['email' => (string)$user['email'], 'methode' => (string)($_SESSION['login_method'] ?? 'mot de passe')], (int)$user['id']);
        unset($_SESSION['login_method']);
        $_SESSION['user_id']   = $user['id'];
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['user_email']= $user['email'];

        // Mise à jour de la dernière connexion
        Database::run(
            "UPDATE cc_users SET last_login = NOW() WHERE id = ?",
            [$user['id']]
        );
    }

    // ── « Se souvenir de moi » (60 jours, cookie sécurisé, un jeton par appareil) ──
    private const RM_COOKIE = 'cc_rm';
    private const RM_DAYS = 60;

    private static function ensureRemember(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try { Database::run("CREATE TABLE IF NOT EXISTS cc_remember_tokens (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
            selector CHAR(24) CHARACTER SET ascii NOT NULL, token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
            label VARCHAR(120) DEFAULT NULL, expires_at DATETIME NOT NULL, last_used DATETIME DEFAULT NULL, created_at DATETIME NOT NULL,
            UNIQUE KEY uq_sel (selector), KEY idx_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    }

    /** À appeler après une connexion réussie quand la case est cochée */
    public static function remember(int $uid): void {
        if ($uid <= 0 || headers_sent()) return;
        self::ensureRemember();
        $sel = bin2hex(random_bytes(12));
        $val = bin2hex(random_bytes(32));
        $ua  = mb_substr(preg_replace('/[^\w .;:\/()\-,]/u', '', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 120);
        try {
            Database::run("INSERT INTO cc_remember_tokens (user_id, selector, token_hash, label, expires_at, last_used, created_at) VALUES (?,?,?,?, NOW() + INTERVAL " . self::RM_DAYS . " DAY, NOW(), NOW())",
                [$uid, $sel, hash('sha256', $val), $ua]);
            if (random_int(1, 10) === 1) Database::run("DELETE FROM cc_remember_tokens WHERE expires_at < NOW()");
        } catch (Throwable $e) { return; }
        self::rmCookie($sel . ':' . $val, time() + self::RM_DAYS * 86400);
    }

    private static function rmCookie(string $v, int $exp): void {
        if (headers_sent()) return;
        $https = class_exists('Security') ? Security::isHttps() : !empty($_SERVER['HTTPS']);
        setcookie(self::RM_COOKIE, $v, ['expires' => $exp, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    }

    /** Session expirée mais appareil mémorisé : reconnexion silencieuse */
    private static function fromRemember(): bool {
        static $tried = false;
        if ($tried) return false;
        $tried = true;
        $c = (string)($_COOKIE[self::RM_COOKIE] ?? '');
        if ($c === '' || session_status() !== PHP_SESSION_ACTIVE) return false;
        if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $c, $m)) { self::rmCookie('', time() - 3600); return false; }
        self::ensureRemember();
        try {
            $row = Database::one("SELECT t.id, t.user_id, t.token_hash, t.last_used, u.* FROM cc_remember_tokens t JOIN cc_users u ON u.id=t.user_id WHERE t.selector=? AND t.expires_at > NOW()", [$m[1]]);
        } catch (Throwable $e) { return false; }
        if (!$row || !hash_equals((string)$row['token_hash'], hash('sha256', $m[2])) || $row['status'] !== 'active') {
            if ($row && $row['status'] !== 'active') { try { Database::run("DELETE FROM cc_remember_tokens WHERE selector=?", [$m[1]]); } catch (Throwable $e) {} }
            self::rmCookie('', time() - 3600);
            return false;
        }
        $tid = (int)$row['id'];
        $user = $row; $user['id'] = (int)$row['user_id'];
        if (!headers_sent()) @session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['remember_sel'] = $m[1];
        try {
            // Le délai repart de zéro (une fois par jour au plus)
            if (!$row['last_used'] || strtotime((string)$row['last_used']) < time() - 86400) {
                Database::run("UPDATE cc_remember_tokens SET last_used=NOW(), expires_at=NOW() + INTERVAL " . self::RM_DAYS . " DAY WHERE id=?", [$tid]);
                self::rmCookie($c, time() + self::RM_DAYS * 86400);
            }
            Database::run("UPDATE cc_users SET last_login = NOW() WHERE id = ?", [$user['id']]);
        } catch (Throwable $e) {}
        return true;
    }

    /** Oublie les connexions mémorisées d'un utilisateur (mot de passe changé, compte suspendu…) */
    public static function forgetRemembered(int $uid): void {
        self::ensureRemember();
        try { Database::run("DELETE FROM cc_remember_tokens WHERE user_id=?", [$uid]); } catch (Throwable $e) {}
    }

    // ── Double authentification par email ────────────────────────
    private const TD_COOKIE = 'cc_td';

    /** Envoie un code à 6 chiffres (valable 10 minutes) et mémorise l'étape en session */
    public static function sendTwoFaCode(array $user, bool $fresh = false): bool {
        $st = $_SESSION['twofa'] ?? null;
        if (!$fresh && (!$st || (int)$st['uid'] !== (int)$user['id'])) return false;
        if (!$fresh && time() - (int)($st['sent'] ?? 0) < 30) return true; // anti-spam : un envoi toutes les 30 s
        if (class_exists('Security') && Security::tooManyAttempts('2fa_send', (string)$user['id'], 6, 15)) return false;
        if (class_exists('Security')) Security::recordAttempt('2fa_send', (string)$user['id']);
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $salt = bin2hex(random_bytes(16));
        $_SESSION['twofa'] = [
            'uid'   => (int)$user['id'],
            'salt'  => $salt,
            'hash'  => hash('sha256', $salt . $code),
            'exp'   => time() + 600,
            'tries' => 0,
            'sent'  => time(),
            'remember' => !empty($st['remember']) && (int)($st['uid'] ?? 0) === (int)$user['id'],
        ];
        try { Mails::send('login_code', (string)$user['email'], (string)$user['firstname'], ['code' => $code]); } catch (Throwable $e) {}
        return true;
    }

    public static function twoFaPending(): ?array {
        $st = $_SESSION['twofa'] ?? null;
        if (!$st || time() > (int)$st['exp']) return null;
        return $st;
    }

    /** Vérifie le code ; connecte l'utilisateur si bon */
    public static function verifyTwoFa(string $code, bool $trust = false): array {
        $st = $_SESSION['twofa'] ?? null;
        if (!$st) return ['success' => false, 'error' => 'Session expirée : reconnectez-vous.', 'restart' => true];
        if (time() > (int)$st['exp']) { unset($_SESSION['twofa']); return ['success' => false, 'error' => 'Code expiré : reconnectez-vous pour en recevoir un nouveau.', 'restart' => true]; }
        $code = preg_replace('/\D/', '', $code);
        $_SESSION['twofa']['tries'] = (int)$st['tries'] + 1;
        if (strlen($code) !== 6 || !hash_equals((string)$st['hash'], hash('sha256', $st['salt'] . $code))) {
            if (class_exists('Security')) Security::recordAttempt('2fa', (string)$st['uid']);
            if ($_SESSION['twofa']['tries'] >= 5) { unset($_SESSION['twofa']); return ['success' => false, 'error' => 'Trop d\'essais : reconnectez-vous.', 'restart' => true]; }
            return ['success' => false, 'error' => 'Code incorrect.'];
        }
        $user = Database::one("SELECT * FROM cc_users WHERE id=?", [(int)$st['uid']]);
        if (!$user || $user['status'] !== 'active') { unset($_SESSION['twofa']); return ['success' => false, 'error' => 'Compte indisponible.', 'restart' => true]; }
        $rm = !empty($_SESSION['twofa']['remember']);
        self::completeLogin($user);
        if ($trust) self::trustDevice((int)$user['id']);
        if ($rm) self::remember((int)$user['id']);
        return ['success' => true, 'user' => $user];
    }

    private static function trustDevice(int $uid): void {
        $sel = bin2hex(random_bytes(12));
        $val = bin2hex(random_bytes(32));
        $ua  = mb_substr(preg_replace('/[^\w .;:\/()\-,]/u', '', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 120);
        Database::run("INSERT INTO cc_trusted_devices (user_id, selector, token_hash, label, expires_at, created_at) VALUES (?,?,?,?, NOW() + INTERVAL 30 DAY, NOW())",
            [$uid, $sel, hash('sha256', $val), $ua]);
        $https = class_exists('Security') && Security::isHttps();
        setcookie(self::TD_COOKIE, $sel . ':' . $val, ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        if (random_int(1, 10) === 1) Database::run("DELETE FROM cc_trusted_devices WHERE expires_at < NOW()");
    }

    private static function isTrustedDevice(int $uid): bool {
        $c = (string)($_COOKIE[self::TD_COOKIE] ?? '');
        if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $c, $m)) return false;
        $row = Database::one("SELECT user_id, token_hash FROM cc_trusted_devices WHERE selector=? AND expires_at > NOW()", [$m[1]]);
        return $row && (int)$row['user_id'] === $uid && hash_equals((string)$row['token_hash'], hash('sha256', $m[2]));
    }

    /** Oublie tous les appareils de confiance d'un utilisateur (désactivation, mot de passe changé...) */
    public static function forgetDevices(int $uid): void {
        try { Database::run("DELETE FROM cc_trusted_devices WHERE user_id=?", [$uid]); } catch (Throwable $e) {}
    }

    // ── Déconnexion ──────────────────────────────────────────────
    public static function logout(): void {
        self::startSession();
        if (!empty($_SESSION['user_id']) && class_exists('ActivityLog')) ActivityLog::log('auth_logout', 'user', (int)$_SESSION['user_id'], [], (int)$_SESSION['user_id']);
        if (preg_match('/^([a-f0-9]{24}):/', (string)($_COOKIE[self::RM_COOKIE] ?? ''), $m)) {
            self::ensureRemember();
            try { Database::run("DELETE FROM cc_remember_tokens WHERE selector=?", [$m[1]]); } catch (Throwable $e) {}
        }
        if (isset($_COOKIE[self::RM_COOKIE])) self::rmCookie('', time() - 3600);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    // ── Inscription ──────────────────────────────────────────────
    public static function register(array $data): array {
        // Inscriptions fermées : aucun compte ne peut être créé, quel que soit le chemin utilisé
        if (!Config::get('allow_register', '1')) return ['success' => false, 'error' => 'Les inscriptions sont actuellement fermées.'];
        $email = strtolower(trim($data['email'] ?? ''));
        $pass  = $data['password'] ?? '';
        $pass2 = $data['password2'] ?? '';

        // Validations
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Adresse email invalide.'];
        }
        if (strlen($pass) < 8) {
            return ['success' => false, 'error' => 'Le mot de passe doit contenir au moins 8 caractères.'];
        }
        if ($pass !== $pass2) {
            return ['success' => false, 'error' => 'Les mots de passe ne correspondent pas.'];
        }
        if (Database::scalar("SELECT COUNT(*) FROM cc_users WHERE email = ?", [$email])) {
            return ['success' => false, 'error' => 'Cette adresse email est déjà utilisée.'];
        }

        // reCAPTCHA v3
        if (Config::get('recaptcha_secret')) {
            $captchaResult = self::verifyRecaptcha($data['g-recaptcha-response'] ?? '');
            if (!$captchaResult['success'] || ($captchaResult['score'] ?? 0) < 0.5) {
                return ['success' => false, 'error' => 'Vérification anti-robot échouée. Réessayez.'];
            }
        }

        $hash  = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
        $token = bin2hex(random_bytes(32));

        $mode       = self::registerMode();
        $needsVerif = $mode === 'email';
        $status     = $mode === 'instant' ? 'active' : 'pending';

        $id = Database::insert(
            "INSERT INTO cc_users (email, password, firstname, lastname, phone, status, email_verified, email_token, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $email, $hash,
                Helpers::sanitize($data['firstname'] ?? ''),
                Helpers::sanitize($data['lastname'] ?? ''),
                Helpers::sanitize($data['phone'] ?? ''),
                $status,
                $needsVerif ? 0 : 1,
                $token,
            ]
        );

        if (class_exists('ActivityLog')) ActivityLog::log('auth_register', 'user', (int)$id, ['email' => $email, 'statut' => $status], (int)$id);
        self::afterRegister((int)$id, $email, (string)($data['firstname'] ?? ''), (string)($data['lastname'] ?? ''), $token, $mode);

        return [
            'success'        => true,
            'id'             => $id,
            'needs_verif'    => $needsVerif,
            'mode'           => $mode,
        ];
    }

    /** Activation des nouveaux comptes : instant (tout de suite), email (après confirmation), admin (validé par le club) */
    public static function registerMode(): string {
        $m = (string)Config::get('register_mode', '');
        if (in_array($m, ['instant', 'email', 'admin'], true)) return $m;
        return Config::get('email_verification', 1) ? 'email' : 'instant';
    }

    /** Emails envoyés après une inscription (membre + responsables, selon les réglages) */
    public static function afterRegister(int $id, string $email, string $firstname, string $lastname, string $token, string $mode, string $via = ''): void {
        // Le lien de confirmation est indispensable : il part toujours en mode « email »
        if ($mode === 'email' || (class_exists('Notify') && Notify::on('member_welcome'))) {
            try { Mailer::sendWelcome($id, $email, $firstname, $token, $mode === 'email', $mode); } catch (Throwable $e) {}
        }
        if (class_exists('Notify')) {
            $txt = ['instant' => 'Le compte est déjà actif.', 'email' => "Le compte sera actif dès que la personne aura confirmé son email.", 'admin' => 'Ce compte attend votre validation (Membres, statut « En attente »).'][$mode] ?? '';
            Notify::mail('admin_register', ['member' => trim($firstname . ' ' . $lastname), 'email' => $email, 'via' => $via ? ' avec ' . $via : '', 'account_state' => $txt],
                '/admin/users/edit/' . $id);
        }
    }

    /** Un responsable vient d'activer un compte en attente : le membre est prévenu */
    public static function onStatusChange(int $uid, string $old, string $new): void {
        if ($old === 'pending' && $new === 'active') {
            try { Database::run("UPDATE cc_users SET email_verified=1, email_token=NULL WHERE id=?", [$uid]); } catch (Throwable $e) {}
            $u = Database::one("SELECT email, firstname FROM cc_users WHERE id=?", [$uid]);
            if ($u && (!class_exists('Notify') || Notify::on('member_welcome'))) {
                try { Mailer::sendActivated((string)$u['email'], (string)$u['firstname']); } catch (Throwable $e) {}
            }
        }
    }

    // ── Vérification email ───────────────────────────────────────
    public static function verifyEmail(string $token): bool {
        if (!preg_match('/^[a-f0-9]{32,128}$/', $token)) return false;
        $user = Database::one(
            "SELECT id FROM cc_users WHERE email_token = ? AND email_verified = 0",
            [$token]
        );
        if (!$user) return false;

        Database::run(
            "UPDATE cc_users SET email_verified = 1, status = IF(status='pending','active',status), email_token = NULL WHERE id = ?",
            [$user['id']]
        );
        return true;
    }

    // ── Mot de passe oublié ──────────────────────────────────────
    public static function requestPasswordReset(string $email): void {
        // Limite l'envoi de mails (spam / énumération)
        if (class_exists('Security')) {
            if (Security::tooManyAttempts('reset', $email, 3, 30)) return;
            Security::recordAttempt('reset', $email);
        }
        $user = Database::one("SELECT id, firstname FROM cc_users WHERE email = ?", [strtolower($email)]);
        if (!$user) return; // Ne pas révéler si l'email existe

        $token   = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));

        Database::run(
            "UPDATE cc_users SET reset_token = ?, reset_expires = ? WHERE id = ?",
            [$token, $expires, $user['id']]
        );

        Mailer::sendPasswordReset($email, $user['firstname'], $token);
    }

    public static function resetPassword(string $token, string $newPassword): array {
        if (strlen($newPassword) < 8) {
            return ['success' => false, 'error' => 'Mot de passe trop court (8 caractères minimum).'];
        }

        if (!preg_match('/^[a-f0-9]{32,128}$/', $token)) {
            return ['success' => false, 'error' => 'Lien invalide ou expiré.'];
        }
        $user = Database::one(
            "SELECT id FROM cc_users WHERE reset_token = ? AND reset_expires > NOW()",
            [$token]
        );
        if (!$user) {
            return ['success' => false, 'error' => 'Lien invalide ou expiré.'];
        }

        $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        Database::run(
            "UPDATE cc_users SET password = ?, reset_token = NULL, reset_expires = NULL WHERE id = ?",
            [$hash, $user['id']]
        );
        if (class_exists('ActivityLog')) ActivityLog::log('auth_password_reset', 'user', (int)$user['id'], [], (int)$user['id']);
        self::forgetDevices((int)$user['id']); // nouveau mot de passe : les appareils de confiance redemandent le code
        self::forgetRemembered((int)$user['id']); // … et les connexions mémorisées sont fermées

        return ['success' => true];
    }

    // ── reCAPTCHA v3 ─────────────────────────────────────────────
    public static function verifyRecaptcha(string $token): array {
        if (empty($token)) return ['success' => false, 'score' => 0];

        $secret  = Config::get('recaptcha_secret', '');
        $payload = http_build_query(['secret' => $secret, 'response' => $token]);
        $response = false;

        // Méthode 1 : cURL (préféré)
        if (function_exists('curl_init')) {
            $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $response = curl_exec($ch);
            curl_close($ch);
        }

        // Méthode 2 : file_get_contents (fallback si cURL absent)
        if ($response === false && ini_get('allow_url_fopen')) {
            $ctx = stream_context_create(['http' => [
                'method'  => 'POST',
                'header'  => 'Content-Type: application/x-www-form-urlencoded',
                'content' => $payload,
                'timeout' => 5,
            ]]);
            $response = @file_get_contents(
                'https://www.google.com/recaptcha/api/siteverify',
                false, $ctx
            );
        }

        // Si aucune méthode disponible : laisser passer (fail open)
        if ($response === false) return ['success' => true, 'score' => 1.0];

        return json_decode($response, true) ?? ['success' => false, 'score' => 0];
    }

    // ── CSRF ─────────────────────────────────────────────────────
    public static function csrfToken(): string {
        self::startSession();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function getCsrfToken(): string {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function csrfField(): string {
        return '<input type="hidden" name="csrf_token" value="' . self::csrfToken() . '">';
    }

    public static function verifyCsrf(): bool {
        self::startSession();
        $sess = $_SESSION['csrf_token'] ?? '';
        if ($sess === '') return false;
        $token = $_POST['csrf_token'] ?? $_POST['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($token === '' && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'json')) {
            static $json = null;
            if ($json === null) { $json = json_decode((string)file_get_contents('php://input'), true); if (!is_array($json)) $json = []; }
            $token = $json['csrf_token'] ?? $json['csrf'] ?? '';
        }
        return is_string($token) && hash_equals($sess, $token);
    }
}
