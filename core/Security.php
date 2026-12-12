<?php
/**
 * ClubCMS — Protections globales
 *  - en-têtes de sécurité HTTP
 *  - jeton anti-CSRF vérifié pour TOUTE requête POST (front + admin + API)
 *  - dossiers d'envoi protégés (aucun script exécutable, sauvegardes inaccessibles)
 *  - limitation des tentatives de connexion / mot de passe oublié
 */
class Security
{
    /** Contenu du .htaccess déposé dans chaque dossier d'envoi (mod_rewrite : déjà requis par le site) */
    public const UPLOAD_HTACCESS = "# ClubCMS : aucun script ne peut être exécuté dans ce dossier\n"
        . "Options -Indexes\n"
        . "<IfModule mod_rewrite.c>\n"
        . "  RewriteEngine On\n"
        . "  RewriteRule \\.(php[0-9]?|phtml|phar|pht|phps|shtml|cgi|pl|py|asp|aspx|jsp|htaccess|htpasswd|ini|sh)$ - [F,NC]\n"
        . "</IfModule>\n"
        . "<IfModule mod_headers.c>\n"
        . "  Header set X-Content-Type-Options \"nosniff\"\n"
        . "  Header set Content-Security-Policy \"script-src 'none'; object-src 'none'\"\n"
        . "</IfModule>\n";

    /** Dossier totalement interdit en accès direct (sauvegardes de la base) */
    public const DENY_HTACCESS = "# ClubCMS : accès direct interdit\n"
        . "Options -Indexes\n"
        . "<IfModule mod_rewrite.c>\n"
        . "  RewriteEngine On\n"
        . "  RewriteRule .* - [F]\n"
        . "</IfModule>\n"
        . "<IfModule mod_authz_core.c>\n"
        . "  Require all denied\n"
        . "</IfModule>\n";

    private const HARDEN_VERSION = '5';

    // ── En-têtes HTTP ─────────────────────────────────────────────
    public static function headers(): void
    {
        if (headers_sent()) return;
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(self), microphone=(), geolocation=(self), payment=(self)');
        header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self' https://www.paypal.com https://www.sandbox.paypal.com https://*.helloasso.com https://*.helloasso-sandbox.com https://checkout.stripe.com");
        if (self::isHttps()) header('Strict-Transport-Security: max-age=15552000');
        header_remove('X-Powered-By');
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
    }

    // ── CSRF : toute requête qui modifie quelque chose doit porter le jeton de la session ──
    public static function csrfGuard(string $module): void
    {
        $m = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (!in_array($m, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return;
        if (Auth::verifyCsrf()) return;

        // Envoi plus gros que la limite du serveur : PHP vide le formulaire (jeton compris)
        $max = self::iniBytes((string)ini_get('post_max_size'));
        $tooBig = $max > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $max;
        $msg = $tooBig
            ? 'Fichier trop lourd pour le serveur (limite : ' . ini_get('post_max_size') . ').'
            : 'Votre session a expiré ou la page est trop ancienne. Rechargez la page puis recommencez.';

        $ajax = Helpers::isAjax() || $module === 'api'
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');
        if ($ajax) Helpers::json(['error' => $msg, 'ok' => false], 403);

        http_response_code(403);
        $back = u('/' . ltrim($_GET['route'] ?? '', '/'));
        echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Action refusée</title>'
           . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0f1f30;color:#fff;font:16px/1.6 system-ui,sans-serif;padding:20px}'
           . '.b{max-width:460px;background:#16283b;border:1px solid rgba(255,255,255,.1);border-radius:18px;padding:28px;text-align:center}'
           . 'a{display:inline-block;margin-top:14px;padding:12px 22px;border-radius:999px;background:#e3122d;color:#fff;text-decoration:none;font-weight:700}</style></head>'
           . '<body><div class="b"><h1 style="margin:0 0 8px;font-size:1.3rem">Action non enregistrée</h1><p style="margin:0;opacity:.85">' . Helpers::e($msg) . '</p>'
           . '<a href="' . Helpers::e($back) . '">Revenir à la page</a></div></body></html>';
        exit;
    }

    private static function iniBytes(string $v): int
    {
        $n = (int)$v; $u = strtolower(substr(trim($v), -1));
        return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n));
    }

