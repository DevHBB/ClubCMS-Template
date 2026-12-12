<?php
/**
 * ClubCMS — Espace membres : annuaire, messages privés, discussion du club, notifications
 */
class Community
{
    public const MAX_LEN = 2000;

    public static function enabled(): bool
    {
        return (string)Config::get('community_enabled', '1') !== '0';
    }

    /** Peut modérer la discussion du club */
    public static function canModerate(): bool
    {
        return Auth::role() === 'superadmin' || (class_exists('Perm') && Perm::can('users'));
    }

    /** Champs publics d'un membre */
    private static function pub(array $u): array
    {
        return ['id' => (int)$u['id'], 'name' => trim($u['firstname'] . ' ' . $u['lastname']), 'first' => (string)$u['firstname'],
            'av' => Helpers::avatarUrl($u), 'ini' => Helpers::initials($u), 'role' => (string)($u['role'] ?? 'member')];
    }

    /** Les deux personnes se sont-elles bloquées (dans un sens ou l'autre) ? */
    public static function blocked(int $a, int $b): bool
    {
        return (bool)Database::scalar("SELECT 1 FROM cc_user_blocks WHERE (user_id=? AND blocked_id=?) OR (user_id=? AND blocked_id=?) LIMIT 1", [$a, $b, $b, $a]);
    }

    public static function iBlocked(int $me, int $other): bool
    {
        return (bool)Database::scalar("SELECT 1 FROM cc_user_blocks WHERE user_id=? AND blocked_id=?", [$me, $other]);
    }

    public static function block(int $me, int $other, bool $on): void
    {
        if ($me === $other) return;
        if ($on) Database::run("INSERT IGNORE INTO cc_user_blocks (user_id, blocked_id) VALUES (?,?)", [$me, $other]);
        else Database::run("DELETE FROM cc_user_blocks WHERE user_id=? AND blocked_id=?", [$me, $other]);
    }

    /** Annuaire : membres actifs au profil public */
    public static function directory(int $me, string $q = '', int $page = 0, int $per = 48): array
    {
        $w = "u.status='active' AND u.public_profile=1 AND TRIM(CONCAT(COALESCE(u.firstname,''),COALESCE(u.lastname,'')))<>'' AND u.id<>? AND NOT EXISTS (SELECT 1 FROM cc_user_blocks b WHERE (b.user_id=? AND b.blocked_id=u.id) OR (b.user_id=u.id AND b.blocked_id=?))";
        $p = [$me, $me, $me];
        $q = trim(mb_substr($q, 0, 60));
        if ($q !== '') {
            foreach (preg_split('/\s+/', $q) as $t) { $w .= " AND (u.firstname LIKE ? OR u.lastname LIKE ?)"; $l = '%' . addcslashes($t, '%_\\') . '%'; $p[] = $l; $p[] = $l; }
        }
        $total = (int)Database::scalar("SELECT COUNT(*) FROM cc_users u WHERE $w", $p);
        $rows = Database::all("SELECT u.id, u.firstname, u.lastname, u.avatar, u.role, u.created_at FROM cc_users u WHERE $w ORDER BY u.firstname, u.lastname LIMIT " . (int)$per . " OFFSET " . (int)($page * $per), $p);
        return ['total' => $total, 'pages' => max(1, (int)ceil($total / $per)), 'items' => array_map(fn($u) => self::pub($u) + ['since' => substr((string)$u['created_at'], 0, 4)], $rows)];
    }

    /** Une personne à qui écrire (ou null si impossible) */
    public static function contact(int $me, int $other): ?array
    {
        if ($other === $me || $other <= 0) return null;
        $u = Database::one("SELECT id, firstname, lastname, avatar, role, status, public_profile FROM cc_users WHERE id=?", [$other]);
        if (!$u || $u['status'] !== 'active') return null;
        // profil privé : seulement s'il y a déjà une conversation
        if (!(int)$u['public_profile'] && !Database::scalar("SELECT 1 FROM cc_pm WHERE (from_id=? AND to_id=?) OR (from_id=? AND to_id=?) LIMIT 1", [$me, $other, $other, $me])) return null;
        return self::pub($u) + ['blocked' => self::iBlocked($me, $other), 'blocked_me' => self::iBlocked($other, $me)];
    }

