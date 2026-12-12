<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Agenda du planning (admin) : lecture, ajout rapide, déplacement, duplication, copie de semaine, suppression.
 * Appelé en JSON depuis planning_agenda.php. La réservation (validation auto/manuelle, liste d'attente…) n'est pas touchée.
 */
$agDo = $_GET['ag'] ?? ($_POST['ag'] ?? '');
if ($agDo === '') return;

@session_write_close();
$agTypes = [];
try { foreach (Database::all("SELECT slug, label, color FROM cc_planning_types ORDER BY sort_order, id") as $t) $agTypes[$t['slug']] = $t; } catch (Throwable $e) {}
if (!$agTypes) $agTypes = ['open' => ['slug' => 'open', 'label' => 'Libre', 'color' => '#22c55e']];

$agDate = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime((string)$v) ? (string)$v : null;
$agTime = fn($v) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v) ? (string)$v : null;

/** Prévenir les inscrits d'un changement */
$agNotify = function (int $sid, string $what) {
    $slot = Database::one("SELECT title, date_start, date_end FROM cc_planning_slots WHERE id=?", [$sid]);
    if (!$slot) return 0;
    $n = 0;
    foreach (Database::all("SELECT b.guest_email, b.guest_name, u.email, u.firstname, b.user_id FROM cc_planning_bookings b LEFT JOIN cc_users u ON u.id=b.user_id WHERE b.slot_id=? AND b.status IN ('confirmed','pending','waitlist')", [$sid]) as $b) {
        $mail = $b['email'] ?: $b['guest_email']; $name = $b['firstname'] ?: $b['guest_name'];
        $when = Helpers::dateTimeFormat($slot['date_start']) . ' – ' . date('H:i', strtotime($slot['date_end']));
        if ($mail) {
            try {
                Mailer::send($mail, (string)$name, 'Changement : ' . $slot['title'] . ' — ' . Config::get('club_name'),
                    Mailer::template($what === 'deleted' ? 'Créneau annulé' : 'Créneau déplacé',
                        '<p>Bonjour ' . htmlspecialchars((string)$name) . ',</p><p>' . ($what === 'deleted'
                            ? 'Le créneau <strong>' . htmlspecialchars($slot['title']) . '</strong> du ' . htmlspecialchars($when) . ' est annulé.'
                            : 'Le créneau <strong>' . htmlspecialchars($slot['title']) . '</strong> auquel vous êtes inscrit a changé : il a maintenant lieu le <strong>' . htmlspecialchars($when) . '</strong>.') . '</p>'));
                $n++;
            } catch (Throwable $e) {}
        }
        if ($b['user_id'] && class_exists('Community')) Community::notify((int)$b['user_id'], 'booking', ($what === 'deleted' ? 'Annulé : ' : 'Nouvel horaire : ') . $slot['title'] . ' — ' . $when, '/planning');
    }
    return $n;
};

