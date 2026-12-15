<?php
/**
 * ClubCMS — Messages WhatsApp reçus dans l'administration (WhatsApp Cloud API de Meta)
 * Les messages arrivent par l'adresse « meta-webhook » (même appli Meta que Facebook / Instagram),
 * sont rangés dans la base, et l'on peut y répondre pendant 24 h après le dernier message reçu.
 */
class WhatsApp
{
    public static function on(): bool { return Config::get('wa_on', '0') === '1' && self::phoneId() !== '' && self::token() !== ''; }
    public static function phoneId(): string { return preg_replace('/[^0-9]/', '', (string)Config::get('wa_phone_id', '')); }
    public static function token(): string { return Mailbox::open((string)Config::get('wa_token', '')); }
    public static function setToken(string $t): void { Config::set('wa_token', $t === '' ? '' : Mailbox::seal($t), 'whatsapp'); }

    public static function unread(): int
    {
        if (!self::on()) return 0;
        try { return (int)Database::scalar("SELECT COUNT(DISTINCT wa_id) FROM cc_wa_messages WHERE direction='in' AND read_at IS NULL"); } catch (Throwable $e) { return 0; }
    }

    /** Messages reçus par le webhook (objet « whatsapp_business_account ») */
    public static function handleWebhook(array $entry): void
    {
        foreach ($entry['changes'] ?? [] as $ch) {
            $v = $ch['value'] ?? [];
            if (($v['metadata']['phone_number_id'] ?? '') !== self::phoneId()) continue; // un autre numéro : ignoré
            $names = [];
            foreach ($v['contacts'] ?? [] as $c) $names[(string)($c['wa_id'] ?? '')] = mb_substr((string)($c['profile']['name'] ?? ''), 0, 120);
            foreach ($v['messages'] ?? [] as $m) {
                $from = preg_replace('/[^0-9]/', '', (string)($m['from'] ?? ''));
                $type = preg_replace('/[^a-z_]/', '', (string)($m['type'] ?? 'text'));
                if ($from === '') continue;
                $text = match ($type) {
                    'text' => (string)($m['text']['body'] ?? ''),
                    'image', 'video', 'document', 'audio', 'sticker' => (string)($m[$type]['caption'] ?? ($m[$type]['filename'] ?? '')),
                    'location' => trim(($m['location']['name'] ?? '') . ' ' . ($m['location']['address'] ?? '') . ' (' . ($m['location']['latitude'] ?? '') . ', ' . ($m['location']['longitude'] ?? '') . ')'),
                    'button' => (string)($m['button']['text'] ?? ''),
                    'interactive' => (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? ''),
                    'reaction' => 'a réagi : ' . (string)($m['reaction']['emoji'] ?? ''),
                    default => '',
                };
                $media = in_array($type, ['image', 'video', 'document', 'audio', 'sticker'], true) ? (string)($m[$type]['id'] ?? '') : '';
                $mime = $media ? (string)($m[$type]['mime_type'] ?? '') : '';
                try {
                    $new = Database::run("INSERT IGNORE INTO cc_wa_messages (wamid, wa_id, name, direction, type, text, media_id, media_mime, created_at) VALUES (?,?,?,'in',?,?,?,?,FROM_UNIXTIME(?))",
                        [mb_substr((string)($m['id'] ?? ''), 0, 120), $from, $names[$from] ?? '', $type, mb_substr($text, 0, 4000), $media ?: null, mb_substr($mime, 0, 80) ?: null, (int)($m['timestamp'] ?? time())]);
                    // Prévenir les responsables (email « Me prévenir » + notification sur leurs appareils) ; pas deux fois si Meta renvoie le même message
                    // (une alerte par conversation toutes les 5 minutes au plus : pas une par message d'une même discussion)
                    $recent = $new ? (int)Database::scalar("SELECT COUNT(*) FROM cc_wa_messages WHERE wa_id=? AND direction='in' AND created_at > NOW() - INTERVAL 5 MINUTE", [$from]) : 0;
                    if ($new && $recent <= 1 && class_exists('Notify')) Notify::mail('admin_whatsapp', ['name' => (string)($names[$from] ?? '') ?: '+' . $from, 'phone' => '+' . $from,
                        'message' => $text !== '' ? $text : ['image' => 'Photo', 'video' => 'Vidéo', 'audio' => 'Message vocal', 'document' => 'Document', 'sticker' => 'Autocollant'][$type] ?? 'Message'], '/admin/whatsapp');
                } catch (Throwable $e) { error_log('WhatsApp : ' . $e->getMessage()); }
            }
            foreach ($v['statuses'] ?? [] as $s) {
                try { Database::run("UPDATE cc_wa_messages SET status=? WHERE wamid=? AND direction='out'", [preg_replace('/[^a-z]/', '', (string)($s['status'] ?? '')), (string)($s['id'] ?? '')]); } catch (Throwable $e) {}
            }
        }
    }

