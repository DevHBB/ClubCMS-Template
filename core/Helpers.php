<?php
/**
 * ClubCMS — Helpers
 */
class Helpers {

    // ── Base path (détecté une fois) ─────────────────────────────
    private static ?string $basePath = null;

    public static function basePath(): string {
        if (self::$basePath === null) {
            // Ex: SCRIPT_NAME = /clubcms/index.php -> basePath = /clubcms
            // Ex: SCRIPT_NAME = /index.php         -> basePath = 
            $dir = dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php');
            self::$basePath = rtrim(str_replace('\\', '/', $dir), '/');
        }
        return self::$basePath;
    }

    /**
     * Génère une URL absolue depuis la racine du site.
     * Fonctionne avec ET sans mod_rewrite, dans un sous-dossier ou à la racine.
     */
    public static function url(string $path, bool $forceCompat = false): string {
        $compat = $forceCompat || (isset($GLOBALS['forceCompat']) && $GLOBALS['forceCompat']);
        $base   = self::basePath();
        $p      = ltrim($path, '/');

        if ($compat) {
            if (empty($p) || $p === 'home') return $base . '/index.php?route=home';
            return $base . '/index.php?route=' . $p;
        }
        return $base . '/' . $p;
    }

    /**
     * Génère une URL vers un asset statique (CSS, JS, images).
     * Toujours un chemin direct — jamais via index.php.
     */
    public static function asset(string $path): string {
        $base = self::basePath();
        return $base . '/' . ltrim($path, '/');
    }

