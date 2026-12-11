<?php
/**
 * ClubCMS — « News » de l'accueil : chaque publication Facebook / Instagram du club devient une news sur le site
 * (une seule news si la même publication est partagée sur les deux réseaux). Ce ne sont pas des articles.
 */
class News
{
    public static function importOn(): bool { return Config::get('news_import_on', '0') === '1'; }
    public static function homeOn(): bool { return Config::get('home_news_on', '1') === '1'; }

    /** News créée depuis « Réseaux sociaux › Publier » (case « Le site ») */
    public static function create(string $text, ?string $image, ?string $video, ?string $link, array $ids = []): int
    {
        $fb = $ids['fb'] ?? null; $ig = $ids['ig'] ?? null;
        // Déjà importée (ex. : Facebook a prévenu le site avant la fin de la publication) : on complète la même news
        $ex = ($fb || $ig) ? Database::one("SELECT id FROM cc_news WHERE (fb_id IS NOT NULL AND fb_id=?) OR (ig_id IS NOT NULL AND ig_id=?) LIMIT 1", [(string)$fb, (string)$ig]) : null;
        if ($ex) {
            Database::run("UPDATE cc_news SET text=?, image=COALESCE(?, image), video=COALESCE(?, video), link=COALESCE(?, link), hidden=0 WHERE id=?",
                [mb_substr(trim($text), 0, 5000), $image, $video, $link, $ex['id']]);
            return (int)$ex['id'];
        }
        return (int)Database::insert("INSERT INTO cc_news (text, image, video, link, fb_id, ig_id, fb_url, ig_url, published_at, created_at) VALUES (?,?,?,?,?,?,?,?,NOW(),NOW())", [
            mb_substr(trim($text), 0, 5000), $image, $video, $link, $fb ?: null, $ig ?: null,
            $fb ? 'https://www.facebook.com/' . rawurlencode((string)$fb) : null, self::cleanUrl((string)($ids['ig_url'] ?? '')),
        ]);
    }

    /** Sources suivies : fb, ig */
    public static function sources(): array
    {
        $s = (string)Config::get('news_sources', 'fb,ig');
        return array_values(array_intersect(explode(',', $s), ['fb', 'ig'])) ?: ['fb', 'ig'];
    }