    /** Trop de messages en peu de temps ? */
    private static function flood(int $me): bool
    {
        $n = (int)Database::scalar("SELECT COUNT(*) FROM cc_pm WHERE from_id=? AND created_at > (NOW() - INTERVAL 1 MINUTE)", [$me])
           + (int)Database::scalar("SELECT COUNT(*) FROM cc_member_chat WHERE user_id=? AND created_at > (NOW() - INTERVAL 1 MINUTE)", [$me]);
        return $n >= 20;
    }

    public static function clean(string $body): string
    {
        $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace("\r\n", "\n", $body)) ?? '';
        return trim(mb_substr($body, 0, self::MAX_LEN));
    }

    /** Envoyer un message privé — renvoie un message d'erreur ou '' */
    public static function send(int $me, int $to, string $body): string
    {
        $body = self::clean($body);
        if ($body === '') return 'Message vide.';
        if (!self::contact($me, $to)) return "Cette personne ne peut pas recevoir de message.";
        if (self::blocked($me, $to)) return "Vous ne pouvez pas écrire à cette personne.";
        if (self::flood($me)) return 'Trop de messages d\'un coup, patientez une minute.';
        Database::run("INSERT INTO cc_pm (from_id, to_id, body) VALUES (?,?,?)", [$me, $to, $body]);
        return '';
    }

    /** Conversations de la personne */
    public static function threads(int $me): array
    {
        $rows = Database::all("SELECT p.*, IF(p.from_id=?, p.to_id, p.from_id) AS other FROM cc_pm p
            JOIN (SELECT MAX(id) mid FROM cc_pm WHERE from_id=? OR to_id=? GROUP BY IF(from_id=?, to_id, from_id)) x ON x.mid=p.id
            ORDER BY p.id DESC LIMIT 100", [$me, $me, $me, $me]);
        if (!$rows) return [];
        $ids = array_map(fn($r) => (int)$r['other'], $rows);
        $users = [];
        foreach (Database::all("SELECT id, firstname, lastname, avatar, role, status FROM cc_users WHERE id IN (" . implode(',', $ids) . ")") as $u) $users[(int)$u['id']] = $u;
        $unread = [];
        foreach (Database::all("SELECT from_id, COUNT(*) n FROM cc_pm WHERE to_id=? AND read_at IS NULL GROUP BY from_id", [$me]) as $r) $unread[(int)$r['from_id']] = (int)$r['n'];
        $out = [];
        foreach ($rows as $r) {
            $o = (int)$r['other'];
            if (!isset($users[$o])) continue;
            $out[] = self::pub($users[$o]) + ['last' => mb_substr($r['body'], 0, 90), 'mine' => (int)$r['from_id'] === $me, 'ts' => strtotime($r['created_at']),
                'unread' => $unread[$o] ?? 0, 'gone' => $users[$o]['status'] !== 'active'];
        }
        return $out;
    }

    /** Messages avec une personne (et marque comme lus ceux reçus) */
    public static function thread(int $me, int $other, int $since = 0): array
    {
        $rows = Database::all("SELECT id, from_id, body, created_at, read_at FROM cc_pm WHERE ((from_id=? AND to_id=?) OR (from_id=? AND to_id=?)) AND id>? ORDER BY id DESC LIMIT 200",
            [$me, $other, $other, $me, $since]);
        $rows = array_reverse($rows);
        Database::run("UPDATE cc_pm SET read_at=NOW() WHERE to_id=? AND from_id=? AND read_at IS NULL", [$me, $other]);
        $seen = (int)Database::scalar("SELECT COALESCE(MAX(id),0) FROM cc_pm WHERE from_id=? AND to_id=? AND read_at IS NOT NULL", [$me, $other]);
        return ['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'mine' => (int)$r['from_id'] === $me, 'body' => $r['body'], 'ts' => strtotime($r['created_at'])], $rows), 'seen' => $seen];
    }

    /** Discussion du club */
    public static function club(int $me, int $since = 0): array
    {
        $rows = Database::all("SELECT c.id, c.user_id, c.body, c.created_at, u.firstname, u.lastname, u.avatar, u.role FROM cc_member_chat c JOIN cc_users u ON u.id=c.user_id
            WHERE c.deleted=0 AND c.id>? ORDER BY c.id DESC LIMIT 150", [$since]);
        $rows = array_reverse($rows);
        $max = $rows ? (int)end($rows)['id'] : 0;
        if ($max) Database::run("UPDATE cc_users SET chat_seen_id=GREATEST(chat_seen_id, ?) WHERE id=?", [$max, $me]);
        $blocked = array_map('intval', array_column(Database::all("SELECT blocked_id FROM cc_user_blocks WHERE user_id=?", [$me]), 'blocked_id'));
        $out = [];
        foreach ($rows as $r) {
            if (in_array((int)$r['user_id'], $blocked, true)) continue;
            $u = ['id' => $r['user_id'], 'firstname' => $r['firstname'], 'lastname' => $r['lastname'], 'avatar' => $r['avatar'], 'role' => $r['role']];
            $out[] = ['id' => (int)$r['id'], 'mine' => (int)$r['user_id'] === $me, 'body' => $r['body'], 'ts' => strtotime($r['created_at'])] + ['who' => self::pub($u)];
        }
        return ['items' => $out, 'last' => $max];
    }

    public static function clubSend(int $me, string $body): string
    {
        $body = self::clean($body);
        if ($body === '') return 'Message vide.';
        if (self::flood($me)) return 'Trop de messages d\'un coup, patientez une minute.';
        $id = (int)Database::insert("INSERT INTO cc_member_chat (user_id, body) VALUES (?,?)", [$me, $body]);
        Database::run("UPDATE cc_users SET chat_seen_id=GREATEST(chat_seen_id, ?) WHERE id=?", [$id, $me]);
        return '';
    }

    /** Retirer un message de la discussion (le sien, ou n'importe lequel pour un modérateur) */
    public static function clubDelete(int $me, int $id): bool
    {
        if (self::canModerate()) return (bool)Database::run("UPDATE cc_member_chat SET deleted=1 WHERE id=?", [$id]);
        return (bool)Database::run("UPDATE cc_member_chat SET deleted=1 WHERE id=? AND user_id=?", [$id, $me]);
    }

    // ── Notifications ───────────────────────────────────────────
    public static function notify(int $uid, string $type, string $title, string $url = ''): void
    {
        if ($uid <= 0) return;
        try { Database::run("INSERT INTO cc_notifications (user_id, type, title, url) VALUES (?,?,?,?)", [$uid, mb_substr($type, 0, 30), mb_substr($title, 0, 255), mb_substr($url, 0, 255) ?: null]); }
        catch (Throwable $e) {}
    }

    /** Suivi d'une commande (appelé à chaque changement d'état) */
    public static function orderStatus(int $orderId, string $status): void
    {
        $labels = ['pending' => 'en attente', 'paid' => 'payée', 'processing' => 'en préparation', 'shipped' => 'expédiée', 'ready' => 'prête à être retirée',
            'delivered' => 'livrée', 'completed' => 'terminée', 'cancelled' => 'annulée', 'refunded' => 'remboursée'];
        try {
            $uid = (int)Database::scalar("SELECT user_id FROM cc_shop_orders WHERE id=?", [$orderId]);
            if ($uid) self::notify($uid, 'order', 'Votre commande n° ' . $orderId . ' est ' . ($labels[$status] ?? $status) . '.', '/membre/commandes');
        } catch (Throwable $e) {}
    }

    public static function notifications(int $me, int $limit = 60): array
    {
        return Database::all("SELECT id, type, title, url, created_at, read_at FROM cc_notifications WHERE user_id=? ORDER BY id DESC LIMIT " . (int)$limit, [$me]);
    }

    public static function markNotificationsRead(int $me): void
    {
        Database::run("UPDATE cc_notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL", [$me]);
    }

    /** Compteurs pour les pastilles : messages privés non lus, discussion du club, notifications */
    public static function counts(int $me): array
    {
        static $cache = [];
        if (isset($cache[$me])) return $cache[$me];
        $c = ['pm' => 0, 'club' => 0, 'notif' => 0];
        try {
            $c['notif'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_notifications WHERE user_id=? AND read_at IS NULL", [$me]);
            if (self::enabled()) {
                $c['pm'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_pm p WHERE p.to_id=? AND p.read_at IS NULL AND NOT EXISTS (SELECT 1 FROM cc_user_blocks b WHERE b.user_id=? AND b.blocked_id=p.from_id)", [$me, $me]);
                $seen = (int)Database::scalar("SELECT chat_seen_id FROM cc_users WHERE id=?", [$me]);
                $c['club'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_member_chat WHERE id>? AND deleted=0 AND user_id<>?", [$seen, $me]);
            }
        } catch (Throwable $e) {}
        $c['total'] = $c['pm'] + $c['notif'];
        return $cache[$me] = $c;
    }
}
