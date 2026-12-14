<?php
/**
 * ClubCMS — Tâches automatiques (sans cron obligatoire)
 *  - rappels par email : licence bientôt expirée / expirée, roulage réservé le lendemain
 *  - sauvegarde automatique de la base (quotidienne ou hebdomadaire, avec rotation)
 *
 * Déclenchement : au plus une fois par heure, APRÈS l'envoi de la page au visiteur
 * (aucun ralentissement), ou par une adresse « cron » protégée par une clé secrète.
 */
class Scheduler
{
    private const MAX_MAILS = 40; // par passage : le reste part au passage suivant

    /** Appelé à chaque page publique : programme un passage si le dernier date de plus d'une heure */
    public static function tick(): void
    {
        try {
            if ((int)Config::get('sched_last_tick', 0) > time() - 3600) return;
            // Verrou : une seule requête lance le passage
            if (!Database::run("UPDATE cc_config SET `value`=? WHERE `key`='sched_last_tick' AND `value`=?", [(string)time(), (string)Config::get('sched_last_tick', '0')])) {
                if (Config::get('sched_last_tick') === null) Config::set('sched_last_tick', (string)time(), 'system'); else return;
            }
        } catch (Throwable $e) { return; }
        register_shutdown_function(function () {
            Helpers::afterResponse();
            @set_time_limit(120);
            Scheduler::run();
        });
    }

    /** Adresse cron : /index.php?route=taches-auto&cle=XXXX */
    public static function cronEndpoint(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        $key = (string)Config::get('cron_key', '');
        if ($key === '' || !hash_equals($key, (string)($_GET['cle'] ?? ''))) { http_response_code(403); echo "Clé invalide\n"; exit; }
        @set_time_limit(300);
        Config::set('sched_last_tick', (string)time(), 'system');
        $r = self::run();
        echo "OK\n" . implode("\n", $r) . "\n";
        exit;
    }

    public static function cronKey(): string
    {
        $k = (string)Config::get('cron_key', '');
        if ($k === '') { $k = bin2hex(random_bytes(16)); Config::set('cron_key', $k, 'system'); }
        return $k;
    }

    public static function run(): array
    {
        $log = [];
        try { $log[] = 'Rappels : ' . self::reminders() . ' email(s)'; } catch (Throwable $e) { error_log('Rappels auto : ' . $e->getMessage()); }
        try { $b = self::autoBackup(); if ($b) $log[] = 'Sauvegarde : ' . $b; } catch (Throwable $e) { error_log('Sauvegarde auto : ' . $e->getMessage()); }
        // News de l'accueil : publications faites directement sur Facebook / Instagram
        try { if (class_exists('News') && News::importOn()) { $n = News::sync(); if ($n) $log[] = 'News importées : ' . $n; } } catch (Throwable $e) { error_log('News auto : ' . $e->getMessage()); }
        // Boutique : paiements en ligne abandonnés -> commande annulée, articles remis en vente
        try { if (class_exists('Shop')) { $x = Shop::expirePending(); if ($x) $log[] = 'Commandes non payées annulées : ' . $x; } } catch (Throwable $e) { error_log('Boutique auto : ' . $e->getMessage()); }
        try { Config::set('sched_last_run', date('Y-m-d H:i:s'), 'system'); } catch (Throwable $e) {}
        return $log;
    }

    // ── Rappels ──────────────────────────────────────────────────
    private static function once(string $kind, int $refId, int $userId, string $refDate): bool
    {
        // true = pas encore envoyé (et désormais réservé)
        return Database::run("INSERT IGNORE INTO cc_reminders_sent (kind, ref_id, user_id, ref_date, sent_at) VALUES (?,?,?,?,NOW())",
            [$kind, $refId, $userId, $refDate]) > 0;
    }