    /** Petit script qui ajoute le jeton à tous les formulaires et requêtes JS du site */
    public static function csrfScript(): string
    {
        $t = Helpers::e(Auth::csrfToken());
        return '<meta name="csrf-token" content="' . $t . '">'
            . '<script>(function(){var t=document.querySelector(\'meta[name="csrf-token"]\').content;'
            . 'function same(u){try{return new URL(u,location.href).origin===location.origin}catch(e){return true}}'
            . 'if(window.fetch){var f=window.fetch;window.fetch=function(u,o){o=o||{};var m=(o.method||"GET").toUpperCase();'
            . 'if(m!=="GET"&&m!=="HEAD"&&same(typeof u==="string"?u:(u&&u.url)||"")){if(o.headers instanceof Headers)o.headers.set("X-CSRF-Token",t);else o.headers=Object.assign({},o.headers||{},{"X-CSRF-Token":t});}return f.call(this,u,o)}}'
            . 'var op=XMLHttpRequest.prototype.open,sd=XMLHttpRequest.prototype.send;'
            . 'XMLHttpRequest.prototype.open=function(m,u){this._ccm=String(m).toUpperCase();this._ccu=u;return op.apply(this,arguments)};'
            . 'XMLHttpRequest.prototype.send=function(){if(this._ccm&&this._ccm!=="GET"&&same(this._ccu)){try{this.setRequestHeader("X-CSRF-Token",t)}catch(e){}}return sd.apply(this,arguments)};'
            . 'function add(f){if(f&&(f.getAttribute("method")||"").toLowerCase()==="post"&&!f.querySelector(\'[name="csrf_token"]\')){var i=document.createElement("input");i.type="hidden";i.name="csrf_token";i.value=t;f.appendChild(i)}}'
            . 'document.addEventListener("submit",function(e){add(e.target)},true);'
            . 'document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll("form").forEach(add)});'
            . '})();</script>';
    }

    // ── Dossiers d'envoi : protections posées une seule fois (et à chaque nouvelle version) ──
    public static function harden(): void
    {
        try {
            if (Config::get('security_harden_v') === self::HARDEN_VERSION) return;
        } catch (Throwable $e) { return; }

        foreach (['assets/uploads', 'uploads', 'uploads/videos', 'uploads/benevoles'] as $d) {
            $dir = CC_ROOT . '/' . $d;
            if (is_dir($dir) && is_writable($dir)) @file_put_contents($dir . '/.htaccess', self::UPLOAD_HTACCESS);
        }
        // Photos proposées par les membres, en attente de validation : visibles seulement depuis l'admin
        $gp = CC_ROOT . '/assets/uploads/gallery_pending';
        @mkdir($gp, 0755, true);
        if (is_writable($gp)) @file_put_contents($gp . '/.htaccess', self::DENY_HTACCESS);
        // Justificatifs de licence : uniquement via /document-licence (contrôle d'accès)
        $lic = CC_ROOT . '/assets/uploads/licenses';
        @mkdir($lic, 0755, true);
        if (is_writable($lic)) @file_put_contents($lic . '/.htaccess', self::DENY_HTACCESS);
        // Sauvegardes : interdites en accès direct + noms imprévisibles (protège aussi les serveurs Nginx)
        $bk = CC_ROOT . '/uploads/backups';
        @mkdir($bk, 0755, true);
        if (is_writable($bk)) {
            @file_put_contents($bk . '/.htaccess', self::DENY_HTACCESS);
            if (!is_file($bk . '/index.html')) @file_put_contents($bk . '/index.html', '');
            foreach (glob($bk . '/backup_*.sql') ?: [] as $f) {
                $b = basename($f);
                if (preg_match('/^backup_[\d_-]+\.sql$/', $b)) {
                    $nb = substr($b, 0, -4) . '_' . bin2hex(random_bytes(8)) . '.sql';
                    if (@rename($f, $bk . '/' . $nb)) {
                        try { Database::run("UPDATE cc_backups SET filename=? WHERE filename=?", [$nb, $b]); } catch (Throwable $e) {}
                    }
                }
            }
        }
        // .htaccess principal (jamais remplacé par la mise à jour) : ajout des nouvelles protections, une seule fois
        $ht = CC_ROOT . '/.htaccess';
        $oldRule = 'RewriteRule ^(config|core|pdf)/.*$ - [F,L]';
        if (is_file($ht) && is_writable($ht)) {
            $c = (string)file_get_contents($ht);
            if (substr_count($c, $oldRule) === 1 && strpos($c, 'admin/sections|admin/partials') === false) {
                $new = "RewriteRule ^(config|core|pdf|install|templates)/.*$ - [F,L]\n"
                     . "RewriteRule ^(modules|admin/sections|admin/partials)/.*\\.php$ - [F,L]\n"
                     . "# Fichiers cachés (.git, .env...) et fichiers de sauvegarde / journaux\n"
                     . "RewriteRule (^|/)\\.(?!well-known/) - [F,L]\n"
                     . "RewriteRule \\.(sql|log|bak|old|orig|swp|ini|sh|env|lock)$ - [F,L,NC]\n"
                     . "RewriteRule (^|/)[^/]*\\.avant-[^/]*$ - [F,L]";
                @copy($ht, CC_ROOT . '/uploads/backups/htaccess.avant-1.7.txt');
                @file_put_contents($ht, str_replace($oldRule, $new, $c), LOCK_EX);
            }
        }
        // Fichiers inutiles laissés par d'anciennes versions (journal de débogage public, test d'installation)
        @unlink(CC_ROOT . '/debug_blocks.txt');
        if (!is_file(CC_ROOT . '/install.php')) @unlink(CC_ROOT . '/rewrite_test.php');
        try { Config::set('security_harden_v', self::HARDEN_VERSION, 'system'); } catch (Throwable $e) {}
    }

