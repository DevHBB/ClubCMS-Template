<?php
/**
 * ClubCMS — Migrations automatiques de la base
 *
 * Lit install/schema.sql (la référence) et met la base à niveau sans rien effacer :
 *  - crée les tables manquantes (CREATE TABLE IF NOT EXISTS)
 *  - ajoute les colonnes manquantes des tables existantes (ALTER TABLE ... ADD COLUMN)
 *  - rejoue les INSERT IGNORE (données de base : modules, types de planning...)
 *  - exécute les requêtes supplémentaires de install/migrations.php
 *
 * Lancé automatiquement quand schema.sql ou migrations.php change (après une mise à jour
 * GitHub ou un envoi FTP), et manuellement depuis Admin > Mise à jour.
 */
class Migrator
{
    /** Empreinte des fichiers de référence : si elle change, on migre. */
    public static function fingerprint(): string
    {
        $h = '';
        foreach (['/install/schema.sql', '/install/migrations.php'] as $f) {
            $p = CC_ROOT . $f;
            if (is_file($p)) $h .= md5_file($p);
        }
        return md5($h);
    }

    /** À appeler à chaque chargement : ne fait rien tant que rien n'a changé. */
    public static function autoRun(): void
    {
        try {
            $fp = self::fingerprint();
            if (Config::get('schema_fingerprint', '') === $fp) return;
            self::run();
            Config::set('schema_fingerprint', $fp, 'system');
        } catch (Throwable $e) {
            // Jamais bloquant pour le site
        }
    }

    /** Lance toutes les migrations. Retourne le détail [['ok'=>bool,'sql'=>..,'err'=>..], ...] */
    public static function run(): array
    {
        $log = [];
        $pdo = Database::get();
        $file = CC_ROOT . '/install/schema.sql';
        if (is_file($file)) {
            foreach (self::statements(file_get_contents($file)) as $sql) {
                if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\((.*)\)[^)]*$/is', $sql, $m)) {
                    $log[] = self::exec($pdo, $sql);
                    $log = array_merge($log, self::addMissingColumns($pdo, $m[1], $m[2]));
                } elseif (preg_match('/^INSERT\s+IGNORE/i', $sql)) {
                    $log[] = self::exec($pdo, $sql);
                }
            }
        }
        $extra = CC_ROOT . '/install/migrations.php';
        if (is_file($extra)) {
            $list = include $extra;
            if (is_array($list)) foreach ($list as $sql) $log[] = self::exec($pdo, $sql);
        }
        return $log;
    }

    /** Découpe un fichier SQL en requêtes (ignore les commentaires). */
    private static function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $out = [];
        foreach (explode(';', $sql) as $s) {
            $s = trim($s);
            if ($s !== '') $out[] = $s;
        }
        return $out;
    }

    /** Ajoute les colonnes décrites dans le CREATE TABLE mais absentes de la base. */
    private static function addMissingColumns(PDO $pdo, string $table, string $body): array
    {
        $log = [];
        try {
            $have = [];
            foreach ($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $have[strtolower($c['Field'])] = true;
            }
        } catch (Throwable $e) {
            return $log;
        }
        foreach (self::columnLines($body) as $line) {
            if (!preg_match('/^`?(\w+)`?\s+/', $line, $m)) continue;
            $col = strtolower($m[1]);
            if (in_array($col, ['primary', 'unique', 'key', 'index', 'constraint', 'foreign', 'fulltext'], true)) continue;
            if (isset($have[$col])) continue;
            // AUTO_INCREMENT impossible à ajouter seul : on l'ignore
            if (stripos($line, 'AUTO_INCREMENT') !== false) continue;
            $log[] = self::exec($pdo, "ALTER TABLE `$table` ADD COLUMN $line");
        }
        return $log;
    }

    /** Sépare les lignes de définition (en tenant compte des parenthèses : enum(...), decimal(10,2)). */
    private static function columnLines(string $body): array
    {
        $lines = []; $depth = 0; $cur = '';
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($ch === "'" ) $q = !($q ?? false);
            if (!empty($q)) { $cur .= $ch; continue; }
            if ($ch === '(') $depth++;
            if ($ch === ')') $depth--;
            if ($ch === ',' && $depth === 0) { $lines[] = trim($cur); $cur = ''; continue; }
            $cur .= $ch;
        }
        if (trim($cur) !== '') $lines[] = trim($cur);
        return $lines;
    }

    private static function exec(PDO $pdo, string $sql): array
    {
        try {
            $pdo->exec($sql);
            return ['ok' => true, 'sql' => $sql];
        } catch (Throwable $e) {
            return ['ok' => false, 'sql' => $sql, 'err' => $e->getMessage()];
        }
    }
}
