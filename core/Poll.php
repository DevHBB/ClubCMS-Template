<?php
/**
 * ClubCMS — Sondages
 * Pour tout le monde, les membres connectés ou les visiteurs seulement ; une ou plusieurs questions
 * (un choix, plusieurs choix, réponse écrite) ; date de fin ; page dédiée, bloc dans un article ou une page,
 * code [sondage:adresse] dans un texte, ou intégration (iframe) sur un autre site.
 * Un vote par personne : compte du membre, ou appareil pour un visiteur (cookie + mémoire du navigateur).
 */
class Poll
{
    public const AUDIENCE = ['all' => 'Tout le monde (connecté ou non)', 'members' => 'Membres connectés uniquement', 'guests' => 'Visiteurs non connectés uniquement'];
    public const RESULTS = ['after_vote' => 'Après avoir voté', 'always' => 'Tout le temps, même sans voter', 'after_end' => 'Seulement une fois le sondage terminé', 'never' => "Jamais (seulement dans l'administration)"];
    public const TYPES = ['single' => 'Un seul choix', 'multiple' => 'Plusieurs choix', 'text' => 'Réponse écrite'];
    private const DEV_COOKIE = 'cc_pv';

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            Database::run("CREATE TABLE IF NOT EXISTS cc_polls (
                id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(120) NOT NULL, title VARCHAR(200) NOT NULL, description TEXT DEFAULT NULL,
                audience ENUM('all','members','guests') NOT NULL DEFAULT 'all', results_mode ENUM('after_vote','always','after_end','never') NOT NULL DEFAULT 'after_vote',
                anonymous TINYINT(1) NOT NULL DEFAULT 0, listed TINYINT(1) NOT NULL DEFAULT 1, status ENUM('draft','published') NOT NULL DEFAULT 'draft',
                starts_at DATETIME DEFAULT NULL, ends_at DATETIME DEFAULT NULL, closed_at DATETIME DEFAULT NULL, thanks VARCHAR(300) DEFAULT NULL,
                created_by INT DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY slug (slug)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            Database::run("CREATE TABLE IF NOT EXISTS cc_poll_questions (
                id INT AUTO_INCREMENT PRIMARY KEY, poll_id INT NOT NULL, position INT NOT NULL DEFAULT 0, label VARCHAR(300) NOT NULL, help VARCHAR(300) DEFAULT NULL,
                type ENUM('single','multiple','text') NOT NULL DEFAULT 'single', required TINYINT(1) NOT NULL DEFAULT 1, max_choices INT NOT NULL DEFAULT 0,
                KEY poll_id (poll_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            Database::run("CREATE TABLE IF NOT EXISTS cc_poll_options (
                id INT AUTO_INCREMENT PRIMARY KEY, question_id INT NOT NULL, position INT NOT NULL DEFAULT 0, label VARCHAR(200) NOT NULL,
                KEY question_id (question_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            Database::run("CREATE TABLE IF NOT EXISTS cc_poll_votes (
                id INT AUTO_INCREMENT PRIMARY KEY, poll_id INT NOT NULL, user_id INT DEFAULT NULL, voter CHAR(64) NOT NULL, ip_hash CHAR(64) DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY poll_voter (poll_id, voter), KEY poll_id (poll_id, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            Database::run("CREATE TABLE IF NOT EXISTS cc_poll_answers (
                id INT AUTO_INCREMENT PRIMARY KEY, vote_id INT NOT NULL, question_id INT NOT NULL, option_id INT DEFAULT NULL, text TEXT DEFAULT NULL,
                KEY vote_id (vote_id), KEY question_id (question_id), KEY option_id (option_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Images (question et choix)
            Database::run("ALTER TABLE cc_poll_questions ADD COLUMN IF NOT EXISTS image VARCHAR(255) DEFAULT NULL");
            Database::run("ALTER TABLE cc_poll_options ADD COLUMN IF NOT EXISTS image VARCHAR(255) DEFAULT NULL");
        } catch (Throwable $e) {}
    }

    // ── Lecture ─────────────────────────────────────────────────
    public static function find(int|string $key): ?array
    {
        self::ensure();
        $p = is_int($key) ? Database::one("SELECT * FROM cc_polls WHERE id=?", [$key]) : Database::one("SELECT * FROM cc_polls WHERE slug=?", [$key]);
        return $p ?: null;
    }

    /** Questions avec leurs choix */
    public static function questions(int $pollId): array
    {
        $qs = Database::all("SELECT * FROM cc_poll_questions WHERE poll_id=? ORDER BY position, id", [$pollId]);
        if (!$qs) return [];
        $ids = array_column($qs, 'id');
        $opts = Database::all("SELECT * FROM cc_poll_options WHERE question_id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY position, id");
        $by = [];
        foreach ($opts as $o) $by[(int)$o['question_id']][] = $o;
        foreach ($qs as &$q) $q['options'] = $by[(int)$q['id']] ?? [];
        return $qs;
    }

    /** draft | scheduled | open | closed */
    public static function state(array $p): string
    {
        if ($p['status'] !== 'published') return 'draft';
        if ($p['closed_at']) return 'closed';
        if ($p['ends_at'] && strtotime((string)$p['ends_at']) <= time()) return 'closed';
        if ($p['starts_at'] && strtotime((string)$p['starts_at']) > time()) return 'scheduled';
        return 'open';
    }

    public static function stateLabel(string $s): string
    {
        return ['draft' => 'Brouillon', 'scheduled' => 'Programmé', 'open' => 'En cours', 'closed' => 'Terminé'][$s] ?? $s;
    }

    public static function voters(int $pollId): int
    {
        return (int)Database::scalar("SELECT COUNT(*) FROM cc_poll_votes WHERE poll_id=?", [$pollId]);
    }

    /** Adresse d'une image du sondage (complète dans une iframe, pour un autre site) */
    public static function img(?string $path, string $ctx = 'block'): string
    {
        $path = (string)$path;
        if (!preg_match('~^assets/uploads/polls/[\w.-]+\.(jpe?g|png|gif|webp)$~i', $path)) return '';
        $u = Helpers::asset($path);
        return $ctx === 'embed' && class_exists('Seo') ? rtrim(Seo::origin(), '/') . $u : $u;
    }

    public static function url(array $p, bool $embed = false): string
    {
        return u('/sondage/' . $p['slug'] . ($embed ? '?embed=1' : ''));
    }

    /** Adresse complète (pour l'iframe sur un autre site) */
    public static function absUrl(array $p, bool $embed = false): string
    {
        $u = self::url($p, $embed);
        return (class_exists('Seo') ? rtrim(Seo::origin(), '/') : '') . $u;
    }

    // ── Votant ──────────────────────────────────────────────────
    /** Jeton de l'appareil d'un visiteur (cookie, sinon celui que la page envoie depuis la mémoire du navigateur) */
    private static function deviceToken(bool $create): string
    {
        $t = (string)($_COOKIE[self::DEV_COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $t)) $t = preg_match('/^[a-f0-9]{32}$/', (string)($_POST['dev'] ?? '')) ? (string)$_POST['dev'] : '';
        if ($t === '' && $create) $t = bin2hex(random_bytes(16));
        if ($t !== '' && !headers_sent() && ($_COOKIE[self::DEV_COOKIE] ?? '') !== $t) {
            $https = class_exists('Security') && Security::isHttps();
            setcookie(self::DEV_COOKIE, $t, ['expires' => time() + 400 * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => $https ? 'None' : 'Lax']);
            $_COOKIE[self::DEV_COOKIE] = $t;
        }
        return $t;
    }

    /** Identifiant (empreinte) du votant pour ce sondage, ou '' si inconnu */
    private static function voterKey(bool $create = false): string
    {
        $uid = (int)(Auth::id() ?? 0);
        if ($uid > 0) return hash_hmac('sha256', 'u:' . $uid, CC_SECRET);
        $t = self::deviceToken($create);
        return $t === '' ? '' : hash_hmac('sha256', 'g:' . $t, CC_SECRET);
    }

    public static function hasVoted(array $p): bool
    {
        $k = self::voterKey();
        return $k !== '' && (bool)Database::scalar("SELECT 1 FROM cc_poll_votes WHERE poll_id=? AND voter=?", [(int)$p['id'], $k]);
    }

    /** null si la personne peut répondre, sinon la raison */
    public static function cannotVote(array $p): ?string
    {
        $st = self::state($p);
        if ($st === 'draft') return 'Ce sondage n\'est pas encore publié.';
        if ($st === 'scheduled') return 'Ce sondage ouvre le ' . self::when((string)$p['starts_at']) . '.';
        if ($st === 'closed') return 'Ce sondage est terminé.';
        $logged = Auth::check();
        if ($p['audience'] === 'members' && !$logged) return 'login';
        if ($p['audience'] === 'guests' && $logged) return 'Ce sondage est réservé aux visiteurs non connectés.';
        return null;
    }

    public static function resultsVisible(array $p, bool $voted): bool
    {
        $closed = self::state($p) === 'closed';
        return match ($p['results_mode']) {
            'always' => true,
            'after_vote' => $voted || $closed,
            'after_end' => $closed,
            default => false,
        };
    }

    // ── Jeton du formulaire (marche aussi dans une iframe sur un autre site, sans session) ──
    public static function formToken(int $pollId): string
    {
        $ts = time();
        return $pollId . '.' . $ts . '.' . substr(hash_hmac('sha256', 'poll|' . $pollId . '|' . $ts, CC_SECRET), 0, 32);
    }

    private static function checkToken(string $t, int $pollId): bool
    {
        if (!preg_match('/^(\d+)\.(\d+)\.([a-f0-9]{32})$/', $t, $m) || (int)$m[1] !== $pollId) return false;
        if ((int)$m[2] < time() - 3 * 86400 || (int)$m[2] > time() + 300) return false;
        return hash_equals(substr(hash_hmac('sha256', 'poll|' . $pollId . '|' . $m[2], CC_SECRET), 0, 32), $m[3]);
    }

    // ── Vote ────────────────────────────────────────────────────
    /** ['ok' => bool, 'error' => ?string] */
    public static function vote(array $p, array $in): array
    {
        if (!self::checkToken((string)($in['t'] ?? ''), (int)$p['id'])) return ['ok' => false, 'error' => 'La page est trop ancienne : rechargez-la puis recommencez.'];
        if (trim((string)($in['website'] ?? '')) !== '') return ['ok' => false, 'error' => 'Réponse refusée.']; // robot
        $why = self::cannotVote($p);
        if ($why === 'login') return ['ok' => false, 'error' => 'Connectez-vous pour répondre à ce sondage.'];
        if ($why !== null) return ['ok' => false, 'error' => $why];
        $act = 'poll_vote_' . (int)$p['id'];
        if (!Auth::check() && Security::tooManyAttempts($act, '', 20, 60)) return ['ok' => false, 'error' => 'Trop de réponses depuis cette connexion internet : réessayez plus tard.'];

        $answers = (array)($in['q'] ?? []);
        $rows = [];
        foreach (self::questions((int)$p['id']) as $q) {
            $qid = (int)$q['id'];
            $v = $answers[$qid] ?? null;
            $valid = array_column($q['options'], 'id');
            $valid = array_map('intval', $valid);
            if ($q['type'] === 'text') {
                $txt = trim(mb_substr(str_replace("\0", '', (string)(is_array($v) ? '' : $v)), 0, 2000));
                if ($txt === '') { if ($q['required']) return ['ok' => false, 'error' => 'Répondez à la question « ' . $q['label'] . ' ».', 'q' => $qid]; continue; }
                $rows[] = [$qid, null, $txt];
                continue;
            }
            $sel = array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v])), fn($x) => in_array($x, $valid, true))));
            if ($q['type'] === 'single') $sel = array_slice($sel, 0, 1);
            if (!$sel) { if ($q['required']) return ['ok' => false, 'error' => 'Répondez à la question « ' . $q['label'] . ' ».', 'q' => $qid]; continue; }
            if ($q['type'] === 'multiple' && (int)$q['max_choices'] > 0 && count($sel) > (int)$q['max_choices'])
                return ['ok' => false, 'error' => (int)$q['max_choices'] . ' choix au plus pour « ' . $q['label'] . ' ».', 'q' => $qid];
            foreach ($sel as $oid) $rows[] = [$qid, $oid, null];
        }
        if (!$rows) return ['ok' => false, 'error' => 'Répondez au moins à une question.'];

        $key = self::voterKey(true);
        if ($key === '') return ['ok' => false, 'error' => 'Réponse impossible depuis ce navigateur.'];
        $pdo = Database::get();
        try {
            $pdo->beginTransaction();
            $vid = (int)Database::insert("INSERT INTO cc_poll_votes (poll_id, user_id, voter, ip_hash, created_at) VALUES (?,?,?,?,NOW())",
                [(int)$p['id'], Auth::id() ?: null, $key, hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . CC_SECRET)]);
            foreach ($rows as [$qid, $oid, $txt]) Database::run("INSERT INTO cc_poll_answers (vote_id, question_id, option_id, text) VALUES (?,?,?,?)", [$vid, $qid, $oid, $txt]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string)$e->getCode() === '23000') return ['ok' => true, 'already' => true]; // déjà voté (double clic)
            error_log('Sondage : ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Erreur, réessayez.'];
        }
        if (!Auth::check()) Security::recordAttempt($act);
        return ['ok' => true];
    }

    // ── Statistiques ────────────────────────────────────────────
    /**
     * Filtres : who (all|members|guests), from, to (Y-m-d), opt (ne garder que ceux qui ont choisi ce choix), sort (order|votes)
     * Retour : voters, members, guests, questions[ {…, answered, options[ {label, count, pct} ], texts[] } ], days[date => n]
     */
    public static function stats(array $p, array $f = []): array
    {
        [$where, $args] = self::voteFilter($p, $f);
        $votes = Database::one("SELECT COUNT(*) n, SUM(user_id IS NOT NULL) m, MIN(created_at) first, MAX(created_at) last FROM cc_poll_votes v WHERE $where", $args);
        $out = ['voters' => (int)$votes['n'], 'members' => (int)$votes['m'], 'guests' => (int)$votes['n'] - (int)$votes['m'], 'first' => $votes['first'], 'last' => $votes['last'], 'questions' => [], 'days' => []];
        $counts = [];
        foreach (Database::all("SELECT a.question_id, a.option_id, COUNT(*) c, COUNT(DISTINCT a.vote_id) r FROM cc_poll_answers a JOIN cc_poll_votes v ON v.id=a.vote_id WHERE $where GROUP BY a.question_id, a.option_id", $args) as $r)
            $counts[(int)$r['question_id']][(int)$r['option_id']] = (int)$r['c'];
        $answered = [];
        foreach (Database::all("SELECT a.question_id, COUNT(DISTINCT a.vote_id) r FROM cc_poll_answers a JOIN cc_poll_votes v ON v.id=a.vote_id WHERE $where GROUP BY a.question_id", $args) as $r)
            $answered[(int)$r['question_id']] = (int)$r['r'];
        foreach (self::questions((int)$p['id']) as $q) {
            $qid = (int)$q['id'];
            $n = $answered[$qid] ?? 0;
            $q['answered'] = $n;
            $opts = [];
            $max = 0;
            foreach ($q['options'] as $o) {
                $c = $counts[$qid][(int)$o['id']] ?? 0;
                $max = max($max, $c);
                $opts[] = ['id' => (int)$o['id'], 'label' => $o['label'], 'image' => (string)($o['image'] ?? ''), 'count' => $c, 'pct' => $n ? round($c * 100 / $n, 1) : 0];
            }
            foreach ($opts as &$o) $o['top'] = $max > 0 && $o['count'] === $max;
            unset($o);
            if (($f['sort'] ?? '') === 'votes') usort($opts, fn($a, $b) => $b['count'] <=> $a['count']);
            $q['stats'] = $opts;
            if ($q['type'] === 'text') {
                $q['texts'] = Database::all("SELECT a.text, v.created_at, v.user_id FROM cc_poll_answers a JOIN cc_poll_votes v ON v.id=a.vote_id WHERE $where AND a.question_id=? AND a.text IS NOT NULL ORDER BY v.created_at DESC LIMIT 300", array_merge($args, [$qid]));
            }
            $out['questions'][] = $q;
        }
        foreach (Database::all("SELECT DATE(created_at) d, COUNT(*) n FROM cc_poll_votes v WHERE $where GROUP BY DATE(created_at) ORDER BY d", $args) as $r) $out['days'][$r['d']] = (int)$r['n'];
        return $out;
    }

    /** Condition SQL sur les votes (alias v) */
    public static function voteFilter(array $p, array $f): array
    {
        $w = ['v.poll_id=?'];
        $a = [(int)$p['id']];
        if (($f['who'] ?? '') === 'members') $w[] = 'v.user_id IS NOT NULL';
        if (($f['who'] ?? '') === 'guests') $w[] = 'v.user_id IS NULL';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['from'] ?? ''))) { $w[] = 'v.created_at >= ?'; $a[] = $f['from'] . ' 00:00:00'; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['to'] ?? ''))) { $w[] = 'v.created_at <= ?'; $a[] = $f['to'] . ' 23:59:59'; }
        if ((int)($f['opt'] ?? 0) > 0) { $w[] = 'v.id IN (SELECT vote_id FROM cc_poll_answers WHERE option_id=?)'; $a[] = (int)$f['opt']; }
        return [implode(' AND ', $w), $a];
    }

    /** Réponses une par une (pour le tableau et l'export) */
    public static function responses(array $p, array $f, int $limit = 50, int $offset = 0): array
    {
        [$where, $args] = self::voteFilter($p, $f);
        $votes = Database::all("SELECT v.id, v.user_id, v.created_at, u.firstname, u.lastname, u.email FROM cc_poll_votes v LEFT JOIN cc_users u ON u.id=v.user_id WHERE $where ORDER BY v.created_at DESC, v.id DESC LIMIT " . max(1, $limit) . " OFFSET " . max(0, $offset), $args);
        if (!$votes) return [];
        $ids = implode(',', array_map('intval', array_column($votes, 'id')));
        $ans = [];
        foreach (Database::all("SELECT a.vote_id, a.question_id, a.text, o.label FROM cc_poll_answers a LEFT JOIN cc_poll_options o ON o.id=a.option_id WHERE a.vote_id IN ($ids) ORDER BY o.position, o.id") as $r)
            $ans[(int)$r['vote_id']][(int)$r['question_id']][] = $r['text'] ?? $r['label'];
        foreach ($votes as &$v) $v['answers'] = $ans[(int)$v['id']] ?? [];
        return $votes;
    }

    // ── Affichage public ────────────────────────────────────────
    public static function when(string $dt): string
    {
        $t = strtotime($dt);
        $m = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        return (int)date('j', $t) . ' ' . $m[(int)date('n', $t)] . (date('Y', $t) !== date('Y') ? ' ' . date('Y', $t) : '') . ' à ' . date('H\hi', $t);
    }

    /**
     * Le sondage prêt à afficher. $ctx : page (titre déjà en haut de page), block (dans un article / une page), embed (iframe)
     * $notice : message affiché en haut (erreur ou merci)
     */
    public static function render(array $p, string $ctx = 'block', ?string $notice = null, bool $justVoted = false): string
    {
        $qs = self::questions((int)$p['id']);
        $voted = $justVoted || self::hasVoted($p);
        $why = $voted ? null : self::cannotVote($p);
        $st = self::state($p);
        $n = self::voters((int)$p['id']);
        $e = fn($s) => Helpers::e((string)$s);

        $meta = [];
        if ($st === 'open' && $p['ends_at']) $meta[] = 'Jusqu\'au ' . self::when((string)$p['ends_at']);
        if ($st === 'closed') $meta[] = 'Terminé' . ($p['closed_at'] || $p['ends_at'] ? ' le ' . self::when((string)($p['closed_at'] ?: $p['ends_at'])) : '');
        if ($st === 'scheduled') $meta[] = 'Ouvre le ' . self::when((string)$p['starts_at']);
        if ($p['audience'] === 'members') $meta[] = 'Réservé aux membres';
        if ($p['results_mode'] !== 'never') $meta[] = $n . ' participant' . ($n > 1 ? 's' : '');

        $h = '<div class="cc-poll cc-poll-' . $e($ctx) . '" id="cc-poll-' . (int)$p['id'] . '" data-id="' . (int)$p['id'] . '">';
        if ($ctx !== 'page') $h .= '<h2 class="cc-poll-title">' . $e($p['title']) . '</h2>';
        if ($ctx !== 'page' && trim((string)$p['description']) !== '') $h .= '<p class="cc-poll-desc">' . nl2br($e($p['description'])) . '</p>';
        if ($meta) $h .= '<div class="cc-poll-meta"><span class="cc-poll-st cc-poll-st-' . $st . '">' . $e(self::stateLabel($st)) . '</span>' . implode('', array_map(fn($m) => '<span>' . $e($m) . '</span>', $meta)) . '</div>';
        if ($notice !== null && $notice !== '') $h .= '<div class="cc-poll-notice' . ($justVoted ? ' ok' : '') . '" role="status">' . $e($notice) . '</div>';

        if ($voted || $why !== null) {
            if ($voted && !$justVoted) $h .= '<div class="cc-poll-done">Vous avez déjà répondu à ce sondage. Merci !</div>';
            if ($why === 'login') {
                $ret = urlencode((string)($_SERVER['REQUEST_URI'] ?? '/'));
                $h .= '<div class="cc-poll-done">Ce sondage est réservé aux membres du club. <a href="' . $e(u('/login?return=' . $ret)) . '"' . ($ctx === 'embed' ? ' target="_blank" rel="noopener"' : '') . '>Se connecter</a></div>';
            } elseif ($why !== null && $st !== 'closed') $h .= '<div class="cc-poll-done">' . $e($why) . '</div>';
            if (self::resultsVisible($p, $voted)) $h .= self::resultsHtml($p, $qs, $ctx);
            elseif ($voted || $st === 'closed') $h .= '<p class="cc-poll-later">' . ($p['results_mode'] === 'after_end' && $st !== 'closed' ? 'Les résultats seront visibles à la fin du sondage' . ($p['ends_at'] ? ', le ' . $e(self::when((string)$p['ends_at'])) : '') . '.' : 'Les résultats ne sont pas publiés.') . '</p>';
            return $h . '</div>' . self::assets();
        }

        // Formulaire
        $h .= '<form class="cc-poll-form" method="post" action="' . $e(u('/sondage-vote')) . '" novalidate>'
            . '<input type="hidden" name="poll" value="' . (int)$p['id'] . '"><input type="hidden" name="t" value="' . $e(self::formToken((int)$p['id'])) . '">'
            . '<input type="hidden" name="ctx" value="' . $e($ctx) . '"><input type="hidden" name="dev" value="">'
            . '<div class="cc-poll-hp" aria-hidden="true"><label>Ne pas remplir <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
        $num = count($qs) > 1;
        foreach ($qs as $i => $q) {
            $qid = (int)$q['id'];
            $hint = $q['type'] === 'multiple' ? ((int)$q['max_choices'] > 0 ? 'Jusqu\'à ' . (int)$q['max_choices'] . ' choix' : 'Plusieurs choix possibles') : '';
            $h .= '<fieldset class="cc-poll-q" data-q="' . $qid . '" data-type="' . $e($q['type']) . '" data-max="' . (int)$q['max_choices'] . '">'
                . '<legend>' . ($num ? '<span class="cc-poll-n">' . ($i + 1) . '</span>' : '') . '<span>' . $e($q['label']) . ($q['required'] ? '' : ' <em>(facultatif)</em>') . '</span></legend>';
            if (trim((string)$q['help']) !== '' || $hint !== '') $h .= '<p class="cc-poll-help">' . $e(trim($q['help'] . ($q['help'] && $hint ? ' · ' : '') . $hint)) . '</p>';
            if ($qi = self::img($q['image'] ?? '', $ctx)) $h .= '<button type="button" class="cc-poll-qimg" data-zoom="' . $e($qi) . '" aria-label="Agrandir l\'image"><img src="' . $e($qi) . '" alt="" loading="lazy"></button>';
            if ($q['type'] === 'text') {
                $h .= '<textarea name="q[' . $qid . ']" rows="3" maxlength="2000" placeholder="Votre réponse"' . ($q['required'] ? ' required' : '') . '></textarea>';
            } else {
                $withImg = (bool)array_filter($q['options'], fn($o) => self::img($o['image'] ?? '') !== '');
                $h .= '<div class="cc-poll-opts' . ($withImg ? ' cc-poll-grid' . (count($q['options']) === 2 || count($q['options']) === 4 ? ' g2' : '') : '') . '">';
                foreach ($q['options'] as $o) {
                    $oi = self::img($o['image'] ?? '', $ctx);
                    $h .= '<label class="cc-poll-opt' . ($withImg ? ' has-img' : '') . '"><input type="' . ($q['type'] === 'multiple' ? 'checkbox' : 'radio') . '" name="q[' . $qid . ']' . ($q['type'] === 'multiple' ? '[]' : '') . '" value="' . (int)$o['id'] . '">'
                        . ($withImg ? '<span class="cc-poll-pic">' . ($oi ? '<img src="' . $e($oi) . '" alt="" loading="lazy"><span class="cc-poll-zoom" role="button" tabindex="0" data-zoom="' . $e($oi) . '" aria-label="Agrandir"></span>' : '') . '</span>' : '')
                        . '<span class="cc-poll-mk"></span><span class="cc-poll-ol">' . $e($o['label']) . '</span></label>';
                }
                $h .= '</div>';
            }
            $h .= '</fieldset>';
        }
        $h .= '<div class="cc-poll-err" role="alert" hidden></div><button type="submit" class="cc-poll-go">Envoyer ma réponse</button>';
        if ($p['results_mode'] === 'after_vote') $h .= '<p class="cc-poll-foot">Les résultats s\'affichent après votre réponse.</p>';
        $h .= '</form>';
        if ($p['results_mode'] === 'always' && $n > 0) $h .= '<details class="cc-poll-peek"><summary>Voir les résultats actuels</summary>' . self::resultsHtml($p, $qs, $ctx) . '</details>';
        return $h . '</div>' . self::assets();
    }

    /** Résultats publics (barres) — les réponses écrites restent dans l'administration */
    public static function resultsHtml(array $p, ?array $qs = null, string $ctx = 'block'): string
    {
        $s = self::stats($p);
        $e = fn($x) => Helpers::e((string)$x);
        $h = '<div class="cc-poll-res">';
        foreach ($s['questions'] as $q) {
            $h .= '<div class="cc-poll-rq"><div class="cc-poll-rl">' . $e($q['label']) . '</div>';
            if ($q['type'] === 'text') { $h .= '<p class="cc-poll-help">' . (int)$q['answered'] . ' réponse' . ((int)$q['answered'] > 1 ? 's' : '') . ' écrite' . ((int)$q['answered'] > 1 ? 's' : '') . '</p></div>'; continue; }
            foreach ($q['stats'] as $o) {
                $pct = $o['pct'];
                $oi = self::img($o['image'] ?? '', $ctx);
                $h .= '<div class="cc-poll-bar' . ($o['top'] ? ' top' : '') . '"><div class="cc-poll-bt"><span>' . ($oi ? '<img class="cc-poll-th" src="' . $e($oi) . '" alt="" loading="lazy" data-zoom="' . $e($oi) . '">' : '') . $e($o['label']) . '</span><b>' . str_replace('.', ',', (string)round($pct)) . ' %</b></div>'
                    . '<div class="cc-poll-bg"><i style="width:' . max(0, min(100, $pct)) . '%"></i></div><small>' . $o['count'] . ' vote' . ($o['count'] > 1 ? 's' : '') . '</small></div>';
            }
            $h .= '</div>';
        }
        return $h . '<p class="cc-poll-total">' . $s['voters'] . ' participant' . ($s['voters'] > 1 ? 's' : '') . '</p></div>';
    }

    /** Styles et script (une fois par page) */
    public static function assets(): string
    {
        static $done = false;
        if ($done) return '';
        $done = true;
        return <<<'HTML'
<style>
.cc-poll{--pc:var(--color-primary,#e3122d);max-width:720px;margin:0 auto 1.75rem;background:#fff;color:#0f172a;border:1.5px solid #e2e8f0;border-radius:18px;padding:1.4rem;box-shadow:0 10px 30px -18px rgba(15,23,42,.35);text-align:left;font-size:1rem}
.cc-poll-page{box-shadow:none}
.cc-poll-title{font-family:var(--font-heading,inherit);font-size:1.35rem;line-height:1.25;margin:0 0 .35rem;color:#0f172a}
.cc-poll-desc{margin:0 0 .8rem;color:#475569;line-height:1.55;font-size:.95rem}
.cc-poll-meta{display:flex;flex-wrap:wrap;gap:.35rem .8rem;align-items:center;font-size:.8rem;color:#64748b;margin:0 0 1.1rem}
.cc-poll-st{font-weight:700;border-radius:999px;padding:.18rem .6rem;background:#f1f5f9;color:#334155}
.cc-poll-st-open{background:color-mix(in srgb,var(--pc) 12%,#fff);color:var(--pc)}.cc-poll-st-closed{background:#f1f5f9;color:#475569}
.cc-poll-q{border:0;margin:0 0 1.15rem;padding:0;min-width:0}
.cc-poll-q legend{display:flex;gap:.55rem;align-items:flex-start;font-weight:700;font-size:1rem;line-height:1.4;margin:0 0 .5rem;padding:0;color:#0f172a}
.cc-poll-q legend em{font-weight:400;color:#94a3b8;font-style:normal;font-size:.85rem}
.cc-poll-n{flex:none;width:24px;height:24px;border-radius:50%;display:grid;place-items:center;background:var(--pc);color:#fff;font-size:.75rem;margin-top:1px}
.cc-poll-help{margin:-.2rem 0 .55rem;font-size:.8rem;color:#64748b}
.cc-poll-opts{display:grid;gap:.45rem}
.cc-poll-opt{position:relative;display:flex;align-items:center;gap:.75rem;padding:.8rem .95rem;border:1.5px solid #e2e8f0;border-radius:13px;background:#fff;cursor:pointer;transition:border-color .15s,background .15s,transform .1s;margin:0;font-weight:500;color:#0f172a;text-transform:none;letter-spacing:normal;min-height:48px}
.cc-poll-opt:hover{border-color:#cbd5e1}.cc-poll-opt:active{transform:scale(.99)}
.cc-poll-opt input{position:absolute;opacity:0;pointer-events:none}
.cc-poll-mk{flex:none;width:20px;height:20px;border:2px solid #cbd5e1;border-radius:50%;display:grid;place-items:center;transition:.15s}
.cc-poll-opt input[type=checkbox]~.cc-poll-mk{border-radius:6px}
.cc-poll-opt input:checked~.cc-poll-mk{border-color:var(--pc);background:var(--pc);box-shadow:inset 0 0 0 3px #fff}
.cc-poll-opt input[type=checkbox]:checked~.cc-poll-mk{box-shadow:none;background:var(--pc) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23fff' stroke-width='3.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M5 12l5 5 9-10'/%3E%3C/svg%3E") center/14px no-repeat}
.cc-poll-opt:has(input:checked){border-color:var(--pc);background:color-mix(in srgb,var(--pc) 6%,#fff)}
.cc-poll-opt input:focus-visible~.cc-poll-mk{outline:2px solid var(--pc);outline-offset:3px}
.cc-poll-ol{line-height:1.35}
.cc-poll textarea{width:100%;box-sizing:border-box;border:1.5px solid #e2e8f0;border-radius:13px;padding:.75rem .9rem;font:inherit;font-size:.95rem;min-height:90px;resize:vertical;background:#fff;color:#0f172a}
.cc-poll textarea:focus{outline:none;border-color:var(--pc)}
.cc-poll-q.bad legend{color:#b91c1c}.cc-poll-q.bad .cc-poll-opt,.cc-poll-q.bad textarea{border-color:#fca5a5}
.cc-poll-hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.cc-poll-go{display:inline-flex;align-items:center;justify-content:center;width:100%;border:0;border-radius:999px;background:var(--pc);color:#fff;font:700 1rem/1 inherit;padding:1rem 1.4rem;cursor:pointer;min-height:52px;transition:filter .15s,transform .1s}
.cc-poll-go:hover{filter:brightness(1.07)}.cc-poll-go:active{transform:scale(.99)}.cc-poll-go:disabled{opacity:.6;cursor:wait}
.cc-poll-err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:12px;padding:.7rem .9rem;font-size:.88rem;margin:0 0 .8rem}
.cc-poll-err[hidden]{display:none}
.cc-poll-foot,.cc-poll-later{font-size:.8rem;color:#64748b;text-align:center;margin:.7rem 0 0}
.cc-poll-notice{border-radius:12px;padding:.75rem .95rem;font-size:.9rem;margin:0 0 1rem;background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.cc-poll-notice.ok{background:#f0fdf4;color:#166534;border-color:#bbf7d0;font-weight:600;animation:ccPollIn .4s ease}
.cc-poll-done{background:#f8fafc;border-radius:12px;padding:.8rem .95rem;font-size:.9rem;color:#334155;margin:0 0 1rem}
.cc-poll-done a{color:var(--pc);font-weight:700}
.cc-poll-res{display:grid;gap:1.1rem}
.cc-poll-rl{font-weight:700;margin:0 0 .55rem;line-height:1.4}
.cc-poll-bar{margin:0 0 .6rem}
.cc-poll-bt{display:flex;justify-content:space-between;gap:.8rem;font-size:.9rem;margin:0 0 .3rem}.cc-poll-bt b{flex:none}
.cc-poll-bg{height:12px;border-radius:999px;background:#f1f5f9;overflow:hidden}
.cc-poll-bg i{display:block;height:100%;border-radius:inherit;background:color-mix(in srgb,var(--pc) 45%,#cbd5e1);transform-origin:left;animation:ccPollBar .9s cubic-bezier(.2,.8,.2,1)}
.cc-poll-bar.top .cc-poll-bg i{background:var(--pc)}.cc-poll-bar.top .cc-poll-bt b{color:var(--pc)}
.cc-poll-bar small{font-size:.74rem;color:#94a3b8}
.cc-poll-total{margin:0;font-size:.82rem;color:#64748b;text-align:right}
.cc-poll-peek{margin-top:1rem;border-top:1px solid #f1f5f9;padding-top:.8rem}.cc-poll-peek summary{cursor:pointer;font-weight:600;font-size:.88rem;color:#475569;margin-bottom:.8rem}
.cc-poll-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:.6rem}.cc-poll-grid.g2{grid-template-columns:repeat(2,minmax(0,1fr))}
.cc-poll-opt.has-img{flex-direction:column;align-items:stretch;padding:.45rem .45rem .7rem;gap:.55rem;position:relative}
.cc-poll-opt.has-img .cc-poll-mk{position:absolute;top:.8rem;left:.8rem;z-index:2;background:#fff;box-shadow:0 1px 4px rgba(15,23,42,.3)}
.cc-poll-opt.has-img .cc-poll-ol{text-align:center;font-weight:600;padding:0 .3rem}
.cc-poll-pic{position:relative;display:block;aspect-ratio:1/1;border-radius:10px;overflow:hidden;background:#f1f5f9}
.cc-poll-pic img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .3s}
.cc-poll-opt.has-img:hover .cc-poll-pic img{transform:scale(1.04)}
.cc-poll-opt.has-img:has(input:checked){box-shadow:0 0 0 2px var(--pc)}
.cc-poll-opt.has-img input:checked~.cc-poll-mk{background:var(--pc);border-color:#fff;box-shadow:0 0 0 2px var(--pc),0 1px 4px rgba(15,23,42,.3)}
.cc-poll-opt.has-img input[type=checkbox]:checked~.cc-poll-mk{background:var(--pc) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23fff' stroke-width='3.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M5 12l5 5 9-10'/%3E%3C/svg%3E") center/14px no-repeat}
.cc-poll-zoom{position:absolute;right:.4rem;bottom:.4rem;width:32px;height:32px;border-radius:50%;background:rgba(15,23,42,.6) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23fff' stroke-width='2.2' stroke-linecap='round'%3E%3Ccircle cx='11' cy='11' r='6'/%3E%3Cpath d='M20 20l-4.5-4.5M11 8.5v5M8.5 11h5'/%3E%3C/svg%3E") center/18px no-repeat;cursor:zoom-in}
.cc-poll-qimg{display:block;width:100%;max-width:520px;margin:0 0 .7rem;padding:0;border:0;border-radius:12px;overflow:hidden;cursor:zoom-in;background:#f1f5f9}
.cc-poll-qimg img{display:block;width:100%;max-height:340px;object-fit:contain}
.cc-poll-th{width:30px;height:30px;border-radius:7px;object-fit:cover;vertical-align:middle;margin-right:.5rem;cursor:zoom-in}
.cc-poll-bt>span{display:flex;align-items:center}
.cc-poll-lb{position:fixed;inset:0;z-index:99999;background:rgba(2,6,23,.88);display:flex;align-items:center;justify-content:center;padding:1rem;cursor:zoom-out;animation:ccPollIn .2s ease}
.cc-poll-lb img{max-width:100%;max-height:100%;border-radius:12px;box-shadow:0 20px 60px rgba(0,0,0,.5)}
.cc-poll-embed{border:0;box-shadow:none;margin:0;max-width:none;padding:1.1rem}
@keyframes ccPollBar{from{transform:scaleX(0)}}
@keyframes ccPollIn{from{opacity:0;transform:translateY(-6px)}}
@media (max-width:560px){.cc-poll-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.cc-poll{padding:1.05rem;border-radius:14px}.cc-poll-embed{padding:.8rem}}
@media (prefers-reduced-motion:reduce){.cc-poll *{animation:none!important;transition:none!important}}
</style>
<script>
(function(){
  if(window.ccPollInit) return; window.ccPollInit=1;
  function dev(){ try{ var d=localStorage.getItem('cc_pv'); if(!/^[a-f0-9]{32}$/.test(d||'')){ d=''; var a=new Uint8Array(16); crypto.getRandomValues(a); for(var i=0;i<16;i++) d+=('0'+a[i].toString(16)).slice(-2); localStorage.setItem('cc_pv',d); } return d; }catch(e){ return ''; } }
  function size(){ if(window.parent!==window){ try{ parent.postMessage({ccPoll:1,h:document.documentElement.scrollHeight},'*'); }catch(e){} } }
  function bind(form){
    if(form.dataset.ok) return; form.dataset.ok=1;
    form.querySelector('[name=dev]').value=dev();
    form.addEventListener('change',function(e){
      var q=e.target.closest('.cc-poll-q'); if(!q) return; q.classList.remove('bad');
      var max=+q.dataset.max; if(q.dataset.type==='multiple'&&max>0){ var c=q.querySelectorAll('input:checked'); q.querySelectorAll('input[type=checkbox]').forEach(function(x){ x.disabled=!x.checked&&c.length>=max; }); }
    });
    form.addEventListener('submit',function(e){
      e.preventDefault();
      var err=form.querySelector('.cc-poll-err'), btn=form.querySelector('.cc-poll-go'), first=null;
      form.querySelectorAll('.cc-poll-q').forEach(function(q){
        var ok=q.dataset.type==='text'?(q.querySelector('textarea').value.trim()!==''||!q.querySelector('textarea[required]')):(!!q.querySelector('input:checked')||!!q.querySelector('legend em'));
        q.classList.toggle('bad',!ok); if(!ok&&!first) first=q;
      });
      if(first){ err.hidden=false; err.textContent='Répondez à toutes les questions obligatoires.'; first.scrollIntoView({behavior:'smooth',block:'center'}); size(); return; }
      err.hidden=true; btn.disabled=true; btn.textContent='Envoi…';
      fetch(form.action,{method:'POST',body:new FormData(form),credentials:'include',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}})
        .then(function(r){ return r.json(); })
        .then(function(j){
          if(j.html){ var box=form.closest('.cc-poll'), w=document.createElement('div'); w.innerHTML=j.html; var nb=w.querySelector('.cc-poll'); if(nb){ box.replaceWith(nb); var tp=nb.getBoundingClientRect().top; if(tp<90||tp>innerHeight) window.scrollBy({top:tp-100,behavior:'smooth'}); setTimeout(size,50); setTimeout(size,1000); return; } }
          btn.disabled=false; btn.textContent='Envoyer ma réponse'; err.hidden=false; err.textContent=j.error||'Erreur, réessayez.';
          if(j.q){ var q=form.querySelector('.cc-poll-q[data-q="'+j.q+'"]'); if(q){ q.classList.add('bad'); q.scrollIntoView({behavior:'smooth',block:'center'}); } }
          size();
        })
        .catch(function(){ btn.disabled=false; btn.textContent='Envoyer ma réponse'; err.hidden=false; err.textContent='Connexion impossible, réessayez.'; size(); });
    });
  }
  document.addEventListener('click',function(e){
    var z=e.target.closest('[data-zoom]'); if(!z||!z.closest('.cc-poll')) return;
    e.preventDefault(); e.stopPropagation();
    var lb=document.createElement('div'); lb.className='cc-poll-lb'; lb.innerHTML='<img alt="">'; lb.firstChild.src=z.dataset.zoom;
    lb.onclick=function(){ lb.remove(); }; document.body.appendChild(lb);
    document.addEventListener('keydown',function k(ev){ if(ev.key==='Escape'){ lb.remove(); document.removeEventListener('keydown',k); } });
  },true);
  function init(){ document.querySelectorAll('.cc-poll-form').forEach(bind); size(); }
  if(document.readyState!=='loading') init(); else document.addEventListener('DOMContentLoaded',init);
  window.addEventListener('load',size); window.addEventListener('resize',size);
})();
</script>
HTML;
    }

    /** Remplace [sondage:adresse] dans un texte d'article ou de page */
    public static function shortcodes(string $html): string
    {
        if (!str_contains($html, '[sondage')) return $html;
        return preg_replace_callback('~(?:<p>\s*)?\[sondage[:\s]+([a-z0-9-]{1,120})\](?:\s*</p>)?~i', function ($m) {
            $p = self::find(strtolower($m[1]));
            if (!$p || $p['status'] !== 'published') return (class_exists('Perm') && Perm::can('polls')) ? '<p style="color:#b91c1c">[Sondage « ' . Helpers::e($m[1]) . ' » introuvable ou non publié]</p>' : '';
            return self::render($p, 'block');
        }, $html);
    }

    /** Supprime un sondage et tout ce qui en dépend */
    public static function delete(int $id): void
    {
        $qids = array_map('intval', array_column(Database::all("SELECT id FROM cc_poll_questions WHERE poll_id=?", [$id]), 'id'));
        Database::run("DELETE a FROM cc_poll_answers a JOIN cc_poll_votes v ON v.id=a.vote_id WHERE v.poll_id=?", [$id]);
        Database::run("DELETE FROM cc_poll_votes WHERE poll_id=?", [$id]);
        if ($qids) Database::run("DELETE FROM cc_poll_options WHERE question_id IN (" . implode(',', $qids) . ")");
        Database::run("DELETE FROM cc_poll_questions WHERE poll_id=?", [$id]);
        Database::run("DELETE FROM cc_polls WHERE id=?", [$id]);
    }

    public static function resetVotes(int $id): void
    {
        Database::run("DELETE a FROM cc_poll_answers a JOIN cc_poll_votes v ON v.id=a.vote_id WHERE v.poll_id=?", [$id]);
        Database::run("DELETE FROM cc_poll_votes WHERE poll_id=?", [$id]);
    }
}
