<?php defined('CC_ROOT') || exit; // accès direct interdit
Auth::require('coach');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) { adminFlash('error','CSRF'); Helpers::redirect(u('/admin/planning')); }
require __DIR__ . '/planning_agenda_api.php'; // agenda : réponses JSON (s'arrête ici si c'est un appel de l'agenda)

// ── Création tables si inexistantes ────────────────────────
try { Database::run("CREATE TABLE IF NOT EXISTS cc_planning_criteria (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    field_type  VARCHAR(20)  NOT NULL DEFAULT 'text',
    options     TEXT         DEFAULT NULL,
    use_color   TINYINT(1)   NOT NULL DEFAULT 0,
    color       VARCHAR(7)   NOT NULL DEFAULT '#6366f1',
    range_min   INT          DEFAULT NULL,
    range_max   INT          DEFAULT NULL,
    range_unit  VARCHAR(30)  NOT NULL DEFAULT '',
    required    TINYINT(1)   NOT NULL DEFAULT 1,
    allow_other TINYINT(1)   NOT NULL DEFAULT 0,
    sort_order  INT          NOT NULL DEFAULT 0,
    active      TINYINT(1)   NOT NULL DEFAULT 1
)"); } catch(Exception $e) {}
// ALTER pour tables existantes (si colonnes manquantes)
try { Database::run("ALTER TABLE cc_planning_criteria ADD COLUMN field_type VARCHAR(20) NOT NULL DEFAULT 'text' AFTER name"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_criteria ADD COLUMN use_color TINYINT(1) NOT NULL DEFAULT 0"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_criteria ADD COLUMN color VARCHAR(7) NOT NULL DEFAULT '#6366f1'"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_criteria ADD COLUMN range_min INT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_criteria ADD COLUMN range_max INT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_criteria ADD COLUMN range_unit VARCHAR(30) NOT NULL DEFAULT ''"); } catch(Exception $e) {}

try { Database::run("CREATE TABLE IF NOT EXISTS cc_planning_criteria_values (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    criteria_id INT NOT NULL,
    value       VARCHAR(255) NOT NULL DEFAULT '',
    value2      VARCHAR(255) NOT NULL DEFAULT '',
    UNIQUE KEY uq_user_crit (user_id, criteria_id)
)"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_criteria_values ADD COLUMN value2 VARCHAR(255) NOT NULL DEFAULT ''"); } catch(Exception $e) {}

try { Database::run("ALTER TABLE cc_planning_slots ADD COLUMN criteria_ids TEXT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_slots ADD COLUMN criteria_required TEXT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_slots ADD COLUMN IF NOT EXISTS criteria_quotas TEXT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_bookings ADD COLUMN criteria_data TEXT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_planning_bookings ADD COLUMN is_waitlist TINYINT(1) NOT NULL DEFAULT 0 AFTER status"); } catch(Exception $e) {}

// ── Liste noire des réservations ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['bl_add']) || isset($_POST['bl_delete']) || isset($_POST['bl_action']) || isset($_POST['bl_message_save']))) {
    BookingBlock::ensureTable();
    if (isset($_POST['bl_message_save'])) {
        Config::set('planning_bl_message', mb_substr(trim(strip_tags((string)($_POST['bl_message'] ?? ''))), 0, 500), 'planning');
        adminFlash('success', 'Message enregistré.');
    } elseif (isset($_POST['bl_delete'])) {
        Database::run("DELETE FROM cc_planning_blacklist WHERE id=?", [(int)$_POST['bl_delete']]);
        adminFlash('success', 'Retiré de la liste noire.');
    } elseif (isset($_POST['bl_action'])) {
        $act = ($_POST['bl_to'] ?? '') === 'pending' ? 'pending' : 'refuse';
        Database::run("UPDATE cc_planning_blacklist SET action=? WHERE id=?", [$act, (int)$_POST['bl_action']]);
        adminFlash('success', 'Réglage modifié.');
    } else {
        $field = (string)($_POST['bl_field'] ?? 'any');
        if (!isset(BookingBlock::FIELDS[$field]) && !preg_match('/^crit:\d+$/', $field)) $field = 'any';
        $act   = ($_POST['bl_act'] ?? '') === 'pending' ? 'pending' : 'refuse';
        $note  = mb_substr(trim(strip_tags((string)($_POST['bl_note'] ?? ''))), 0, 255);
        $n = 0;
        // Plusieurs valeurs possibles : une par ligne
        foreach (preg_split('/\r?\n/', (string)($_POST['bl_value'] ?? '')) as $v) {
            $v = mb_substr(trim(strip_tags($v)), 0, 255);
            $norm = BookingBlock::norm($v);
            if ($norm === '') continue;
            if (Database::one("SELECT id FROM cc_planning_blacklist WHERE field=? AND norm=?", [$field, $norm])) continue;
            Database::insert("INSERT INTO cc_planning_blacklist (field,value,norm,action,note,created_by,created_at) VALUES (?,?,?,?,?,?,NOW())", [$field, $v, $norm, $act, $note !== '' ? $note : null, Auth::id()]);
            $n++;
        }
        if (class_exists('ActivityLog') && $n) ActivityLog::log('blacklist_added', 'planning', 0, ['count' => $n]);
        adminFlash($n ? 'success' : 'error', $n ? ($n > 1 ? "$n entrées ajoutées à la liste noire." : 'Ajouté à la liste noire.') : 'Rien d\'ajouté (valeur vide ou déjà dans la liste).');
    }
    Helpers::redirect(u('/admin/planning?tab=blacklist'));
}

// ── Handler : sauvegarder un critère ───────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_criteria'])) {
    $cid       = (int)($_POST['criteria_id'] ?? 0);
    $name      = Helpers::sanitize($_POST['criteria_name'] ?? '');
    $ftype     = in_array($_POST['field_type']??'',['text','number','range','select','radio']) ? $_POST['field_type'] : 'text';
    $required  = isset($_POST['criteria_required'])    ? 1 : 0;
    $allowOth  = isset($_POST['criteria_allow_other']) ? 1 : 0;
    $useColor  = isset($_POST['use_color'])            ? 1 : 0;
    $color     = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['color']??'') ? $_POST['color'] : '#6366f1';
    $order     = (int)($_POST['criteria_order'] ?? 0);
    $rangeMin  = $_POST['range_min'] !== '' ? (int)$_POST['range_min'] : null;
    $rangeMax  = $_POST['range_max'] !== '' ? (int)$_POST['range_max'] : null;
    $rangeUnit = Helpers::sanitize($_POST['range_unit'] ?? '');
    // Options pour select/radio
    $options = [];
    foreach ($_POST['opt_label'] ?? [] as $i => $lbl) {
        $lbl = trim($lbl);
        if ($lbl) $options[] = ['label'=>$lbl, 'color'=>$_POST['opt_color'][$i]??'#6366f1'];
    }
    if ($name) {
        $data = [$name,$ftype,json_encode($options,JSON_UNESCAPED_UNICODE),$useColor,$color,$rangeMin,$rangeMax,$rangeUnit,$required,$allowOth,$order];
        if ($cid) {
            Database::run("UPDATE cc_planning_criteria SET name=?,field_type=?,options=?,use_color=?,color=?,range_min=?,range_max=?,range_unit=?,required=?,allow_other=?,sort_order=? WHERE id=?",
                [...$data, $cid]);
        } else {
            Database::run("INSERT INTO cc_planning_criteria (name,field_type,options,use_color,color,range_min,range_max,range_unit,required,allow_other,sort_order,active) VALUES (?,?,?,?,?,?,?,?,?,?,?,1)",
                $data);
        }
        adminFlash('success', 'Critère sauvegardé.');
    }
    Helpers::redirect(u('/admin/planning?tab=criteria'));
}

// ── Handler : supprimer un critère ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_criteria'])) {
    $cid = (int)($_POST['criteria_id'] ?? 0);
    if ($cid) {
        Database::run("DELETE FROM cc_planning_criteria WHERE id=?", [$cid]);
        Database::run("DELETE FROM cc_planning_criteria_values WHERE criteria_id=?", [$cid]);
        adminFlash('success', 'Critère supprimé.');
    }
    Helpers::redirect(u('/admin/planning?tab=criteria'));
}

// ── Handler : modifier statut inscription ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_booking_status'])) {
    $bid    = (int)($_POST['booking_id'] ?? 0);
    $status = in_array($_POST['status']??'', ['confirmed','cancelled','pending']) ? $_POST['status'] : 'confirmed';
    $sid    = (int)($_POST['slot_id'] ?? 0);
    if ($bid) {
        $oldBooking = Database::one("SELECT b.*, u.email AS user_email, u.firstname, s.title, s.date_start
            FROM cc_planning_bookings b
            LEFT JOIN cc_users u ON b.user_id = u.id
            LEFT JOIN cc_planning_slots s ON b.slot_id = s.id
            WHERE b.id=?", [$bid]);
        Database::run("UPDATE cc_planning_bookings SET status=? WHERE id=?", [$status, $bid]);

        // Envoyer email si statut change vers confirmed ou cancelled
        $emailTo   = $oldBooking['user_email'] ?? $oldBooking['guest_email'] ?? '';
        $emailName = $oldBooking['firstname']   ?? $oldBooking['guest_name']  ?? 'Membre';
        $club      = Config::get('club_name', 'Mon Club');
        $slotTitle = htmlspecialchars($oldBooking['title'] ?? '');
        $slotDate  = Helpers::dateTimeFormat($oldBooking['date_start'] ?? '');

        if ($emailTo && $status === 'confirmed') {
            if (!class_exists('Notify') || Notify::on('member_booking')) Mails::send('booking_validated', (string)$emailTo, (string)$emailName, ['slot_title' => (string)($oldBooking['title'] ?? ''), 'slot_date' => $slotDate]);

            // Promouvoir automatiquement depuis la liste d'attente si besoin
        } elseif ($emailTo && $status === 'cancelled') {
            if (!class_exists('Notify') || Notify::on('member_booking')) Mails::send('booking_cancelled', (string)$emailTo, (string)$emailName, ['slot_title' => (string)($oldBooking['title'] ?? ''), 'slot_date' => $slotDate]);

            // Si une place se libère, promouvoir le premier en liste d'attente
            if ($oldBooking && $status === 'cancelled') {
                $slot = Database::one("SELECT * FROM cc_planning_slots WHERE id=?", [$sid]);
                $hasQuota = $slot && SlotQuota::of($slot);
                if ($slot && ($slot['max_participants'] || $hasQuota)) {
                    $taken = (int)Database::scalar(
                        "SELECT COUNT(*) FROM cc_planning_bookings WHERE slot_id=? AND status='confirmed'", [$sid]);
                    if (!$slot['max_participants'] || $taken < $slot['max_participants']) {
                        // Premier de la liste d'attente qui rentre (places par choix comprises : un Pro remplace un Pro)
                        $next = null;
                        foreach (Database::all(
                            "SELECT b.*, u.email AS ue, u.firstname AS fn
                             FROM cc_planning_bookings b LEFT JOIN cc_users u ON b.user_id=u.id
                             WHERE b.slot_id=? AND b.is_waitlist=1 AND b.status='pending'
                             ORDER BY b.created_at ASC", [$sid]) as $cand) {
                            if (!$hasQuota || !SlotQuota::check($slot, json_decode((string)$cand['form_data'], true)['_criteria'] ?? [])) { $next = $cand; break; }
                        }
                        if ($next) {
                            Database::run("UPDATE cc_planning_bookings SET status='confirmed', is_waitlist=0 WHERE id=?", [$next['id']]);
                            $ne = $next['ue'] ?? $next['guest_email'] ?? '';
                            $nn = $next['fn'] ?? $next['guest_name'] ?? 'Membre';
                            if ($ne) {
                                Mails::send('booking_promoted', (string)$ne, (string)$nn, ['slot_title' => (string)($oldBooking['title'] ?? ''), 'slot_date' => $slotDate]);
                            }
                        }
                    }
                }
            }
        }
        adminFlash('success', 'Statut mis à jour' . ($emailTo ? ' et email envoyé.' : '.'));
    }
    Helpers::redirect(u('/admin/planning?tab=inscriptions&slot='.$sid));
}

// ── Handler : supprimer inscription ────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_booking'])) {
    $bid = (int)($_POST['booking_id'] ?? 0);
    $sid = (int)($_POST['slot_id'] ?? 0);
    if ($bid) Database::run("DELETE FROM cc_planning_bookings WHERE id=?", [$bid]);
    adminFlash('success', 'Inscription supprimée.');
    Helpers::redirect(u('/admin/planning?tab=inscriptions&slot='.$sid));
}

