<?php
/**
 * ClubCMS — Référencement naturel (SEO)
 *  - titre et description affichés sur Google, modifiables (accueil, pages du site, pages créées, articles)
 *  - balises de partage (Facebook, WhatsApp, X), adresse canonique, robots
 *  - données structurées schema.org (club sportif, site, article, fil d'Ariane)
 *  - sitemap.xml et robots.txt générés automatiquement
 */
class Seo
{
    /** Pages fournies avec le site : clé => [route, nom, description par défaut] */
    public const MODULES = [
        'actualites' => ['actualites', 'Actualités', 'Toutes les actualités et annonces du {club} : vie du club, résultats, événements et informations pratiques.'],
        'planning'   => ['planning', 'Planning & réservations', 'Consultez le planning du {club} et réservez vos créneaux de roulage, entraînements et stages en ligne.'],
        'resultats'  => ['resultats', 'Résultats', 'Résultats et classements des pilotes du {club} en compétition.'],
        'galerie'    => ['galerie', 'Galerie photos', 'Les photos du {club} : roulages, courses, événements et vie du club.'],
        'videos'     => ['videos', 'Vidéos', 'Les vidéos du {club} : courses, roulages et moments forts du terrain.'],
        'forum'      => ['forum', 'Forum', 'Le forum des membres du {club} : entraide, discussions et annonces.'],
        'boutique'   => ['boutique', 'Boutique', 'La boutique officielle du {club} : vêtements, accessoires et licences.'],
        'tombola'    => ['tombola', 'Tombola', 'Participez à la tombola du {club}.'],
        'contact'    => ['contact', 'Contact', 'Contactez le {club} : adresse du terrain, téléphone, e-mail et formulaire de contact.'],
    ];

    /** Pages qui ne doivent jamais apparaître sur Google */
    private const NOINDEX = '~^(login|logout|register|forgot-password|reset-password|verify-email|membre|profile|verifier-carte|newsletter|boutique/(panier|commande)|planning/reserver|forum/nouveau|admin|api|benevole)(/|$)~';

    /** Infos de la page en cours (renseignées par index.php pour les articles et pages créées) */
    public static array $page = [];

