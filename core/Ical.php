<?php
/**
 * ClubCMS — Agenda (iCalendar)
 *  - abonnement au planning : le téléphone (Google Agenda, iPhone, Outlook) se met à jour tout seul
 *  - un créneau : lien Google Agenda + fichier .ics
 * Le lien d'abonnement des membres contient une clé personnelle (les agendas n'envoient pas de cookie de connexion).
 */
class Ical
{
    public static function tz(): string
    {
        $tz = (string)Config::get('timezone', 'Europe/Paris');
        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Europe/Paris';
    }

    private static function secret(): string
    {
        $s = (string)Config::get('ical_secret', '');
        if ($s === '') { $s = bin2hex(random_bytes(24)); Config::set('ical_secret', $s, 'system'); }
        return $s;
    }

    /** Clé personnelle d'abonnement (changer « ical_secret » invalide toutes les clés) */
    public static function userKey(int $uid): string
    {
        return $uid . '-' . substr(hash_hmac('sha256', 'ical|' . $uid, self::secret()), 0, 32);
    }

    /** Utilisateur correspondant à une clé, ou null */
    public static function userFromKey(string $k): ?array
    {
        if (!preg_match('/^(\d{1,10})-([a-f0-9]{32})$/', $k, $m)) return null;
        if (!hash_equals(self::userKey((int)$m[1]), $k)) return null;
        $u = Database::one("SELECT id, role, status FROM cc_users WHERE id=?", [(int)$m[1]]);
        return ($u && $u['status'] === 'active') ? $u : null;
    }

    /** Adresse d'abonnement pour la personne connectée (ou publique) */
    public static function feedUrl(): string
    {
        $q = Auth::check() ? '?k=' . self::userKey((int)Auth::id()) : '';
        return Seo::baseUrl() . u('/planning/abonnement' . $q);
    }