    /** Conversations : dernier message, non lus, possibilité de répondre (fenêtre de 24 h) */
    public static function conversations(): array
    {
        return Database::all("SELECT m.wa_id, MAX(m.created_at) last_at,
              (SELECT name FROM cc_wa_messages x WHERE x.wa_id=m.wa_id AND x.name<>'' ORDER BY x.id DESC LIMIT 1) name,
              (SELECT text FROM cc_wa_messages x WHERE x.wa_id=m.wa_id ORDER BY x.id DESC LIMIT 1) last_text,
              (SELECT type FROM cc_wa_messages x WHERE x.wa_id=m.wa_id ORDER BY x.id DESC LIMIT 1) last_type,
              SUM(m.direction='in' AND m.read_at IS NULL) unread,
              MAX(CASE WHEN m.direction='in' THEN m.created_at END) last_in
            FROM cc_wa_messages m GROUP BY m.wa_id ORDER BY last_at DESC LIMIT 100");
    }

    public static function canReply(string $waId): bool
    {
        $last = Database::scalar("SELECT MAX(created_at) FROM cc_wa_messages WHERE wa_id=? AND direction='in'", [$waId]);
        return $last && strtotime((string)$last) > time() - 86400;
    }

    public static function send(string $waId, string $text): void
    {
        if (!self::canReply($waId)) throw new RuntimeException('Plus de 24 h depuis le dernier message de cette personne : WhatsApp interdit de lui écrire depuis le site (elle doit vous réécrire).');
        $r = self::api('POST', '/' . self::phoneId() . '/messages', ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $waId, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => $text]]);
        Database::run("INSERT INTO cc_wa_messages (wamid, wa_id, name, direction, type, text, status, created_at, read_at) VALUES (?,?,'','out','text',?,'sent',NOW(),NOW())",
            [mb_substr((string)($r['messages'][0]['id'] ?? ('local' . bin2hex(random_bytes(6)))), 0, 120), $waId, mb_substr($text, 0, 4000)]);
    }

    /** Conversation ouverte : messages marqués lus (aussi côté WhatsApp : coches bleues) */
    public static function markRead(string $waId): void
    {
        $last = Database::one("SELECT wamid FROM cc_wa_messages WHERE wa_id=? AND direction='in' AND read_at IS NULL ORDER BY id DESC LIMIT 1", [$waId]);
        Database::run("UPDATE cc_wa_messages SET read_at=NOW() WHERE wa_id=? AND direction='in' AND read_at IS NULL", [$waId]);
        if ($last) { try { self::api('POST', '/' . self::phoneId() . '/messages', ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $last['wamid']]); } catch (Throwable $e) {} }
    }

    /** Fichier reçu (photo, document…) : téléchargé une fois depuis Meta puis gardé dans un dossier fermé au public */
    public static function mediaFile(array $msg): ?array
    {
        $dir = CC_ROOT . '/uploads/whatsapp';
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); @file_put_contents($dir . '/.htaccess', Security::DENY_HTACCESS); @file_put_contents($dir . '/index.html', ''); }
        if (!empty($msg['media_file']) && preg_match('/^wa_[a-f0-9]{32}$/', $msg['media_file']) && is_file($dir . '/' . $msg['media_file'])) return ['path' => $dir . '/' . $msg['media_file'], 'mime' => (string)$msg['media_mime']];
        if (empty($msg['media_id']) || !preg_match('/^[0-9]{3,40}$/', $msg['media_id'])) return null;
        $info = self::api('GET', '/' . $msg['media_id'], []);
        $url = (string)($info['url'] ?? '');
        if (!preg_match('~^https://[a-z0-9.\-]+\.(fbsbx\.com|whatsapp\.net|facebook\.com|fbcdn\.net)/~i', $url)) throw new RuntimeException('Adresse du fichier inattendue.');
        if ((int)($info['file_size'] ?? 0) > 64 * 1048576) throw new RuntimeException('Fichier trop lourd.');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::token()], CURLOPT_SSL_VERIFYPEER => true, CURLOPT_MAXFILESIZE => 64 * 1048576]);
        $data = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($data === false || $code >= 400) throw new RuntimeException('Téléchargement impossible.');
        $name = 'wa_' . bin2hex(random_bytes(16));
        file_put_contents($dir . '/' . $name, $data);
        Database::run("UPDATE cc_wa_messages SET media_file=? WHERE id=?", [$name, (int)$msg['id']]);
        return ['path' => $dir . '/' . $name, 'mime' => (string)($info['mime_type'] ?? $msg['media_mime'])];
    }

    /** Vérifie le numéro et le jeton : renvoie le numéro affiché */
    public static function check(): string
    {
        $r = self::api('GET', '/' . self::phoneId(), ['fields' => 'display_phone_number,verified_name']);
        return trim(($r['verified_name'] ?? '') . ' ' . ($r['display_phone_number'] ?? ''));
    }

    private static function api(string $method, string $path, array $data): array
    {
        $tok = self::token();
        if ($tok === '') throw new RuntimeException('WhatsApp n\'est pas configuré.');
        $url = Meta::GRAPH . $path . ($method === 'GET' && $data ? '?' . http_build_query($data) : '');
        $ch = curl_init($url);
        $h = ['Authorization: Bearer ' . $tok, 'Accept: application/json'];
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CUSTOMREQUEST => $method];
        if ($method !== 'GET') { $opts[CURLOPT_POSTFIELDS] = json_encode($data, JSON_UNESCAPED_UNICODE); $h[] = 'Content-Type: application/json'; }
        $opts[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($out === false) throw new RuntimeException('Réseau : ' . $err);
        $j = json_decode((string)$out, true);
        if ($code >= 400 || isset($j['error'])) throw new RuntimeException(Meta::human((string)($j['error']['message'] ?? ('HTTP ' . $code))));
        return is_array($j) ? $j : [];
    }
}