try {
    // ── Lecture d'une période ──
    if ($agDo === 'list') {
        $from = $agDate($_GET['from'] ?? '') ?? date('Y-m-d', strtotime('monday this week'));
        $to = $agDate($_GET['to'] ?? '') ?? date('Y-m-d', strtotime($from . ' +6 days'));
        if (strtotime($to) - strtotime($from) > 62 * 86400) $to = date('Y-m-d', strtotime($from . ' +62 days'));
        $rows = Database::all("SELECT s.id, s.title, s.type, s.date_start, s.date_end, s.max_participants, s.require_booking, s.booking_mode, s.published, s.coach_id, s.description,
              (SELECT COUNT(*) FROM cc_planning_bookings b WHERE b.slot_id=s.id AND b.status='confirmed') AS booked,
              (SELECT COUNT(*) FROM cc_planning_bookings b WHERE b.slot_id=s.id AND b.status='pending') AS waiting
            FROM cc_planning_slots s WHERE s.date_start <= ? AND s.date_end >= ? ORDER BY s.date_start", [$to . ' 23:59:59', $from . ' 00:00:00']);
        Helpers::json(['ok' => true, 'items' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'title' => $r['title'], 'type' => $r['type'], 'day' => substr($r['date_start'], 0, 10),
            'start' => substr($r['date_start'], 11, 5), 'end' => substr($r['date_end'], 11, 5), 'endDay' => substr($r['date_end'], 0, 10),
            'max' => $r['max_participants'] !== null ? (int)$r['max_participants'] : null, 'booking' => (int)$r['require_booking'], 'mode' => $r['booking_mode'] ?: 'auto',
            'published' => (int)$r['published'], 'coach' => $r['coach_id'] ? (int)$r['coach_id'] : null, 'desc' => (string)$r['description'],
            'booked' => (int)$r['booked'], 'waiting' => (int)$r['waiting']], $rows)]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') Helpers::json(['ok' => false], 405);

    // ── Ajouter / modifier (fenêtre rapide) ──
    if ($agDo === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $day = $agDate($_POST['day'] ?? ''); $st = $agTime($_POST['start'] ?? ''); $en = $agTime($_POST['end'] ?? '');
        if (!$day || !$st || !$en) Helpers::json(['ok' => false, 'error' => 'Date ou heures invalides.'], 422);
        $ds = "$day $st:00"; $de = "$day $en:00";
        if (strtotime($de) <= strtotime($ds)) $de = date('Y-m-d H:i:s', strtotime($de . ' +1 day')); // finit après minuit
        $type = isset($agTypes[$_POST['type'] ?? '']) ? $_POST['type'] : array_key_first($agTypes);
        $title = mb_substr(Helpers::sanitize((string)($_POST['title'] ?? '')), 0, 255);
        if ($title === '') $title = $agTypes[$type]['label'];
        $coach = (int)($_POST['coach'] ?? 0);
        if ($coach && !Database::scalar("SELECT 1 FROM cc_users WHERE id=? AND role IN ('coach','admin','superadmin')", [$coach])) $coach = 0;
        $data = [
            'title' => $title, 'type' => $type, 'date_start' => $ds, 'date_end' => $de,
            'max_participants' => ($m = (int)($_POST['max'] ?? 0)) > 0 ? min($m, 100000) : null,
            'require_booking' => !empty($_POST['booking']) ? 1 : 0,
            'booking_mode' => ($_POST['mode'] ?? '') === 'manual' ? 'manual' : 'auto',
            'published' => !empty($_POST['published']) ? 1 : 0,
            'coach_id' => $coach ?: null,
            'description' => mb_substr(Helpers::sanitize((string)($_POST['desc'] ?? '')), 0, 2000),
        ];
        $moved = false;
        if ($id) {
            $old = Database::one("SELECT date_start, date_end FROM cc_planning_slots WHERE id=?", [$id]);
            if (!$old) Helpers::json(['ok' => false, 'error' => 'Créneau introuvable.'], 404);
            $moved = $old['date_start'] !== $ds || $old['date_end'] !== $de;
            $sets = implode(',', array_map(fn($k) => "`$k`=?", array_keys($data)));
            Database::run("UPDATE cc_planning_slots SET $sets WHERE id=?", [...array_values($data), $id]);
        } else {
            $data['color'] = $agTypes[$type]['color'] ?? '#3b82f6';
            $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($data)));
            $id = (int)Database::insert("INSERT INTO cc_planning_slots ($cols, created_at) VALUES (" . implode(',', array_fill(0, count($data), '?')) . ", NOW())", array_values($data));
        }
        // répéter chaque semaine
        $weeks = max(0, min(52, (int)($_POST['repeat'] ?? 0))); $made = 0;
        if ($weeks) {
            $base = Database::one("SELECT * FROM cc_planning_slots WHERE id=?", [$id]);
            unset($base['id'], $base['created_at']);
            for ($i = 1; $i <= $weeks; $i++) {
                $c = $base; $c['date_start'] = date('Y-m-d H:i:s', strtotime($base['date_start'] . " +$i week")); $c['date_end'] = date('Y-m-d H:i:s', strtotime($base['date_end'] . " +$i week"));
                $c['recurrence'] = 'none';
                Database::insert("INSERT INTO cc_planning_slots (" . implode(',', array_map(fn($k) => "`$k`", array_keys($c))) . ", created_at) VALUES (" . implode(',', array_fill(0, count($c), '?')) . ", NOW())", array_values($c));
                $made++;
            }
        }
        $warned = ($moved && !empty($_POST['notify'])) ? $agNotify($id, 'moved') : 0;
        Helpers::json(['ok' => true, 'id' => $id, 'copies' => $made, 'warned' => $warned]);
    }

    // ── Déplacer (glisser-déposer) ──
    if ($agDo === 'move') {
        $id = (int)($_POST['id'] ?? 0); $day = $agDate($_POST['day'] ?? '');
        $s = Database::one("SELECT date_start, date_end FROM cc_planning_slots WHERE id=?", [$id]);
        if (!$s || !$day) Helpers::json(['ok' => false, 'error' => 'Déplacement impossible.'], 422);
        $shift = (strtotime($day) - strtotime(substr($s['date_start'], 0, 10))) ;
        if ($shift === 0) Helpers::json(['ok' => true, 'warned' => 0]);
        Database::run("UPDATE cc_planning_slots SET date_start=?, date_end=? WHERE id=?",
            [date('Y-m-d H:i:s', strtotime($s['date_start']) + $shift), date('Y-m-d H:i:s', strtotime($s['date_end']) + $shift), $id]);
        Helpers::json(['ok' => true, 'warned' => !empty($_POST['notify']) ? $agNotify($id, 'moved') : 0]);
    }

    // ── Dupliquer un créneau sur une autre date ──
    if ($agDo === 'dup') {
        $id = (int)($_POST['id'] ?? 0); $day = $agDate($_POST['day'] ?? '');
        $s = Database::one("SELECT * FROM cc_planning_slots WHERE id=?", [$id]);
        if (!$s || !$day) Helpers::json(['ok' => false, 'error' => 'Copie impossible.'], 422);
        $shift = strtotime($day) - strtotime(substr($s['date_start'], 0, 10));
        unset($s['id'], $s['created_at']);
        $s['date_start'] = date('Y-m-d H:i:s', strtotime($s['date_start']) + $shift); $s['date_end'] = date('Y-m-d H:i:s', strtotime($s['date_end']) + $shift); $s['recurrence'] = 'none';
        $nid = (int)Database::insert("INSERT INTO cc_planning_slots (" . implode(',', array_map(fn($k) => "`$k`", array_keys($s))) . ", created_at) VALUES (" . implode(',', array_fill(0, count($s), '?')) . ", NOW())", array_values($s));
        Helpers::json(['ok' => true, 'id' => $nid]);
    }

    // ── Copier toute une semaine sur la suivante ──
    if ($agDo === 'copyweek') {
        $from = $agDate($_POST['from'] ?? ''); $weeks = max(1, min(12, (int)($_POST['weeks'] ?? 1)));
        if (!$from) Helpers::json(['ok' => false], 422);
        $rows = Database::all("SELECT * FROM cc_planning_slots WHERE date_start >= ? AND date_start <= ?", [$from . ' 00:00:00', date('Y-m-d', strtotime($from . ' +6 days')) . ' 23:59:59']);
        $n = 0;
        foreach ($rows as $s) {
            unset($s['id'], $s['created_at']);
            for ($i = 1; $i <= $weeks; $i++) {
                $c = $s; $c['date_start'] = date('Y-m-d H:i:s', strtotime($s['date_start'] . " +$i week")); $c['date_end'] = date('Y-m-d H:i:s', strtotime($s['date_end'] . " +$i week")); $c['recurrence'] = 'none';
                // pas de doublon exact
                if (Database::scalar("SELECT 1 FROM cc_planning_slots WHERE date_start=? AND title=? AND type=? LIMIT 1", [$c['date_start'], $c['title'], $c['type']])) continue;
                Database::insert("INSERT INTO cc_planning_slots (" . implode(',', array_map(fn($k) => "`$k`", array_keys($c))) . ", created_at) VALUES (" . implode(',', array_fill(0, count($c), '?')) . ", NOW())", array_values($c));
                $n++;
            }
        }
        Helpers::json(['ok' => true, 'copies' => $n]);
    }

    // ── Supprimer ──
    if ($agDo === 'del') {
        $id = (int)($_POST['id'] ?? 0);
        if (!Database::scalar("SELECT 1 FROM cc_planning_slots WHERE id=?", [$id])) Helpers::json(['ok' => false], 404);
        $warned = !empty($_POST['notify']) ? $agNotify($id, 'deleted') : 0;
        Database::run("DELETE FROM cc_planning_bookings WHERE slot_id=?", [$id]);
        Database::run("DELETE FROM cc_planning_slots WHERE id=?", [$id]);
        Helpers::json(['ok' => true, 'warned' => $warned]);
    }
    Helpers::json(['ok' => false, 'error' => 'Action inconnue.'], 400);
} catch (Throwable $e) {
    error_log('Agenda planning : ' . $e->getMessage());
    Helpers::json(['ok' => false, 'error' => 'Une erreur est survenue, réessayez.'], 500);
}