    public static function reminders(): int
    {
        $sent = 0;
        $club = (string)Config::get('club_name', 'Le club');
        $base = Seo::origin();

        // 1) Licence : J-30 (réglable), J-7, puis le lendemain de l'expiration
        if (Config::get('rem_licence_on', '1') === '1') {
            $first = max(1, min(90, (int)Config::get('rem_licence_days', 30)));
            $rows = Database::all("SELECT id, email, firstname, license_expiry FROM cc_users
                WHERE status='active' AND license_expiry IS NOT NULL AND license_status IN ('valid','pending','expired')
                  AND license_expiry BETWEEN (CURDATE() - INTERVAL 3 DAY) AND (CURDATE() + INTERVAL ? DAY)", [$first]);
            foreach ($rows as $u) {
                if ($sent >= self::MAX_MAILS) break;
                $days = (int)floor((strtotime($u['license_expiry']) - strtotime(date('Y-m-d'))) / 86400);
                $kind = $days < 0 ? 'lic_expired' : ($days <= 7 ? 'lic_7' : 'lic_30');
                if (!self::once($kind, 0, (int)$u['id'], $u['license_expiry'])) continue;
                if ($days < 0) {
                    Database::run("UPDATE cc_users SET license_status='expired' WHERE id=? AND license_status='valid'", [$u['id']]);
                    $title = 'Votre licence a expiré';
                    $txt = 'Votre licence a expiré le <strong>' . date('d/m/Y', strtotime($u['license_expiry'])) . '</strong>. Pensez à la renouveler auprès de la FFM puis à déposer la nouvelle sur votre espace membre pour continuer à rouler.';
                } else {
                    $title = 'Votre licence expire bientôt';
                    $txt = 'Votre licence expire le <strong>' . date('d/m/Y', strtotime($u['license_expiry'])) . '</strong> (dans ' . $days . ' jour' . ($days > 1 ? 's' : '') . '). Pensez à la renouveler auprès de la FFM, puis à déposer la nouvelle sur votre espace membre.';
                }
                Mailer::send($u['email'], (string)$u['firstname'], $title . ' - ' . $club, Mailer::template($title,
                    '<p>Bonjour ' . htmlspecialchars((string)$u['firstname']) . ',</p><p>' . $txt . '</p>'
                    . '<p><a href="' . htmlspecialchars($base . u('/membre/licence')) . '" style="display:inline-block;background:#e3122d;color:#fff;padding:.7rem 1.4rem;border-radius:999px;text-decoration:none;font-weight:700">Mettre à jour ma licence</a></p>'));
                $sent++;
            }
        }

        // 2) Roulage / séance réservé(e) demain
        if (Config::get('rem_slot_on', '1') === '1') {
            $rows = Database::all("SELECT b.id AS bid, b.user_id, b.guest_name, b.guest_email, s.id AS sid, s.title, s.date_start, s.date_end,
                       u.email, u.firstname
                FROM cc_planning_bookings b
                JOIN cc_planning_slots s ON s.id=b.slot_id
                LEFT JOIN cc_users u ON u.id=b.user_id
                WHERE DATE(s.date_start) = CURDATE() + INTERVAL 1 DAY AND s.published=1
                  AND b.is_waitlist=0 AND b.status IN ('confirmed','approved','validated')");
            foreach ($rows as $b) {
                if ($sent >= self::MAX_MAILS) break;
                $to = $b['email'] ?: $b['guest_email']; $name = $b['firstname'] ?: (string)$b['guest_name'];
                if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) continue;
                if (!self::once('slot_d1', (int)$b['bid'], (int)$b['user_id'], substr($b['date_start'], 0, 10))) continue;
                $when = 'demain ' . self::frDate($b['date_start']) . ' de ' . date('H\hi', strtotime($b['date_start'])) . ' à ' . date('H\hi', strtotime($b['date_end']));
                Mailer::send($to, $name, 'Rappel : ' . $b['title'] . ' demain - ' . $club, Mailer::template('À demain sur la piste !',
                    '<p>Bonjour ' . htmlspecialchars($name) . ',</p><p>Petit rappel : vous êtes inscrit(e) à <strong>' . htmlspecialchars($b['title']) . '</strong>, ' . $when . '.</p>'
                    . '<p>Pensez à votre licence, votre équipement et à vérifier la météo. En cas d\'empêchement, annulez votre réservation pour libérer la place.</p>'
                    . '<p><a href="' . htmlspecialchars($base . u('/planning')) . '" style="display:inline-block;background:#e3122d;color:#fff;padding:.7rem 1.4rem;border-radius:999px;text-decoration:none;font-weight:700">Voir le planning</a></p>'));
                $sent++;
            }
        }
        if (random_int(1, 20) === 1) Database::run("DELETE FROM cc_reminders_sent WHERE sent_at < NOW() - INTERVAL 400 DAY");
        return $sent;
    }

    private static function frDate(string $dt): string
    {
        $j = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
        $m = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $t = strtotime($dt);
        return $j[(int)date('w', $t)] . ' ' . (int)date('j', $t) . ' ' . $m[(int)date('n', $t)];
    }

    // ── Sauvegardes ──────────────────────────────────────────────
    private static function autoBackup(): ?string
    {
        $freq = (string)Config::get('backup_freq', 'off');
        if (!in_array($freq, ['daily', 'weekly'], true)) return null;
        $last = (string)Database::scalar("SELECT MAX(created_at) FROM cc_backups WHERE type='auto'");
        $gap = $freq === 'daily' ? 86400 - 3600 : 7 * 86400 - 3600;
        if ($last && strtotime($last) > time() - $gap) return null;
        $f = self::backup('auto');
        // Rotation : on garde les N dernières sauvegardes automatiques
        $keep = max(2, min(60, (int)Config::get('backup_keep', 10)));
        $old = Database::all("SELECT id, filename FROM cc_backups WHERE type='auto' ORDER BY created_at DESC, id DESC LIMIT 1000 OFFSET " . $keep);
        foreach ($old as $o) {
            if (preg_match('/^backup_[\w-]+\.sql$/', $o['filename'])) @unlink(CC_ROOT . '/uploads/backups/' . $o['filename']);
            Database::run("DELETE FROM cc_backups WHERE id=?", [$o['id']]);
        }
        return $f;
    }

    /** Crée une sauvegarde SQL complète (écrite au fil de l'eau : pas de saturation mémoire) ; renvoie le nom du fichier */
    public static function backup(string $type = 'manual'): string
    {
        $dir = CC_ROOT . '/uploads/backups/';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (is_writable($dir) && !is_file($dir . '.htaccess')) @file_put_contents($dir . '.htaccess', Security::DENY_HTACCESS);
        if (!is_file($dir . 'index.html')) @file_put_contents($dir . 'index.html', '');
        $filename = 'backup_' . date('Y-m-d_H-i-s') . '_' . bin2hex(random_bytes(8)) . '.sql';
        $fh = fopen($dir . $filename, 'wb');
        if (!$fh) throw new RuntimeException('Dossier uploads/backups non accessible en écriture');
        $pdo = Database::get();
        fwrite($fh, "-- ClubCMS Backup (" . $type . ") - " . date('Y-m-d H:i:s') . "\n-- Database: " . DB_NAME . "\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        foreach ($pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $t = str_replace('`', '``', $table);
            $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM);
            fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n" . $create[1] . ";\n\n");
            $st = $pdo->query("SELECT * FROM `$t`", PDO::FETCH_ASSOC);
            $cols = null;
            while ($row = $st->fetch()) {
                if ($cols === null) $cols = '`' . implode('`,`', array_map(fn($c) => str_replace('`', '``', $c), array_keys($row))) . '`';
                fwrite($fh, "INSERT INTO `$t` ($cols) VALUES (" . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ");\n");
            }
            if ($cols !== null) fwrite($fh, "\n");
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        $size = (int)filesize($dir . $filename);
        Database::run("INSERT INTO cc_backups (filename,size,type) VALUES (?,?,?)", [$filename, $size, $type]);
        if (class_exists('ActivityLog')) { try { ActivityLog::log('backup_created', 'backup', 0, ['filename' => $filename, 'size' => $size, 'type' => $type]); } catch (Throwable $e) {} }
        return $filename;
    }
}