// ── Handler : paramètres de réservation ────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_booking_settings'])) {
    $mode       = in_array($_POST['booking_mode']??'', ['auto','manual']) ? $_POST['booking_mode'] : 'auto';
    $waitlist   = isset($_POST['enable_waitlist']) ? 1 : 0;
    $maxWait    = max(0, (int)($_POST['max_waitlist'] ?? 0));
    Config::set('booking_mode',         $mode,    'planning');
    Config::set('booking_waitlist',     $waitlist,'planning');
    Config::set('booking_max_waitlist', $maxWait, 'planning');
    if (isset($_POST['display_form'])) {
        Config::set('planning_default_view', ($_POST['planning_default_view'] ?? '') === 'calendar' ? 'calendar' : 'boutons', 'planning');
        Config::set('planning_mini_cal', !empty($_POST['planning_mini_cal']) ? '1' : '0', 'planning');
        Config::set('planning_allow_switch', !empty($_POST['planning_allow_switch']) ? '1' : '0', 'planning');
        Config::set('planning_btn_days', (string)(in_array((int)($_POST['planning_btn_days'] ?? 60), [14, 30, 60, 90], true) ? (int)$_POST['planning_btn_days'] : 60), 'planning');
    }
    adminFlash('success', 'Paramètres de réservation sauvegardés.');
    Helpers::redirect(u('/admin/planning?tab=booking_settings'));
}

// ── Handler : sauvegarde paramètres export ─────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_export_settings'])) {
    Config::set('planning_export_access', in_array($_POST['export_access']??'',['all','members','admin']) ? $_POST['export_access'] : 'members', 'planning');
    adminFlash('success', "Paramètres d'export sauvegardés.");
    Helpers::redirect(u('/admin/planning?tab=export'));
}

// ── Handler : créer / modifier un type ─────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_slot_type'])) {
    // S'assurer que la table existe
    try {
        Database::run("CREATE TABLE IF NOT EXISTS cc_planning_types (
            id INT AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(50) NOT NULL UNIQUE,
            label VARCHAR(100) NOT NULL,
            color VARCHAR(7) NOT NULL DEFAULT '#6366f1',
            is_system TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0
        )");
    } catch (Exception $e) {}

    $tid   = (int)($_POST['type_id'] ?? 0);
    $label = Helpers::sanitize($_POST['type_label'] ?? '');
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['type_color']??'') ? $_POST['type_color'] : '#6366f1';
    $btnTxt = mb_substr(Helpers::sanitize($_POST['type_button'] ?? ''), 0, 80);
    if ($label) {
        try {
            if ($tid) {
                // le nom des types de base est modifiable aussi (leur identifiant interne ne change pas)
                Database::run("UPDATE cc_planning_types SET label=?, color=? WHERE id=?", [$label, $color, $tid]);
                try { Database::run("UPDATE cc_planning_types SET button_text=? WHERE id=?", [$btnTxt !== '' ? $btnTxt : null, $tid]); } catch (Throwable $e) {}
            } else {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $label));
                Database::run(
                    "INSERT INTO cc_planning_types (slug, label, color, is_system, sort_order)
                     VALUES (?,?,?,0,99)
                     ON DUPLICATE KEY UPDATE label=VALUES(label), color=VALUES(color)",
                    [$slug, $label, $color]
                );
                try { Database::run("UPDATE cc_planning_types SET button_text=? WHERE slug=?", [$btnTxt !== '' ? $btnTxt : null, $slug]); } catch (Throwable $e) {}
            }
            adminFlash('success', 'Type sauvegardé.');
        } catch (Exception $e) {
            adminFlash('error', 'Erreur : ' . $e->getMessage());
        }
    }
    Helpers::redirect(u('/admin/planning?tab=types'));
}