    // ── Adresse du site ───────────────────────────────────────────
    public static function baseUrl(): string
    {
        $cfg = rtrim((string)Config::get('site_url', ''), '/');
        if (preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/[^\s?#]*)?$~i', $cfg)) return $cfg;
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/', $host)) $host = 'localhost';
        $cur = (Security::isHttps() ? 'https://' : 'http://') . $host . (defined('CC_BASE') ? CC_BASE : '');
        // Adresse « officielle » apprise lors des visites d'un administrateur : un visiteur qui envoie un faux
        // en-tête Host ne peut pas détourner les liens des emails (mot de passe oublié, validation...)
        try {
            $canon = (string)Config::get('canonical_url', '');
            if (class_exists('Auth') && Auth::check() && Auth::isAdmin()) {
                if ($canon !== $cur) Config::set('canonical_url', $cur, 'system');
                return $cur;
            }
            if (preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/[^\s?#]*)?$~i', $canon)) return $canon;
        } catch (Throwable $e) {}
        return $cur;
    }
    /** Origine du site (https://domaine) sans le sous-dossier : à coller devant u('...') */
    public static function origin(): string
    {
        $p = parse_url(self::baseUrl());
        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? 'localhost') . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    public static function abs(string $pathOrUrl): string
    {
        if ($pathOrUrl === '' || preg_match('~^https?://~i', $pathOrUrl)) return $pathOrUrl;
        $base = self::baseUrl();
        $basePath = (string)parse_url($base, PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($pathOrUrl, $basePath)) $pathOrUrl = substr($pathOrUrl, strlen($basePath));
        return $base . '/' . ltrim($pathOrUrl, '/');
    }

    /** Adresse publique d'une page : courte (/actualites) si activée, sinon index.php?route=… */
    public static function link(string $path): string
    {
        $p = ltrim($path, '/');
        if ($p === '' || $p === 'home') return self::baseUrl() . '/';
        return self::abs(u('/' . $p));
    }

    public static function siteName(): string
    {
        return trim((string)(Config::get('seo_site_name', '') ?: Config::get('club_name', 'Mon club')));
    }

    private static function fill(string $s): string
    {
        return strtr($s, ['{club}' => self::siteName(), '{ville}' => (string)Config::get('club_city', '')]);
    }

    private static function clip(string $s, int $max): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8')));
        if (mb_strlen($s) <= $max) return $s;
        $cut = mb_substr($s, 0, $max - 1);
        $sp = mb_strrpos($cut, ' ');
        return rtrim($sp > $max * .6 ? mb_substr($cut, 0, $sp) : $cut, " ,;:.-–") . '…';
    }

    // ── Calcul des informations de la page ────────────────────────
    public static function data(?string $pageTitle = null): array
    {
        $route = trim((string)($_GET['route'] ?? ''), '/');
        if ($route === '' || $route === 'index.php') $route = 'home';
        $first = explode('/', $route)[0];
        $alias = ['articles' => 'actualites', 'agenda' => 'planning', 'gallery' => 'galerie', 'video' => 'videos', 'results' => 'resultats', 'shop' => 'boutique'];
        $mod = $alias[$first] ?? $first;
        $site = self::siteName();
        $sep = ' – ';
        $d = ['title' => '', 'description' => '', 'image' => '', 'type' => 'website', 'robots' => 'index,follow,max-image-preview:large', 'canonical' => '', 'crumb' => null];

        if ($route === 'home') {
            $d['title'] = self::fill((string)Config::get('seo_home_title', '')) ?: $site . ((string)Config::get('club_city', '') ? $sep . 'Club de motocross à ' . Config::get('club_city') : '');
            $d['description'] = self::fill((string)Config::get('seo_home_description', '')) ?: self::defaultDescription();
            $d['canonical'] = self::link('/');
        } elseif (self::$page) {
            $p = self::$page;
            $seo = $p['seo'] ?? [];
            $d['title'] = ($seo['meta_title'] ?? '') ?: $p['title'] . $sep . $site;
            $d['description'] = ($seo['meta_description'] ?? '') ?: (($p['excerpt'] ?? '') ?: (class_exists('BlockRenderer') ? BlockRenderer::plainText((string)($p['content'] ?? '')) : ''));
            $d['image'] = $p['cover'] ?? '';
            $d['type'] = $p['type'] === 'article' ? 'article' : 'website';
            $d['canonical'] = self::link($p['slug']);
            if (($p['access_mode'] ?? 'public') === 'members' || empty($p['published'])) $d['robots'] = 'noindex,follow';
            $d['crumb'] = $p['type'] === 'article' ? ['Actualités', u('/actualites')] : null;
        } elseif (isset(self::MODULES[$mod]) && count(explode('/', $route)) === 1) {
            [$r, $name, $desc] = self::MODULES[$mod];
            $d['title'] = (string)Config::get('seo_mod_' . $mod . '_title', '') ?: (($pt = (string)Config::get('ph_' . ($mod === 'actualites' ? 'articles' : ($mod === 'resultats' ? 'results' : $mod)) . '_title', '')) ? $pt : $name) . $sep . $site;
            $d['description'] = self::fill((string)Config::get('seo_mod_' . $mod . '_description', '') ?: $desc);
            $d['canonical'] = self::link($r);
            $d['crumb'] = [$name, u('/' . $r)];
        } else {
            $t = trim((string)$pageTitle);
            $d['title'] = $t !== '' ? (str_contains($t, $site) ? $t : $t . $sep . $site) : $site;
            $d['canonical'] = self::link($route);
        }
        // Pagination conservée dans l'adresse canonique
        if (!empty($_GET['page']) && (int)$_GET['page'] > 1 && $d['canonical']) $d['canonical'] .= '&page=' . (int)$_GET['page'];

        if (preg_match(self::NOINDEX, $route) || http_response_code() >= 400) $d['robots'] = 'noindex,follow';
        if (Config::get('seo_noindex', '0') === '1') $d['robots'] = 'noindex,nofollow';

        if ($d['description'] === '') $d['description'] = self::fill((string)Config::get('seo_home_description', '')) ?: self::defaultDescription();
        $d['title'] = self::clip($d['title'], 70);
        $d['description'] = self::clip($d['description'], 160);
        $img = $d['image'] ?: (string)Config::get('seo_share_image', '') ?: (Theme::get('hero_bg') ?: (string)Config::get('hero_image', '')) ?: (string)Config::get('logo', '');
        $d['image'] = $img ? self::abs(asset($img)) : '';
        return $d;
    }

    public static function defaultDescription(): string
    {
        $city = trim((string)Config::get('club_city', ''));
        return self::siteName() . ($city ? ', club de motocross à ' . $city : ', club de motocross')
            . ' : terrain, roulages, école de pilotage, actualités, planning et réservations en ligne.';
    }

    // ── Balises <head> ────────────────────────────────────────────
    public static function head(?string $pageTitle = null): string
    {
        $d = self::data($pageTitle);
        $e = fn($s) => Helpers::e((string)$s);
        $h  = '<title>' . $e($d['title']) . "</title>\n";
        $h .= '<meta name="description" content="' . $e($d['description']) . "\">\n";
        $h .= '<meta name="robots" content="' . $e($d['robots']) . "\">\n";
        if ($d['canonical'] && !str_starts_with($d['robots'], 'noindex')) $h .= '<link rel="canonical" href="' . $e($d['canonical']) . "\">\n";
        $h .= '<meta property="og:locale" content="fr_FR"><meta property="og:type" content="' . $e($d['type']) . '"><meta property="og:site_name" content="' . $e(self::siteName()) . "\">\n";
        $h .= '<meta property="og:title" content="' . $e($d['title']) . '"><meta property="og:description" content="' . $e($d['description']) . '">';
        if ($d['canonical']) $h .= '<meta property="og:url" content="' . $e($d['canonical']) . '">';
        if ($d['image']) $h .= '<meta property="og:image" content="' . $e($d['image']) . '"><meta name="twitter:image" content="' . $e($d['image']) . '">';
        $h .= "\n" . '<meta name="twitter:card" content="' . ($d['image'] ? 'summary_large_image' : 'summary') . '"><meta name="twitter:title" content="' . $e($d['title']) . '"><meta name="twitter:description" content="' . $e($d['description']) . "\">\n";
        if ($v = trim((string)Config::get('seo_google_verify', ''))) $h .= '<meta name="google-site-verification" content="' . $e($v) . "\">\n";
        if ($v = trim((string)Config::get('seo_bing_verify', ''))) $h .= '<meta name="msvalidate.01" content="' . $e($v) . "\">\n";
        $h .= '<link rel="alternate" type="application/rss+xml" title="' . $e(self::siteName()) . ' — Actualités" href="' . $e(u('/rss.xml')) . "\">\n";
        $h .= self::jsonLd($d);
        return $h;
    }

    private static function jsonLd(array $d): string
    {
        $base = self::link('/');
        $logo = Theme::emblemUrl() ?: (Config::get('logo') ? asset(Config::get('logo')) : '');
        $same = array_values(array_filter(array_map(fn($k) => trim((string)Config::get($k, '')), ['social_facebook', 'social_instagram', 'social_twitter', 'social_youtube'])));
        $graph = [];
        $org = ['@type' => ['SportsClub', 'SportsOrganization'], '@id' => $base . '#club', 'name' => self::siteName(), 'url' => $base, 'sport' => 'Motocross'];
        if ($logo) { $org['logo'] = self::abs($logo); $org['image'] = self::abs($logo); }
        if ($same) $org['sameAs'] = $same;
        if ($v = Config::get('club_email')) $org['email'] = (string)$v;
        if ($v = Config::get('club_phone')) $org['telephone'] = (string)$v;
        $addr = array_filter(['@type' => 'PostalAddress', 'streetAddress' => (string)Config::get('club_address', ''), 'postalCode' => (string)Config::get('seo_zip', ''), 'addressLocality' => (string)Config::get('club_city', ''), 'addressCountry' => 'FR']);
        if (count($addr) > 2) $org['address'] = $addr;
        if (($lat = (string)Config::get('seo_lat', '')) !== '' && ($lng = (string)Config::get('seo_lng', '')) !== '') $org['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float)$lat, 'longitude' => (float)$lng];
        if ($v = Config::get('seo_home_description')) $org['description'] = self::fill((string)$v);
        $graph[] = $org;
        $graph[] = ['@type' => 'WebSite', '@id' => $base . '#site', 'url' => $base, 'name' => self::siteName(), 'inLanguage' => 'fr-FR', 'publisher' => ['@id' => $base . '#club']];
        if (self::$page && (self::$page['type'] ?? '') === 'article') {
            $p = self::$page;
            $art = ['@type' => 'NewsArticle', 'headline' => self::clip($p['title'], 110), 'description' => $d['description'], 'mainEntityOfPage' => $d['canonical'],
                    'datePublished' => date('c', strtotime($p['created_at'])), 'dateModified' => date('c', strtotime($p['updated_at'] ?: $p['created_at'])),
                    'author' => ['@id' => $base . '#club'], 'publisher' => ['@id' => $base . '#club'], 'inLanguage' => 'fr-FR'];
            if ($d['image']) $art['image'] = [$d['image']];
            $graph[] = $art;
        }
        if ($d['crumb']) {
            $items = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Accueil', 'item' => $base]];
            $items[] = ['@type' => 'ListItem', 'position' => 2, 'name' => $d['crumb'][0], 'item' => self::link(preg_replace('~^.*route=~', '', $d['crumb'][1]))];
            if (self::$page) $items[] = ['@type' => 'ListItem', 'position' => 3, 'name' => self::$page['title'], 'item' => $d['canonical']];
            $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
        }
        return '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n";
    }

    // ── robots.txt / sitemap.xml / flux RSS ──────────────────────
    public static function robots(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        if (Config::get('seo_noindex', '0') === '1') { echo "User-agent: *\nDisallow: /\n"; exit; }
        $b = parse_url(self::baseUrl(), PHP_URL_PATH) ?: '';
        echo "User-agent: *\nAllow: /\n";
        foreach (['admin', 'api', 'login', 'register', 'membre', 'benevole', 'forgot-password', 'reset-password', 'boutique/panier', 'boutique/commande'] as $p) {
            echo "Disallow: $b/$p\nDisallow: $b/index.php?route=$p\n";
        }
        echo "Disallow: $b/config/\nDisallow: $b/core/\nDisallow: $b/uploads/backups/\n\nSitemap: " . self::link('sitemap.xml') . "\n";
        exit;
    }

    public static function sitemap(): void
    {
        header('Content-Type: application/xml; charset=utf-8');
        $urls = [[self::link('/'), date('Y-m-d'), '1.0']];
        $mods = [];
        try { foreach (Database::all("SELECT slug, enabled, require_login FROM cc_modules") as $m) $mods[$m['slug']] = $m; } catch (Throwable $e) {}
        $modSlug = ['planning' => 'planning', 'forum' => 'forum', 'galerie' => 'gallery', 'boutique' => 'shop', 'videos' => 'videos', 'resultats' => 'results'];
        foreach (self::MODULES as $k => [$r]) {
            $ms = $modSlug[$k] ?? null;
            if ($ms && isset($mods[$ms]) && (!$mods[$ms]['enabled'] || $mods[$ms]['require_login'])) continue;
            if ($k === 'tombola') continue;
            $urls[] = [self::link($r), null, $k === 'actualites' || $k === 'planning' ? '0.8' : '0.6'];
        }
        try {
            foreach (Database::all("SELECT slug, type, updated_at, created_at FROM cc_articles WHERE published=1 AND COALESCE(access_mode,'public')<>'members' ORDER BY created_at DESC LIMIT 2000") as $a) {
                $urls[] = [self::link($a['slug']), substr($a['updated_at'] ?: $a['created_at'], 0, 10), $a['type'] === 'page' ? '0.7' : '0.6'];
            }
        } catch (Throwable $e) {}
        foreach (['mentions-legales' => 'legal_mentions_legales', 'reglement' => 'legal_reglement', 'confidentialite' => 'legal_confidentialite'] as $r => $k) {
            if (Config::get($k, '')) $urls[] = [self::link($r), null, '0.3'];
        }
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as [$loc, $mod, $prio]) {
            echo '  <url><loc>' . htmlspecialchars($loc, ENT_XML1) . '</loc>' . ($mod ? '<lastmod>' . $mod . '</lastmod>' : '') . '<priority>' . $prio . "</priority></url>\n";
        }
        echo "</urlset>\n";
        exit;
    }

    public static function rss(): void
    {
        header('Content-Type: application/rss+xml; charset=utf-8');
        $site = self::siteName();
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n<rss version=\"2.0\"><channel>\n";
        echo '<title>' . htmlspecialchars($site . ' — Actualités', ENT_XML1) . '</title><link>' . htmlspecialchars(self::link('actualites'), ENT_XML1) . '</link><language>fr-FR</language><description>' . htmlspecialchars(self::fill((string)Config::get('seo_home_description', '')) ?: $site, ENT_XML1) . "</description>\n";
        try {
            foreach (Database::all("SELECT * FROM cc_articles WHERE type='article' AND published=1 AND COALESCE(access_mode,'public')='public' ORDER BY created_at DESC LIMIT 20") as $a) {
                $desc = $a['excerpt'] ?: (class_exists('BlockRenderer') ? BlockRenderer::plainText((string)$a['content']) : strip_tags((string)$a['content']));
                echo '<item><title>' . htmlspecialchars($a['title'], ENT_XML1) . '</title><link>' . htmlspecialchars(self::link($a['slug']), ENT_XML1) . '</link><guid>' . htmlspecialchars(self::link($a['slug']), ENT_XML1) . '</guid><pubDate>' . date(DATE_RSS, strtotime($a['created_at'])) . '</pubDate><description>' . htmlspecialchars(self::clip($desc, 300), ENT_XML1) . "</description></item>\n";
            }
        } catch (Throwable $e) {}
        echo "</channel></rss>\n";
        exit;
    }
}
