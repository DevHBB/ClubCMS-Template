<?php
/**
 * ClubCMS — Facebook / Instagram / Messenger depuis l'administration
 *
 *  - connexion de la page Facebook (et du compte Instagram pro qui lui est relié)
 *  - publication : post (texte, photo, plusieurs photos), story, reel (vidéo)
 *  - dernières publications, commentaires et réponses
 *  - messages privés (Messenger + Instagram) et réponses automatiques
 *
 * Le jeton de la page est chiffré avant d'être enregistré (clé tirée du fichier de configuration).
 */
class Meta
{
    public const GRAPH = 'https://graph.facebook.com/v21.0';
    public const SCOPES = 'pages_show_list,pages_read_engagement,pages_manage_posts,pages_read_user_content,pages_manage_engagement,pages_manage_metadata,pages_messaging,instagram_basic,instagram_content_publish,instagram_manage_comments,instagram_manage_messages,instagram_manage_insights,read_insights,business_management';

    // ── Réglages ─────────────────────────────────────────────────
    public static function appId(): string
    {
        return (string)(Config::get('meta_app_id', '') ?: Config::get('oauth_facebook_id', ''));
    }

    private static function appSecret(): string
    {
        return (string)(Config::get('meta_app_secret', '') ?: Config::get('oauth_facebook_secret', ''));
    }

    public static function appReady(): bool
    {
        return self::appId() !== '' && self::appSecret() !== '';
    }

    public static function connected(): bool
    {
        return (string)Config::get('meta_page_id', '') !== '' && self::pageToken() !== '';
    }

    public static function pageId(): string { return (string)Config::get('meta_page_id', ''); }
    public static function pageName(): string { return (string)Config::get('meta_page_name', ''); }
    public static function igId(): string { return (string)Config::get('meta_ig_id', ''); }
    public static function igName(): string { return (string)Config::get('meta_ig_username', ''); }

    public static function redirectUri(): string
    {
        return Seo::origin() . u('/meta-retour');
    }

    public static function webhookUrl(): string
    {
        return Seo::origin() . u('/meta-webhook');
    }

    public static function verifyToken(): string
    {
        $t = (string)Config::get('meta_verify_token', '');
        if ($t === '') { $t = bin2hex(random_bytes(16)); Config::set('meta_verify_token', $t, 'social'); }
        return $t;
    }