    // ── Sécurité ─────────────────────────────────────────────────
    public static function e(?string $s): string {
        return htmlspecialchars($s ?? '', ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Initiales d'une personne (2 lettres, accents compris) */
    public static function initials(?array $u): string {
        $i = mb_substr(trim((string)($u['firstname'] ?? '')), 0, 1) . mb_substr(trim((string)($u['lastname'] ?? '')), 0, 1);
        return mb_strtoupper($i !== '' ? $i : '?');
    }

    /** Adresse publique de la photo de profil (ou chaîne vide) */
    public static function avatarUrl(?array $u): string {
        $a = (string)($u['avatar'] ?? '');
        return ($a !== '' && preg_match('~^assets/uploads/avatars/[\w.-]+$~', $a) && is_file(CC_ROOT . '/' . $a)) ? asset($a) : '';
    }

    /** Contenu d'une pastille d'avatar : la photo si la personne en a mis une, sinon ses initiales */
    public static function avatar(?array $u): string {
        $url = self::avatarUrl($u);
        return $url !== '' ? '<img src="' . self::e($url) . '" alt="" loading="lazy" class="av-img">' : self::e(self::initials($u));
    }

    /** Valeur pour du JavaScript placé dans un attribut HTML (onclick="f(<?=Helpers::js($x)?>)") — guillemets inclus */
    public static function js(mixed $v): string {
        return htmlspecialchars(json_encode($v, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8');
    }

    public static function sanitize(string $s): string {
        return trim(strip_tags($s));
    }

    public static function isAjax(): bool {
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    }

    // ── Redirections ─────────────────────────────────────────────
    public static function redirect(string $url): void {
        header('Location: ' . $url);
        exit;
    }

    public static function json(mixed $data, int $code = 200): void {
        while (ob_get_level()) ob_end_clean();
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // ── Dates ────────────────────────────────────────────────────
    public static function dateFormat(?string $date): string {
        if (!$date) return '—';
        try { return (new DateTime($date))->format('d/m/Y'); } catch(Exception $e) { return $date; }
    }

    public static function dateTimeFormat(?string $date): string {
        if (!$date) return '—';
        try { return (new DateTime($date))->format('d/m/Y à H:i'); } catch(Exception $e) { return $date; }
    }

    public static function timeAgo(?string $date): string {
        if (!$date) return '—';
        try {
            $diff = (new DateTime())->getTimestamp() - (new DateTime($date))->getTimestamp();
            if ($diff < 60)        return 'à l\'instant';
            if ($diff < 3600)      return 'il y a ' . floor($diff / 60) . ' min';
            if ($diff < 86400)     return 'il y a ' . floor($diff / 3600) . ' h';
            if ($diff < 604800)    return 'il y a ' . floor($diff / 86400) . ' j';
            if ($diff < 2592000)   return 'il y a ' . floor($diff / 604800) . ' sem.';
            if ($diff < 31536000)  return 'il y a ' . floor($diff / 2592000) . ' mois';
            return 'il y a ' . floor($diff / 31536000) . ' an' . (floor($diff / 31536000) > 1 ? 's' : '');
        } catch(Exception $e) { return $date; }
    }

    // ── Strings ──────────────────────────────────────────────────
    public static function excerpt(string $text, int $len = 120): string {
        $text = strip_tags($text);
        if (mb_strlen($text) <= $len) return $text;
        return mb_substr($text, 0, $len) . '…';
    }

    public static function slug(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[àâäáãå]/u', 'a', $text);
        $text = preg_replace('/[éèêë]/u',   'e', $text);
        $text = preg_replace('/[îïíì]/u',   'i', $text);
        $text = preg_replace('/[ôöóòõ]/u',  'o', $text);
        $text = preg_replace('/[ùûüúì]/u',  'u', $text);
        $text = preg_replace('/[ç]/u',      'c', $text);
        $text = preg_replace('/[ñ]/u',      'n', $text);
        $text = preg_replace('/[^a-z0-9\-]/u', '-', $text);
        $text = preg_replace('/-+/', '-', $text);
        return trim($text, '-');
    }

    public static function uniqueSlug(string $title, string $table): string {
        $base = self::slug($title) ?: 'page';
        $slug = $base;
        $i    = 1;
        while (Database::scalar("SELECT COUNT(*) FROM `$table` WHERE slug=?", [$slug])) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }

    // ── Images ───────────────────────────────────────────────────
    /**
     * Envoi sécurisé d'une image (ou d'un PDF / SVG si autorisés explicitement).
     * L'extension n'est JAMAIS reprise du nom envoyé : elle est déduite du contenu réel du fichier
     * (un fichier « photo.php » déguisé en image ne peut donc pas devenir exécutable).
     * $extra : types supplémentaires acceptés, ex. ['application/pdf'] ou ['image/svg+xml'].
     */
    /** Module du club correspondant à un lien du menu (« /boutique » -> shop), sinon null */
    public static function moduleFromUrl(string $url): ?string {
        $path = strtolower(trim((string)parse_url($url, PHP_URL_PATH), '/'));
        if (str_contains($path, 'index.php') || $path === '') {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
            $path = strtolower(trim((string)($q['route'] ?? $path), '/'));
        }
        $first = explode('/', $path)[0] ?? '';
        return ['forum' => 'forum', 'galerie' => 'gallery', 'planning' => 'planning', 'boutique' => 'shop',
                'resultats' => 'results', 'videos' => 'videos'][$first] ?? null;
    }

    public static function uploadImage(array $file, string $destDir, int $maxMb = 10, ?array $extra = null): array {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            return ['success'=>false,'error'=>'Erreur d\'envoi du fichier.'];
        }
        if ($file['size'] > $maxMb * 1024 * 1024) {
            return ['success'=>false,'error'=>'Fichier trop lourd (max '.$maxMb.' Mo)'];
        }
        $extra = $extra ?? [];
        $ext   = null;
        $info  = @getimagesize($file['tmp_name']);
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
        if ($info && isset($types[$info[2]])) {
            $ext = $types[$info[2]];
        } else {
            $mime = function_exists('mime_content_type') ? (string)@mime_content_type($file['tmp_name']) : '';
            $head = (string)@file_get_contents($file['tmp_name'], false, null, 0, 2048);
            if (in_array('application/pdf', $extra, true) && str_starts_with($head, '%PDF-')) {
                $ext = 'pdf';
            } elseif (in_array('image/svg+xml', $extra, true) && ($mime === 'image/svg+xml' || stripos($head, '<svg') !== false)) {
                $svg = (string)file_get_contents($file['tmp_name']);
                if (stripos($svg, '<svg') === false || self::svgUnsafe($svg)) {
                    return ['success'=>false,'error'=>'SVG refusé (contenu non autorisé).'];
                }
                $ext = 'svg';
            }
        }
        if (!$ext) return ['success'=>false,'error'=>'Format non autorisé (JPG, PNG, GIF ou WEBP'
            . (in_array('application/pdf', $extra, true) ? ', PDF' : '') . (in_array('image/svg+xml', $extra, true) ? ', SVG' : '') . ').'];
        @mkdir($destDir, 0755, true);
        self::protectUploadDir($destDir);
        $filename = date('Ymd') . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $destDir . '/' . $filename)) {
            return ['success'=>false,'error'=>'Impossible d\'enregistrer le fichier (droits du dossier).'];
        }
        @chmod($destDir . '/' . $filename, 0644);
        if (in_array($ext, ['jpg', 'png', 'webp'], true)) self::optimizeImage($destDir . '/' . $filename, $ext);
        return ['success'=>true,'filename'=>$filename];
    }

    /**
     * Allège une image envoyée : redressée selon le téléphone, réduite à $maxDim px (côté le plus long),
     * recompressée, et nettoyée de ses métadonnées (position GPS, modèle de téléphone…).
     * En cas de souci (mémoire, format), l'original est conservé tel quel.
     */
    public static function optimizeImage(string $path, string $ext, int $maxDim = 2000): void {
        if (!function_exists('imagecreatetruecolor') || !is_file($path)) return;
        try {
            $info = @getimagesize($path);
            if (!$info) return;
            [$w, $h] = $info;
            if ($w * $h > 50000000) return; // image démesurée : on n'y touche pas
            $oldLimit = ini_get('memory_limit');
            @ini_set('memory_limit', '512M');
            $src = match ($ext) {
                'jpg'  => @imagecreatefromjpeg($path),
                'png'  => @imagecreatefrompng($path),
                'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
                default => false,
            };
            if (!$src) { @ini_set('memory_limit', $oldLimit); return; }
            // Orientation des photos de téléphone
            if ($ext === 'jpg' && function_exists('exif_read_data')) {
                $o = (int)(@exif_read_data($path)['Orientation'] ?? 1);
                $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
                if ($rot) { $r = imagerotate($src, $rot, 0); if ($r) { imagedestroy($src); $src = $r; } }
            }
            $w = imagesx($src); $h = imagesy($src);
            $k = min(1, $maxDim / max($w, $h));
            $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
            $dst = imagecreatetruecolor($nw, $nh);
            if ($ext !== 'jpg') { imagealphablending($dst, false); imagesavealpha($dst, true); imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127)); }
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($src);
            $tmp = $path . '.tmp';
            $ok = match ($ext) {
                'jpg'  => (function () use ($dst, $tmp) { imageinterlace($dst, true); return imagejpeg($dst, $tmp, 82); })(),
                'png'  => imagepng($dst, $tmp, 9),
                'webp' => function_exists('imagewebp') && imagewebp($dst, $tmp, 80),
            };
            imagedestroy($dst);
            @ini_set('memory_limit', $oldLimit);
            // On garde la version optimisée si elle a été réduite, ou si elle est plus légère (sinon l'original)
            if ($ok && is_file($tmp) && filesize($tmp) > 0 && ($k < 1 || $ext === 'jpg' || filesize($tmp) < filesize($path))) {
                @rename($tmp, $path);
            } else {
                @unlink($tmp);
            }
            @chmod($path, 0644);
        } catch (Throwable $e) {
            @unlink($path . '.tmp');
        }
    }

