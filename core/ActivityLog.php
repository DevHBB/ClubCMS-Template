<?php
/**
 * ClubCMS — Journal d'activité : qui a fait quoi, quand, d'où.
 * - chaque envoi de formulaire (administration et site) est noté automatiquement, en fin de requête
 * - les réglages modifiés sont notés avec l'ancienne et la nouvelle valeur
 * - connexions, échecs de connexion et déconnexions
 * Les mots de passe, jetons et codes ne sont jamais enregistrés.
 */
class ActivityLog {
    private static ?array $req = null;     // requête en cours (formulaire envoyé)
    private static array $changes = [];    // réglages modifiés pendant la requête
    private static bool $done = false;
    private static bool $explicit = false; // une action déjà notée en détail pendant la requête

    public const SECTIONS = [
        'dashboard' => 'Tableau de bord', 'essentiel' => "L'essentiel", 'users' => 'Membres', 'licences' => 'Licences', 'pages' => 'Accueil et pages',
        'articles' => 'Articles', 'menu' => 'Menu', 'seo' => 'Référencement', 'legal' => 'Mentions légales', 'contact' => 'Contact',
        'planning' => 'Planning', 'forum' => 'Forum', 'shop' => 'Boutique', 'invoices' => 'Factures', 'results' => 'Résultats', 'videos' => 'Vidéos',
        'gallery' => 'Galerie', 'tombola' => 'Tombola', 'social' => 'Réseaux sociaux', 'whatsapp' => 'WhatsApp', 'mails' => 'Modèles emails',
        'newsletter' => 'Newsletter', 'popup' => 'Pop-up annonces', 'design' => 'Design du site', 'config' => 'Paramètres', 'update' => 'Mise à jour',
        'logs' => 'Logs et sauvegardes', 'modules' => 'Modules', 'benevole' => 'Bénévoles', 'pageheaders' => 'En-têtes de pages',
        'membre' => 'Espace membre', 'login' => 'Connexion', 'register' => 'Inscription', 'boutique' => 'Boutique', 'contact-site' => 'Formulaire de contact',
        'galerie' => 'Galerie', 'api' => 'Action sur le site', 'mot-de-passe-oublie' => 'Mot de passe oublié', 'benevoles' => 'Bénévoles',
    ];
    /** Clés internes qui changent toutes seules : jamais notées comme « réglage modifié » */
    private const VOLATILE = '/(cache|_last|last_|_since|unread|_seen|sched_|fingerprint|migr|harden|verify_token|_state$|canonical_url|_display$|cron_key)/i';
    private const SECRET = '/(pass|secret|token|csrf|code|otp|card|iban|cvv|cle\b|api_?key|private_key|hash)/i';

    // ── API simple ───────────────────────────────────────────────
    public static function log(string $action, string $entity = '', int $entityId = 0, array $details = [], ?int $userId = null): void {
        if (self::$req !== null && !self::$done && !str_starts_with($action, 'auth_')) self::$explicit = true;
        try {
            Database::run(
                "INSERT INTO cc_activity_log (user_id,action,entity,entity_id,details,ip) VALUES (?,?,?,?,?,?)",
                [
                    $userId ?? (class_exists('Auth') ? (Auth::id() ?: null) : null),
                    mb_substr($action, 0, 100),
                    $entity !== '' ? mb_substr($entity, 0, 50) : null,
                    $entityId ?: null,
                    !empty($details) ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
                    self::ip(),
                ]
            );
            if (random_int(1, 200) === 1) Database::run("DELETE FROM cc_activity_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 YEAR)");
        } catch (Throwable $e) {
            error_log('ActivityLog error: ' . $e->getMessage());
        }
    }

    private static function ip(): ?string {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return $ip !== '' ? mb_substr($ip, 0, 45) : null;
    }