// ── Handler : supprimer un type personnalisé ───────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_slot_type'])) {
    $tid = (int)($_POST['type_id'] ?? 0);
    if ($tid) {
        $t = Database::one("SELECT is_system, slug FROM cc_planning_types WHERE id=?", [$tid]);
        if ($t && !$t['is_system']) {
            Database::run("UPDATE cc_planning_slots SET type='open' WHERE type=?", [$t['slug']]);
            Database::run("DELETE FROM cc_planning_types WHERE id=? AND is_system=0", [$tid]);
            adminFlash('success', 'Type supprimé.');
        }
    }
    Helpers::redirect(u('/admin/planning?tab=types'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_slot'])) {
    $id = (int)($_POST['slot_id'] ?? 0);
    // Jour + heures (nouveau formulaire) ou date complète (ancien)
    $okD = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v);
    $okT = fn($v) => preg_match('/^\d{2}:\d{2}$/', (string)$v);
    if ($okD($_POST['day'] ?? '') && $okT($_POST['start'] ?? '') && $okT($_POST['end'] ?? '')) {
        $sfStart = $_POST['day'] . ' ' . $_POST['start'] . ':00';
        $sfEnd   = ($okD($_POST['end_day'] ?? '') ? $_POST['end_day'] : $_POST['day']) . ' ' . $_POST['end'] . ':00';
    } else {
        $sfStart = strtotime((string)($_POST['date_start'] ?? '')) ? date('Y-m-d H:i:s', strtotime($_POST['date_start'])) : '';
        $sfEnd   = strtotime((string)($_POST['date_end'] ?? '')) ? date('Y-m-d H:i:s', strtotime($_POST['date_end'])) : '';
    }
    if ($sfStart === '' || $sfEnd === '' || strtotime($sfEnd) <= strtotime($sfStart)) {
        adminFlash('error', 'Vérifiez le jour et les horaires : la fin doit être après le début.');
        Helpers::redirect(u('/admin/planning?edit=' . $id));
    }
    $data = [
        'title'           => Helpers::sanitize($_POST['title']??''),
        'type'            => (function($t) {
            $valid = Database::all("SELECT slug FROM cc_planning_types");
            $slugs = array_column($valid,'slug');
            return in_array($t, $slugs) ? $t : 'open';
        })($_POST['type']??'open'),
        'coach_id'        => (int)($_POST['coach_id']??0)?:null,
        'description'     => Helpers::sanitize($_POST['description']??''),
        'date_start'      => $sfStart,
        'date_end'        => $sfEnd,
        'max_participants'=> (int)($_POST['max_participants']??0)?:null,
        'require_booking' => (int)($_POST['require_booking']??0),
        'booking_mode'    => ($_POST['booking_mode'] ?? '') === 'manual' ? 'manual' : 'auto',
        'booking_form'    => ($_POST['booking_form'] ?? '') === 'external' ? 'external' : 'internal',
        'criteria_ids'      => json_encode(array_map('intval',$_POST['criteria_ids']??[]),JSON_UNESCAPED_UNICODE),
        'criteria_required' => json_encode(array_map('intval',$_POST['criteria_required']??[]),JSON_UNESCAPED_UNICODE),
        // Places limitées par choix d'un critère (option) : seulement pour les critères cochés et la case « Limiter » cochée
        'criteria_quotas'   => (function () {
            $out = []; $ids = array_map('intval', $_POST['criteria_ids'] ?? []);
            foreach ((array)($_POST['quota'] ?? []) as $cid => $opts) {
                $cid = (int)$cid;
                if (!in_array($cid, $ids, true) || empty($_POST['quota_on'][$cid]) || !is_array($opts)) continue;
                foreach ($opts as $label => $n) if ((int)$n > 0) $out[$cid][mb_substr(trim((string)$label), 0, 100)] = min(100000, (int)$n);
            }
            return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null;
        })(),
        'external_url'    => Helpers::sanitize($_POST['external_url']??''),
        // Couleur du type, sauf couleur personnalisée (ancien formulaire : couleur toujours envoyée)
        'color'           => (!isset($_POST['sf']) || !empty($_POST['color_custom'])) && preg_match('/^#[0-9a-fA-F]{6}$/',$_POST['color']??'') ? $_POST['color']
                             : (string)(Database::scalar("SELECT color FROM cc_planning_types WHERE slug=?", [(string)($_POST['type'] ?? 'open')]) ?: '#3b82f6'),
        'recurrence'      => in_array($_POST['recurrence']??'none',['none','daily','weekly','monthly'])?$_POST['recurrence']:'none',
        'recurrence_end'  => ($_POST['recurrence_end']??'') ?: null,
        'published'       => isset($_POST['published']) ? ((int)$_POST['published'] ? 1 : 0) : 1,
        'members_only'    => isset($_POST['members_only'])    ? 1 : 0,
        'members_message' => isset($_POST['members_message']) ? 1 : 0,
        'members_msg_text'=> Helpers::sanitize($_POST['members_msg_text'] ?? 'Il faut être membre pour participer.'),
    ];
    // Dates des copies : intervalle libre (tous les N jours/semaines/mois) ou dates cochées ; ancien champ « recurrence » accepté
    $repDates = [];
    $s0 = strtotime($data['date_start']); $len = max(0, strtotime($data['date_end']) - $s0); $tStart = date('H:i:s', $s0);
    $rm = (string)($_POST['rep_mode'] ?? '');
    if ($rm === '' && $data['recurrence'] !== 'none' && $okD($data['recurrence_end'] ?? '')) { $rm = 'every'; $_POST['rep_n'] = 1; $_POST['rep_unit'] = ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'][$data['recurrence']]; $_POST['rep_until'] = $data['recurrence_end']; }
    if ($rm === 'every' && $okD($_POST['rep_until'] ?? '')) {
        $n = max(1, min(365, (int)($_POST['rep_n'] ?? 1))); $unit = in_array($_POST['rep_unit'] ?? '', ['day', 'week', 'month'], true) ? $_POST['rep_unit'] : 'week';
        $limit = strtotime($_POST['rep_until'] . ' 23:59:59');
        for ($k = 1; $k <= 200; $k++) {
            $t = (new DateTime($data['date_start']))->modify('+' . ($k * $n * ($unit === 'week' ? 7 : 1)) . ' ' . ($unit === 'month' ? 'month' : 'day'))->getTimestamp();
            if ($t > $limit) break;
            $repDates[] = $t;
        }
    } elseif ($rm === 'dates') {
        foreach (array_slice(array_unique(explode(',', (string)($_POST['rep_dates'] ?? ''))), 0, 200) as $d) {
            if ($okD($d) && $d !== date('Y-m-d', $s0)) $repDates[] = strtotime($d . ' ' . $tStart);
        }
    }
    $data['recurrence'] = 'none'; $data['recurrence_end'] = null; // chaque date devient un vrai créneau
    $cols = implode(',',array_map(fn($k)=>"`$k`",array_keys($data)));
    $vals = implode(',',array_fill(0,count($data),'?'));
    $nRep = 0;
    if ($id) {
        $sets = implode(',',array_map(fn($k)=>"`$k`=?",array_keys($data)));
        Database::run("UPDATE cc_planning_slots SET $sets WHERE id=?",[...array_values($data),$id]);
    } else {
        Database::insert("INSERT INTO cc_planning_slots ($cols,created_at) VALUES ($vals,NOW())",array_values($data));
    }
    foreach ($repDates as $t) {
        $c = $data; $c['date_start'] = date('Y-m-d H:i:s', $t); $c['date_end'] = date('Y-m-d H:i:s', $t + $len);
        Database::insert("INSERT INTO cc_planning_slots ($cols,created_at) VALUES ($vals,NOW())", array_values($c));
        $nRep++;
    }
    if ($id) {
        adminFlash('success', 'Créneau modifié' . ($nRep ? ', et copié sur ' . $nRep . ' autre' . ($nRep > 1 ? 's' : '') . ' date' . ($nRep > 1 ? 's' : '') : '') . '.');
    } else {
        adminFlash('success', $nRep ? 'Créneau créé, avec ' . $nRep . ' répétition' . ($nRep > 1 ? 's' : '') . '.' : 'Créneau créé.');
    }
    Helpers::redirect(u('/admin/planning'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_slot'])) {
    $id = (int)($_POST['slot_id']??0);
    Database::run("DELETE FROM cc_planning_bookings WHERE slot_id=?",[$id]);
    Database::run("DELETE FROM cc_planning_slots WHERE id=?",[$id]);
    adminFlash('success','Créneau supprimé.'); Helpers::redirect(u('/admin/planning'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_booking'])) {
    $bid = (int)($_POST['booking_id']??0);
    $st  = in_array($_POST['booking_status']??'',['confirmed','cancelled','waitlist'])?$_POST['booking_status']:null;
    if ($bid && $st) {
        Database::run("UPDATE cc_planning_bookings SET status=? WHERE id=?",[$st,$bid]);
        $booking = Database::one("SELECT b.*, u.email, u.firstname FROM cc_planning_bookings b LEFT JOIN cc_users u ON b.user_id=u.id WHERE b.id=?",[$bid]);
        $slot    = Database::one("SELECT title, date_start FROM cc_planning_slots WHERE id=?",[$booking['slot_id']??0]);
        if ($booking && $slot) {
            $email = $booking['email'] ?? $booking['guest_email'] ?? null;
            $name  = $booking['firstname'] ?? $booking['guest_name'] ?? '';
            if ($email) {
                $tplKey = ['confirmed' => 'booking_validated', 'cancelled' => 'booking_cancelled', 'waitlist' => 'booking_wait'][$st];
                Mails::send($tplKey, (string)$email, (string)$name, ['slot_title' => (string)$slot['title'], 'slot_date' => Helpers::dateTimeFormat($slot['date_start'])]);
            }
        }
        adminFlash('success','Réservation mise à jour.');
    }
    $slotId = $booking['slot_id'] ?? 0;
    Helpers::redirect(u('/admin/planning?view_slot='.$slotId));
}

$editId   = (int)($_GET['edit']??0);
$viewSlot = (int)($_GET['view_slot']??0);
$editSlot = $editId ? Database::one("SELECT * FROM cc_planning_slots WHERE id=?",[$editId]) : null;
$coaches  = Database::all("SELECT id,firstname,lastname FROM cc_users WHERE role IN ('coach','admin','superadmin') AND status='active'");

$tab       = $_GET['tab'] ?? '';
$allCriteria = [];
try { $allCriteria = Database::all("SELECT * FROM cc_planning_criteria ORDER BY sort_order,name"); } catch(Exception $e) {}

// Créer la table si elle n'existe pas encore
try { Database::run("CREATE TABLE IF NOT EXISTS cc_planning_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(50) NOT NULL UNIQUE,
    label VARCHAR(100) NOT NULL,
    color VARCHAR(7) NOT NULL DEFAULT '#6366f1',
    is_system TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0
)"); } catch (Exception $e) {}

// Insérer les types par défaut si la table est vide
try {
    $nb = (int)Database::scalar("SELECT COUNT(*) FROM cc_planning_types");
    if ($nb === 0) {
        $defs = [
            ['open','Libre','#22c55e',1,1],
            ['training','Entraînement','#3b82f6',1,2],
            ['event','Événement','#f59e0b',1,3],
            ['maintenance','Fermé','#6b7280',1,4],
            ['competition','Compétition','#ef4444',1,5],
        ];
        foreach ($defs as $d) {
            try { Database::run("INSERT INTO cc_planning_types (slug,label,color,is_system,sort_order) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE color=VALUES(color)", $d); } catch(Exception $e) {}
        }
    }
} catch (Exception $e) {}

$slotTypes = [];
try {
    $slotTypes = Database::all("SELECT * FROM cc_planning_types ORDER BY sort_order, label");
} catch (Exception $e) { $slotTypes = []; }
$typeMap   = array_column($slotTypes, null, 'slug');

$pageTitle = 'Planning — Administration';

// ── Export PDF inscriptions (avant ob_start pour éviter corruption) ──
if (($tab??'') === 'inscriptions' && isset($_GET['export']) && $_GET['export'] === 'pdf') {
    $expSlot = (int)($_GET['slot'] ?? 0);
    if ($expSlot) {
        $expSlotDetail = Database::one("SELECT * FROM cc_planning_slots WHERE id=?", [$expSlot]);
        $expBookings   = Database::all(
            "SELECT b.*, u.firstname, u.lastname, u.email AS user_email
             FROM cc_planning_bookings b LEFT JOIN cc_users u ON b.user_id=u.id
             WHERE b.slot_id=? ORDER BY b.created_at ASC", [$expSlot]);
        $expTaken = count(array_filter($expBookings, fn($b)=>$b['status']==='confirmed'));
        $expMax   = (int)($expSlotDetail['max_participants'] ?? 0);

        if (!$expSlotDetail) { adminFlash('error', 'Créneau introuvable.'); Helpers::redirect(u('/admin/planning?tab=inscriptions')); }
        require_once CC_ROOT . '/core/PdfKit.php';
        $dtS = new DateTime($expSlotDetail['date_start']);
        $dtE = new DateTime($expSlotDetail['date_end']);

        // Critères du créneau, champs du formulaire, liste noire
        $pdfCritIds = array_map('intval', json_decode($expSlotDetail['criteria_ids'] ?? '[]', true) ?: []);
        $pdfCriteria = [];
        if ($pdfCritIds) { try { $pdfCriteria = Database::all("SELECT * FROM cc_planning_criteria WHERE id IN (" . implode(',', $pdfCritIds) . ") ORDER BY sort_order, name"); } catch (Exception $e) {} }
        $pdfFields = array_values(array_filter(json_decode($expSlotDetail['custom_form_fields'] ?? '[]', true) ?: [], fn($f) => !empty($f['name'])));
        $blIds = [];
        try { foreach (Database::all("SELECT id, note FROM cc_planning_blacklist") as $r) $blIds[(int)$r['id']] = (string)$r['note']; } catch (Throwable $e) {}
        $phones = [];
        $uids = array_filter(array_map(fn($b) => (int)$b['user_id'], $expBookings));
        if ($uids) foreach (Database::all("SELECT id, phone, license_number FROM cc_users WHERE id IN (" . implode(',', $uids) . ")") as $r) $phones[(int)$r['id']] = $r;

        // Ordre : confirmés, à valider, liste d'attente, annulés (dans l'ordre d'arrivée)
        $rank = fn($b) => $b['status'] === 'cancelled' ? 3 : ((int)($b['is_waitlist'] ?? 0) ? 2 : ($b['status'] === 'pending' ? 1 : 0));
        usort($expBookings, fn($a, $b) => [$rank($a), $a['created_at'], $a['id']] <=> [$rank($b), $b['created_at'], $b['id']]);
        $nb = ['confirmed' => 0, 'pending' => 0, 'wait' => 0, 'cancelled' => 0, 'bl' => 0];
        foreach ($expBookings as $b) {
            $r = $rank($b); $nb[['confirmed', 'pending', 'wait', 'cancelled'][$r]]++;
            if (!empty(json_decode($b['form_data'] ?? '{}', true)['_blacklist']) && $b['status'] !== 'cancelled') $nb['bl']++;
        }

        $pdf = new ClubPdf('L');
        $pdf->title = Config::get('club_name', 'Club') . ' - Liste des inscrits';
        $pdf->subtitle = $expSlotDetail['title'] . '  ·  ' . PdfKit::frDate($dtS) . ', ' . $dtS->format('H:i') . ' - ' . $dtE->format('H:i');
        $pdf->right = $nb['confirmed'] . ($expMax ? ' / ' . $expMax : '') . ' confirmé' . ($nb['confirmed'] > 1 ? 's' : '') . ($expMax ? "\n" . max(0, $expMax - $nb['confirmed']) . ' place' . (max(0, $expMax - $nb['confirmed']) > 1 ? 's' : '') . ' libre' . (max(0, $expMax - $nb['confirmed']) > 1 ? 's' : '') : '');
        $pdf->AddPage();

        $chips = [[$nb['confirmed'] . ' confirmé' . ($nb['confirmed'] > 1 ? 's' : ''), [220, 252, 231], [21, 128, 61]]];
        if ($nb['pending']) $chips[] = [$nb['pending'] . ' à valider', [254, 243, 199], [146, 64, 14]];
        if ($nb['wait']) $chips[] = [$nb['wait'] . " en liste d'attente", [224, 231, 255], [55, 48, 163]];
        if ($nb['cancelled']) $chips[] = [$nb['cancelled'] . ' annulé' . ($nb['cancelled'] > 1 ? 's' : ''), [241, 245, 249], [100, 116, 139]];
        if ($nb['bl']) $chips[] = [$nb['bl'] . ' sur la liste noire', [254, 226, 226], [185, 28, 28]];
        foreach (SlotQuota::state($expSlotDetail) as $qs) foreach ($qs as $ql => $st)
            $chips[] = [$ql . ' : ' . $st['taken'] . ' / ' . $st['max'] . ($st['left'] <= 0 ? ' (complet)' : ''), $st['left'] <= 0 ? [254, 226, 226] : [241, 245, 249], $st['left'] <= 0 ? [185, 28, 28] : [51, 65, 85]];
        $pdf->chips($chips);

        // Colonnes : un critère = une colonne (jusqu'à 4), sinon une colonne « Critères » ; champs du formulaire dans « Infos »
        $splitCrit = count($pdfCriteria) <= 4;
        $cols = [7, 44, 56]; $heads = ['#', 'Pilote', 'Contact']; $al = ['C', 'L', 'L'];
        $flex = [];
        if ($pdfCriteria) { if ($splitCrit) foreach ($pdfCriteria as $c) { $flex[] = 'c' . $c['id']; $heads[] = $c['name']; } else { $flex[] = 'crit'; $heads[] = 'Critères'; } }
        if ($pdfFields) { $flex[] = 'infos'; $heads[] = 'Infos du formulaire'; }
        $fixedEnd = [21, 25];
        $left = 277 - array_sum($cols) - array_sum($fixedEnd);
        if ($flex) { $wEach = floor($left / count($flex) * 10) / 10; foreach ($flex as $f) { $cols[] = $wEach; $al[] = 'L'; } $cols[2] += $left - $wEach * count($flex); }
        else $cols[2] += $left;
        $cols[] = $fixedEnd[0]; $heads[] = 'Inscrit le'; $al[] = 'C';
        $cols[] = $fixedEnd[1]; $heads[] = 'Statut'; $al[] = 'C';

        if (!$expBookings) {
            $pdf->SetFont('Arial', 'I', 10); $pdf->SetTextColor(148, 163, 184);
            $pdf->Cell(0, 14, PdfKit::t('Aucune inscription pour ce créneau.'), 0, 1, 'C');
        } else {
            $pdf->table($cols, $heads, $al);
            $i = 0; $even = false;
            foreach ($expBookings as $b2) {
                $fd = json_decode($b2['form_data'] ?? '{}', true) ?: [];
                $cd = $fd['_criteria'] ?? (json_decode($b2['criteria_data'] ?? '{}', true) ?: []);
                $u = $phones[(int)$b2['user_id']] ?? [];
                $isBl = !empty($fd['_blacklist']);
                $name = [[trim((string)($b2['firstname'] ? $b2['firstname'] . ' ' . $b2['lastname'] : ($b2['guest_name'] ?: 'Visiteur'))), true],
                    [($b2['user_id'] ? 'Membre' : 'Visiteur') . (!empty($u['license_number']) ? ' · Licence ' . $u['license_number'] : ''), false, [100, 116, 139]]];
                if ($isBl) $name[] = ['LISTE NOIRE' . (!empty($blIds[(int)$fd['_blacklist']]) ? ' : ' . $blIds[(int)$fd['_blacklist']] : ''), true, [185, 28, 28]];
                $contact = [[(string)($b2['user_email'] ?: ($b2['guest_email'] ?: '-')), false]];
                if (!empty($u['phone'])) $contact[] = [(string)$u['phone'], false, [71, 85, 105]];
                $row = [(string)(++$i), $name, $contact];
                $style = ['fill' => $isBl ? [254, 242, 242] : ($even ? [248, 250, 252] : [255, 255, 255]), 'cells' => []];
                if ($isBl) $style['bar'] = [220, 38, 38];
                foreach ($flex as $f) {
                    if ($f === 'infos') {
                        $parts = [];
                        foreach ($pdfFields as $fl) { $v = trim((string)($fd[$fl['name']] ?? '')); if ($v !== '') $parts[] = ($fl['label'] ?? $fl['name']) . ' : ' . $v; }
                        $row[] = $parts ? implode("\n", $parts) : '-';
                    } elseif ($f === 'crit') {
                        $parts = [];
                        foreach ($pdfCriteria as $c) { $v = trim((string)($cd[$c['id']]['value'] ?? '')); if ($v !== '') $parts[] = $c['name'] . ' : ' . $v . (!empty($c['range_unit']) && $c['field_type'] === 'range' ? ' ' . $c['range_unit'] : ''); }
                        $row[] = $parts ? implode("\n", $parts) : '-';
                    } else {
                        $c = null; foreach ($pdfCriteria as $cc) if ('c' . $cc['id'] === $f) $c = $cc;
                        $v = trim((string)($cd[$c['id']]['value'] ?? ''));
                        if ($v !== '' && $c['field_type'] === 'range' && !empty($c['range_unit'])) $v .= ' ' . $c['range_unit'];
                        $row[] = $v !== '' ? $v : '-';
                        // Couleur du critère (si « couleur » est activée sur ce critère)
                        if ($v !== '' && !empty($c['use_color'])) { $bg = PdfKit::rgb($c['color'] ?? '', [226, 232, 240]); $style['cells'][count($row) - 1] = ['badge' => $bg, 'color' => PdfKit::ink($bg), 'bold' => true]; }
                    }
                }
                $row[] = (new DateTime($b2['created_at']))->format('d/m/Y') . "\n" . (new DateTime($b2['created_at']))->format('H:i');
                $r = $rank($b2);
                $row[] = ['Confirmé', 'À valider', "Liste d'attente", 'Annulé'][$r];
                $style['cells'][count($row) - 1] = ['bold' => true, 'color' => [[21, 128, 61], [180, 83, 9], [67, 56, 202], [148, 163, 184]][$r]];
                $pdf->row($row, $style);
                $even = !$even;
            }
            $pdf->endTable();
            if ($nb['bl']) {
                $pdf->SetFont('Arial', '', 7.5); $pdf->SetTextColor(185, 28, 28);
                $pdf->MultiCell(0, 4, PdfKit::t('Lignes en rouge : personne présente sur la liste noire du club (Planning > Liste noire). Ne pas diffuser ce document.'));
            }
        }
        PdfKit::download($pdf, 'inscriptions-' . $dtS->format('Y-m-d') . '-' . $expSlot . '.pdf');
    }
}

ob_start();
?>
<div class="page-head">
  <h1><?=Theme::icon('calendar',16)?> Planning</h1>
  <div style="display:flex;gap:.5rem;flex-wrap:wrap">
    <a href="<?=u('/admin/planning')?>" class="btn <?=in_array($tab??'', ['', 'list'], true)?'btn-primary':'btn-ghost'?>"><?=Theme::icon('list',16)?> Créneaux</a>
    <a href="<?=u('/admin/planning?tab=types')?>" class="btn <?=($tab??'')==='types'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('tag',16)?> Types</a>
    <a href="<?=u('/admin/planning?tab=inscriptions')?>" class="btn <?=($tab??'')==='inscriptions'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('list',16)?> Inscriptions</a>
    <a href="<?=u('/admin/planning?tab=criteria')?>" class="btn <?=($tab??'')==='criteria'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('tag',16)?> Critères</a>
    <a href="<?=u('/admin/planning?tab=booking_settings')?>" class="btn <?=($tab??'')==='booking_settings'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('settings',16)?> Réservations</a>
    <a href="<?=u('/admin/planning?tab=blacklist')?>" class="btn <?=($tab??'')==='blacklist'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('ban',16)?> Liste noire</a>
    <a href="<?=u('/admin/planning?tab=export')?>" class="btn <?=($tab??'')==='export'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('download',16)?> Export</a>
    <?php if(($tab??'')==='list'):?>
    <a href="<?=u('/admin/planning?edit=0')?>" class="btn btn-ghost">+ Nouveau créneau</a>
    <?php endif;?>
  </div>
</div>

<?php if(isset($_GET['edit'])): ?>
<?php include __DIR__ . '/planning_slot_form.php'; ?>

<?php elseif($viewSlot): ?>
<?php
$slot     = Database::one("SELECT s.*,u.firstname AS cn,u.lastname AS cl FROM cc_planning_slots s LEFT JOIN cc_users u ON s.coach_id=u.id WHERE s.id=?",[$viewSlot]);
$bookings = Database::all("SELECT b.*,u.firstname,u.lastname,u.email FROM cc_planning_bookings b LEFT JOIN cc_users u ON b.user_id=u.id WHERE b.slot_id=? ORDER BY b.created_at",[$viewSlot]);
?>
<div class="page-head" style="margin-bottom:1rem">
  <h2 style="font-size:1.2rem"><?=Helpers::e($slot['title']??'')?> — <?=Helpers::dateTimeFormat($slot['date_start']??'')?></h2>
  <a href="<?=u('/admin/planning')?>" class="btn btn-ghost btn-sm">← Retour</a>
</div>
<div class="ac">
  <div class="ac-header"><h2>Réservations (<?=count($bookings)?>)</h2></div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Personne</th><th>Email</th><th>Statut</th><th>Date</th><th>Action</th></tr></thead>
    <tbody>
      <?php foreach($bookings as $b): ?>
      <tr>
        <td><?=Helpers::e(($b['firstname']??$b['guest_name']??'').' '.($b['lastname']??''))?></td>
        <td style="font-size:.8rem"><?=Helpers::e($b['email']??$b['guest_email']??'')?></td>
        <td>
          <span class="badge badge-<?=match($b['status']){
            'confirmed'=>'success','waitlist'=>'warning',default=>'muted'
          }?>">
            <?=match($b['status']){'confirmed'=>'Confirmé','cancelled'=>'Annulé','waitlist'=>'Liste attente',default=>$b['status']}?>
          </span>
        </td>
        <td style="font-size:.78rem"><?=Helpers::dateFormat($b['created_at'])?></td>
        <td>
          <form method="post" style="display:inline-flex;gap:.35rem">
            <?=Auth::csrfField()?>
            <input type="hidden" name="booking_id" value="<?=$b['id']?>">
            <select name="booking_status" style="padding:.2rem .4rem;border:1px solid #e2e8f0;border-radius:6px;font-size:.78rem">
              <option value="confirmed" <?=$b['status']==='confirmed'?'selected':''?>>Confirmé</option>
              <option value="waitlist"  <?=$b['status']==='waitlist' ?'selected':''?>>Liste attente</option>
              <option value="cancelled" <?=$b['status']==='cancelled'?'selected':''?>>Annulé</option>
            </select>
            <button type="submit" name="update_booking" class="btn btn-ghost btn-sm">✓</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if(empty($bookings)): ?><tr><td colspan="5" style="text-align:center;padding:2rem;color:#94a3b8">Aucune réservation</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<?php elseif($tab === ''): ?>
<?php include __DIR__ . '/planning_agenda.php'; ?>
<p style="margin-top:1rem;font-size:.82rem"><a href="<?=u('/admin/planning?tab=list')?>"><?=Theme::icon('list',14)?> Voir tous les créneaux sous forme de tableau</a></p>

<?php elseif($tab === 'list'): ?>
<div class="ac">
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Titre</th><th>Type</th><th>Date</th><th>Coach</th><th>Places</th><th>Mode</th><th>Actions</th></tr></thead>
    <tbody>
      <?php
      $allSlots = Database::all("SELECT s.*, u.firstname AS cn, u.lastname AS cl,
        (SELECT COUNT(*) FROM cc_planning_bookings b WHERE b.slot_id=s.id AND b.status='confirmed') AS booked
        FROM cc_planning_slots s LEFT JOIN cc_users u ON s.coach_id=u.id ORDER BY s.date_start DESC LIMIT 60");
      foreach($allSlots as $s):
        $typeRow   = $typeMap[$s['type']] ?? null;
        $slotColor = $typeRow['color'] ?? '#3b82f6';
        $typeLabel = $typeRow['label'] ?? $s['type'];
      ?>
      <tr>
        <td><strong><?=Helpers::e($s['title'])?></strong></td>
        <td><span class="badge" style="background:<?=Helpers::e($slotColor)?>;color:#fff;font-size:.65rem"><?=Helpers::e($s['type'])?></span></td>
        <td style="font-size:.8rem"><?=Helpers::dateTimeFormat($s['date_start'])?></td>
        <td><?=$s['cn']?Helpers::e($s['cn'].' '.$s['cl']):'—'?></td>
        <td><?=$s['max_participants']?$s['booked'].'/'.$s['max_participants']:'∞'?></td>
        <td><span class="badge badge-muted" style="font-size:.65rem"><?=($s['booking_mode']??'auto')==='manual'?'Manuel':'Auto'?></span></td>
        <td style="display:flex;gap:.35rem">
          <?php if($s['max_participants']): ?>
            <a href="<?=u('/admin/planning?view_slot='.$s['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('users',16)?> <?=$s['booked']?></a>
          <?php endif; ?>
          <a href="<?=u('/admin/planning?edit='.$s['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('edit',16)?></a>
          <form method="post" onsubmit="return confirm('Supprimer ce créneau ?')">
            <?=Auth::csrfField()?>
            <input type="hidden" name="slot_id" value="<?=$s['id']?>">
            <button type="submit" name="delete_slot" class="btn btn-danger btn-sm"><?=Theme::icon('trash',16)?></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if(empty($allSlots)): ?>
        <tr><td colspan="7" style="text-align:center;padding:2rem;color:#94a3b8">Aucun créneau. <a href="<?=u('/admin/planning?edit=0')?>">Créer le premier →</a></td></tr>
      <?php endif; ?>
    </tbody>
  </table></div>
</div>

<?php elseif($tab === 'criteria'): ?>
<?php
$editCritId = (int)($_GET['edit_crit'] ?? 0);
$editCrit   = $editCritId ? Database::one("SELECT * FROM cc_planning_criteria WHERE id=?",[$editCritId]) : null;
$editOpts   = $editCrit ? (json_decode($editCrit['options']??'[]',true)??[]) : [];
$ftype      = $editCrit['field_type'] ?? 'text';
?>

<style>
/* Type selector */
.crit-type-grid { display:grid; grid-template-columns:repeat(4,1fr); gap:.5rem; margin-top:.4rem; }
.crit-type-card { position:relative; }
.crit-type-card input[type=radio] { position:absolute;opacity:0;width:0;height:0; }
.crit-type-card label {
  display:flex; flex-direction:column; align-items:center; justify-content:center;
  gap:.2rem; padding:.6rem .4rem; border-radius:10px; border:2px solid #e2e8f0;
  cursor:pointer; text-align:center; transition:all .15s; background:#fff;
  font-size:.78rem; font-weight:600; color:#374151; line-height:1.3;
}
.crit-type-card label .icon { font-size:1.3rem; margin-bottom:.1rem; }
.crit-type-card label .sub  { font-size:.68rem; font-weight:400; color:#94a3b8; }
.crit-type-card input:checked + label {
  border-color:var(--color-primary); background:#eff6ff; color:var(--color-primary);
}
.crit-type-card input:checked + label .sub { color:#6366f1; }
/* Sections conditionnelles */
/* crit-section géré uniquement par JS */
</style>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;align-items:start">

  <!-- FORMULAIRE -->
  <div class="ac">
    <div class="ac-header">
      <h2><?=$editCrit?'Modifier le critère':'Nouveau critère'?></h2>
      <?php if($editCrit):?><a href="<?=u('/admin/planning?tab=criteria')?>" class="btn btn-ghost btn-sm">← Annuler</a><?php endif;?>
    </div>
    <div class="ac-body">
      <form method="post">
        <?=Auth::csrfField()?>
        <input type="hidden" name="criteria_id" value="<?=$editCrit['id']??0?>">

        <!-- Nom -->
        <div class="fg" style="margin-bottom:1rem">
          <label>Nom du critère *</label>
          <input type="text" name="criteria_name" class="be-input" required
            value="<?=Helpers::e($editCrit['name']??'')?>" placeholder="Ex: Niveau, Âge, Catégorie…">
        </div>

        <!-- Type — grille 4 colonnes, style card CSS pur -->
        <div class="fg" style="margin-bottom:1rem">
          <label>Type de champ</label>
          <div class="crit-type-grid">
            <?php
            $types = [
              'text'   => [Theme::icon('edit',18),'Texte libre'],
              'number' => [Theme::icon('list',18),'Nombre'],
              'range'  => [Theme::icon('scale',18),'Tranche min/max'],
              'select' => [Theme::icon('list',18),'Liste déroulante'],
            ];
            foreach($types as $k=>[$ico,$lbl]):
              $sel = $ftype===$k;
            ?>
            <div class="crit-type-card">
              <input type="radio" name="field_type" value="<?=$k?>" id="ft-<?=$k?>"
                <?=$sel?'checked':''?> onchange="showCritSection(this.value)">
              <label for="ft-<?=$k?>">
                <span class="icon"><?=$ico?></span>
                <?=$lbl?>
              </label>
            </div>
            <?php endforeach;?>
          </div>
        </div>

        <!-- Section : RANGE -->
        <div id="cs-range" class="crit-section<?=$ftype==='range'?' active':''?>"
          style="background:#f8fafc;border-radius:10px;padding:.875rem;margin-bottom:.875rem">
          <label style="display:block;font-size:.82rem;font-weight:700;color:#64748b;margin-bottom:.5rem">Bornes de la tranche</label>
          <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
            <input type="number" name="range_min" class="be-input" style="max-width:80px"
              value="<?=$editCrit['range_min']??''?>" placeholder="Min">
            <span style="color:#64748b;font-size:.875rem">à</span>
            <input type="number" name="range_max" class="be-input" style="max-width:80px"
              value="<?=$editCrit['range_max']??''?>" placeholder="Max">
            <input type="text" name="range_unit" class="be-input" style="max-width:100px"
              value="<?=Helpers::e($editCrit['range_unit']??'')?>" placeholder="Ex: ans">
          </div>
          <div style="font-size:.72rem;color:#94a3b8;margin-top:.4rem">Le membre verra deux champs : "entre X et Y ans"</div>
        </div>

        <!-- Section : OPTIONS (select) -->
        <div id="cs-select" class="crit-section<?=$ftype==='select'?' active':''?>"
          style="background:#f8fafc;border-radius:10px;padding:.875rem;margin-bottom:.875rem">
          <label style="display:block;font-size:.82rem;font-weight:700;color:#64748b;margin-bottom:.5rem">
            Options du menu déroulant
          </label>
          <div id="crit-options">
            <?php foreach($editOpts as $o):?>
            <div class="crit-opt-row" style="display:flex;gap:.4rem;align-items:center;margin-bottom:.4rem">
              <input type="color" name="opt_color[]" value="<?=Helpers::e($o['color']??'#6366f1')?>"
                style="width:34px;height:34px;border-radius:6px;border:1.5px solid #e2e8f0;cursor:pointer;padding:2px;flex-shrink:0">
              <input type="text" name="opt_label[]" value="<?=Helpers::e($o['label']??'')?>"
                class="be-input" style="flex:1" placeholder="Ex: Benjamin, Cadet…">
              <button type="button" onclick="this.closest('.crit-opt-row').remove()"
                style="background:#fee2e2;border:none;border-radius:6px;width:30px;height:30px;cursor:pointer;color:#dc2626;flex-shrink:0;font-size:1rem">×</button>
            </div>
            <?php endforeach;?>
          </div>
          <button type="button" onclick="addCritOpt()"
            style="background:#fff;border:1.5px dashed #6366f1;border-radius:8px;padding:.4rem .875rem;cursor:pointer;font-size:.82rem;color:#6366f1;width:100%;margin-top:.25rem;font-family:inherit;font-weight:600">
            + Ajouter une option
          </button>
          <label style="display:flex;align-items:center;gap:.4rem;margin-top:.625rem;font-size:.82rem;cursor:pointer">
            <input type="checkbox" name="criteria_allow_other" value="1"
              <?=($editCrit['allow_other']??0)?'checked':''?> style="accent-color:var(--color-primary)">
            Autoriser "Autre" (champ texte libre en plus)
          </label>
        </div>

        <!-- Couleur globale -->
        <div style="display:flex;align-items:center;gap:.875rem;padding:.75rem;background:#f8fafc;border-radius:10px;margin-bottom:.875rem">
          <label style="display:flex;align-items:center;gap:.4rem;cursor:pointer;font-size:.875rem;font-weight:600;flex:1">
            <input type="checkbox" name="use_color" value="1"
              id="use-color-chk" <?=($editCrit['use_color']??0)?'checked':''?>
              onchange="document.getElementById('color-pick').style.opacity=this.checked?'1':'.3';document.getElementById('color-pick').disabled=!this.checked"
              style="accent-color:var(--color-primary)">
            Associer une couleur au critère
          </label>
          <input type="color" name="color" id="color-pick"
            value="<?=Helpers::e($editCrit['color']??'#6366f1')?>"
            <?=($editCrit['use_color']??0)?'':'disabled'?>
            style="width:38px;height:34px;border-radius:6px;border:1.5px solid #e2e8f0;cursor:pointer;padding:2px;opacity:<?=($editCrit['use_color']??0)?'1':'.3'?>">
        </div>

        <!-- Obligatoire -->
        <label style="display:flex;align-items:center;gap:.4rem;cursor:pointer;font-size:.875rem;margin-bottom:1rem">
          <input type="checkbox" name="criteria_required" value="1"
            <?=($editCrit['required']??1)?'checked':''?> style="accent-color:var(--color-primary)">
          <strong>Obligatoire par défaut</strong>
          <span style="color:#94a3b8;font-size:.78rem">(peut être ajusté par créneau)</span>
        </label>

        <button type="submit" name="save_criteria" class="btn btn-primary">
          <?=$editCrit?'Modifier le critère':'Créer le critère'?>
        </button>
      </form>
    </div>
  </div>

  <!-- LISTE -->
  <div class="ac">
    <div class="ac-header"><h2>Critères existants (<?=count($allCriteria)?>)</h2></div>
    <?php if(empty($allCriteria)):?>
    <div style="padding:2rem;text-align:center;color:#94a3b8">Aucun critère.</div>
    <?php else:?>
    <div style="padding:.5rem">
      <?php
      $typeIcons = ['text'=>Theme::icon('edit',18),'number'=>Theme::icon('list',18),'range'=>Theme::icon('scale',18),'select'=>Theme::icon('list',18)];
      foreach($allCriteria as $cr):
        $opts2 = json_decode($cr['options']??'[]',true)??[];
      ?>
      <div style="padding:.875rem 1rem;border-radius:10px;border:1.5px solid #e2e8f0;margin-bottom:.5rem;background:#fff">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:.5rem">
          <div style="flex:1;min-width:0">
            <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.3rem;flex-wrap:wrap">
              <?php if($cr['use_color']??0):?>
              <span style="width:11px;height:11px;border-radius:50%;background:<?=Helpers::e($cr['color']??'#6366f1')?>;display:inline-block;flex-shrink:0"></span>
              <?php endif;?>
              <strong style="font-size:.9rem"><?=Helpers::e($cr['name'])?></strong>
              <span style="background:#f1f5f9;color:#64748b;padding:.1rem .4rem;border-radius:4px;font-size:.68rem;font-weight:700">
                <?=($typeIcons[$cr['field_type']??'text']??Theme::icon('edit',18)).' '.(['text'=>'Texte','number'=>'Nombre','range'=>'Tranche','select'=>'Liste'][$cr['field_type']??'text']??'Texte')?>
              </span>
              <?php if($cr['required']):?><span style="color:#ef4444;font-size:.68rem;font-weight:700">*obligatoire</span><?php endif;?>
            </div>
            <?php if($cr['field_type']==='range'):?>
            <div style="font-size:.75rem;color:#64748b">entre <?=$cr['range_min']??'?'?> et <?=$cr['range_max']??'?'?> <?=Helpers::e($cr['range_unit']??'')?></div>
            <?php elseif(!empty($opts2)):?>
            <div style="display:flex;flex-wrap:wrap;gap:.2rem;margin-top:.25rem">
              <?php foreach($opts2 as $o2):?>
              <span style="background:<?=Helpers::e($o2['color']??'#6366f1')?>;color:#fff;padding:.1rem .45rem;border-radius:99px;font-size:.7rem;font-weight:700">
                <?=Helpers::e($o2['label'])?>
              </span>
              <?php endforeach;?>
            </div>
            <?php endif;?>
          </div>
          <div style="display:flex;gap:.35rem;flex-shrink:0">
            <a href="<?=u('/admin/planning?tab=criteria&edit_crit='.$cr['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('edit',16)?></a>
            <form method="post" onsubmit="return confirm('Supprimer ce critère ?')">
              <?=Auth::csrfField()?>
              <input type="hidden" name="criteria_id" value="<?=$cr['id']?>">
              <button type="submit" name="delete_criteria" class="btn btn-danger btn-sm"><?=Theme::icon('trash',16)?></button>
            </form>
          </div>
        </div>
      </div>
      <?php endforeach;?>
    </div>
    <?php endif;?>
  </div>
</div>

<script>
// Initialiser les sections cachées dès que le script est parsé
(function initCritSections() {
  // Cacher TOUTES les sections conditionnelles via style inline
  var sections = ['cs-range', 'cs-select'];
  sections.forEach(function(id) {
    var el = document.getElementById(id);
    if (el) el.style.display = 'none';
  });
  // Afficher celle qui correspond au type actuellement sélectionné
  var checked = document.querySelector('[name="field_type"]:checked');
  var current = checked ? checked.value : 'text';
  var toShow = document.getElementById('cs-' + current);
  if (toShow) toShow.style.display = 'block';
})();

function showCritSection(val) {
  // Cacher toutes les sections
  ['cs-range', 'cs-select'].forEach(function(id) {
    var el = document.getElementById(id);
    if (el) el.style.display = 'none';
  });
  // Afficher la bonne
  var target = document.getElementById('cs-' + val);
  if (target) target.style.display = 'block';
}

function removeOptRow(btn) {
  var row = btn.parentNode;
  if (row) row.parentNode.removeChild(row);
}

function addCritOpt() {
  var c = document.getElementById('crit-options');
  if (!c) return;
  var row = document.createElement('div');
  row.style.cssText = 'display:flex;gap:.4rem;align-items:center;margin-bottom:.4rem';
  var colorIn = document.createElement('input');
  colorIn.type = 'color'; colorIn.name = 'opt_color[]'; colorIn.value = '#6366f1';
  colorIn.style.cssText = 'width:34px;height:34px;border-radius:6px;border:1.5px solid #e2e8f0;cursor:pointer;padding:2px;flex-shrink:0';
  var textIn = document.createElement('input');
  textIn.type = 'text'; textIn.name = 'opt_label[]'; textIn.placeholder = 'Ex: Benjamin, Cadet…';
  textIn.className = 'be-input'; textIn.style.cssText = 'flex:1';
  var delBtn = document.createElement('button');
  delBtn.type = 'button'; delBtn.innerHTML = '×';
  delBtn.style.cssText = 'background:#fee2e2;border:none;border-radius:6px;width:30px;height:30px;cursor:pointer;color:#dc2626;flex-shrink:0;font-size:1rem';
  delBtn.onclick = function() { removeOptRow(this); };
  row.appendChild(colorIn); row.appendChild(textIn); row.appendChild(delBtn);
  c.appendChild(row);
  textIn.focus();
}
</script>

<?php elseif($tab === 'booking_settings'): ?>
<?php
$bookingMode    = Config::get('booking_mode',         'auto');
$waitlistOn     = (int)Config::get('booking_waitlist',     0);
$maxWaitlist    = (int)Config::get('booking_max_waitlist', 10);
?>
<div class="ac" style="max-width:680px">
  <div class="ac-header"><h2><?=Theme::icon('settings',16)?> Paramètres de réservation</h2></div>
  <div class="ac-body">
    <form method="post">
      <?=Auth::csrfField()?>

      <!-- Mode de confirmation -->
      <div style="margin-bottom:2rem">
        <label style="display:block;font-weight:700;font-size:.95rem;margin-bottom:1rem">Mode de confirmation des inscriptions</label>

        <label style="display:flex;align-items:flex-start;gap:1rem;padding:1.1rem 1.25rem;border:2px solid <?=$bookingMode==='auto'?'var(--color-primary)':'#e2e8f0'?>;border-radius:12px;cursor:pointer;margin-bottom:.75rem;background:<?=$bookingMode==='auto'?'#eff6ff':'#fff'?>">
          <input type="radio" name="booking_mode" value="auto" <?=$bookingMode==='auto'?'checked':''?> style="margin-top:3px;accent-color:var(--color-primary);width:18px;height:18px;flex-shrink:0">
          <div>
            <div style="font-weight:700;font-size:.95rem;margin-bottom:.2rem"><?=Theme::icon('check',16)?> Confirmation automatique</div>
            <div style="font-size:.83rem;color:#64748b;line-height:1.5">L'inscription est confirmée immédiatement. Un email de confirmation est envoyé automatiquement à l'utilisateur.</div>
          </div>
        </label>

        <label style="display:flex;align-items:flex-start;gap:1rem;padding:1.1rem 1.25rem;border:2px solid <?=$bookingMode==='manual'?'var(--color-primary)':'#e2e8f0'?>;border-radius:12px;cursor:pointer;background:<?=$bookingMode==='manual'?'#eff6ff':'#fff'?>">
          <input type="radio" name="booking_mode" value="manual" <?=$bookingMode==='manual'?'checked':''?> style="margin-top:3px;accent-color:var(--color-primary);width:18px;height:18px;flex-shrink:0">
          <div>
            <div style="font-weight:700;font-size:.95rem;margin-bottom:.2rem"><?=Theme::icon('clock',16)?> Validation manuelle</div>
            <div style="font-size:.83rem;color:#64748b;line-height:1.5">L'inscription passe en statut "En attente". Un email d'attente est envoyé à l'utilisateur. Vous devez confirmer ou refuser depuis l'onglet Inscriptions. Un email de confirmation ou de refus est envoyé à la validation.</div>
          </div>
        </label>
      </div>

      <!-- Liste d'attente -->
      <div style="margin-bottom:2rem;padding:1.25rem;background:#f8fafc;border-radius:12px;border:1.5px solid #e2e8f0">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.75rem">
          <div>
            <div style="font-weight:700;font-size:.95rem"><?=Theme::icon('list',16)?> Liste d'attente</div>
            <div style="font-size:.83rem;color:#64748b;margin-top:.2rem">Si toutes les places sont prises, proposer une liste d'attente</div>
          </div>
          <!-- Toggle CSS pur -->
          <label style="display:flex;align-items:center;gap:.5rem;cursor:pointer">
            <span style="font-size:.82rem;color:#64748b"><?=$waitlistOn?'Activée':'Désactivée'?></span>
            <span style="position:relative;display:inline-block;width:44px;height:24px">
              <input type="checkbox" name="enable_waitlist" value="1" <?=$waitlistOn?'checked':''?>
                id="waitlist-toggle"
                onchange="document.getElementById('waitlist-opts').style.display=this.checked?'block':'none';this.previousElementSibling.previousElementSibling.textContent=this.checked?'Activée':'Désactivée'"
                style="opacity:0;position:absolute;inset:0;margin:0;cursor:pointer;z-index:2;width:100%;height:100%">
              <span style="position:absolute;inset:0;border-radius:99px;transition:background .2s;pointer-events:none"
                id="waitlist-track"
                class="wl-track <?=$waitlistOn?'wl-on':'wl-off'?>"></span>
              <span style="position:absolute;top:3px;width:18px;height:18px;background:#fff;border-radius:50%;transition:left .2s;box-shadow:0 1px 3px rgba(0,0,0,.2);pointer-events:none"
                id="waitlist-thumb"
                class="wl-thumb <?=$waitlistOn?'wl-on':'wl-off'?>"></span>
            </span>
          </label>
        </div>
        <style>
          .wl-track.wl-on  { background:var(--color-primary); }
          .wl-track.wl-off { background:#e2e8f0; }
          .wl-thumb.wl-on  { left:23px; }
          .wl-thumb.wl-off { left:3px; }
          #waitlist-toggle:checked ~ .wl-track { background:var(--color-primary); }
          #waitlist-toggle:checked ~ .wl-thumb { left:23px; }
          /* Approche native CSS */
          #waitlist-toggle:checked + span.wl-track { background:var(--color-primary); }
        </style>
        <script>
        (function() {
          var chk   = document.getElementById('waitlist-toggle');
          var track = document.getElementById('waitlist-track');
          var thumb = document.getElementById('waitlist-thumb');
          if (!chk) return;
          function update() {
            track.style.background = chk.checked ? 'var(--color-primary)' : '#e2e8f0';
            thumb.style.left       = chk.checked ? '23px' : '3px';
          }
          update();
          chk.addEventListener('change', update);
        })();
        </script>
        <div id="waitlist-opts" style="<?=$waitlistOn?'':'display:none'?>">
          <div class="fg" style="margin:0;max-width:280px">
            <label style="font-size:.82rem;font-weight:600">Nombre max de personnes en liste d'attente (0 = illimité)</label>
            <input type="number" name="max_waitlist" value="<?=$maxWaitlist?>" min="0" max="999"
              class="be-input" style="max-width:100px;margin-top:.35rem">
          </div>
        </div>
      </div>

      <!-- Résumé comportement -->
      <div style="padding:1rem 1.25rem;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;margin-bottom:1.5rem;font-size:.85rem;line-height:1.6;color:#166534">
        <strong>Comportement actuel :</strong><br>
        <?php if($bookingMode==='auto'): ?>
        • Inscription → statut <strong>Confirmé</strong> + email de confirmation envoyé<br>
        <?php else: ?>
        • Inscription → statut <strong>En attente</strong> + email "votre demande est en cours d'examen"<br>
        • Admin confirme → email de confirmation envoyé<br>
        • Admin annule → email de refus envoyé<br>
        <?php endif; ?>
        <?php if($waitlistOn): ?>
        • Si créneau complet → inscription en <strong>liste d'attente</strong>
          <?=$maxWaitlist>0?' (max '.$maxWaitlist.' personnes)':' (illimitée)'?><br>
        • Si place se libère → premier en liste promu automatiquement
        <?php else: ?>
        • Si créneau complet → inscription refusée
        <?php endif; ?>
      </div>

      <!-- Affichage sur le site -->
      <?php $dv = Config::get('planning_default_view', 'boutons'); $bd = (int)Config::get('planning_btn_days', 60); ?>
      <input type="hidden" name="display_form" value="1">
      <div class="pl-disp">
        <label style="display:block;font-weight:700;font-size:.95rem;margin:0 0 .3rem">Affichage de la page Planning</label>
        <p style="font-size:.83rem;color:#64748b;margin:0 0 .9rem">Ce que les visiteurs voient en arrivant.</p>
        <div class="pl-dchoice">
          <label><input type="radio" name="planning_default_view" value="boutons"<?=$dv !== 'calendar' ? ' checked' : ''?>><span><i class="pl-dimg pl-dimg-b"><b></b><b></b><b></b></i><strong>Des boutons</strong><small>« S'inscrire le mercredi 16 décembre… » : le plus simple</small></span></label>
          <label><input type="radio" name="planning_default_view" value="calendar"<?=$dv === 'calendar' ? ' checked' : ''?>><span><i class="pl-dimg pl-dimg-c"><b></b><b></b><b></b><b></b><b></b><b></b><b></b><b></b></i><strong>Un calendrier</strong><small>Le mois en entier, comme avant</small></span></label>
        </div>
        <label class="pl-dsw"><span><b>Petit calendrier à côté des boutons</b><small>Pour choisir une date d'un coup d'œil.</small></span><input type="checkbox" name="planning_mini_cal" value="1"<?=Config::get('planning_mini_cal', '1') === '1' ? ' checked' : ''?>><i></i></label>
        <label class="pl-dsw"><span><b>Les visiteurs peuvent changer d'affichage</b><small>Boutons « Dates / Mois / Semaine / Liste » en haut du planning.</small></span><input type="checkbox" name="planning_allow_switch" value="1"<?=Config::get('planning_allow_switch', '1') === '1' ? ' checked' : ''?>><i></i></label>
        <div style="margin-top:.9rem"><label style="font-weight:600;font-size:.88rem">Boutons affichés pour les</label>
          <select name="planning_btn_days" class="be-select" style="max-width:220px;margin-top:.3rem">
            <?php foreach ([14 => '2 prochaines semaines', 30 => 'prochains 30 jours', 60 => 'prochains 2 mois', 90 => 'prochains 3 mois'] as $k => $l): ?><option value="<?=$k?>"<?=$bd === $k ? ' selected' : ''?>><?=$l?></option><?php endforeach; ?>
          </select></div>
        <p style="font-size:.8rem;color:#64748b;margin:.8rem 0 0">Le texte de chaque bouton se règle par type, dans l'onglet <a href="<?=u('/admin/planning?tab=types')?>">Types</a>.</p>
      </div>
      <style>
      .pl-disp{border-top:1px solid #e2e8f0;margin:1.75rem 0 1.5rem;padding-top:1.5rem}
      .pl-dchoice{display:grid;grid-template-columns:1fr 1fr;gap:.6rem;margin-bottom:.9rem}
      .pl-dchoice label{position:relative;margin:0;text-transform:none;letter-spacing:normal;cursor:pointer}
      .pl-dchoice input{position:absolute;opacity:0}
      .pl-dchoice span{display:flex;flex-direction:column;gap:.25rem;padding:.9rem;border:2px solid #e2e8f0;border-radius:14px;height:100%;box-sizing:border-box;transition:.15s}
      .pl-dchoice input:checked+span{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 6%,#fff)}
      .pl-dchoice input:focus-visible+span{outline:2px solid var(--color-primary);outline-offset:2px}
      .pl-dchoice strong{font-size:.92rem;color:#0f172a}.pl-dchoice small{font-size:.78rem;color:#64748b;font-weight:400}
      .pl-dimg{display:grid;gap:4px;height:54px;margin-bottom:.35rem}
      .pl-dimg-b{grid-template-rows:repeat(3,1fr)}.pl-dimg-b b{background:var(--color-primary);opacity:.8;border-radius:5px}
      .pl-dimg-c{grid-template-columns:repeat(4,1fr)}.pl-dimg-c b{background:#e2e8f0;border-radius:3px}.pl-dimg-c b:nth-child(3),.pl-dimg-c b:nth-child(6){background:var(--color-primary)}
      .pl-dsw{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.75rem .9rem;background:#f8fafc;border-radius:10px;margin:.45rem 0 0;cursor:pointer;position:relative;text-transform:none;letter-spacing:normal}
      .pl-dsw b{display:block;font-size:.88rem;color:#0f172a}.pl-dsw small{display:block;font-size:.76rem;color:#64748b;font-weight:400}
      .pl-dsw input{position:absolute;opacity:0}
      .pl-dsw i{flex:none;width:44px;height:26px;border-radius:999px;background:#cbd5e1;position:relative;transition:.2s}
      .pl-dsw i::after{content:'';position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:.2s}
      .pl-dsw input:checked+i{background:var(--color-primary)}.pl-dsw input:checked+i::after{left:21px}
      .pl-dsw input:focus-visible+i{outline:2px solid var(--color-primary);outline-offset:2px}
      @media(max-width:520px){.pl-dchoice{grid-template-columns:1fr}}
      </style>

      <button type="submit" name="save_booking_settings" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
    </form>
  </div>
</div>

<?php elseif($tab === 'inscriptions'): ?>
<?php
// Charger tous les créneaux qui ont des inscriptions
$filterSlot = (int)($_GET['slot'] ?? 0);
$slotsWithBookings = Database::all(
    "SELECT s.*, COUNT(b.id) AS total, SUM(b.status='confirmed') AS confirmed
     FROM cc_planning_slots s
     JOIN cc_planning_bookings b ON b.slot_id = s.id
     WHERE s.published=1
     GROUP BY s.id
     ORDER BY s.date_start DESC"
);
$bookings = $filterSlot
    ? Database::all(
        "SELECT b.*, u.firstname, u.lastname, u.email AS user_email
         FROM cc_planning_bookings b
         LEFT JOIN cc_users u ON b.user_id = u.id
         WHERE b.slot_id = ?
         ORDER BY b.created_at ASC", [$filterSlot])
    : [];
$slotDetail = $filterSlot ? Database::one("SELECT * FROM cc_planning_slots WHERE id=?", [$filterSlot]) : null;
$slotVolunteers = $filterSlot ? Database::all(
    "SELECT u.firstname,u.lastname,u.email,sv.created_at FROM cc_benv_slot_volunteers sv JOIN cc_users u ON u.id=sv.user_id WHERE sv.slot_id=?",
    [$filterSlot]
) : [];
?>
<div style="display:grid;grid-template-columns:300px 1fr;gap:1.5rem;align-items:start">

  <!-- Colonne gauche : liste des créneaux -->
  <div class="ac">
    <div class="ac-header"><h2>Créneaux (<?=count($slotsWithBookings)?>)</h2></div>
    <?php if(empty($slotsWithBookings)): ?>
    <div style="padding:1.5rem;text-align:center;color:#94a3b8;font-size:.875rem">Aucune inscription pour l'instant.</div>
    <?php else: ?>
    <div style="padding:.5rem">
      <?php foreach($slotsWithBookings as $sw):
        $isActive = $filterSlot === (int)$sw['id'];
        $dt = new DateTime($sw['date_start']);
      ?>
      <a href="<?=u('/admin/planning?tab=inscriptions&slot='.$sw['id'])?>"
         style="display:block;padding:.65rem .875rem;border-radius:8px;text-decoration:none;margin-bottom:.25rem;background:<?=$isActive?'var(--color-primary)':'#f8fafc'?>;color:<?=$isActive?'#fff':'#1e293b'?>;transition:background .15s">
        <div style="font-weight:600;font-size:.875rem"><?=Helpers::e($sw['title'])?></div>
        <div style="font-size:.75rem;opacity:.75;margin-top:.1rem">
          <?=$dt->format('d/m/Y à H:i')?> &bull;
          <span style="font-weight:700"><?=$sw['confirmed']?>/<?=$sw['total']?> confirmées</span>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- Colonne droite : inscriptions du créneau sélectionné -->
  <div>
    <?php if(!$filterSlot): ?>
    <div class="ac">
      <div style="padding:3rem;text-align:center;color:#94a3b8">
        <div style="font-size:2rem;margin-bottom:.5rem"><?=Theme::icon('dot',16)?></div>
        Sélectionnez un créneau pour voir ses inscriptions
      </div>
    </div>
    <?php else: ?>
    <?php
    $dtSlot = new DateTime($slotDetail['date_start']);
    $deSlot = new DateTime($slotDetail['date_end']);
    $takenSlot = count(array_filter($bookings, fn($b)=>$b['status']==='confirmed'));
    $maxSlot   = (int)$slotDetail['max_participants'];
    ?>
    <div class="ac" style="margin-bottom:1rem">
      <div class="ac-header" style="flex-wrap:wrap;gap:.5rem">
        <div>
          <h2 style="margin-bottom:.2rem"><?=Helpers::e($slotDetail['title'])?></h2>
          <div style="font-size:.8rem;color:#64748b">
            <?=$dtSlot->format('d/m/Y')?> • <?=$dtSlot->format('H:i')?> – <?=$deSlot->format('H:i')?>
            <?php if($maxSlot): ?>
            &bull; <strong><?=$takenSlot?>/<?=$maxSlot?> places</strong>
            (<?=max(0,$maxSlot-$takenSlot)?> restantes)
            <?php else: ?>
            &bull; <strong><?=$takenSlot?> inscrit<?=$takenSlot>1?'s':''?></strong> (places illimitées)
            <?php endif; ?>
          </div>
          <?php if ($qState = SlotQuota::state($slotDetail)): ?>
          <div class="q-chips">
            <?php foreach ($qState as $qs) foreach ($qs as $ql => $st): ?>
            <span class="<?=$st['left'] <= 0 ? 'full' : ''?>"><b><?=Helpers::e($ql)?></b> <?=$st['taken']?>/<?=$st['max']?><?=$st['left'] <= 0 ? ' · complet' : ''?></span>
            <?php endforeach; ?>
          </div>
          <style>.q-chips{display:flex;flex-wrap:wrap;gap:.35rem;margin-top:.45rem}.q-chips span{font-size:.75rem;background:#f1f5f9;color:#334155;border-radius:999px;padding:.2rem .6rem}.q-chips span.full{background:#fee2e2;color:#b91c1c}</style>
          <?php endif; ?>
        </div>
        <a href="<?=u('/admin/planning?tab=inscriptions&slot='.$filterSlot.'&export=pdf')?>"
           class="btn btn-ghost btn-sm"><?=Theme::icon('file',16)?> Exporter PDF</a>
      </div>
    </div>

    <?php if(empty($bookings)): ?>
    <div class="ac"><div style="padding:2rem;text-align:center;color:#94a3b8">Aucune inscription.</div></div>
    <?php else: ?>
    <div class="ac">
      <div class="at-wrap"><table class="at">
        <thead>
          <tr>
            <th>#</th>
            <th>Nom / Email</th>
            <th>Critères</th>
            <th>Date inscription</th>
            <th>Statut</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach($bookings as $i=>$b):
          $name  = $b['firstname'] ? Helpers::e($b['firstname'].' '.$b['lastname']) : Helpers::e($b['guest_name']??'Visiteur');
          $email = $b['user_email'] ?? $b['guest_email'] ?? '—';
          $statusColors = ['confirmed'=>['#dcfce7','#16a34a','Confirmé'],'cancelled'=>['#fee2e2','#dc2626','Annulé'],'pending'=>['#fef3c7','#d97706','En attente']];
          [$bg,$fg,$lbl] = $statusColors[$b['status']] ?? ['#f1f5f9','#64748b',$b['status']];
        ?>
        <tr>
          <td style="color:#94a3b8;font-size:.8rem"><?=$i+1?></td>
          <td>
            <strong><?=$name?></strong>
            <?php if($b['user_id']): ?><span style="font-size:.7rem;background:#eff6ff;color:#3b82f6;padding:.1rem .35rem;border-radius:4px;margin-left:.3rem">Membre</span><?php endif; ?>
            <?php if(!empty(json_decode($b['form_data']??'{}',true)['_blacklist'])): ?><span style="font-size:.7rem;background:#fee2e2;color:#b91c1c;padding:.1rem .35rem;border-radius:4px;margin-left:.3rem;font-weight:700">Liste noire</span><?php endif; ?>
            <div style="font-size:.78rem;color:#64748b"><?=Helpers::e($email)?><?php if($email !== '—'): ?> · <a href="<?=u('/admin/planning?tab=blacklist&bl_value=' . rawurlencode($email))?>" style="color:#94a3b8">liste noire</a><?php endif; ?></div>
          </td>
          <td>
            <?php
            if(!class_exists('CriteriaRenderer'))require_once CC_ROOT.'/core/CriteriaRenderer.php';
            $critData = json_decode($b['form_data']??'{}',true)['_criteria']??[];
            foreach($critData as $cid=>$cv):
              if(empty($cv['value'])) continue;
              $crMatch = array_values(array_filter($allCriteria,fn($c)=>$c['id']==$cid));
              if($crMatch) {
                  echo CriteriaRenderer::badge($crMatch[0], $cv['value'], $cv['value2']??'');
              } else {
                  // Critère supprimé mais valeur existante : affichage simple
                  echo '<span style="display:inline-block;background:#e2e8f0;color:#374151;padding:.15rem .5rem;border-radius:99px;font-size:.72rem;font-weight:700;margin:.1rem">'
                      .Helpers::e($cv['value']).'</span>';
              }
            ?>
            <?php endforeach;?>
          </td>
          <td style="font-size:.82rem;color:#64748b"><?=(new DateTime($b['created_at']))->format('d/m/Y H:i')?></td>
          <td>
            <span style="background:<?=$bg?>;color:<?=$fg?>;padding:.2rem .6rem;border-radius:99px;font-size:.75rem;font-weight:700">
              <?=$lbl?>
            </span>
          </td>
          <td>
            <div style="display:flex;gap:.35rem;align-items:center;flex-wrap:wrap">
              <!-- Changer statut -->
              <form method="post" style="display:inline">
                <?=Auth::csrfField()?>
                <input type="hidden" name="booking_id" value="<?=$b['id']?>">
                <input type="hidden" name="slot_id" value="<?=$filterSlot?>">
                <select name="status" onchange="this.form.submit()" style="border:1.5px solid #e2e8f0;border-radius:6px;padding:.25rem .4rem;font-size:.75rem;font-family:inherit;cursor:pointer">
                  <option value="confirmed" <?=$b['status']==='confirmed'?'selected':''?>>Confirmé</option>
                  <option value="pending"   <?=$b['status']==='pending'  ?'selected':''?>>En attente</option>
                  <option value="cancelled" <?=$b['status']==='cancelled'?'selected':''?>>Annulé</option>
                </select>
                <input type="hidden" name="update_booking_status" value="1">
              </form>
              <!-- Supprimer -->
              <form method="post" onsubmit="return confirm('Supprimer cette inscription ?')">
                <?=Auth::csrfField()?>
                <input type="hidden" name="booking_id" value="<?=$b['id']?>">
                <input type="hidden" name="slot_id" value="<?=$filterSlot?>">
                <button type="submit" name="delete_booking" class="btn btn-danger btn-sm" style="padding:.25rem .5rem"><?=Theme::icon('trash',16)?></button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

</div>



<?php elseif($tab === 'blacklist'): ?>
<?php
BookingBlock::ensureTable();
$blList = Database::all("SELECT * FROM cc_planning_blacklist ORDER BY created_at DESC, id DESC");
$blCrit = array_values(array_filter($allCriteria, fn($c) => (int)($c['active'] ?? 1) === 1));
$prefill = (string)($_GET['bl_value'] ?? '');
?>
<div class="bl-wrap">
  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('ban',16)?> Ajouter à la liste noire</h2></div>
    <div class="ac-body">
      <p class="bl-p">Quand une personne réserve, le site compare ce qu'elle donne (email, nom, licence, critères de base ou ajoutés, champs du formulaire) à cette liste. Majuscules, accents, espaces et tirets ne comptent pas : « 123 456-A » = « 123456a ».</p>
      <form method="post"><?=Auth::csrfField()?>
        <div class="fg"><label for="bl-value">Valeur à bloquer</label>
          <textarea name="bl_value" id="bl-value" rows="3" placeholder="ex. jean.dupont@mail.fr, Jean Dupont ou 1234567 (une valeur par ligne)" required><?=Helpers::e($prefill)?></textarea></div>
        <div class="fg"><label for="bl-field">Où la chercher</label>
          <select name="bl_field" id="bl-field">
            <?php foreach (BookingBlock::FIELDS as $fk => $fl): ?><option value="<?=$fk?>"><?=Helpers::e($fl)?></option><?php endforeach; ?>
            <?php if ($blCrit): ?><optgroup label="Critères de réservation">
              <?php foreach ($blCrit as $c): ?><option value="crit:<?=(int)$c['id']?>"><?=Helpers::e($c['name'])?></option><?php endforeach; ?>
            </optgroup><?php endif; ?>
          </select>
          <small class="bl-s">« Partout » est le plus sûr : la valeur est cherchée dans tous les champs.</small></div>
        <div class="fg"><label>Que faire si elle réserve ?</label>
          <div class="bl-acts">
            <label class="bl-act"><input type="radio" name="bl_act" value="refuse" checked><span><b>Refuser directement</b><small>Rien n'est enregistré ; la personne voit le message ci-dessous.</small></span></label>
            <label class="bl-act"><input type="radio" name="bl_act" value="pending"><span><b>Mettre en attente de validation</b><small>La réservation arrive « à valider » avec la mention « Liste noire » ; vous acceptez ou refusez.</small></span></label>
          </div></div>
        <div class="fg"><label for="bl-note">Note pour les responsables (jamais montrée)</label>
          <input type="text" name="bl_note" id="bl-note" maxlength="255" placeholder="ex. comportement dangereux le 12/10"></div>
        <button type="submit" name="bl_add" value="1" class="btn btn-primary"><?=Theme::icon('plus',16)?> Ajouter</button>
      </form>
    </div>
  </div>

  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('chat',16)?> Message en cas de refus</h2></div>
    <div class="ac-body">
      <form method="post"><?=Auth::csrfField()?>
        <textarea name="bl_message" rows="3" maxlength="500" style="width:100%"><?=Helpers::e(BookingBlock::message())?></textarea>
        <small class="bl-s">Restez neutre : la personne ne doit pas savoir qu'elle est sur une liste.</small>
        <div style="margin-top:.6rem"><button type="submit" name="bl_message_save" value="1" class="btn btn-ghost"><?=Theme::icon('save',16)?> Enregistrer le message</button></div>
      </form>
    </div>
  </div>
</div>

<div class="ac" style="margin-top:1.25rem">
  <div class="ac-header"><h2><?=Theme::icon('list',16)?> Liste noire (<?=count($blList)?>)</h2></div>
  <div class="ac-body">
    <?php if (!$blList): ?><p class="bl-p" style="margin:0">Personne pour l'instant.</p><?php else: ?>
    <div class="bl-list">
      <?php foreach ($blList as $b): ?>
      <div class="bl-row">
        <div class="bl-main">
          <strong><?=Helpers::e($b['value'])?></strong>
          <span class="bl-tag"><?=Helpers::e(BookingBlock::fieldLabel((string)$b['field'], $allCriteria))?></span>
          <span class="bl-tag <?=$b['action'] === 'refuse' ? 'bl-red' : 'bl-amb'?>"><?=$b['action'] === 'refuse' ? 'Refus direct' : 'À valider'?></span>
          <?php if ($b['note']): ?><div class="bl-note"><?=Helpers::e($b['note'])?></div><?php endif; ?>
          <div class="bl-meta">Ajouté le <?=date('d/m/Y', strtotime($b['created_at']))?><?=(int)$b['hits'] ? ' · ' . (int)$b['hits'] . ' tentative' . ((int)$b['hits'] > 1 ? 's' : '') . ', la dernière le ' . date('d/m/Y à H:i', strtotime($b['last_hit'])) : ' · aucune tentative'?></div>
        </div>
        <div class="bl-btns">
          <form method="post"><?=Auth::csrfField()?><input type="hidden" name="bl_to" value="<?=$b['action'] === 'refuse' ? 'pending' : 'refuse'?>">
            <button type="submit" name="bl_action" value="<?=(int)$b['id']?>" class="btn btn-ghost btn-sm"><?=$b['action'] === 'refuse' ? 'Passer en « à valider »' : 'Passer en refus direct'?></button></form>
          <form method="post" onsubmit="return confirm('Retirer de la liste noire ?')"><?=Auth::csrfField()?>
            <button type="submit" name="bl_delete" value="<?=(int)$b['id']?>" class="btn btn-ghost btn-sm"><?=Theme::icon('trash',14)?> Retirer</button></form>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</div>
<style>
.bl-wrap{display:grid;grid-template-columns:minmax(0,3fr) minmax(0,2fr);gap:1.25rem;align-items:start}
.bl-p{color:#64748b;font-size:.86rem;line-height:1.55;margin:0 0 1rem}
.bl-s{display:block;color:#94a3b8;font-size:.76rem;margin-top:.3rem;line-height:1.45}
.bl-acts{display:grid;gap:.5rem}
.bl-acts .bl-act{display:flex;gap:.7rem;align-items:flex-start;border:1px solid #e2e8f0;border-radius:10px;padding:.75rem .9rem;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:400;margin:0;color:#0f172a}
.bl-acts .bl-act input{width:18px;height:18px;flex:none;margin:.1rem 0 0}
.bl-act span{flex:1;min-width:0}
.bl-act:has(input:checked){border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 6%,transparent)}
.bl-act input{margin-top:.2rem;accent-color:var(--color-primary)}
.bl-act b{display:block;font-size:.9rem}
.bl-act small{display:block;color:#64748b;font-size:.78rem;line-height:1.45;margin-top:.15rem}
.bl-list{display:grid;gap:.6rem}
.bl-row{display:flex;gap:1rem;align-items:center;justify-content:space-between;flex-wrap:wrap;border:1px solid #e2e8f0;border-radius:10px;padding:.75rem .9rem}
.bl-main{min-width:0;flex:1 1 260px}
.bl-main strong{word-break:break-all;margin-right:.35rem}
.bl-tag{display:inline-block;font-size:.7rem;font-weight:700;border-radius:999px;padding:.12rem .5rem;background:#f1f5f9;color:#475569;margin:.15rem .2rem 0 0}
.bl-red{background:#fee2e2;color:#b91c1c}.bl-amb{background:#fef3c7;color:#92400e}
.bl-note{font-size:.82rem;color:#334155;margin-top:.3rem}
.bl-meta{font-size:.74rem;color:#94a3b8;margin-top:.25rem}
.bl-btns{display:flex;gap:.4rem;flex-wrap:wrap}
@media (max-width:900px){.bl-wrap{grid-template-columns:1fr}.bl-btns{width:100%}.bl-btns form{flex:1}.bl-btns .btn{width:100%;justify-content:center;min-height:40px}}
</style>

<?php elseif($tab === 'export'): ?>
<?php $exportAccess = Config::get('planning_export_access','members'); ?>
<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('download',16)?> Export du planning</h2></div>
  <div class="ac-body">
    <p style="color:#64748b;margin-bottom:1.5rem;font-size:.9rem">
      Permettez aux visiteurs de télécharger le planning (PDF imprimable ou iCal pour agenda).
    </p>
    <form method="post">
      <?=Auth::csrfField()?>
      <div class="fg" style="max-width:420px;margin-bottom:1.5rem">
        <label style="font-weight:700;margin-bottom:.75rem;display:block">Qui peut télécharger le planning ?</label>
        <?php foreach(['all'=>[Theme::icon('globe',18),'Tout le monde'],'members'=>[Theme::icon('users',18),'Membres connectés uniquement'],'admin'=>[Theme::icon('key',18),'Admins et coachs uniquement']] as $v=>[$ico,$lbl]): ?>
        <label style="display:flex;align-items:center;gap:.875rem;padding:.875rem 1rem;margin-bottom:.5rem;border:2px solid <?=$exportAccess===$v?'var(--color-primary)':'#e2e8f0'?>;border-radius:10px;cursor:pointer;background:<?=$exportAccess===$v?'#eff6ff':'#fff'?>">
          <input type="radio" name="export_access" value="<?=$v?>" <?=$exportAccess===$v?'checked':''?> style="accent-color:var(--color-primary);width:18px;height:18px;flex-shrink:0">
          <span style="font-size:1.2rem"><?=$ico?></span>
          <span><?=$lbl?></span>
        </label>
        <?php endforeach; ?>
      </div>
      <button type="submit" name="save_export_settings" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
    </form>
    <div style="margin-top:2rem;padding:1.25rem;background:#f8fafc;border-radius:10px;border:1px solid #e2e8f0">
      <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#64748b;margin-bottom:.6rem">Liens d'export</div>
      <div style="font-size:.82rem;font-family:monospace;background:#fff;padding:.4rem .75rem;border-radius:6px;border:1px solid #e2e8f0;margin-bottom:.4rem"><?=u('/planning/export/pdf')?></div>
      <div style="font-size:.82rem;font-family:monospace;background:#fff;padding:.4rem .75rem;border-radius:6px;border:1px solid #e2e8f0"><?=u('/planning/export/ical')?></div>
    </div>
  </div>
</div>

<?php elseif($tab === 'types'): ?>
<?php
$editTypeId = (int)($_GET['edit_type'] ?? 0);
$editType   = $editTypeId ? Database::one("SELECT * FROM cc_planning_types WHERE id=?",[$editTypeId]) : null;
?>
<div class="ac" style="margin-bottom:1.5rem">
  <div class="ac-header">
    <h2><?=$editType ? 'Modifier le type' : 'Nouveau type'?></h2>
    <?php if($editType): ?><a href="<?=u('/admin/planning?tab=types')?>" class="btn btn-ghost btn-sm">← Annuler</a><?php endif; ?>
  </div>
  <div class="ac-body">
    <form method="post">
      <?=Auth::csrfField()?>
      <input type="hidden" name="type_id" value="<?=$editType['id']??0?>">
      <div class="form-row" style="grid-template-columns:1fr 120px">
        <div class="fg">
          <label>Nom du type *</label>
          <input type="text" name="type_label" value="<?=Helpers::e($editType['label']??'')?>" required placeholder="Ex : Roulage libre, Cours de pilotage…">
        </div>
        <div class="fg">
          <label>Couleur</label>
          <input type="color" name="type_color" value="<?=Helpers::e($editType['color']??'#6366f1')?>"
            style="height:42px;width:100%;border-radius:8px;border:1.5px solid #e2e8f0;cursor:pointer;padding:3px">
        </div>
      </div>
      <div class="fg" style="margin-top:.75rem">
        <label>Texte des boutons sur le site</label>
        <input type="text" name="type_button" maxlength="80" value="<?=Helpers::e($editType['button_text']??'')?>" placeholder="Ex : S'inscrire au roulage, Réserver un cours de pilotage">
        <small style="color:#94a3b8">Sur la page Planning, chaque date de ce type devient un bouton : « <?=Helpers::e(($editType['button_text']??'') ?: "S'inscrire")?> le mercredi 16 décembre de 14h à 17h ».</small>
      </div>
      <button type="submit" name="save_slot_type" class="btn btn-primary"><?=$editType?'Modifier':'Créer le type'?></button>
    </form>
  </div>
</div>
<div class="ac">
  <div class="ac-header"><h2>Types de créneaux (<?=count($slotTypes)?>)</h2></div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Type</th><th>Slug</th><th>Système</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach($slotTypes as $st): ?>
    <tr>
      <td><div style="display:flex;align-items:center;gap:.6rem"><div style="width:28px;height:28px;border-radius:6px;background:<?=Helpers::e($st['color'])?>"></div><strong><?=Helpers::e($st['label'])?></strong></div></td>
      <td style="font-family:monospace;font-size:.8rem;color:#64748b"><?=Helpers::e($st['slug'])?></td>
      <td><?=$st['is_system']?'<span style="color:#94a3b8;font-size:.8rem">Système</span>':'<span style="color:#22c55e;font-size:.8rem">Personnalisé</span>'?></td>
      <td style="display:flex;gap:.4rem">
        <a href="<?=u('/admin/planning?tab=types&edit_type='.$st['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('edit',16)?></a>
        <?php if(!$st['is_system']): ?>
        <form method="post" onsubmit="return confirm('Supprimer ce type ?')">
          <?=Auth::csrfField()?>
          <input type="hidden" name="type_id" value="<?=$st['id']?>">
          <button type="submit" name="delete_slot_type" class="btn btn-danger btn-sm"><?=Theme::icon('trash',16)?></button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

    <!-- Liste bénévoles pour ce créneau -->
    <?php if(!empty($slotVolunteers)): ?>
    <div class="ac" style="margin-top:1.25rem">
      <div class="ac-header">
        <h2><?=Theme::icon('hands',16)?> Bénévoles présents (<?=count($slotVolunteers)?>)</h2>
        <span style="font-size:.78rem;color:#64748b">Bénévoles inscrits via l'espace bénévoles</span>
      </div>
      <div class="at-wrap"><table class="at">
        <thead><tr><th>Nom</th><th>Email</th><th>Inscrit le</th></tr></thead>
        <tbody>
        <?php foreach($slotVolunteers as $sv): ?>
        <tr>
          <td><strong><?=Helpers::e($sv['firstname'].' '.$sv['lastname'])?></strong></td>
          <td style="font-size:.82rem"><?=Helpers::e($sv['email'])?></td>
          <td style="font-size:.78rem;color:#64748b"><?=(new DateTime($sv['created_at']))->format('d/m/Y H:i')?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
    <?php endif; ?>

<?php endif; ?>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