    private static function esc(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", strip_tags($s));
        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $s);
    }

    /** Coupe les lignes à 75 octets (norme iCalendar) */
    private static function fold(string $line): string
    {
        $out = ''; $cur = '';
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            if (strlen($cur . $ch) > 74) { $out .= $cur . "\r\n "; $cur = ''; }
            $cur .= $ch;
        }
        return $out . $cur . "\r\n";
    }

    private static function dt(string $sqlDate): string
    {
        return (new DateTime($sqlDate))->format('Ymd\THis');
    }

    public static function event(array $s, array $extra = []): string
    {
        $tz = self::tz();
        $host = parse_url(Seo::baseUrl(), PHP_URL_HOST) ?: 'clubcms';
        $desc = trim((string)($s['description'] ?? ''));
        if (!empty($s['coach'])) $desc = 'Encadrant : ' . $s['coach'] . ($desc !== '' ? "\n\n" . $desc : '');
        if (!empty($extra['note'])) $desc = $extra['note'] . ($desc !== '' ? "\n\n" . $desc : '');
        $url = Seo::baseUrl() . u('/planning/reserver/' . (int)$s['id']);
        $L = [
            'BEGIN:VEVENT',
            'UID:slot-' . (int)$s['id'] . '@' . $host,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART;TZID=' . $tz . ':' . self::dt($s['date_start']),
            'DTEND;TZID=' . $tz . ':' . self::dt($s['date_end']),
            'SUMMARY:' . self::esc(($extra['prefix'] ?? '') . $s['title']),
            'URL:' . $url,
        ];
        if ($desc !== '') $L[] = 'DESCRIPTION:' . self::esc($desc);
        $loc = (string)Config::get('club_address', '');
        if ($loc !== '') $L[] = 'LOCATION:' . self::esc($loc);
        if (!empty($extra['alarm'])) { $L[] = 'BEGIN:VALARM'; $L[] = 'ACTION:DISPLAY'; $L[] = 'DESCRIPTION:' . self::esc($s['title']); $L[] = 'TRIGGER:-PT2H'; $L[] = 'END:VALARM'; }
        $L[] = 'END:VEVENT';
        return implode('', array_map([self::class, 'fold'], $L));
    }

    public static function calendar(string $name, string $events): string
    {
        $tz = self::tz();
        $h = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//ClubCMS//Planning//FR\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n"
           . self::fold('X-WR-CALNAME:' . self::esc($name))
           . "X-WR-TIMEZONE:$tz\r\nREFRESH-INTERVAL;VALUE=DURATION:PT6H\r\nX-PUBLISHED-TTL:PT6H\r\n";
        if ($tz === 'Europe/Paris') {
            $h .= "BEGIN:VTIMEZONE\r\nTZID:Europe/Paris\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\n"
                . "BEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";
        }
        return $h . $events . "END:VCALENDAR\r\n";
    }

    private static function send(string $ics, string $filename, bool $download): void
    {
        header('Content-Type: text/calendar; charset=utf-8');
        header('X-Robots-Tag: noindex');
        header('Cache-Control: private, max-age=900');
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
        echo $ics;
        exit;
    }

    /** Flux d'abonnement : créneaux publiés du mois passé à un an */
    public static function feed(): void
    {
        $key = (string)($_GET['k'] ?? '');
        $u = $key !== '' ? self::userFromKey($key) : null;
        if ($key !== '' && !$u) { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); echo "Lien d'agenda invalide : récupérez le nouveau lien sur la page Planning.\n"; exit; }
        $access = (string)Config::get('planning_export_access', 'members');
        $isStaff = $u && in_array($u['role'], ['admin', 'superadmin', 'coach'], true);
        if (($access === 'members' && !$u) || ($access === 'admin' && !$isStaff)) {
            http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); echo "Accès réservé : utilisez le lien personnel affiché sur la page Planning une fois connecté.\n"; exit;
        }
        $where = $u ? '' : ' AND COALESCE(s.members_only,0)=0';
        $slots = Database::all("SELECT s.*, TRIM(CONCAT(COALESCE(c.firstname,''),' ',COALESCE(c.lastname,''))) AS coach
            FROM cc_planning_slots s LEFT JOIN cc_users c ON c.id=s.coach_id
            WHERE s.published=1 AND s.date_start BETWEEN (NOW() - INTERVAL 31 DAY) AND (NOW() + INTERVAL 366 DAY)$where
            ORDER BY s.date_start LIMIT 2000");
        $mine = [];
        if ($u) foreach (Database::all("SELECT slot_id, is_waitlist FROM cc_planning_bookings WHERE user_id=? AND status='confirmed'", [$u['id']]) as $b) $mine[(int)$b['slot_id']] = (int)$b['is_waitlist'];
        $ev = '';
        foreach ($slots as $s) {
            $x = [];
            if (isset($mine[(int)$s['id']])) { $x['prefix'] = $mine[(int)$s['id']] ? '[Liste d\'attente] ' : '[Inscrit] '; $x['alarm'] = true; }
            $ev .= self::event($s, $x);
        }
        self::send(self::calendar('Planning - ' . Config::get('club_name', 'Club'), $ev), 'planning.ics', false);
    }

    /** Un seul créneau (.ics), mêmes règles de visibilité que la page du créneau */
    public static function single(int $id): void
    {
        $s = Database::one("SELECT s.*, TRIM(CONCAT(COALESCE(c.firstname,''),' ',COALESCE(c.lastname,''))) AS coach
            FROM cc_planning_slots s LEFT JOIN cc_users c ON c.id=s.coach_id WHERE s.id=? AND s.published=1", [$id]);
        if (!$s || (!empty($s['members_only']) && !Auth::check())) { http_response_code(404); exit; }
        self::send(self::calendar((string)Config::get('club_name', 'Club'), self::event($s, ['alarm' => true])), 'creneau-' . $id . '.ics', true);
    }

    /** Lien « Ajouter à Google Agenda » */
    public static function googleLink(array $s): string
    {
        $f = fn($d) => (new DateTime($d))->format('Ymd\THis');
        return 'https://calendar.google.com/calendar/render?' . http_build_query([
            'action'  => 'TEMPLATE',
            'text'    => $s['title'],
            'dates'   => $f($s['date_start']) . '/' . $f($s['date_end']),
            'ctz'     => self::tz(),
            'details' => mb_substr(trim((string)($s['description'] ?? '')) . "\n\n" . Seo::baseUrl() . u('/planning/reserver/' . (int)$s['id']), 0, 1200),
            'location'=> (string)Config::get('club_address', ''),
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
