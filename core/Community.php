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
        $rows = Database::all("SELECT u.id, u.firstname, u.lastname, u.avatar, u.role, u.created_at, u.allow_pm FROM cc_users u WHERE $w ORDER BY u.firstname, u.lastname LIMIT " . (int)$per . " OFFSET " . (int)($page * $per), $p);
        return ['total' => $total, 'pages' => max(1, (int)ceil($total / $per)), 'items' => array_map(fn($u) => self::pub($u) + ['since' => substr((string)$u['created_at'], 0, 4), 'pm' => (int)$u['allow_pm'] === 1], $rows)];
    }

    /** Une personne à qui écrire (ou null si impossible) */
    public static function contact(int $me, int $other): ?array
    {
        if ($other === $me || $other <= 0) return null;
        $u = Database::one("SELECT id, firstname, lastname, avatar, role, status, public_profile, allow_pm FROM cc_users WHERE id=?", [$other]);
        if (!$u || $u['status'] !== 'active') return null;
        $talked = (bool)Database::scalar("SELECT 1 FROM cc_pm WHERE (from_id=? AND to_id=?) OR (from_id=? AND to_id=?) LIMIT 1", [$me, $other, $other, $me]);
        // pas dans la liste : seulement s'il y a déjà une conversation
        if (!(int)$u['public_profile'] && !$talked) return null;
        // ne veut pas qu'on lui écrive : on peut seulement lui répondre s'il nous a écrit
        $canWrite = (int)$u['allow_pm'] === 1 || (bool)Database::scalar("SELECT 1 FROM cc_pm WHERE from_id=? AND to_id=? LIMIT 1", [$other, $me]);
        if (!$canWrite && !$talked) return null;
        return self::pub($u) + ['blocked' => self::iBlocked($me, $other), 'blocked_me' => self::iBlocked($other, $me), 'closed' => !$canWrite];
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
        $c = self::contact($me, $to);
        if (!$c || !empty($c['closed'])) return "Cette personne ne souhaite pas recevoir de message.";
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



    // ── Fiche d'un membre (ce qu'il a choisi de montrer) ─────────
    /** Infos qu'un membre peut choisir de montrer : clé => [libellé, valeur lisible, couleur] */
    public static function cardFields(array $u): array
    {
        $out = [];
        if (trim((string)($u['city'] ?? '')) !== '') $out['city'] = ['Ville', trim($u['city']), null];
        if (!empty($u['birthdate']) && ($b = strtotime($u['birthdate']))) { $age = (int)((time() - $b) / 31557600); if ($age > 0 && $age < 120) $out['age'] = ['Âge', $age . ' ans', null]; }
        try {
            foreach (Database::all("SELECT c.id, c.name, c.field_type, c.options, c.range_unit, c.use_color, c.color, v.value, v.value2 FROM cc_planning_criteria c
                JOIN cc_planning_criteria_values v ON v.criteria_id=c.id AND v.user_id=? WHERE c.active=1 AND v.value<>'' ORDER BY c.sort_order, c.name", [(int)$u['id']]) as $c) {
                $unit = (string)$c['range_unit'];
                $txt = $c['field_type'] === 'range' ? $c['value'] . ' – ' . $c['value2'] . ($unit ? ' ' . $unit : '') : ($c['field_type'] === 'number' ? $c['value'] . ($unit ? ' ' . $unit : '') : $c['value']);
                $col = $c['use_color'] ? $c['color'] : null;
                if (in_array($c['field_type'], ['radio', 'select'], true)) foreach (json_decode((string)$c['options'], true) ?: [] as $o) if (($o['label'] ?? null) === $c['value'] && !empty($o['color'])) $col = $o['color'];
                $out['crit_' . $c['id']] = [$c['name'], $txt, ($col && preg_match('/^#[0-9a-fA-F]{6}$/', $col)) ? $col : null];
            }
        } catch (Throwable $e) {}
        return $out;
    }

    public static function card(int $me, int $id): ?array
    {
        $u = Database::one("SELECT id, firstname, lastname, avatar, role, created_at, city, birthdate, bio, public_fields, allow_pm FROM cc_users WHERE id=? AND status='active' AND public_profile=1", [$id]);
        if (!$u || ($id !== $me && self::blocked($me, $id))) return null;
        $show = json_decode((string)$u['public_fields'], true) ?: [];
        $fields = [];
        foreach (self::cardFields($u) as $k => [$l, $v, $c]) if (in_array($k, $show, true)) $fields[] = ['label' => $l, 'value' => $v, 'color' => $c];
        $roles = ['superadmin' => 'Bureau', 'admin' => 'Bureau', 'coach' => 'Coach', 'benevole' => 'Bénévole'];
        return self::pub($u) + ['since' => substr((string)$u['created_at'], 0, 4), 'roleLabel' => $roles[$u['role']] ?? 'Membre',
            'bio' => in_array('bio', $show, true) ? trim((string)$u['bio']) : '', 'fields' => $fields, 'pm' => (int)$u['allow_pm'] === 1 && $id !== $me];
    }

    // ── Groupes de discussion ────────────────────────────────────
    public static function isGroupMember(int $gid, int $uid): bool
    {
        return (bool)Database::scalar("SELECT 1 FROM cc_pm_group_members WHERE group_id=? AND user_id=?", [$gid, $uid]);
    }

    private static function groupName(string $n): string
    {
        return trim(mb_substr(preg_replace('/\s+/u', ' ', strip_tags($n)) ?? '', 0, 80));
    }

    /** Personnes qu'on peut ajouter (actives, qui acceptent les messages, non bloquées) */
    private static function addable(int $me, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0 && $i !== $me)));
        if (!$ids) return [];
        $in = implode(',', $ids);
        $ok = array_map('intval', array_column(Database::all("SELECT id FROM cc_users WHERE id IN ($in) AND status='active' AND allow_pm=1 AND public_profile=1"), 'id'));
        return array_values(array_filter($ok, fn($i) => !self::blocked($me, $i)));
    }

    public static function groupCreate(int $me, string $name, array $members): array
    {
        $name = self::groupName($name);
        if ($name === '') return ['error' => 'Donnez un nom au groupe.'];
        $ids = array_slice(self::addable($me, $members), 0, 49);
        if (!$ids) return ['error' => 'Choisissez au moins une personne.'];
        if ((int)Database::scalar("SELECT COUNT(*) FROM cc_pm_groups WHERE created_by=? AND created_at > (NOW() - INTERVAL 1 HOUR)", [$me]) >= 10) return ['error' => 'Trop de groupes créés, réessayez plus tard.'];
        $gid = (int)Database::insert("INSERT INTO cc_pm_groups (name, created_by) VALUES (?,?)", [$name, $me]);
        foreach (array_merge([$me], $ids) as $u) Database::run("INSERT IGNORE INTO cc_pm_group_members (group_id, user_id) VALUES (?,?)", [$gid, $u]);
        self::groupSystem($gid, $me, 'a créé le groupe « ' . $name . ' »');
        return ['id' => $gid];
    }

    /** Petit message automatique dans le groupe (création, renommage, arrivée, départ) */
    private static function groupSystem(int $gid, int $uid, string $what): void
    {
        Database::run("INSERT INTO cc_pm_group_msgs (group_id, user_id, body) VALUES (?,?,?)", [$gid, $uid, "\u{0001}" . $what]);
    }

    public static function groupRename(int $me, int $gid, string $name): string
    {
        if (!self::isGroupMember($gid, $me)) return 'Groupe introuvable.';
        $name = self::groupName($name);
        if ($name === '') return 'Donnez un nom au groupe.';
        Database::run("UPDATE cc_pm_groups SET name=? WHERE id=?", [$name, $gid]);
        self::groupSystem($gid, $me, 'a renommé le groupe en « ' . $name . ' »');
        return '';
    }

    public static function groupAdd(int $me, int $gid, array $members): string
    {
        if (!self::isGroupMember($gid, $me)) return 'Groupe introuvable.';
        $n = (int)Database::scalar("SELECT COUNT(*) FROM cc_pm_group_members WHERE group_id=?", [$gid]);
        $added = [];
        foreach (self::addable($me, $members) as $u) {
            if ($n >= 50) break;
            if (Database::run("INSERT IGNORE INTO cc_pm_group_members (group_id, user_id, last_read_id) VALUES (?,?,(SELECT COALESCE(MAX(id),0) FROM cc_pm_group_msgs WHERE group_id=?))", [$gid, $u, $gid])) { $added[] = $u; $n++; }
        }
        if (!$added) return 'Personne à ajouter.';
        $names = array_column(Database::all("SELECT firstname FROM cc_users WHERE id IN (" . implode(',', $added) . ")"), 'firstname');
        self::groupSystem($gid, $me, 'a ajouté ' . implode(', ', $names));
        return '';
    }

    public static function groupLeave(int $me, int $gid): void
    {
        if (!self::isGroupMember($gid, $me)) return;
        self::groupSystem($gid, $me, 'a quitté le groupe');
        Database::run("DELETE FROM cc_pm_group_members WHERE group_id=? AND user_id=?", [$gid, $me]);
    }

    public static function groupSend(int $me, int $gid, string $body): string
    {
        $body = self::clean($body);
        if ($body === '') return 'Message vide.';
        if (!self::isGroupMember($gid, $me)) return 'Vous ne faites plus partie de ce groupe.';
        if (self::flood($me)) return 'Trop de messages d\'un coup, patientez une minute.';
        $id = (int)Database::insert("INSERT INTO cc_pm_group_msgs (group_id, user_id, body) VALUES (?,?,?)", [$gid, $me, $body]);
        Database::run("UPDATE cc_pm_group_members SET last_read_id=? WHERE group_id=? AND user_id=?", [$id, $gid, $me]);
        return '';
    }

    public static function groupInfo(int $me, int $gid): ?array
    {
        if (!self::isGroupMember($gid, $me)) return null;
        $g = Database::one("SELECT id, name, created_by FROM cc_pm_groups WHERE id=?", [$gid]);
        if (!$g) return null;
        $mem = Database::all("SELECT u.id, u.firstname, u.lastname, u.avatar, u.role FROM cc_pm_group_members m JOIN cc_users u ON u.id=m.user_id WHERE m.group_id=? ORDER BY u.firstname", [$gid]);
        return ['id' => (int)$g['id'], 'name' => $g['name'], 'members' => array_map(fn($u) => self::pub($u), $mem)];
    }

    /** Messages d'un groupe (et marque comme lu) */
    public static function groupMsgs(int $me, int $gid, int $since = 0): array
    {
        $rows = array_reverse(Database::all("SELECT m.id, m.user_id, m.body, m.created_at, u.firstname, u.lastname, u.avatar, u.role FROM cc_pm_group_msgs m LEFT JOIN cc_users u ON u.id=m.user_id
            WHERE m.group_id=? AND m.id>? ORDER BY m.id DESC LIMIT 200", [$gid, $since]));
        if ($rows) Database::run("UPDATE cc_pm_group_members SET last_read_id=GREATEST(last_read_id, ?) WHERE group_id=? AND user_id=?", [(int)end($rows)['id'], $gid, $me]);
        return array_map(function ($r) use ($me) {
            $sys = str_starts_with($r['body'], "\u{0001}");
            $u = ['id' => (int)$r['user_id'], 'firstname' => (string)$r['firstname'], 'lastname' => (string)$r['lastname'], 'avatar' => $r['avatar'], 'role' => $r['role']];
            return ['id' => (int)$r['id'], 'mine' => !$sys && (int)$r['user_id'] === $me, 'sys' => $sys, 'body' => $sys ? trim($r['firstname'] . ' ' . substr($r['body'], 1)) : $r['body'], 'ts' => strtotime($r['created_at']), 'who' => self::pub($u)];
        }, $rows);
    }

    /** Groupes de la personne, pour la liste des conversations */
    public static function groups(int $me): array
    {
        $rows = Database::all("SELECT g.id, g.name, m.last_read_id,
              (SELECT MAX(id) FROM cc_pm_group_msgs x WHERE x.group_id=g.id) AS last_id,
              (SELECT COUNT(*) FROM cc_pm_group_msgs x WHERE x.group_id=g.id AND x.id>m.last_read_id AND x.user_id<>?) AS unread,
              (SELECT COUNT(*) FROM cc_pm_group_members y WHERE y.group_id=g.id) AS n
            FROM cc_pm_group_members m JOIN cc_pm_groups g ON g.id=m.group_id WHERE m.user_id=? ORDER BY last_id DESC LIMIT 100", [$me, $me]);
        $out = [];
        foreach ($rows as $g) {
            $l = $g['last_id'] ? Database::one("SELECT m.body, m.user_id, m.created_at, u.firstname FROM cc_pm_group_msgs m LEFT JOIN cc_users u ON u.id=m.user_id WHERE m.id=?", [(int)$g['last_id']]) : null;
            $sys = $l && str_starts_with($l['body'], "\u{0001}");
            $out[] = ['id' => 'g' . $g['id'], 'group' => true, 'name' => $g['name'], 'n' => (int)$g['n'], 'unread' => (int)$g['unread'],
                'last' => $l ? ($sys ? trim($l['firstname'] . ' ' . substr($l['body'], 1)) : ((int)$l['user_id'] === $me ? 'Vous : ' : $l['firstname'] . ' : ') . mb_substr($l['body'], 0, 80)) : '',
                'mine' => false, 'ts' => $l ? strtotime($l['created_at']) : 0];
        }
        return $out;
    }

    // ── Signalements : l'administration ne voit une conversation QUE si un membre l'a signalée ──
    public static function report(int $me, string $kind, int $target, string $reason): string
    {
        if (!in_array($kind, ['pm', 'group', 'club'], true)) return 'Signalement impossible.';
        if ($kind === 'pm' && !Database::scalar("SELECT 1 FROM cc_pm WHERE (from_id=? AND to_id=?) OR (from_id=? AND to_id=?) LIMIT 1", [$me, $target, $target, $me])) return 'Aucune conversation à signaler.';
        if ($kind === 'group' && !self::isGroupMember($target, $me)) return 'Groupe introuvable.';
        if ($kind === 'club') $target = 0;
        if ((int)Database::scalar("SELECT COUNT(*) FROM cc_reports WHERE reporter_id=? AND created_at > (NOW() - INTERVAL 1 HOUR)", [$me]) >= 5) return 'Vous avez déjà envoyé plusieurs signalements, l\'équipe va les regarder.';
        Database::run("INSERT INTO cc_reports (reporter_id, kind, target_id, reason) VALUES (?,?,?,?)", [$me, $kind, $target, mb_substr(self::clean($reason), 0, 1000)]);
        return '';
    }

    /** Conversation complète liée à un signalement (pour l'administration) */
    public static function reportConversation(array $r): array
    {
        $who = fn($id) => Database::one("SELECT id, firstname, lastname, avatar, role FROM cc_users WHERE id=?", [$id]);
        if ($r['kind'] === 'pm') {
            $a = (int)$r['reporter_id']; $b = (int)$r['target_id'];
            $msgs = Database::all("SELECT p.id, p.from_id AS uid, p.body, p.created_at FROM cc_pm p WHERE (p.from_id=? AND p.to_id=?) OR (p.from_id=? AND p.to_id=?) ORDER BY p.id", [$a, $b, $b, $a]);
            $people = array_filter([$who($a), $who($b)]);
        } elseif ($r['kind'] === 'group') {
            $msgs = Database::all("SELECT id, user_id AS uid, body, created_at FROM cc_pm_group_msgs WHERE group_id=? ORDER BY id", [(int)$r['target_id']]);
            $people = Database::all("SELECT u.id, u.firstname, u.lastname, u.avatar, u.role FROM cc_pm_group_members m JOIN cc_users u ON u.id=m.user_id WHERE m.group_id=?", [(int)$r['target_id']]);
        } else {
            $msgs = array_reverse(Database::all("SELECT id, user_id AS uid, body, created_at FROM cc_member_chat WHERE created_at <= (? + INTERVAL 1 DAY) ORDER BY id DESC LIMIT 300", [$r['created_at']]));
            $people = [];
        }
        $names = [];
        foreach (Database::all("SELECT id, firstname, lastname FROM cc_users WHERE id IN (" . (implode(',', array_unique(array_map(fn($m) => (int)$m['uid'], $msgs))) ?: '0') . ")") as $u) $names[(int)$u['id']] = trim($u['firstname'] . ' ' . $u['lastname']);
        return ['people' => array_values($people), 'msgs' => array_map(function ($m) use ($names) {
            $sys = str_starts_with((string)$m['body'], "\u{0001}");
            return ['uid' => (int)$m['uid'], 'name' => $names[(int)$m['uid']] ?? 'Compte supprimé', 'body' => $sys ? substr($m['body'], 1) : $m['body'], 'sys' => $sys, 'at' => $m['created_at']];
        }, $msgs)];
    }

    public static function openReports(): int
    {
        try { return (int)Database::scalar("SELECT COUNT(*) FROM cc_reports WHERE status='open'"); } catch (Throwable $e) { return 0; }
    }

    // ── Notifications ───────────────────────────────────────────
    public static function notify(int $uid, string $type, string $title, string $url = ''): void
    {
        if ($uid <= 0) return;
        try { Database::run("INSERT INTO cc_notifications (user_id, type, title, url) VALUES (?,?,?,?)", [$uid, mb_substr($type, 0, 30), mb_substr($title, 0, 255), mb_substr($url, 0, 255) ?: null]); }
        catch (Throwable $e) {}
        // Même chose en notification sur ses appareils (s'il l'a activée)
        if (class_exists('Push')) Push::toUser($uid, (string)Config::get('club_name', ''), $title, $url ?: '/membre/notifications', $type);
    }

    /** Suivi d'une commande (appelé à chaque changement d'état) */
    public static function orderStatus(int $orderId, string $status): void
    {
        $labels = ['pending' => 'en attente', 'paid' => 'payée', 'processing' => 'en préparation', 'shipped' => 'expédiée', 'ready' => 'prête à être retirée',
            'delivered' => 'livrée', 'completed' => 'terminée', 'cancelled' => 'annulée', 'refunded' => 'remboursée'];
        try {
            $o = Database::one("SELECT user_id, shipping_address FROM cc_shop_orders WHERE id=?", [$orderId]);
            $uid = (int)($o['user_id'] ?? 0);
            if ($status === 'shipped' && ((json_decode($o['shipping_address'] ?? '{}', true) ?: [])['delivery'] ?? '') === 'pickup') $labels['shipped'] = 'remise';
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
                $c['pm'] += (int)Database::scalar("SELECT COUNT(*) FROM cc_pm_group_members m JOIN cc_pm_group_msgs x ON x.group_id=m.group_id AND x.id>m.last_read_id AND x.user_id<>m.user_id WHERE m.user_id=?", [$me]);
                $seen = (int)Database::scalar("SELECT chat_seen_id FROM cc_users WHERE id=?", [$me]);
                $c['club'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_member_chat WHERE id>? AND deleted=0 AND user_id<>?", [$seen, $me]);
            }
        } catch (Throwable $e) {}
        $c['total'] = $c['pm'] + $c['notif'];
        return $cache[$me] = $c;
    }
}