    /** Inscrit l'acheteur aux tombolas liées aux produits d'une commande payée (une seule fois par commande) */
    public static function tombolaFromOrder(int $orderId): void {
        try {
            $o = Database::one("SELECT * FROM cc_shop_orders WHERE id=?", [$orderId]);
            if (!$o || !$o['user_id']) return;
            if (Database::scalar("SELECT COUNT(*) FROM cc_tombola_participants WHERE order_id=?", [$orderId])) return;
            $u = Database::one("SELECT firstname, lastname, email FROM cc_users WHERE id=?", [$o['user_id']]);
            if (!$u) return;
            foreach (json_decode((string)$o['items'], true) ?: [] as $item) {
                $t = Database::one("SELECT * FROM cc_tombola WHERE product_id=? AND status='active'", [(int)($item['product_id'] ?? 0)]);
                if (!$t) continue;
                if (!$t['multi_entry'] && Database::scalar("SELECT COUNT(*) FROM cc_tombola_participants WHERE tombola_id=? AND user_id=?", [$t['id'], $o['user_id']])) continue;
                $n = $t['multi_entry'] ? max(1, (int)($item['qty'] ?? 1)) : 1;
                // réponses aux conditions données avant l'achat
                $ack = null;
                try { $ack = Database::scalar("SELECT answers FROM cc_tombola_acks WHERE tombola_id=? AND user_id=?", [$t['id'], $o['user_id']]) ?: null; } catch (Throwable $e) {}
                for ($k = 0; $k < $n; $k++) {
                    Database::run("INSERT INTO cc_tombola_participants (tombola_id,user_id,name,email,order_id,extra_data) VALUES (?,?,?,?,?,?)",
                        [$t['id'], $o['user_id'], trim($u['firstname'] . ' ' . $u['lastname']), $u['email'], $orderId, $ack]);
                }
            }
        } catch (Throwable $e) {}
    }