    // ── Limitation des tentatives (connexion, mot de passe oublié) ──
    private static function ipKey(): string
    {
        return hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '0') . '|' . (defined('DB_NAME') ? DB_NAME : 'cc'));
    }

    /** true si trop de tentatives récentes pour cette action (par adresse IP et par identifiant) */
    public static function tooManyAttempts(string $action, string $ident = '', int $max = 8, int $minutes = 15): bool
    {
        try {
            $since = date('Y-m-d H:i:s', time() - $minutes * 60);
            $byIp  = (int)Database::scalar("SELECT COUNT(*) FROM cc_login_attempts WHERE action=? AND ip_hash=? AND created_at>?", [$action, self::ipKey(), $since]);
            if ($byIp >= $max * 2) return true;
            if ($ident !== '') {
                $byId = (int)Database::scalar("SELECT COUNT(*) FROM cc_login_attempts WHERE action=? AND ident=? AND created_at>?", [$action, hash('sha256', strtolower($ident)), $since]);
                if ($byId >= $max) return true;
            }
        } catch (Throwable $e) {}
        return false;
    }

    public static function recordAttempt(string $action, string $ident = ''): void
    {
        try {
            Database::run("INSERT INTO cc_login_attempts (action, ip_hash, ident, created_at) VALUES (?,?,?,NOW())",
                [$action, self::ipKey(), $ident !== '' ? hash('sha256', strtolower($ident)) : '']);
            if (random_int(1, 50) === 1) Database::run("DELETE FROM cc_login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)");
        } catch (Throwable $e) {}
    }

    public static function clearAttempts(string $action, string $ident): void
    {
        try { Database::run("DELETE FROM cc_login_attempts WHERE action=? AND ident=?", [$action, hash('sha256', strtolower($ident))]); } catch (Throwable $e) {}
    }

    /**
     * Nettoie un HTML saisi par une personne qui n'est pas super administrateur :
     * retire scripts, gestionnaires on…, liens javascript:, balises dangereuses.
     * Les iframes (vidéos, cartes) restent autorisées en https.
     */
    public static function cleanHtml(string $html): string
    {
        if ($html === '' || !preg_match('~<[a-z/!?]|javascript:|vbscript:~i', $html)) return $html;
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="cc-root">' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $x = new DOMXPath($doc);
        foreach (iterator_to_array($x->query('//script|//object|//embed|//applet|//base|//meta|//link|//form|//frame|//frameset|//svg|//math')) as $n) $n->parentNode?->removeChild($n);
        foreach (iterator_to_array($x->query('//*')) as $el) {
            /** @var DOMElement $el */
            foreach (iterator_to_array($el->attributes) as $at) {
                $n = strtolower($at->name); $v = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($at->value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (str_starts_with($n, 'on') || in_array($n, ['formaction', 'action', 'srcdoc', 'xlink:href', 'ping'], true)) { $el->removeAttribute($at->name); continue; }
                if (in_array($n, ['href', 'src', 'background', 'poster', 'data', 'srcset'], true) && preg_match('~^(javascript|vbscript|data:(?!image/(png|jpe?g|gif|webp);))~i', $v)) { $el->removeAttribute($at->name); continue; }
                if ($n === 'style' && preg_match('~expression\s*\(|javascript:|url\s*\(\s*["\']?\s*(javascript|vbscript)~i', $v)) $el->removeAttribute($at->name);
            }
            if (strtolower($el->nodeName) === 'iframe' && !preg_match('~^https://~i', $el->getAttribute('src'))) $el->parentNode?->removeChild($el);
        }
        $root = $doc->getElementById('cc-root');
        if (!$root) return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        $out = '';
        foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
        return $out;
    }

    /** Nettoie récursivement les textes d'une liste de blocs, en gardant tel quel ce qui existait déjà (ajouté par le super administrateur) */
    public static function cleanBlocks(array $blocks, array $keep = []): array
    {
        if (Auth::role() === 'superadmin') return $blocks;
        $keep = array_flip(array_filter($keep, 'is_string'));
        $walk = function ($v) use (&$walk, $keep) {
            if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = $walk($x); return $v; }
            if (!is_string($v) || isset($keep[$v])) return $v;
            if (preg_match('~^\s*(javascript|vbscript|data:(?!image/))~i', $v)) return '';
            return self::cleanHtml($v);
        };
        return $walk($blocks);
    }

    /** Tous les textes d'un contenu en blocs (JSON) — pour cleanBlocks($nouveau, $existant) */
    public static function blockStrings(?string $json): array
    {
        $out = [];
        $d = json_decode((string)$json, true);
        if (is_array($d)) array_walk_recursive($d, function ($v) use (&$out) { if (is_string($v)) $out[] = $v; });
        elseif (is_string($json) && $json !== '') $out[] = $json;
        return $out;
    }
}