    // ── Envoi de formulaire : noté automatiquement en fin de requête ──
    public static function begin(string $area, string $section): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || self::$req !== null) return;
        self::$req = ['area' => $area, 'section' => preg_replace('/[^a-z0-9_-]/i', '', $section) ?: 'accueil'];
        register_shutdown_function([self::class, 'finish']);
    }

    /** Appelé par Config::set : retient l'ancienne et la nouvelle valeur */
    public static function configChange(string $key, $old, $new): void {
        if (self::$req === null || preg_match(self::VOLATILE, $key)) return;
        $old = (string)($old ?? ''); $new = (string)($new ?? '');
        if ($old === $new) return;
        if (preg_match(self::SECRET, $key)) { $old = $old === '' ? '' : '(masqué)'; $new = $new === '' ? '(vide)' : '(modifié)'; }
        if (!isset(self::$changes[$key])) self::$changes[$key] = [self::short($old), self::short($new)];
        else self::$changes[$key][1] = self::short($new);
    }

    private static function short(string $v, int $n = 140): string {
        $v = trim(preg_replace('/\s+/', ' ', strip_tags($v)));
        return mb_strlen($v) > $n ? mb_substr($v, 0, $n) . '…' : $v;
    }

    /** Verbe lisible d'après les champs envoyés (le bouton cliqué) */
    private static function verb(array $keys): array {
        $rules = [
            'Suppression' => '/(delete|del_|_del$|remove|suppr|purge|trash|unlink|detach)/i', 'Refus' => '/(refuse|reject|cancel|ban|suspend)/i',
            'Validation' => '/(accept|approve|valid|confirm|activate)/i', 'Envoi' => '/(send|reply|notify|newsletter)/i', 'Publication' => '/(publish|job_create)/i',
            'Création' => '/(create|add_|_add$|new_|^new|insert|upload)/i', 'Connexion' => '/(connect|login|oauth)/i', 'Restauration' => '/(restore|rollback)/i',
            'Sauvegarde' => '/(backup)/i', 'Mise à jour du site' => '/(run_update)/i', 'Modification' => '/(save|edit|update|set|toggle|change|ess_key|order|move|sort|status|act)/i',
        ];
        foreach ($keys as $k) foreach ($rules as $label => $rx) if (preg_match($rx, (string)$k)) return [$label, (string)$k];
        return ['Action', (string)($keys[0] ?? '')];
    }

    public static function finish(): void {
        if (self::$done || self::$req === null) return;
        self::$done = true;
        if (self::$explicit && !self::$changes) return; // déjà noté par l'action elle-même
        try {
            $post = $_POST;
            $keys = array_values(array_filter(array_keys($post), fn($k) => !preg_match('/^(csrf_token|_token|g-recaptcha-response|website|hp_)/', (string)$k)));
            if (!$keys && empty($_FILES) && !self::$changes) return;
            // l'action de fond d'une publication (une étape) est déjà résumée par la publication elle-même
            if (isset($post['job_run']) || isset($post['preview'])) return; // exécution de tâche, aperçu : rien n'est modifié
            [$verb, $btn] = self::verb(array_merge(array_values(array_filter($keys, fn($k) => !in_array($k, ['id', 'tab', 'acc', 'f'], true))), $keys));
            $d = [];
            $ids = [];
            foreach ($post as $k => $v) if (is_scalar($v) && (preg_match('/(^id$|_id$|_msg$|^uid|^user)/', (string)$k) || $k === $btn) && preg_match('/^\d{1,10}$/', (string)$v)) $ids[$k] = (int)$v;
            if ($ids) $d['ids'] = $ids;
            // les champs qui disent « sur quoi » (titre, nom, email…)
            $show = [];
            foreach ($post as $k => $v) {
                if (!in_array($k, $keys, true)) continue;
                if (preg_match(self::SECRET, (string)$k)) { if (is_scalar($v) && $v !== '') $show[$k] = '(masqué)'; continue; }
                if (is_array($v)) { $flat = array_filter($v, 'is_scalar'); if ($flat && count($flat) <= 12 && preg_match('/^(formats|targets|roles?|status|modules?)$/', (string)$k)) $show[$k] = self::short(implode(', ', $flat), 120); continue; }
                if (preg_match('/^(title|titre|name|nom|label|slug|email|subject|sujet|role|status|statut|kind|ess_key|ess_val|to|price|prix|date\w*|firstname|lastname|mbx_act|news_act|news_id|text|message|body|reply_text|content|excerpt)$/i', (string)$k) && trim((string)$v) !== '')
                    $show[$k] = self::short((string)$v, in_array($k, ['text', 'message', 'body', 'reply_text', 'content', 'excerpt'], true) ? 90 : 140);
            }
            if ($show) $d['champs'] = array_slice($show, 0, 20, true);
            if (count($keys) > count($show) + count($ids)) $d['autres_champs'] = count($keys) - count($show) - count($ids);
            if (self::$changes) $d['reglages'] = array_slice(self::$changes, 0, 60, true);
            if (!empty($_FILES)) {
                $names = [];
                array_walk_recursive($_FILES, function ($v, $k) use (&$names) { if ($k === 'name' && is_string($v) && $v !== '') $names[] = self::short($v, 60); });
                if ($names) $d['fichiers'] = array_slice($names, 0, 10);
            }
            if (!empty($_SESSION['admin_flash']['msg'])) $d['resultat'] = (($_SESSION['admin_flash']['type'] ?? '') === 'error' ? 'Erreur : ' : '') . self::short((string)$_SESSION['admin_flash']['msg'], 200);
            $code = http_response_code();
            if (is_int($code) && $code >= 400) $d['refuse'] = 'Refusé (code ' . $code . ')';
            $sec = self::$req['section'];
            $d['ou'] = self::SECTIONS[$sec] ?? ucfirst(str_replace('-', ' ', $sec));
            $d['quoi'] = $verb;
            if ($btn !== '') $d['bouton'] = $btn;
            self::log(self::$req['area'] . ':' . $sec . ':' . mb_strtolower($verb), $sec, (int)(reset($ids) ?: 0), $d);
        } catch (Throwable $e) { error_log('ActivityLog finish : ' . $e->getMessage()); }
    }

    // ── Lecture ─────────────────────────────────────────────────
    public static function recent(int $limit = 50): array { return self::search([], $limit)[0]; }

    /** Liste filtrée : ['q','user','type' (admin|site|auth|system),'from','to'] → [lignes, total] */
    public static function search(array $f, int $limit = 50, int $offset = 0): array {
        [$where, $p] = self::where($f);
        try {
            $rows = Database::all("SELECT l.*, u.firstname, u.lastname, u.email AS user_email, u.role FROM cc_activity_log l LEFT JOIN cc_users u ON l.user_id = u.id $where ORDER BY l.id DESC LIMIT " . max(1, (int)$limit) . " OFFSET " . max(0, (int)$offset), $p);
            $total = (int)Database::scalar("SELECT COUNT(*) FROM cc_activity_log l LEFT JOIN cc_users u ON l.user_id = u.id $where", $p);
            return [$rows, $total];
        } catch (Throwable $e) { return [[], 0]; }
    }

    private static function where(array $f): array {
        $w = []; $p = [];
        if (!empty($f['user'])) { $w[] = 'l.user_id = ?'; $p[] = (int)$f['user']; }
        $type = $f['type'] ?? '';
        if ($type === 'admin') $w[] = "l.action LIKE 'admin:%'";
        elseif ($type === 'site') $w[] = "l.action LIKE 'site:%'";
        elseif ($type === 'auth') $w[] = "l.action LIKE 'auth\\_%'";
        elseif ($type === 'system') $w[] = "l.action NOT LIKE 'admin:%' AND l.action NOT LIKE 'site:%' AND l.action NOT LIKE 'auth\\_%'";
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['from'])) { $w[] = 'l.created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['to'])) { $w[] = 'l.created_at <= ?'; $p[] = $f['to'] . ' 23:59:59'; }
        if (($q = trim((string)($f['q'] ?? ''))) !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 100)) . '%';
            $w[] = "(l.action LIKE ? OR l.details LIKE ? OR l.ip LIKE ? OR CONCAT_WS(' ', u.firstname, u.lastname, u.email) LIKE ?)";
            array_push($p, $like, $like, $like, $like);
        }
        return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
    }

    /** Phrase lisible pour une ligne du journal */
    public static function sentence(array $l): string {
        $d = json_decode((string)($l['details'] ?? ''), true) ?: [];
        $a = (string)$l['action'];
        $fixed = [
            'auth_login' => 'Connexion', 'auth_login_failed' => 'Connexion refusée (mauvais mot de passe)', 'auth_logout' => 'Déconnexion',
            'auth_login_blocked' => 'Connexion bloquée (trop d\'essais)', 'auth_register' => 'Nouveau compte créé', 'auth_password_reset' => 'Mot de passe changé (oubli)',
            'order_placed' => 'Commande passée', 'order_paid_online' => 'Commande payée en ligne', 'invoice_created' => 'Facture créée',
            'backup_created' => 'Sauvegarde automatique créée', 'social_publish' => 'Publication (réseaux / site)', 'mail_sent' => 'Email envoyé depuis la boîte mail',
            '2fa_enabled' => 'Double authentification activée', '2fa_disabled' => 'Double authentification désactivée', 'gallery_submission_approved' => 'Photos de membre validées',
        ];
        if (isset($fixed[$a])) return $fixed[$a];
        if (isset($d['quoi'], $d['ou'])) return $d['quoi'] . ' — ' . $d['ou'];
        return $a;
    }
}