    /** Un SVG contient-il du code actif (script, événements, liens javascript, contenu externe) ? */
    public static function svgUnsafe(string $svg): bool {
        return (bool)preg_match('/<script|<foreignObject|<iframe|<embed|<object|\son[a-z]+\s*=|javascript:|data:text\/html|<!ENTITY|xlink:href\s*=\s*["\']?\s*(?!#|data:image)/i', $svg);
    }

    /** Empêche l'exécution de scripts dans un dossier d'envoi (Apache) */
    public static function protectUploadDir(string $dir): void {
        $ht = rtrim($dir, '/') . '/.htaccess';
        if (is_file($ht) || !is_dir($dir) || !is_writable($dir)) return;
        if (class_exists('Security')) @file_put_contents($ht, Security::UPLOAD_HTACCESS);
    }

    /**
     * Fin de page : envoie la page au visiteur tout de suite et libère sa session,
     * pour que les tâches lancées ensuite (synchronisations…) ne le fassent pas attendre.
     */
    public static function afterResponse(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
        @ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
    }

    /** Adresse de retour sûre (même site uniquement) — évite les redirections vers un site externe */
    /** Inscriptions ouvertes ? (Admin > Paramètres) */
    public static function registerOpen(): bool {
        return (bool)Config::get('allow_register', '1');
    }

    /** Lien vers la page d'inscription ? (masqué partout quand les inscriptions sont fermées) */
    public static function isRegisterUrl(?string $url): bool {
        return (bool)preg_match('~(^|/|route=)(register|inscription)/?($|[?&#])~i', trim((string)$url));
    }

    /** Retire de la page les liens vers l'inscription quand elle est fermée */
    public static function hideRegisterLinks(string $html): string {
        if (self::registerOpen() || stripos($html, 'register') === false) return $html;
        return preg_replace('~<a\b[^>]*\bhref=(["\'])[^"\']*(?:/|route=)register/?(?:[?&#][^"\']*)?\1[^>]*>.*?</a>~is', '', $html) ?? $html;
    }

    public static function safeReturn(?string $url, string $default = '/membre'): string {
        $url = trim((string)$url);
        if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//') || str_contains($url, '\\')
            || preg_match('/[\x00-\x1f]/', $url) || preg_match('~^/[^?]*:~', $url)) {
            $url = $default;
        }
        // URL déjà au format index.php?route=…
        if (preg_match('~^(?:' . preg_quote(defined('CC_BASE') ? CC_BASE : '', '~') . ')?/index\.php\?route=(.*)$~', $url, $m)) {
            $url = '/' . ltrim(preg_replace('/&/', '?', $m[1], 1), '/');
        }
        return u($url);
    }

    // ── Prix ─────────────────────────────────────────────────────
    public static function price(float $amount, string $currency = null): string {
        $sym = $currency ?? Config::get('currency_symbol','€');
        return number_format($amount, 2, ',', ' ') . ' ' . $sym;
    }

    // ── Pagination ───────────────────────────────────────────────
    public static function paginate(int $total, int $perPage = 15): array {
        $page    = max(1, (int)($_GET['page'] ?? 1));
        $pages   = max(1, (int)ceil($total / $perPage));
        $page    = min($page, $pages);
        $offset  = ($page - 1) * $perPage;
        return compact('page','pages','perPage','offset','total');
    }

    // ── Hash carte membre ─────────────────────────────────────────
    public static function memberCardHash(int $userId): string {
        return substr(hash_hmac('sha256', (string)$userId, CC_SECRET), 0, 12);
    }
}
