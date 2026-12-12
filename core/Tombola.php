<?php
/**
 * ClubCMS — Tombola : qui peut participer (y compris selon les créneaux réservés) et conditions à remplir
 */
class Tombola
{
    public const WHO = [
        'all'      => 'Tout le monde (même sans compte)',
        'members'  => 'Les membres du club',
        'slots'    => 'Les membres inscrits à certaines dates',
        'benevole' => 'Les bénévoles (et plus)',
        'coach'    => 'Les coachs (et plus)',
        'admin'    => "L'équipe d'administration",
    ];

    /** Mise à jour des colonnes (anciennes installations) */
    public static function migrate(): void
    {
        static $done = false;
        if ($done) return; $done = true;
        try { Database::run("ALTER TABLE cc_tombola MODIFY COLUMN participation VARCHAR(20) DEFAULT 'all'"); } catch (Throwable $e) {}
        try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS elig_rule TEXT DEFAULT NULL"); } catch (Throwable $e) {}
        try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS conditions TEXT DEFAULT NULL"); } catch (Throwable $e) {}
    }

    /** Règle « inscrits à certaines dates » : types de créneaux + période */
    public static function rule(array $t): array
    {
        $r = json_decode((string)($t['elig_rule'] ?? ''), true);
        $r = is_array($r) ? $r : [];
        return ['types' => array_values(array_filter((array)($r['types'] ?? []), 'is_string')),
            'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($r['from'] ?? '')) ? $r['from'] : '',
            'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($r['to'] ?? '')) ? $r['to'] : ''];
    }

    /** Conditions à remplir : [label, url, ask] */
    public static function conditions(array $t): array
    {
        $c = json_decode((string)($t['conditions'] ?? ''), true);
        $out = [];
        foreach (is_array($c) ? $c : [] as $x) {
            $l = trim((string)($x['label'] ?? ''));
            if ($l === '') continue;
            $url = trim((string)($x['url'] ?? ''));
            $out[] = ['label' => $l, 'url' => preg_match('~^https?://~i', $url) ? $url : '', 'ask' => trim((string)($x['ask'] ?? ''))];
        }
        return $out;
    }

    /** Les créneaux qui comptent pour la règle (requête SQL + paramètres) */
    private static function slotWhere(array $r): array
    {
        $w = "s.id=b.slot_id AND b.status='confirmed'"; $p = [];
        if ($r['types']) { $w .= " AND s.type IN (" . implode(',', array_fill(0, count($r['types']), '?')) . ")"; $p = array_merge($p, $r['types']); }
        if ($r['from'] !== '') { $w .= " AND s.date_start >= ?"; $p[] = $r['from'] . ' 00:00:00'; }
        if ($r['to'] !== '') { $w .= " AND s.date_start <= ?"; $p[] = $r['to'] . ' 23:59:59'; }
        return [$w, $p];
    }

    /** Une personne peut-elle participer ? [oui/non, explication si non] */
    public static function eligible(array $t, ?array $user): array
    {
        $who = (string)($t['participation'] ?? 'all');
        if ($who === 'all') return [true, ''];
        if (!$user) return [false, 'Connectez-vous avec votre compte membre pour participer.'];
        $role = (string)($user['role'] ?? 'member');
        if (in_array($who, ['benevole', 'coach', 'admin'], true)) return Auth::hasRole($who) ? [true, ''] : [false, 'Cette tombola est réservée à une partie de l\'équipe.'];
        if ($who === 'slots') {
            [$w, $p] = self::slotWhere(self::rule($t));
            $ok = (bool)Database::scalar("SELECT 1 FROM cc_planning_bookings b JOIN cc_planning_slots s ON $w WHERE b.user_id=? LIMIT 1", array_merge($p, [(int)$user['id']]));
            return $ok ? [true, ''] : [false, 'Pour participer, il faut être inscrit à ' . self::ruleText($t) . '.'];
        }
        return [true, ''];
    }

    /** Phrase lisible de la règle : « un roulage libre ou un cours de pilotage entre le 1er et le 31 décembre 2026 » */
    public static function ruleText(array $t): string
    {
        $r = self::rule($t);
        $labels = [];
        try { foreach (Database::all("SELECT slug, label FROM cc_planning_types") as $x) $labels[$x['slug']] = $x['label']; } catch (Throwable $e) {}
        $what = $r['types'] ? implode(' ou ', array_map(fn($s) => mb_strtolower($labels[$s] ?? $s), $r['types'])) : 'un créneau du planning';
        $f = fn($d) => (int)date('j', strtotime($d)) . (date('j', strtotime($d)) === '1' ? 'er' : '') . ' ' . ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'][(int)date('n', strtotime($d)) - 1] . ' ' . date('Y', strtotime($d));
        $when = $r['from'] && $r['to'] ? ' entre le ' . $f($r['from']) . ' et le ' . $f($r['to']) : ($r['from'] ? ' à partir du ' . $f($r['from']) : ($r['to'] ? ' jusqu\'au ' . $f($r['to']) : ''));
        return ($r['types'] ? 'un ' : '') . $what . $when;
    }

    /** Membres concernés par la règle (pour les inscrire d'office) */
    public static function eligibleMembers(array $t): array
    {
        $who = (string)($t['participation'] ?? 'all');
        if ($who === 'slots') {
            [$w, $p] = self::slotWhere(self::rule($t));
            return Database::all("SELECT DISTINCT u.id, u.firstname, u.lastname, u.email FROM cc_planning_bookings b JOIN cc_planning_slots s ON $w JOIN cc_users u ON u.id=b.user_id WHERE u.status='active' ORDER BY u.firstname", $p);
        }
        $roles = ['members' => null, 'all' => null, 'benevole' => ['benevole', 'coach', 'admin', 'superadmin'], 'coach' => ['coach', 'admin', 'superadmin'], 'admin' => ['admin', 'superadmin']][$who] ?? null;
        if ($roles) return Database::all("SELECT id, firstname, lastname, email FROM cc_users WHERE status='active' AND role IN ('" . implode("','", $roles) . "') ORDER BY firstname");
        return Database::all("SELECT id, firstname, lastname, email FROM cc_users WHERE status='active' ORDER BY firstname");
    }

    /** Réponses aux conditions envoyées par le formulaire — [réponses, erreur] */
    public static function answers(array $t, array $post): array
    {
        $out = [];
        foreach (self::conditions($t) as $i => $c) {
            if (empty($post['cond'][$i])) return [[], 'Cochez toutes les conditions pour participer.'];
            $a = '';
            if ($c['ask'] !== '') {
                $a = mb_substr(trim(strip_tags((string)($post['cond_ans'][$i] ?? ''))), 0, 200);
                if ($a === '') return [[], 'Répondez à : « ' . $c['ask'] . ' ».'];
            }
            $out[$c['label']] = $a !== '' ? $a : 'Fait';
        }
        return [$out, ''];
    }

    /** Tirage équitable (un ticket = une chance) */
    public static function draw(array $parts): ?array
    {
        $total = 0;
        foreach ($parts as $p) $total += max(1, (int)$p['tickets']);
        if ($total < 1) return null;
        $n = random_int(1, $total);
        foreach ($parts as $p) { $n -= max(1, (int)$p['tickets']); if ($n <= 0) return $p; }
        return end($parts) ?: null;
    }
}