    // ── Chiffrement du jeton ─────────────────────────────────────
    private static function key(): string
    {
        return hash('sha256', 'clubcms-meta|' . (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . (defined('DB_USER') ? DB_USER : ''), true);
    }

    private static function seal(string $plain): string
    {
        $iv = random_bytes(12); $tag = '';
        $c = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'v1:' . base64_encode($iv . $tag . $c);
    }

    private static function open(string $sealed): string
    {
        if (!str_starts_with($sealed, 'v1:')) return '';
        $raw = base64_decode(substr($sealed, 3), true);
        if ($raw === false || strlen($raw) < 29) return '';
        $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $p === false ? '' : $p;
    }

    private static function pageToken(): string
    {
        return self::open((string)Config::get('meta_page_token', ''));
    }

    // ── Connexion de la page ─────────────────────────────────────
    public static function connectUrl(): string
    {
        $state = bin2hex(random_bytes(20));
        $_SESSION['meta_state'] = ['s' => $state, 't' => time()];
        return 'https://www.facebook.com/v21.0/dialog/oauth?' . http_build_query([
            'client_id' => self::appId(), 'redirect_uri' => self::redirectUri(), 'state' => $state,
            'scope' => self::SCOPES, 'response_type' => 'code',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Retour de Facebook : récupère les pages gérées (jetons longue durée) */
    public static function handleCallback(): void
    {
        if (!Auth::check() || !Auth::isAdmin()) { http_response_code(403); exit; }
        $st = $_SESSION['meta_state'] ?? null; unset($_SESSION['meta_state']);
        $back = u('/admin/social');
        if (isset($_GET['error']) || !$st || time() - $st['t'] > 900 || !hash_equals((string)$st['s'], (string)($_GET['state'] ?? ''))) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'msg' => 'Connexion à Facebook annulée ou expirée. Réessayez.'];
            Helpers::redirect($back);
        }
        try {
            $tok = self::get('/oauth/access_token', ['client_id' => self::appId(), 'client_secret' => self::appSecret(), 'redirect_uri' => self::redirectUri(), 'code' => (string)($_GET['code'] ?? '')], null);
            $long = self::get('/oauth/access_token', ['grant_type' => 'fb_exchange_token', 'client_id' => self::appId(), 'client_secret' => self::appSecret(), 'fb_exchange_token' => $tok['access_token'] ?? ''], null);
            $ut = (string)($long['access_token'] ?? $tok['access_token'] ?? '');
            $pages = self::get('/me/accounts', ['fields' => 'id,name,access_token,instagram_business_account{id,username,profile_picture_url}', 'limit' => 50], $ut);
            $list = [];
            foreach ($pages['data'] ?? [] as $pg) {
                $list[] = ['id' => (string)$pg['id'], 'name' => (string)$pg['name'], 'token' => self::seal((string)$pg['access_token']),
                           'ig' => (string)($pg['instagram_business_account']['id'] ?? ''), 'ig_user' => (string)($pg['instagram_business_account']['username'] ?? '')];
            }
            if (!$list) throw new RuntimeException('Aucune page Facebook trouvée sur ce compte (il faut être administrateur de la page).');
            if (count($list) === 1) { self::choosePage($list[0]); $_SESSION['admin_flash'] = ['type' => 'success', 'msg' => 'Page « ' . $list[0]['name'] . ' » connectée.']; }
            else $_SESSION['meta_pages'] = $list;
        } catch (Throwable $e) {
            error_log('Meta connexion : ' . $e->getMessage());
            $_SESSION['admin_flash'] = ['type' => 'error', 'msg' => 'Facebook a refusé la connexion : ' . mb_substr($e->getMessage(), 0, 160)];
        }
        Helpers::redirect($back);
    }

    public static function choosePage(array $pg): void
    {
        Config::set('meta_page_id', $pg['id'], 'social');
        Config::set('meta_page_name', $pg['name'], 'social');
        Config::set('meta_page_token', $pg['token'], 'social');
        Config::set('meta_ig_id', $pg['ig'], 'social');
        Config::set('meta_ig_username', $pg['ig_user'], 'social');
        // Abonne la page aux messages pour les réponses automatiques (ignoré si la permission n'est pas encore accordée)
        try { self::post('/' . $pg['id'] . '/subscribed_apps', ['subscribed_fields' => 'messages,messaging_postbacks,feed']); } catch (Throwable $e) {}
        Config::set('meta_feed_cache', '', 'social');
    }

    public static function disconnect(): void
    {
        foreach (['meta_page_id', 'meta_page_name', 'meta_page_token', 'meta_ig_id', 'meta_ig_username', 'meta_feed_cache'] as $k) Config::set($k, '', 'social');
    }

    // ── Publication ──────────────────────────────────────────────
    /**
     * $targets : fb, ig ; $kind : post | story | reel ; $images : URLs publiques (JPEG) ; $video : URL publique (MP4)
     * Renvoie [cible => ['ok'=>bool,'msg'=>string,'url'=>?string]]
     */
    /**
     * Fichier du site correspondant à une adresse (photos / vidéos préparées dans assets/uploads/social).
     * Les fichiers sont envoyés directement à Facebook : il n'a pas besoin de venir les chercher sur le site
     * (certains hébergeurs bloquent les robots de Facebook / Instagram).
     */
    private static function localFile(string $url): ?string
    {
        if (!preg_match('~/assets/uploads/social/([A-Za-z0-9_.\-]+)$~', parse_url($url, PHP_URL_PATH) ?? '', $m)) return null;
        $f = CC_ROOT . '/assets/uploads/social/' . $m[1];
        return is_file($f) ? $f : null;
    }

    /** Photo vers Facebook : envoi direct du fichier si possible, sinon par adresse */
    private static function fbPhoto(string $img, array $params): array
    {
        $pid = self::pageId();
        $f = self::localFile($img);
        if ($f) return self::postFile("/$pid/photos", $params, 'source', $f, 'image/jpeg');
        return self::post("/$pid/photos", $params + ['url' => $img]);
    }

    /**
     * Adresse d'une photo qu'Instagram pourra toujours récupérer : la photo est d'abord déposée (non publiée)
     * sur la page Facebook, puis Instagram la prend sur les serveurs de Facebook.
     */
    private static function igImage(string $img): string
    {
        if (!self::localFile($img)) return $img;
        try {
            $ph = self::fbPhoto($img, ['published' => 'false']);
            $r = self::get('/' . ($ph['id'] ?? ''), ['fields' => 'images']);
            $best = '';
            $w = 0;
            foreach ($r['images'] ?? [] as $i) if ((int)($i['width'] ?? 0) > $w && !empty($i['source'])) { $w = (int)$i['width']; $best = (string)$i['source']; }
            if ($best !== '') return $best;
        } catch (Throwable $e) { error_log('Meta igImage : ' . $e->getMessage()); }
        return $img;
    }

    /** Vidéo Facebook en 3 temps (reel ou story vidéo) : réservation, envoi du fichier, publication */
    private static function fbVideoFlow(string $edge, string $video, array $finish): array
    {
        $pid = self::pageId();
        $f = self::localFile($video);
        $st = self::post("/$pid/$edge", ['upload_phase' => 'start']);
        $vid = (string)($st['video_id'] ?? '');
        if ($vid === '') throw new RuntimeException('Facebook n\'a pas accepté la vidéo.');
        $up = (string)($st['upload_url'] ?? ('https://rupload.facebook.com/video-upload/' . substr(self::GRAPH, strrpos(self::GRAPH, '/') + 1) . '/' . $vid));
        if ($f) self::rupload($up, $f);
        else self::rupload($up, null, ['file_url: ' . $video]);
        return self::post("/$pid/$edge", ['upload_phase' => 'finish', 'video_id' => $vid] + $finish) + ['video_id' => $vid];
    }

    /** Publie sur Facebook et/ou Instagram ; renvoie ['fb' => [ok, msg, id], 'ig' => …] */
    public static function publish(array $targets, string $kind, string $text, array $images = [], string $video = '', string $link = ''): array
    {
        $res = [];
        if (in_array('fb', $targets, true)) $res['fb'] = self::publishFb($kind, $text, $images, $video, $link);
        if (in_array('ig', $targets, true)) $res['ig'] = self::publishIg($kind, $text, $images, $video, $link);
        return $res;
    }

    /** Une publication Facebook (post, story ou reel) */
    public static function publishFb(string $kind, string $text, array $images = [], string $video = '', string $link = ''): array
    {
        @set_time_limit(300);
        $pid = self::pageId();
        try {
            if ($kind === 'story') {
                if ($video !== '') {
                    self::fbVideoFlow('video_stories', $video, []);
                } else {
                    if (!$images) throw new RuntimeException('Une story a besoin d\'une photo ou d\'une vidéo.');
                    $ph = self::fbPhoto($images[0], ['published' => 'false']);
                    self::post("/$pid/photo_stories", ['photo_id' => $ph['id'] ?? '']);
                }
                return ['ok' => true, 'msg' => 'Story publiée sur Facebook'];
            } elseif ($kind === 'reel') {
                if ($video === '') throw new RuntimeException('Un reel a besoin d\'une vidéo.');
                $r = self::fbVideoFlow('video_reels', $video, ['video_state' => 'PUBLISHED', 'description' => $text]);
                return ['ok' => true, 'msg' => 'Reel envoyé sur Facebook (visible dans quelques minutes)', 'id' => $r['post_id'] ?? $r['video_id'] ?? ''];
            } elseif ($video !== '') {
                $f = self::localFile($video);
                $r = $f ? self::postFile("/$pid/videos", ['description' => $text], 'source', $f, 'video/mp4')
                        : self::post("/$pid/videos", ['file_url' => $video, 'description' => $text]);
                return ['ok' => true, 'msg' => 'Vidéo envoyée sur Facebook (visible dans quelques minutes)', 'id' => $r['id'] ?? ''];
            } elseif (count($images) > 1) {
                $ids = [];
                foreach (array_slice($images, 0, 10) as $u) { $ph = self::fbPhoto($u, ['published' => 'false']); $ids[] = ['media_fbid' => $ph['id'] ?? '']; }
                $r = self::post("/$pid/feed", ['message' => $text, 'attached_media' => json_encode($ids)] + ($link ? ['link' => $link] : []));
                return ['ok' => true, 'msg' => 'Publié sur Facebook', 'id' => $r['id'] ?? ''];
            } elseif ($images) {
                $r = self::fbPhoto($images[0], ['caption' => trim($text . ($link ? "\n\n" . $link : ''))]);
                return ['ok' => true, 'msg' => 'Publié sur Facebook', 'id' => $r['post_id'] ?? $r['id'] ?? ''];
            } else {
                $r = self::post("/$pid/feed", ['message' => $text] + ($link ? ['link' => $link] : []));
                return ['ok' => true, 'msg' => 'Publié sur Facebook', 'id' => $r['id'] ?? ''];
            }
        } catch (Throwable $e) { return ['ok' => false, 'msg' => 'Facebook : ' . self::human($e->getMessage())]; }
        finally { Config::set('meta_feed_cache', '', 'social'); }
    }

    /** Une publication Instagram (post, carrousel, story ou reel) */
    public static function publishIg(string $kind, string $text, array $images = [], string $video = '', string $link = ''): array
    {
        @set_time_limit(300);
        $ig = self::igId();
        try {
            if ($ig === '') throw new RuntimeException('Aucun compte Instagram professionnel n\'est relié à la page Facebook.');
            $caption = trim($text . ($link ? "\n\n" . $link : ''));
            $vf = $video !== '' ? self::localFile($video) : null;
            // Vidéo : envoi direct du fichier à Instagram (envoi « en plusieurs morceaux » prévu par Meta)
            $igVideo = function (array $p) use ($ig, $video, $vf): array {
                if ($vf) {
                    $c = self::post("/$ig/media", $p + ['upload_type' => 'resumable']);
                    if (empty($c['uri'])) throw new RuntimeException('Instagram n\'a pas accepté la vidéo.');
                    self::rupload((string)$c['uri'], $vf);
                    return $c;
                }
                return self::post("/$ig/media", $p + ['video_url' => $video]);
            };
            if ($kind === 'story') {
                if (!$images && $video === '') throw new RuntimeException('Une story a besoin d\'une photo ou d\'une vidéo.');
                $c = $video !== '' ? $igVideo(['media_type' => 'STORIES']) : self::post("/$ig/media", ['media_type' => 'STORIES', 'image_url' => self::igImage($images[0])]);
            } elseif ($kind === 'reel' || $video !== '') {
                if ($video === '') throw new RuntimeException('Un reel a besoin d\'une vidéo.');
                $c = $igVideo(['media_type' => 'REELS', 'caption' => $caption]);
            } elseif (count($images) > 1) {
                $kids = [];
                foreach (array_slice($images, 0, 10) as $u) { $k = self::post("/$ig/media", ['image_url' => self::igImage($u), 'is_carousel_item' => 'true']); $kids[] = $k['id'] ?? ''; }
                $c = self::post("/$ig/media", ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'caption' => $caption]);
            } elseif ($images) {
                $c = self::post("/$ig/media", ['image_url' => self::igImage($images[0]), 'caption' => $caption]);
            } else {
                throw new RuntimeException('Sur Instagram, une publication a toujours une photo ou une vidéo : ajoutez-en une (le texte devient la légende).');
            }
            $cid = (string)($c['id'] ?? '');
            // Les vidéos doivent être traitées par Instagram avant publication (jusqu'à 2 min)
            for ($i = 0; $i < 40; $i++) {
                $s = self::get("/$cid", ['fields' => 'status_code,status']);
                $sc = $s['status_code'] ?? 'FINISHED';
                if ($sc === 'FINISHED') break;
                if ($sc === 'ERROR' || $sc === 'EXPIRED') throw new RuntimeException('Instagram n\'a pas pu traiter le fichier' . (!empty($s['status']) ? ' (' . $s['status'] . ')' : '') . '. Vérifiez le format : MP4 (H.264), vertical 9:16, 3 à 90 s.');
                sleep(3);
            }
            $r = self::post("/$ig/media_publish", ['creation_id' => $cid]);
            return ['ok' => true, 'msg' => $kind === 'story' ? 'Story publiée sur Instagram' : 'Publié sur Instagram', 'id' => $r['id'] ?? ''];
        } catch (Throwable $e) { return ['ok' => false, 'msg' => 'Instagram : ' . self::human($e->getMessage())]; }
        finally { Config::set('meta_feed_cache', '', 'social'); }
    }

    /** Lien public d'une publication Instagram */
    public static function igPermalink(string $mediaId): ?string
    {
        try { $r = self::get('/' . $mediaId, ['fields' => 'permalink']); return isset($r['permalink']) ? (string)$r['permalink'] : null; } catch (Throwable $e) { return null; }
    }

    /**
     * Nombre de personnes touchées par des publications (Facebook : spectateurs uniques, Instagram : couverture).
     * $keys = ['fb:123_456', 'ig:789', …] ; renvoie ['fb:123_456' => 1520 | null, …]. Mis en cache 3 h.
     */
    public static function reach(array $keys): array
    {
        $out = [];
        if (!self::connected()) return $out;
        $cache = json_decode((string)Config::get('meta_reach_cache', ''), true);
        if (!is_array($cache)) $cache = [];
        $now = time(); $dirty = false;
        foreach (array_slice(array_unique($keys), 0, 30) as $k) {
            if (!preg_match('/^(fb|ig):([0-9_]{1,60})$/', (string)$k, $m)) continue;
            if (isset($cache[$k]) && $cache[$k][1] > $now - 10800) { $out[$k] = $cache[$k][0]; continue; }
            $val = null;
            $metrics = $m[1] === 'ig' ? ['reach', 'views'] : ['post_total_media_view_unique', 'post_impressions_unique'];
            foreach ($metrics as $metric) {
                try {
                    $r = self::get('/' . $m[2] . '/insights', ['metric' => $metric]);
                    $v = $r['data'][0]['values'][0]['value'] ?? ($r['data'][0]['total_value']['value'] ?? null);
                    if (is_numeric($v)) { $val = (int)$v; break; }
                } catch (Throwable $e) { /* métrique indisponible : on essaie la suivante */ }
            }
            $out[$k] = $val; $cache[$k] = [$val, $now]; $dirty = true;
        }
        if ($dirty) {
            uasort($cache, fn($a, $b) => $b[1] <=> $a[1]);
            Config::set('meta_reach_cache', json_encode(array_slice($cache, 0, 200, true)), 'social');
        }
        return $out;
    }

    // ── Dernières publications (admin + bloc du site) ────────────
    public static function recent(int $limit = 8, bool $useCache = true): array
    {
        if (!self::connected()) return [];
        $cache = json_decode((string)Config::get('meta_feed_cache', ''), true);
        if ($useCache && is_array($cache) && ($cache['t'] ?? 0) > time() - 1800) return array_slice($cache['items'] ?? [], 0, $limit);
        $items = [];
        try {
            $fb = self::get('/' . self::pageId() . '/posts', ['fields' => 'id,message,created_time,full_picture,permalink_url,likes.summary(true).limit(0),comments.summary(true).limit(0)', 'limit' => 12]);
            foreach ($fb['data'] ?? [] as $p) $items[] = ['net' => 'fb', 'id' => $p['id'], 'text' => (string)($p['message'] ?? ''), 'time' => strtotime($p['created_time'] ?? 'now'),
                'img' => (string)($p['full_picture'] ?? ''), 'url' => (string)($p['permalink_url'] ?? ''), 'likes' => (int)($p['likes']['summary']['total_count'] ?? 0), 'comments' => (int)($p['comments']['summary']['total_count'] ?? 0)];
        } catch (Throwable $e) { error_log('Meta fb posts : ' . $e->getMessage()); }
        if (self::igId() !== '') {
            try {
                $ig = self::get('/' . self::igId() . '/media', ['fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count', 'limit' => 12]);
                foreach ($ig['data'] ?? [] as $p) $items[] = ['net' => 'ig', 'id' => $p['id'], 'text' => (string)($p['caption'] ?? ''), 'time' => strtotime($p['timestamp'] ?? 'now'),
                    'img' => (string)(($p['media_type'] ?? '') === 'VIDEO' ? ($p['thumbnail_url'] ?? '') : ($p['media_url'] ?? '')), 'url' => (string)($p['permalink'] ?? ''),
                    'likes' => (int)($p['like_count'] ?? 0), 'comments' => (int)($p['comments_count'] ?? 0)];
            } catch (Throwable $e) { error_log('Meta ig media : ' . $e->getMessage()); }
        }
        usort($items, fn($a, $b) => $b['time'] <=> $a['time']);
        Config::set('meta_feed_cache', json_encode(['t' => time(), 'items' => array_slice($items, 0, 24)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'social');
        return array_slice($items, 0, $limit);
    }

    // ── Commentaires ─────────────────────────────────────────────
    public static function comments(string $net, string $postId): array
    {
        if (!preg_match('/^[0-9_]+$/', $postId)) return [];
        $out = [];
        if ($net === 'ig') {
            $r = self::get("/$postId/comments", ['fields' => 'id,text,username,timestamp,replies{id,text,username,timestamp}', 'limit' => 50]);
            foreach ($r['data'] ?? [] as $c) $out[] = ['id' => $c['id'], 'who' => (string)($c['username'] ?? ''), 'text' => (string)($c['text'] ?? ''), 'time' => strtotime($c['timestamp'] ?? 'now'),
                'replies' => array_map(fn($x) => ['who' => (string)($x['username'] ?? ''), 'text' => (string)($x['text'] ?? '')], $c['replies']['data'] ?? [])];
        } else {
            $r = self::get("/$postId/comments", ['fields' => 'id,message,from,created_time,comments{message,from}', 'limit' => 50, 'filter' => 'toplevel']);
            foreach ($r['data'] ?? [] as $c) $out[] = ['id' => $c['id'], 'who' => (string)($c['from']['name'] ?? 'Quelqu\'un'), 'text' => (string)($c['message'] ?? ''), 'time' => strtotime($c['created_time'] ?? 'now'),
                'replies' => array_map(fn($x) => ['who' => (string)($x['from']['name'] ?? ''), 'text' => (string)($x['message'] ?? '')], $c['comments']['data'] ?? [])];
        }
        return $out;
    }

    public static function replyComment(string $net, string $commentId, string $text): void
    {
        if (!preg_match('/^[0-9_]+$/', $commentId)) throw new RuntimeException('Commentaire inconnu');
        if ($net === 'ig') self::post("/$commentId/replies", ['message' => $text]);
        else self::post("/$commentId/comments", ['message' => $text]);
    }

    // ── Messages privés ──────────────────────────────────────────
    public static function conversations(string $platform): array
    {
        $plat = $platform === 'instagram' ? 'instagram' : 'messenger';
        // Du plus complet au plus léger : Meta refuse parfois (« Please reduce the amount of data… »), surtout pour Instagram.
        // On retient la formule qui marche pour ne pas refaire les appels ratés à chaque fois.
        $tries = [
            ['id,updated_time,participants,unread_count,messages.limit(1){message,from,created_time,attachments{mime_type}}', 25],
            ['id,updated_time,participants,messages.limit(1){message,from,created_time}', 25],
            ['id,updated_time,participants,messages.limit(1){message,from,created_time}', 10],
            ['id,updated_time,participants', 25],
            ['id,updated_time,participants', 10],
        ];
        $lvl = max(0, min(count($tries) - 1, (int)Config::get('meta_conv_level_' . $plat, 0)));
        $r = null; $err = null;
        // Chaque essai est limité à 12 s : si Meta traîne, on passe tout de suite à une formule plus légère
        for ($i = $lvl; $i < count($tries) && $r === null; $i++) {
            $t0 = microtime(true);
            try {
                $r = self::get('/' . self::pageId() . '/conversations', ['platform' => $plat, 'fields' => $tries[$i][0], 'limit' => $tries[$i][1]], '__page', 12);
                $next = $i;
                if (microtime(true) - $t0 > 6 && $i < 2) $next = $i + 1; // ça marche mais c'est lent : plus léger la prochaine fois (l'aperçu du dernier message est gardé)
                if ($next !== $lvl) Config::set('meta_conv_level_' . $plat, (string)$next, 'social');
            }
            catch (Throwable $e) { $err = $e; }
        }
        if ($r === null) throw $err ?? new RuntimeException('Conversations indisponibles');
        $out = [];
        $me = $plat === 'instagram' ? self::igId() : self::pageId();
        foreach ($r['data'] ?? [] as $c) {
            $other = null;
            foreach ($c['participants']['data'] ?? [] as $p) if ((string)($p['id'] ?? '') !== $me) $other = $p;
            $last = $c['messages']['data'][0] ?? [];
            $txt = (string)($last['message'] ?? '');
            if ($txt === '' && !empty($last['attachments']['data'])) {
                $mt = (string)($last['attachments']['data'][0]['mime_type'] ?? '');
                $txt = str_starts_with($mt, 'video') ? 'Vidéo' : (str_starts_with($mt, 'image') || $mt === '' ? 'Photo' : 'Fichier');
            }
            if ($txt === '' && !isset($c['messages'])) $txt = 'Ouvrir la conversation';
            $out[] = ['id' => $c['id'], 'who' => (string)($other['name'] ?? $other['username'] ?? 'Contact'), 'uid' => (string)($other['id'] ?? ''),
                'last' => $txt, 'mine' => (string)($last['from']['id'] ?? '') === $me, 'time' => strtotime($c['updated_time'] ?? 'now'),
                'unread' => (int)($c['unread_count'] ?? 0)];
        }
        return $out;
    }

    /** Adresse https sûre venant de Meta (photos, vidéos, fichiers des messages) */
    private static function mediaUrl($u): string
    {
        $u = (string)$u;
        return preg_match('~^https://[a-z0-9.\-]+\.(fbcdn\.net|fbsbx\.com|facebook\.com|cdninstagram\.com|instagram\.com)/~i', $u) ? $u : '';
    }

    public static function thread(string $convId, string $platform = 'messenger'): array
    {
        $lk = 'meta_thread_level_' . ($platform === 'instagram' ? 'instagram' : 'messenger');
        if (!preg_match('/^[A-Za-z0-9_:\-]+$/', $convId)) return [];
        $r = null; $err = null;
        $tries = ['messages.limit(30){message,from,created_time,sticker,attachments{mime_type,name,file_url,image_data{url,preview_url},video_data{url,preview_url}},shares{link,name}}',
                  'messages.limit(15){message,from,created_time,attachments{mime_type,image_data{url,preview_url},video_data{url,preview_url}}}',
                  'messages.limit(20){message,from,created_time}', 'messages.limit(8){message,from,created_time}'];
        // On repart de la formule qui a marché la dernière fois (Instagram refuse souvent la plus complète)
        $lvl = max(0, min(count($tries) - 1, (int)Config::get($lk, 0)));
        for ($i = $lvl; $i < count($tries); $i++) {
            try { $r = self::get("/$convId", ['fields' => $tries[$i]], '__page', 12); if ($i !== $lvl) Config::set($lk, (string)$i, 'social'); break; }
            catch (Throwable $e) { $err = $e; }
        }
        if ($r === null && $lvl > 0) { // la formule retenue ne marche plus : on réessaie depuis la plus complète
            try { $r = self::get("/$convId", ['fields' => $tries[0]], '__page', 12); Config::set($lk, '0', 'social'); } catch (Throwable $e) { $err = $e; }
        }
        if ($r === null) throw $err;
        $out = [];
        foreach ($r['messages']['data'] ?? [] as $m) {
            $media = [];
            foreach ($m['attachments']['data'] ?? [] as $a) {
                $mt = (string)($a['mime_type'] ?? '');
                if (!empty($a['image_data']['url'])) $media[] = ['type' => 'image', 'url' => self::mediaUrl($a['image_data']['url']), 'preview' => self::mediaUrl($a['image_data']['preview_url'] ?? $a['image_data']['url'])];
                elseif (!empty($a['video_data']['url'])) $media[] = ['type' => 'video', 'url' => self::mediaUrl($a['video_data']['url']), 'preview' => self::mediaUrl($a['video_data']['preview_url'] ?? '')];
                elseif (!empty($a['file_url'])) $media[] = ['type' => str_starts_with($mt, 'image') ? 'image' : (str_starts_with($mt, 'video') ? 'video' : 'file'), 'url' => self::mediaUrl($a['file_url']), 'preview' => str_starts_with($mt, 'image') ? self::mediaUrl($a['file_url']) : '', 'name' => mb_substr((string)($a['name'] ?? 'Fichier'), 0, 80)];
            }
            if (!empty($m['sticker'])) $media[] = ['type' => 'image', 'url' => self::mediaUrl($m['sticker']), 'preview' => self::mediaUrl($m['sticker']), 'sticker' => 1];
            foreach ($m['shares']['data'] ?? [] as $sh) if (!empty($sh['link']) && preg_match('~^https://~', (string)$sh['link'])) $media[] = ['type' => 'link', 'url' => (string)$sh['link'], 'name' => mb_substr((string)($sh['name'] ?? $sh['link']), 0, 120)];
            $media = array_values(array_filter($media, fn($x) => $x['url'] !== ''));
            $out[] = ['text' => (string)($m['message'] ?? ''), 'from' => (string)($m['from']['id'] ?? ''), 'name' => (string)($m['from']['name'] ?? $m['from']['username'] ?? ''),
                'time' => strtotime($m['created_time'] ?? 'now'), 'media' => $media];
        }
        return array_reverse($out);
    }

    /** Photos de profil des personnes qui écrivent (mises en cache 12 h) */
    public static function pics(array $uids): array
    {
        $cache = json_decode((string)Config::get('meta_pics_cache', ''), true);
        if (!is_array($cache)) $cache = [];
        $now = time(); $out = []; $dirty = false;
        foreach (array_slice(array_unique($uids), 0, 30) as $uid) {
            $uid = (string)$uid;
            if (!preg_match('/^[0-9]{3,40}$/', $uid)) continue;
            if (isset($cache[$uid]) && $cache[$uid][1] > $now - 43200) { $out[$uid] = $cache[$uid][0]; continue; }
            $pic = '';
            try { $r = self::get('/' . $uid, ['fields' => 'profile_pic']); $pic = self::mediaUrl($r['profile_pic'] ?? ''); } catch (Throwable $e) {}
            $out[$uid] = $pic; $cache[$uid] = [$pic, $now]; $dirty = true;
        }
        if ($dirty) { uasort($cache, fn($a, $b) => $b[1] <=> $a[1]); Config::set('meta_pics_cache', json_encode(array_slice($cache, 0, 300, true), JSON_UNESCAPED_SLASHES), 'social'); }
        return $out;
    }

    /** Notifications en cache : ['n' => conversations non lues, 'c' => nouveaux commentaires, 't' => date] (actualisées en arrière-plan) */
    public static function notifs(): array
    {
        if (!self::connected()) return ['n' => 0, 'c' => 0, 't' => 0];
        $c = json_decode((string)Config::get('meta_unread_cache', ''), true);
        return ['n' => (int)($c['n'] ?? 0), 'c' => (int)($c['c'] ?? 0), 't' => (int)($c['t'] ?? 0)];
    }

    /** Nombre total à traiter (messages non lus + nouveaux commentaires) */
    public static function unread(): int
    {
        $x = self::notifs();
        return $x['n'] + $x['c'];
    }

    /** Le compteur a plus de 5 minutes : la page demande au navigateur de l'actualiser (sans faire attendre l'affichage) */
    public static function unreadStale(): bool
    {
        return self::connected() && self::notifs()['t'] < time() - 300;
    }

    /** Les commentaires actuels sont considérés comme vus (ouverture de l'onglet « Publications ») */
    public static function commentsSeen(array $items): void
    {
        $seen = [];
        foreach ($items as $p) $seen[$p['net'] . ':' . $p['id']] = (int)$p['comments'];
        Config::set('meta_comments_seen', json_encode($seen), 'social');
        $c = json_decode((string)Config::get('meta_unread_cache', ''), true) ?: [];
        $c['c'] = 0;
        Config::set('meta_unread_cache', json_encode($c), 'social');
    }

    public static function refreshUnread(): int
    {
        $n = 0;
        foreach (['messenger', 'instagram'] as $p) {
            if ($p === 'instagram' && self::igId() === '') continue;
            try { foreach (self::conversations($p) as $c) if ($c['unread'] > 0) $n++; } catch (Throwable $e) {}
        }
        // Nouveaux commentaires : comparaison avec les nombres vus la dernière fois
        $newC = 0;
        try {
            $items = self::recent(12, false);
            $seen = json_decode((string)Config::get('meta_comments_seen', ''), true);
            if (!is_array($seen) || !$seen) self::commentsSeen($items); // première fois : point de départ
            else foreach ($items as $it) { $k = $it['net'] . ':' . $it['id']; $newC += max(0, (int)$it['comments'] - (int)($seen[$k] ?? 0)); }
        } catch (Throwable $e) {}
        Config::set('meta_unread_cache', json_encode(['n' => $n, 'c' => $newC, 't' => time()]), 'social');
        return $n + $newC;
    }

    /** Marque la conversation comme lue côté Facebook / Instagram */
    public static function markSeen(string $recipientId): void
    {
        if (!preg_match('/^[0-9]+$/', $recipientId)) return;
        try { self::post('/' . self::pageId() . '/messages', ['recipient' => json_encode(['id' => $recipientId]), 'sender_action' => 'mark_seen']); } catch (Throwable $e) {}
    }

    public static function sendMessage(string $recipientId, string $text): void
    {
        if (!preg_match('/^[0-9]+$/', $recipientId)) throw new RuntimeException('Destinataire inconnu');
        self::post('/' . self::pageId() . '/messages', ['recipient' => json_encode(['id' => $recipientId]), 'message' => json_encode(['text' => mb_substr($text, 0, 1900)]), 'messaging_type' => 'RESPONSE']);
    }

    // ── Réponses automatiques (notification envoyée par Meta) ────
    public static function webhook(): void
    {
        // Vérification de l'adresse par Meta
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
            if (($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals(self::verifyToken(), (string)($_GET['hub_verify_token'] ?? ''))) {
                header('Content-Type: text/plain'); echo preg_replace('/[^0-9A-Za-z_\-]/', '', (string)($_GET['hub_challenge'] ?? '')); exit;
            }
            http_response_code(403); exit;
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 500000);
        // Signature obligatoire : seule Meta (qui connaît la clé secrète de l'appli) peut appeler cette adresse
        $sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
        if (!self::appReady() || !hash_equals('sha256=' . hash_hmac('sha256', $raw, self::appSecret()), $sig)) { http_response_code(403); exit; }
        http_response_code(200); header('Content-Type: text/plain'); echo 'EVENT_RECEIVED';
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        $j = json_decode($raw, true) ?: [];
        // WhatsApp : messages rangés dans l'admin (fonctionne même si la page Facebook n'est pas reliée)
        if (($j['object'] ?? '') === 'whatsapp_business_account') {
            if (class_exists('WhatsApp') && WhatsApp::on()) foreach ($j['entry'] ?? [] as $entry) WhatsApp::handleWebhook($entry);
            exit;
        }
        if (!self::connected()) exit;
        $autoOn = Config::get('meta_auto_on', '0') === '1';
        // nouveau message ou commentaire : le compteur de l'admin sera actualisé à la prochaine page
        $c = json_decode((string)Config::get('meta_unread_cache', ''), true) ?: [];
        $c['t'] = 0; Config::set('meta_unread_cache', json_encode($c), 'social');
        $net = ($j['object'] ?? '') === 'instagram' ? 'Instagram' : 'Messenger';
        foreach ($j['entry'] ?? [] as $entry) {
            if (class_exists('Push')) self::pushEntry($entry, $net);
            if (!empty($entry['changes']) && class_exists('News') && News::importOn()) { try { News::sync(); } catch (Throwable $e) {} }
            foreach ($autoOn ? ($entry['messaging'] ?? []) : [] as $ev) {
                $from = (string)($ev['sender']['id'] ?? '');
                $text = (string)($ev['message']['text'] ?? '');
                if ($from === '' || !empty($ev['message']['is_echo']) || $from === self::pageId() || $from === self::igId()) continue;
                $reply = self::autoReply($from, $text);
                if ($reply !== '') { try { self::sendMessage($from, $reply); } catch (Throwable $e) { error_log('Meta réponse auto : ' . $e->getMessage()); } }
            }
        }
        exit;
    }

    /** Notifications aux responsables : message reçu (une alerte par personne toutes les 5 minutes au plus), nouveau commentaire */
    private static function pushEntry(array $entry, string $net): void
    {
        try {
            $seen = json_decode((string)Config::get('meta_push_seen', '{}'), true) ?: [];
            foreach ($entry['messaging'] ?? [] as $ev) {
                $from = (string)($ev['sender']['id'] ?? '');
                if ($from === '' || empty($ev['message']) || !empty($ev['message']['is_echo']) || $from === self::pageId() || $from === self::igId()) continue;
                $k = substr(hash('sha256', $net . $from), 0, 16);
                if (($seen[$k] ?? 0) > time() - 300) continue;
                $seen[$k] = time();
                $text = (string)($ev['message']['text'] ?? '');
                Push::toStaff('social', 'Nouveau message ' . $net, $text !== '' ? $text : 'Photo ou pièce jointe', '/admin/social?tab=messages', 'social-' . $k);
            }
            foreach ($entry['changes'] ?? [] as $ch) {
                $v = $ch['value'] ?? [];
                $isComment = ($v['item'] ?? '') === 'comment' && ($v['verb'] ?? '') === 'add' || ($ch['field'] ?? '') === 'comments';
                if (!$isComment) continue;
                $who = (string)($v['from']['name'] ?? $v['from']['username'] ?? '');
                if (($v['from']['id'] ?? '') === self::pageId() || ($v['from']['id'] ?? '') === self::igId()) continue;
                Push::toStaff('comments', 'Commentaire ' . ($ch['field'] === 'comments' ? 'Instagram' : 'Facebook') . ($who !== '' ? ' de ' . $who : ''), (string)($v['message'] ?? $v['text'] ?? ''), '/admin/social?tab=publications', 'comments');
            }
            $seen = array_filter($seen, fn($t) => $t > time() - 3600);
            Config::set('meta_push_seen', json_encode($seen), 'social');
        } catch (Throwable $e) {}
    }

    /** Règles : mots-clés d'abord, sinon message d'accueil (une fois par jour et par personne) */
    public static function autoReply(string $from, string $text): string
    {
        $rules = json_decode((string)Config::get('meta_auto_rules', '[]'), true) ?: [];
        $t = mb_strtolower($text);
        foreach ($rules as $r) {
            foreach (array_filter(array_map('trim', explode(',', mb_strtolower((string)($r['keys'] ?? ''))))) as $k) {
                if ($k !== '' && str_contains($t, $k)) return (string)($r['reply'] ?? '');
            }
        }
        $welcome = trim((string)Config::get('meta_auto_welcome', ''));
        if ($welcome === '') return '';
        $seen = json_decode((string)Config::get('meta_auto_seen', '{}'), true) ?: [];
        $key = substr(hash('sha256', $from), 0, 16);
        if (($seen[$key] ?? 0) > time() - 86400) return '';
        $seen[$key] = time();
        $seen = array_filter($seen, fn($v) => $v > time() - 86400);
        Config::set('meta_auto_seen', json_encode($seen), 'social');
        return $welcome;
    }

    // ── Appels à l'API ───────────────────────────────────────────
    private static function get(string $path, array $q = [], ?string $token = '__page', int $timeout = 60): array
    {
        if ($token === '__page') $token = self::pageToken();
        if ($token) { $q['access_token'] = $token; $q['appsecret_proof'] = hash_hmac('sha256', $token, self::appSecret()); }
        return self::http('GET', self::GRAPH . $path . '?' . http_build_query($q), null, $timeout);
    }

    private static function post(string $path, array $data): array
    {
        $tok = self::pageToken();
        if ($tok === '') throw new RuntimeException('Page Facebook non connectée');
        $data['access_token'] = $tok;
        $data['appsecret_proof'] = hash_hmac('sha256', $tok, self::appSecret());
        return self::http('POST', self::GRAPH . $path, http_build_query($data));
    }

    /** Envoi d'un fichier (formulaire multipart) */
    private static function postFile(string $path, array $data, string $field, string $file, string $mime): array
    {
        $tok = self::pageToken();
        if ($tok === '') throw new RuntimeException('Page Facebook non connectée');
        $data['access_token'] = $tok;
        $data['appsecret_proof'] = hash_hmac('sha256', $tok, self::appSecret());
        $data[$field] = new CURLFile($file, $mime, basename($file));
        return self::http('POST', self::GRAPH . $path, $data, 300);
    }

    /** Envoi brut d'un fichier vers les serveurs d'upload de Meta (vidéos) */
    private static function rupload(string $url, ?string $file, array $headers = []): array
    {
        if (!preg_match('~^https://rupload\.facebook\.com/~', $url)) throw new RuntimeException('Adresse d\'envoi inattendue');
        $tok = self::pageToken();
        $h = array_merge(['Authorization: OAuth ' . $tok, 'offset: 0'], $headers);
        $ch = curl_init($url);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 600, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if ($file !== null) {
            $size = filesize($file);
            $fh = fopen($file, 'rb');
            $h[] = 'file_size: ' . $size; $h[] = 'Content-Type: application/octet-stream'; $h[] = 'Content-Length: ' . $size;
            $opts[CURLOPT_UPLOAD] = true; $opts[CURLOPT_CUSTOMREQUEST] = 'POST'; $opts[CURLOPT_INFILE] = $fh; $opts[CURLOPT_INFILESIZE] = $size;
        } else {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        $opts[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if (isset($fh) && is_resource($fh)) fclose($fh);
        if ($out === false) throw new RuntimeException('Réseau : ' . $err);
        $j = json_decode((string)$out, true);
        if ($code >= 400 || isset($j['error']) || (isset($j['success']) && !$j['success'])) {
            $m = $j['error']['message'] ?? $j['debug_info']['message'] ?? ('HTTP ' . $code);
            throw new RuntimeException('Envoi du fichier refusé : ' . $m);
        }
        return is_array($j) ? $j : [];
    }

    private static function http(string $method, string $url, $body, int $timeout = 60): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($out === false) throw new RuntimeException('Réseau : ' . $err);
        $j = json_decode((string)$out, true);
        if ($code >= 400 || isset($j['error'])) throw new RuntimeException((string)($j['error']['message'] ?? ('HTTP ' . $code)));
        return is_array($j) ? $j : [];
    }

    /** Message d'erreur compréhensible */
    public static function human(string $m): string
    {
        if (stripos($m, 'permission') !== false || stripos($m, '(#10)') !== false || stripos($m, '(#200)') !== false)
            return 'Meta refuse cette action pour l\'instant (autorisation manquante dans l\'appli Meta). Détail : ' . mb_substr($m, 0, 180);
        if (stripos($m, 'session has expired') !== false || stripos($m, 'access token') !== false) return 'La connexion à Facebook a expiré : cliquez sur « Reconnecter ».';
        if (stripos($m, 'image') !== false && stripos($m, 'url') !== false) return 'Instagram n\'a pas pu récupérer l\'image (le site doit être en ligne, image en JPEG). Détail : ' . mb_substr($m, 0, 160);
        if (stripos($m, 'aspect ratio') !== false) return 'format de photo refusé par Instagram (de 4:5 en hauteur à 1,91:1 en largeur). Recadrez la photo avec « Modifier ».';
        if (stripos($m, '24 hour') !== false || stripos($m, 'outside of allowed window') !== false) return 'Plus de 24 h depuis le dernier message de cette personne : Meta interdit de lui répondre ici.';
        return mb_substr($m, 0, 200);
    }
}