    /** Lancé au plus toutes les 10 minutes, après l'affichage de l'accueil (aucun ralentissement) */
    public static function tick(): void
    {
        if (!self::importOn() || !class_exists('Meta') || !Meta::connected()) return;
        if ((int)Config::get('news_last_sync', 0) > time() - 600) return;
        Config::set('news_last_sync', (string)time(), 'social');
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            try { News::sync(); } catch (Throwable $e) { error_log('News : ' . $e->getMessage()); }
        });
    }

    /** Récupère les dernières publications et crée les news manquantes ; renvoie le nombre de news créées */
    public static function sync(): int
    {
        if (!self::importOn() || !Meta::connected()) return 0;
        Config::set('news_last_sync', (string)time(), 'social');
        $since = (int)Config::get('news_since', 0);
        $src = self::sources();
        $created = 0;
        $items = Meta::recent(24, false);
        usort($items, fn($a, $b) => $a['time'] <=> $b['time']); // du plus ancien au plus récent
        foreach ($items as $it) {
            if (!in_array($it['net'], $src, true) || $it['time'] < $since) continue;
            $col = $it['net'] === 'ig' ? 'ig_id' : 'fb_id';
            if (Database::scalar("SELECT COUNT(*) FROM cc_news WHERE $col=?", [(string)$it['id']])) continue;
            // Même publication déjà importée depuis l'autre réseau ? (texte identique, à moins de 3 h)
            $other = $it['net'] === 'ig' ? 'fb' : 'ig';
            $twin = null;
            foreach (Database::all("SELECT * FROM cc_news WHERE {$other}_id IS NOT NULL AND {$col} IS NULL AND published_at BETWEEN ? AND ?",
                [date('Y-m-d H:i:s', $it['time'] - 10800), date('Y-m-d H:i:s', $it['time'] + 10800)]) as $n) {
                if (self::same((string)$n['text'], $it['text'])) { $twin = $n; break; }
            }
            $urlCol = $it['net'] === 'ig' ? 'ig_url' : 'fb_url';
            if ($twin) {
                Database::run("UPDATE cc_news SET $col=?, $urlCol=? WHERE id=?", [(string)$it['id'], self::cleanUrl($it['url']), $twin['id']]);
                if (!$twin['image'] && $it['img']) Database::run("UPDATE cc_news SET image=? WHERE id=?", [self::fetchImage($it['img']), $twin['id']]);
                continue;
            }
            Database::run("INSERT INTO cc_news (text, image, $col, $urlCol, published_at, created_at) VALUES (?,?,?,?,?,NOW())", [
                mb_substr(trim($it['text']), 0, 5000), $it['img'] ? self::fetchImage($it['img']) : null, (string)$it['id'], self::cleanUrl($it['url']), date('Y-m-d H:i:s', $it['time']),
            ]);
            $created++;
        }
        return $created;
    }

    /** Deux textes sont « la même publication » ? */
    public static function same(string $a, string $b): bool
    {
        $n = fn($s) => mb_substr(preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(preg_replace('~https?://\S+~', '', $s))), 0, 80);
        $x = $n($a); $y = $n($b);
        if ($x === '' && $y === '') return true;
        if ($x === '' || $y === '') return false;
        if ($x === $y) return true;
        similar_text($x, $y, $pct);
        return $pct >= 85;
    }

    private static function cleanUrl(string $u): ?string
    {
        return preg_match('~^https://(www\.)?(facebook\.com|instagram\.com|fb\.me|m\.facebook\.com)/~i', $u) ? mb_substr($u, 0, 500) : null;
    }

    /** Copie l'image sur le site (les liens Facebook/Instagram expirent) : seulement depuis les serveurs de Meta */
    private static function fetchImage(string $url): ?string
    {
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        if (($p['scheme'] ?? '') !== 'https' || !preg_match('/(^|\.)(fbcdn\.net|cdninstagram\.com|facebook\.com|instagram\.com)$/', $host)) return null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_MAXFILESIZE => 15 * 1048576]);
        $data = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if (!is_string($data) || $code !== 200 || strlen($data) > 15 * 1048576) return null;
        $info = @getimagesizefromstring($data);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if (!$ext) return null;
        $dir = CC_ROOT . '/assets/uploads/news';
        @mkdir($dir, 0755, true); Helpers::protectUploadDir($dir);
        $name = 'news_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $name, $data) === false) return null;
        Helpers::optimizeImage($dir . '/' . $name, $ext, 1600);
        return 'assets/uploads/news/' . $name;
    }

    /** Section « News » de l'accueil */
    public static function homeSection(): string
    {
        if (!self::homeOn()) return '';
        $n = max(2, min(12, (int)Config::get('home_news_count', 6)));
        $rows = Database::all("SELECT * FROM cc_news WHERE hidden=0 ORDER BY published_at DESC LIMIT $n");
        if (!$rows) return '';
        $title = (string)Config::get('home_news_title', '') ?: 'Les news du club';
        $h = '<section class="nw"><div class="container"><h2 class="nw-t">' . Helpers::e($title) . '</h2><div class="nw-g">';
        foreach ($rows as $r) {
            $txt = trim((string)$r['text']);
            $h .= '<article class="nw-c">';
            if (!empty($r['video'])) $h .= '<div class="nw-i"><video src="' . Helpers::e(asset($r['video'])) . '" controls preload="metadata" playsinline' . ($r['image'] ? ' poster="' . Helpers::e(asset($r['image'])) . '"' : '') . '></video></div>';
            elseif ($r['image']) $h .= '<div class="nw-i"><img src="' . Helpers::e(asset($r['image'])) . '" alt="" loading="lazy"></div>';
            $h .= '<div class="nw-b"><time>' . Helpers::e(Helpers::dateFormat($r['published_at'])) . '</time>';
            if ($txt !== '') $h .= '<p>' . nl2br(Helpers::e(mb_strimwidth($txt, 0, 420, '…'))) . '</p>';
            $h .= '<div class="nw-l">';
            if (!empty($r['link'])) $h .= '<a class="st" href="' . Helpers::e($r['link']) . '">Lire la suite</a>';
            if ($r['fb_url']) $h .= '<a class="fb" href="' . Helpers::e($r['fb_url']) . '" target="_blank" rel="noopener">Voir sur Facebook</a>';
            if ($r['ig_url']) $h .= '<a class="ig" href="' . Helpers::e($r['ig_url']) . '" target="_blank" rel="noopener">Voir sur Instagram</a>';
            $h .= '</div></div></article>';
        }
        $h .= '</div></div></section>';
        $h .= '<style>.nw{padding:3rem 0}.nw-t{font-family:var(--font-heading);font-size:clamp(1.7rem,3.2vw,2.4rem);letter-spacing:.04em;margin:0 0 1.4rem;text-align:center}'
            . '.nw-g{display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:1.1rem}'
            . '.nw-c{background:var(--color-surface,#fff);border:1px solid var(--color-border,#e2e8f0);border-radius:18px;overflow:hidden;display:flex;flex-direction:column;transition:transform .2s,box-shadow .2s}'
            . '.nw-c:hover{transform:translateY(-3px);box-shadow:0 14px 30px rgba(15,23,42,.12)}'
            . '.nw-i{aspect-ratio:4/3;overflow:hidden;background:#0f172a}.nw-i img,.nw-i video{width:100%;height:100%;object-fit:cover;display:block}'
            . '.nw-b{padding:1rem 1.1rem 1.1rem;display:flex;flex-direction:column;gap:.5rem;flex:1}.nw-b time{font-size:.78rem;font-weight:700;color:var(--color-primary);text-transform:uppercase;letter-spacing:.06em}'
            . '.nw-b p{margin:0;font-size:.95rem;line-height:1.55;color:var(--color-text)}'
            . '.nw-l{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:auto;padding-top:.4rem}.nw-l a{font-size:.8rem;font-weight:700;padding:.4rem .8rem;border-radius:999px;color:#fff;text-decoration:none;background:#1877f2}'
            . '.nw-l a.ig{background:linear-gradient(45deg,#f09433,#dc2743,#bc1888)}.nw-l a.st{background:var(--color-primary)}</style>';
        return $h;
    }
}
