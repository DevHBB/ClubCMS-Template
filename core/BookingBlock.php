<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Liste noire des réservations (Planning > Liste noire)
 *
 * Une entrée = une valeur cherchée (email, nom, n° de licence, valeur d'un critère ou d'un champ du formulaire)
 * et ce qui se passe quand elle est trouvée : refus direct, ou réservation mise « à valider ».
 * La comparaison ignore majuscules, accents, espaces et ponctuation (« 123 456-A » = « 123456a »).
 */
final class BookingBlock
{
    /** Où chercher : clé => libellé (les critères s'ajoutent en « crit:<id> ») */
    public const FIELDS = [
        'any'     => 'Partout (tous les champs)',
        'email'   => 'Adresse email',
        'name'    => 'Nom et prénom',
        'license' => 'N° de licence (profil du membre)',
    ];

    public const ACTIONS = [
        'refuse'  => 'Refuser directement',
        'pending' => 'Mettre en attente de validation',
    ];

    public const DEFAULT_MESSAGE = 'Bonjour, désolé : votre inscription est impossible. Pour toute question, contactez le club.';

    public static function ensureTable(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            Database::run("CREATE TABLE IF NOT EXISTS cc_planning_blacklist (
                id INT AUTO_INCREMENT PRIMARY KEY,
                field VARCHAR(30) NOT NULL DEFAULT 'any',
                value VARCHAR(255) NOT NULL,
                norm VARCHAR(255) NOT NULL,
                action VARCHAR(10) NOT NULL DEFAULT 'refuse',
                note VARCHAR(255) DEFAULT NULL,
                hits INT NOT NULL DEFAULT 0,
                last_hit DATETIME DEFAULT NULL,
                created_by INT DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY norm (norm)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {}
    }

    /** Forme comparable : minuscules, sans accents, sans espaces ni ponctuation */
    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : false;
        if (is_string($t) && $t !== '') $s = $t;
        return preg_replace('/[^a-z0-9@]+/', '', $s);
    }

    /** Mots triés : « Jean Dupont » = « DUPONT jean » (l'ordre des mots ne compte pas) */
    public static function words(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : false;
        if (is_string($t) && $t !== '') $s = $t;
        $w = preg_split('/[^a-z0-9@]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
        sort($w);
        return implode('', $w);
    }

    /** Variantes d'un nom : écrit tel quel et mots triés */
    private static function names(string $a, string $b = ''): array
    {
        $out = [];
        foreach ([self::norm(trim("$a $b")), self::words("$a $b")] as $k) if ($k !== '') $out[$k] = true;
        return array_keys($out);
    }

    /**
     * Cherche la personne qui réserve dans la liste noire.
     * $who : ['email','firstname','lastname','guest_name','license','user_id'] ; $criteria : [id => ['value'=>…]] ; $fields : champs du formulaire du créneau.
     * Retourne l'entrée trouvée (le refus passe avant la mise en attente) ou null.
     */
    public static function check(array $who, array $criteria = [], array $fields = []): ?array
    {
        self::ensureTable();
        try { $list = Database::all("SELECT * FROM cc_planning_blacklist"); } catch (Throwable $e) { return null; }
        if (!$list) return null;

        // Ce que la personne a donné, rangé par endroit
        $have = ['email' => [], 'name' => [], 'license' => []];
        if (($e = self::norm((string)($who['email'] ?? ''))) !== '') $have['email'][] = $e;
        foreach (self::names((string)($who['firstname'] ?? ''), (string)($who['lastname'] ?? '')) as $n) $have['name'][] = $n;
        if (!empty($who['guest_name'])) foreach (self::names((string)$who['guest_name']) as $n) $have['name'][] = $n;
        if (($l = self::norm((string)($who['license'] ?? ''))) !== '') $have['license'][] = $l;
        foreach ($criteria as $cid => $cv) {
            $v = self::norm((string)(is_array($cv) ? ($cv['value'] ?? '') : $cv));
            if ($v !== '') $have['crit:' . (int)$cid][] = $v;
        }
        // Valeurs déjà enregistrées par un membre (ex. sa licence donnée à une réservation précédente)
        if (!empty($who['user_id'])) {
            try {
                foreach (Database::all("SELECT criteria_id, value FROM cc_planning_criteria_values WHERE user_id=?", [(int)$who['user_id']]) as $r) {
                    $v = self::norm((string)$r['value']);
                    if ($v !== '') $have['crit:' . (int)$r['criteria_id']][] = $v;
                }
            } catch (Throwable $e) {}
        }
        $any = [];
        foreach ($have as $vals) foreach ($vals as $v) $any[$v] = true;
        foreach ($fields as $v) if (is_scalar($v) && ($v = self::norm((string)$v)) !== '') $any[$v] = true;

        $found = null;
        foreach ($list as $b) {
            $n = (string)$b['norm'];
            if ($n === '') continue;
            $keys = array_unique([$n, self::words((string)$b['value'])]);
            $pool = $b['field'] === 'any' ? array_keys($any) : ($have[$b['field']] ?? []);
            $hit = (bool)array_intersect($keys, $pool);
            if (!$hit) continue;
            if (!$found || ($b['action'] === 'refuse' && $found['action'] !== 'refuse')) $found = $b;
        }
        if ($found) {
            try { Database::run("UPDATE cc_planning_blacklist SET hits=hits+1, last_hit=NOW() WHERE id=?", [(int)$found['id']]); } catch (Throwable $e) {}
        }
        return $found;
    }

    /** Message montré à la personne refusée */
    public static function message(): string
    {
        $m = trim((string)Config::get('planning_bl_message', ''));
        return $m !== '' ? $m : self::DEFAULT_MESSAGE;
    }

    /** Libellé de l'endroit cherché */
    public static function fieldLabel(string $field, array $criteria = []): string
    {
        if (isset(self::FIELDS[$field])) return self::FIELDS[$field];
        if (str_starts_with($field, 'crit:')) {
            foreach ($criteria as $c) if ('crit:' . (int)$c['id'] === $field) return 'Critère « ' . $c['name'] . ' »';
            return 'Critère supprimé';
        }
        return $field;
    }
}
