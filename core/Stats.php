<?php
/**
 * ClubCMS — Statistiques de visite (sans cookie, sans donnée personnelle)
 *
 * Un visiteur = une empreinte anonyme du jour (adresse IP + navigateur + sel secret qui change chaque jour).
 * L'adresse IP n'est jamais enregistrée et l'empreinte ne permet pas de suivre quelqu'un d'un jour à l'autre.
 * Chaque page n'est comptée qu'une fois par visiteur et par jour : les actualisations (F5), les robots,
 * les requêtes techniques (AJAX, API, préchargement) et l'équipe du club connectée ne sont pas comptés.
 */
class Stats
{
    private const BOTS = '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|quora|pinterest|whatsapp|telegram|discord|preview|monitor|uptime|curl|wget|python|java\/|go-http|okhttp|axios|headless|phantom|lighthouse|pagespeed|gtmetrix|semrush|ahrefs|mj12|dotbot|petal|yandex|baidu|sogou|exabot|ia_archiver|feedfetcher|scrapy|httpclient|node-fetch|libwww/i';

    public static function track(): void
    {
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
            if (Helpers::isAjax()) return;
            if (http_response_code() !== 200) return;
            $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
            if ($ua === '' || preg_match(self::BOTS, $ua)) return;
            // Préchargements du navigateur (pas une vraie visite)
            $purpose = strtolower(($_SERVER['HTTP_SEC_PURPOSE'] ?? '') . ($_SERVER['HTTP_PURPOSE'] ?? '') . ($_SERVER['HTTP_X_MOZ'] ?? ''));
            if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) return;
            // L'équipe du club (coachs, admins) qui navigue sur le site ne gonfle pas les chiffres
            if (Auth::check() && Auth::hasRole('coach')) return;

            $route = trim((string)($_GET['route'] ?? ''), '/');
            if ($route === '' || $route === 'index.php') $route = 'home';
            if (preg_match('~^(admin|api|login|logout|register|forgot-password|reset-password|verify-email)(/|$)~', $route)) return;
            $page = '/' . mb_substr(preg_replace('~[^a-z0-9/_-]~i', '', $route), 0, 140);

            $date = date('Y-m-d');
            $ip   = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            // Sous-réseau seulement (IPv4 /24, IPv6 /48) : encore moins identifiant
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $ip = preg_replace('/\.\d+$/', '.0', $ip);
            elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $ip = implode(':', array_slice(explode(':', $ip), 0, 3));
            $vh = substr(hash('sha256', self::salt($date) . '|' . $ip . '|' . $ua), 0, 32);

            Database::run("INSERT IGNORE INTO cc_visit_hits (date, vhash, page) VALUES (?,?,?)", [$date, $vh, $page]);
            if (random_int(1, 200) === 1) Database::run("DELETE FROM cc_visit_hits WHERE date < (CURDATE() - INTERVAL 400 DAY)");
        } catch (Throwable $e) {}
    }

    /** Sel secret du jour : dérivé d'une clé propre au site, jamais affiché */
    private static function salt(string $date): string
    {
        $key = (string)Config::get('stats_secret', '');
        if (strlen($key) < 32) {
            $key = bin2hex(random_bytes(32));
            Config::set('stats_secret', $key, 'system');
        }
        return hash_hmac('sha256', $date, $key);
    }

    /** Chiffres pour le tableau de bord */
    public static function summary(): array
    {
        $q = fn(string $sql) => (int)Database::scalar($sql);
        $out = [
            'today'      => $q("SELECT COUNT(DISTINCT vhash) FROM cc_visit_hits WHERE date = CURDATE()"),
            'week'       => $q("SELECT COUNT(DISTINCT date, vhash) FROM cc_visit_hits WHERE date >= CURDATE() - INTERVAL 6 DAY"),
            'month'      => $q("SELECT COUNT(DISTINCT date, vhash) FROM cc_visit_hits WHERE date >= CURDATE() - INTERVAL 29 DAY"),
            'pagesToday' => $q("SELECT COUNT(*) FROM cc_visit_hits WHERE date = CURDATE()"),
            'pagesMonth' => $q("SELECT COUNT(*) FROM cc_visit_hits WHERE date >= CURDATE() - INTERVAL 29 DAY"),
            'pages'      => Database::all("SELECT page, COUNT(*) AS total FROM cc_visit_hits WHERE date >= CURDATE() - INTERVAL 29 DAY GROUP BY page ORDER BY total DESC LIMIT 8"),
        ];
        // 14 derniers jours, jours sans visite compris
        $rows = [];
        foreach (Database::all("SELECT date, COUNT(DISTINCT vhash) AS total FROM cc_visit_hits WHERE date >= CURDATE() - INTERVAL 13 DAY GROUP BY date") as $r) {
            $rows[$r['date']] = (int)$r['total'];
        }
        $days = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i day"));
            $days[] = ['date' => $d, 'total' => $rows[$d] ?? 0];
        }
        $out['days'] = $days;
        return $out;
    }
}
