<?php
/**
 * ClubCMS — Boîte mail du club dans l'administration
 * Lecture (IMAP) et envoi (SMTP) en PHP pur : aucune extension particulière n'est nécessaire.
 * Les mots de passe sont chiffrés (AES-256-GCM) dans la base.
 */
class Mailbox
{
    public const PRESETS = [
        'gmail'   => ['label' => 'Gmail', 'imap_host' => 'imap.gmail.com', 'imap_port' => 993, 'imap_sec' => 'ssl', 'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 465, 'smtp_sec' => 'ssl'],
        'outlook' => ['label' => 'Outlook / Hotmail', 'imap_host' => 'outlook.office365.com', 'imap_port' => 993, 'imap_sec' => 'ssl', 'smtp_host' => 'smtp.office365.com', 'smtp_port' => 587, 'smtp_sec' => 'tls'],
        'ovh'     => ['label' => 'OVH', 'imap_host' => 'ssl0.ovh.net', 'imap_port' => 993, 'imap_sec' => 'ssl', 'smtp_host' => 'ssl0.ovh.net', 'smtp_port' => 465, 'smtp_sec' => 'ssl'],
        'infomaniak' => ['label' => 'Infomaniak', 'imap_host' => 'mail.infomaniak.com', 'imap_port' => 993, 'imap_sec' => 'ssl', 'smtp_host' => 'mail.infomaniak.com', 'smtp_port' => 465, 'smtp_sec' => 'ssl'],
        'autre'   => ['label' => 'Mon hébergeur (adresse du site)', 'imap_host' => '', 'imap_port' => 993, 'imap_sec' => 'ssl', 'smtp_host' => '', 'smtp_port' => 465, 'smtp_sec' => 'ssl'],
    ];
    public const MAX_MESSAGE = 30 * 1048576; // 30 Mo par message lu

    // ── Comptes ─────────────────────────────────────────────────
    public static function accounts(): array
    {
        $a = json_decode((string)Config::get('mailbox_accounts', '[]'), true);
        return is_array($a) ? array_values(array_filter($a, 'is_array')) : [];
    }

    public static function account(string $id): ?array
    {
        foreach (self::accounts() as $a) if (($a['id'] ?? '') === $id) return $a;
        return null;
    }

    public static function saveAccounts(array $list): void
    {
        Config::set('mailbox_accounts', json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'mailbox');
    }

    /** Contrôle d'un serveur de messagerie : nom d'hôte valide, port de messagerie, adresse publique (pas un serveur interne) */
    public static function checkServer(string $host, int $port, bool $smtp): string
    {
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $host)) return 'Nom de serveur invalide.';
        $ports = $smtp ? [465, 587, 25, 2525] : [993, 143];
        if (!in_array($port, $ports, true)) return 'Port non autorisé (' . implode(', ', $ports) . ').';
        $ips = @gethostbynamel($host) ?: [];
        if (!$ips) return 'Serveur introuvable.';
        foreach ($ips as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return 'Ce serveur est une adresse interne : refusé.';
        return '';
    }

    private static function key(): string
    {
        return hash('sha256', 'clubcms-mail|' . (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . (defined('DB_USER') ? DB_USER : ''), true);
    }
    public static function seal(string $plain): string
    {
        $iv = random_bytes(12); $tag = '';
        $c = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'v1:' . base64_encode($iv . $tag . $c);
    }
    public static function open(string $sealed): string
    {
        if (!str_starts_with($sealed, 'v1:')) return '';
        $raw = base64_decode(substr($sealed, 3), true);
        if ($raw === false || strlen($raw) < 29) return '';
        $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $p === false ? '' : $p;
    }

    /**
     * Messagerie hébergée sur le même serveur que le site (ex. Plesk) : certains serveurs ne peuvent pas
     * se joindre eux-mêmes par leur adresse publique. On passe alors par l'intérieur (127.0.0.1),
     * en vérifiant toujours le certificat au nom du vrai serveur. Réservé au domaine du site.
     */
    public static function isOwnServer(string $host): bool
    {
        $site = preg_replace('/^www\./', '', strtolower((string)parse_url(class_exists('Seo') ? Seo::origin() : '', PHP_URL_HOST)));
        $host = strtolower($host);
        if ($site !== '' && ($host === $site || $host === 'mail.' . $site)) return true;
        $me = (string)($_SERVER['SERVER_ADDR'] ?? '');
        return $me !== '' && in_array($me, @gethostbynamel($host) ?: [], true);
    }
    /** Adresse à composer pour ce compte : '' = normale, '127.0.0.1' = passage par l'intérieur du serveur */
    public static function via(array $acc, string $kind): string
    {
        $v = $acc[$kind . '_local'] ?? '';
        if ($v === true || $v === 1 || $v === '1') $v = '127.0.0.1'; // ancien enregistrement
        if (!is_string($v) || $v === '' || !self::isOwnServer((string)$acc[$kind . '_host'])) return '';
        return in_array($v, self::localTargets(), true) ? $v : '';
    }
    /**
     * Nom attendu sur le certificat quand on passe par son propre serveur et que la messagerie y présente
     * le certificat de l'hébergeur (ex. plesk01-eu-lim1.iglao.net). Le certificat reste vérifié (autorité reconnue).
     */
    public static function peer(array $acc, string $kind): string
    {
        $p = strtolower((string)($acc[$kind . '_peer'] ?? ''));
        if ($p === '*') return self::via($acc, $kind) === '127.0.0.1' ? '*' : '';
        return (self::via($acc, $kind) !== '' && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $p)) ? $p : '';
    }

    /** Adresses « internes » autorisées pour joindre sa propre messagerie : 127.0.0.1 et l'IP du serveur */
    public static function localTargets(): array
    {
        $t = ['127.0.0.1'];
        $me = (string)($_SERVER['SERVER_ADDR'] ?? '');
        if ($me !== '' && filter_var($me, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $me !== '127.0.0.1') $t[] = $me;
        $saved = (string)(Config::get('mail_server_ip', '') ?? '');
        if ($saved !== '' && filter_var($saved, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !in_array($saved, $t, true)) $t[] = $saved; // retenue lors d'une visite (les tâches planifiées n'ont pas SERVER_ADDR)
        return $t;
    }

    /**
     * Contexte de chiffrement. Le certificat est toujours vérifié, sauf pour une connexion à 127.0.0.1
     * (la messagerie du même serveur) quand son certificat n'est pas reconnu : rien ne sort alors de la machine.
     */
    public static function sslContext(string $host, string $via, string $peer)
    {
        if ($via === '127.0.0.1' && $peer === '*') return stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        return stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => ($via !== '' && $peer !== '' && $peer !== '*') ? $peer : $host]]);
    }

    /** Dernière erreur de chiffrement (OpenSSL), pour un message compréhensible */
    public static function sslError(): string
    {
        $e = ''; while (($m = openssl_error_string()) !== false) $e = $m;
        $l = error_get_last()['message'] ?? '';
        if (preg_match('/certificate verify failed[^)]*|self[- ]signed[^)]*|certificate has expired|unable to get local issuer certificate/i', $e . ' ' . $l, $mm)) {
            $t = strtolower($mm[0]);
            if (str_contains($t, 'self')) return 'certificat « fait maison » (auto-signé), non reconnu';
            if (str_contains($t, 'expired')) return 'certificat expiré';
            if (str_contains($t, 'local issuer')) return 'certificat incomplet (chaîne de l\'autorité manquante)';
            return 'certificat refusé (' . $mm[0] . ')';
        }
        return '';
    }

    /** Raison claire d'un échec de connexion : port fermé, ou port ouvert mais certificat au nom d'un autre serveur */
    public static function whyFailed(string $host, int $port, string $sec, string $via, string $what, string $msg, string $peer = ''): string
    {
        $why = self::sslError();
        if ($peer !== '') return 'Connexion au serveur de ' . $what . ' impossible (' . ($via ?: $host) . ':' . $port . ($peer !== '*' ? ', certificat ' . $peer : '') . ') ' . ($why ?: $msg);
        $base = 'Connexion au serveur de ' . $what . ' impossible (' . $host . ':' . $port . ')';
        if ($sec !== 'ssl') return $base . ' ' . $msg;
        $t = @stream_socket_client('tcp://' . ($via !== '' ? $via : $host) . ':' . $port, $e, $m, 5);
        if (!$t) return $base . ' ' . $msg;
        fclose($t); // le port répond : c'est le certificat qui ne correspond pas
        $names = self::diagnoseCertNames($host, $port);
        if ($why !== '' && !$names) return 'Certificat : le serveur ' . $host . ' répond, mais ' . $why . '.';
        return 'Certificat : le serveur ' . $host . ' répond, mais son certificat de sécurité est au nom de ' . ($names ? implode(', ', $names) : 'un autre serveur') . ($why !== '' ? ' (' . $why . ')' : '')
            . ($names ? '. Mettez « ' . $names[0] . ' » comme serveur de réception et d\'envoi.' : '.');
    }

    /** Noms inscrits sur le certificat présenté par le serveur (lecture seule), pour proposer le bon nom de serveur */
    public static function diagnoseCertNames(string $host, int $port): array
    {
        $names = [];
        $ips = array_merge(@gethostbynamel($host) ?: [], self::localTargets());
        foreach (array_unique($ips) as $ip) {
            $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
            $e = 0; $m = '';
            $c = @stream_socket_client(($port === 993 || $port === 465 ? 'ssl://' : 'tcp://') . $ip . ':' . $port, $e, $m, 4, STREAM_CLIENT_CONNECT, $ctx);
            if (!$c) continue;
            $pc = stream_context_get_params($c)['options']['ssl']['peer_certificate'] ?? null; fclose($c);
            $inf = $pc ? openssl_x509_parse($pc) : [];
            foreach (array_merge([(string)($inf['subject']['CN'] ?? '')], explode(',', str_replace('DNS:', '', (string)($inf['extensions']['subjectAltName'] ?? '')))) as $n) {
                $n = strtolower(trim($n));
                if ($n !== '' && $n !== strtolower($host) && !str_contains($n, '*') && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $n)) $names[$n] = true;
            }
            if ($names) break;
        }
        return array_slice(array_keys($names), 0, 3);
    }

    /** Cloudflare (proxy orange) : laisse passer le web mais pas la messagerie */
    public static function isCloudflare(string $ip): bool
    {
        foreach (['173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22','141.101.64.0/18','108.162.192.0/18','190.93.240.0/20','188.114.96.0/20','197.234.240.0/22','198.41.128.0/17','162.158.0.0/15','104.16.0.0/13','104.24.0.0/14','172.64.0.0/13','131.0.72.0/22'] as $r) {
            [$net, $bits] = explode('/', $r); $m = -1 << (32 - (int)$bits);
            if ((ip2long($ip) & $m) === (ip2long($net) & $m)) return true;
        }
        return false;
    }

    /**
     * Diagnostic de connexion à la messagerie : résolution du nom, ouverture des ports, certificat.
     * Uniquement vers le serveur indiqué et vers le serveur du site lui-même, ports de messagerie seulement.
     */
    public static function diagnose(string $host): array
    {
        $out = ['host' => $host, 'ips' => [], 'cloudflare' => false, 'server' => (string)($_SERVER['SERVER_ADDR'] ?? ''), 'rows' => [], 'php' => function_exists('stream_socket_client')];
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $host)) { $out['error'] = 'Nom de serveur invalide.'; return $out; }
        $out['ips'] = @gethostbynamel($host) ?: [];
        foreach ($out['ips'] as $ip) if (self::isCloudflare($ip)) $out['cloudflare'] = true;
        $public = array_values(array_filter($out['ips'], fn($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)));
        $targets = [];
        foreach ($public as $ip) $targets[$ip] = 'adresse de ' . $host;
        if (self::isOwnServer($host)) foreach (self::localTargets() as $ip) $targets[$ip] = $targets[$ip] ?? ($ip === '127.0.0.1' ? 'intérieur du serveur' : 'IP du serveur du site');
        $ports = [993 => 'ssl', 143 => 'tls', 465 => 'ssl', 587 => 'tls', 25 => 'tls'];
        @set_time_limit(120);
        foreach ($targets as $ip => $what) foreach ($ports as $port => $sec) {
            $t0 = microtime(true); $e = 0; $m = '';
            $s = @stream_socket_client('tcp://' . $ip . ':' . $port, $e, $m, 4);
            $row = ['ip' => $ip, 'what' => $what, 'port' => $port, 'open' => (bool)$s, 'ms' => (int)((microtime(true) - $t0) * 1000), 'err' => $s ? '' : trim($m), 'cert' => ''];
            if ($s) fclose($s);
            if ($s && $sec === 'ssl') { // certificat présenté (lecture seule)
                $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
                $c = @stream_socket_client('ssl://' . $ip . ':' . $port, $e, $m, 6, STREAM_CLIENT_CONNECT, $ctx);
                if ($c) { $row['cert'] = 'valide pour ' . $host; fclose($c); }
                else {
                    $ctx2 = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
                    $c2 = @stream_socket_client('ssl://' . $ip . ':' . $port, $e, $m, 6, STREAM_CLIENT_CONNECT, $ctx2);
                    $names = '';
                    if ($c2) { $pc = stream_context_get_params($c2)['options']['ssl']['peer_certificate'] ?? null; $inf = $pc ? openssl_x509_parse($pc) : [];
                        $names = trim(($inf['subject']['CN'] ?? '') . ' ' . str_replace('DNS:', '', (string)($inf['extensions']['subjectAltName'] ?? ''))); fclose($c2); }
                    $first = strtolower(trim(explode(' ', $names)[0] ?? ''));
                    $why = '';
                    if ($first !== '') {
                        @openssl_error_string();
                        $c3 = @stream_socket_client('ssl://' . $ip . ':' . $port, $e, $m, 6, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $first, 'SNI_enabled' => true]]));
                        if ($c3) { fclose($c3); $why = 'mais valide pour ' . $first; } else $why = self::sslError() ?: 'non reconnu même pour ' . $first;
                    }
                    $row['cert'] = 'NON valide pour ' . $host . ($names !== '' ? ' (certificat au nom de : ' . mb_substr($names, 0, 120) . ')' : '') . ($why !== '' ? ' : ' . $why : '');
                    $row['cert_names'] = $names;
                }
            }
            $out['rows'][] = $row;
        }
        return $out;
    }

    public static function imap(array $acc): MailImap
    {
        $c = new MailImap();
        $c->connect((string)$acc['imap_host'], (int)$acc['imap_port'], (string)$acc['imap_sec'], self::via($acc, 'imap'), self::peer($acc, 'imap'));
        $c->login((string)$acc['user'], self::open((string)($acc['pass'] ?? '')));
        return $c;
    }

    // ── Notifications : nombre de messages non lus (en cache, actualisé en arrière-plan) ──
    public static function unread(): int
    {
        $c = json_decode((string)Config::get('mailbox_unread', ''), true);
        return (int)($c['n'] ?? 0);
    }
    public static function unreadStale(): bool
    {
        if (!self::accounts()) return false;
        $c = json_decode((string)Config::get('mailbox_unread', ''), true);
        return (int)($c['t'] ?? 0) < time() - 300;
    }
    public static function refreshUnread(): int
    {
        Config::set('mailbox_unread', json_encode(['n' => self::unread(), 't' => time()]), 'mailbox'); // une seule actualisation à la fois
        $n = 0;
        foreach (self::accounts() as $a) {
            try { $c = self::imap($a); $n += $c->unseen('INBOX'); self::pushNew($c, $a); $c->logout(); } catch (Throwable $e) { error_log('Boîte mail ' . ($a['email'] ?? '') . ' : ' . $e->getMessage()); }
        }
        Config::set('mailbox_unread', json_encode(['n' => $n, 't' => time()]), 'mailbox');
        return $n;
    }

    /**
     * Notification sur les appareils des responsables pour chaque nouvel email reçu (non lu, arrivé depuis le dernier passage).
     * Appelé à l'actualisation du compteur (toutes les 5 min quand l'administration est ouverte) et par les tâches automatiques.
     */
    public static function pushNew(MailImap $c, array $acc): int
    {
        if (!class_exists('Push') || !Push::available() || (class_exists('Notify') && !Notify::on('admin_mailbox'))) return 0;
        $id = (string)($acc['id'] ?? $acc['email']);
        $last = json_decode((string)Config::get('mailbox_push_last', ''), true) ?: [];
        $c->select('INBOX', true);
        $uids = [];
        foreach ($c->cmd('UID SEARCH UNSEEN') as $l) if (stripos($l, '* SEARCH') === 0) foreach (preg_split('/\s+/', trim(substr($l, 8))) as $u) if (ctype_digit($u)) $uids[] = (int)$u;
        $max = $uids ? max($uids) : 0;
        if (!isset($last[$id])) { $last[$id] = $max; Config::set('mailbox_push_last', json_encode($last), 'mailbox'); return 0; } // premier passage : on part d'ici
        $new = array_values(array_filter($uids, fn($u) => $u > (int)$last[$id]));
        if (!$new) return 0;
        $last[$id] = max($max, (int)$last[$id]);
        Config::set('mailbox_push_last', json_encode($last), 'mailbox');
        rsort($new);
        // Les messages du formulaire de contact (envoyés par le site lui-même) ont déjà leur alerte
        $heads = array_values(array_filter($c->headers(array_slice($new, 0, 6)), fn($h) => strtolower((string)($h['from']['email'] ?? '')) !== strtolower((string)$acc['email'])));
        if (!$heads) return 0;
        if (count($new) > 3) {
            Push::toStaff('contact', count($new) . ' nouveaux emails', 'Dernier : ' . ($heads[0]['from']['name'] ?: $heads[0]['from']['email']) . ' — ' . ($heads[0]['subject'] ?: '(sans objet)'), '/admin/contact?tab=mail', 'mailbox');
        } else {
            foreach ($heads as $h) Push::toStaff('contact', 'Email de ' . ($h['from']['name'] ?: $h['from']['email']), $h['subject'] ?: '(sans objet)', '/admin/contact?tab=mail', 'mail-' . $h['uid']);
        }
        return count($heads);
    }

    // ── Envoi (SMTP) ────────────────────────────────────────────
    /**
     * $to / $cc : listes d'adresses ; $files : [['name','type','data']] ; $reply : ['message_id','references']
     * Renvoie le message brut (pour le ranger dans « Envoyés »).
     */
    public static function send(array $acc, array $to, array $cc, string $subject, string $html, array $files = [], array $reply = [], bool $build = false): string
    {
        $clean = function (array $l): array {
            $out = [];
            foreach ($l as $e) { $e = trim((string)$e); if ($e === '') continue; if (!filter_var($e, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Adresse invalide : ' . $e); $out[] = $e; }
            return array_values(array_unique($out));
        };
        $to = $clean($to); $cc = $clean($cc);
        if (!$to) throw new RuntimeException('Indiquez au moins un destinataire.');
        if (count($to) + count($cc) > 50) throw new RuntimeException('50 destinataires maximum.');
        $from = (string)$acc['email']; $name = (string)($acc['name'] ?? '');
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject));
        $enc = fn(string $s) => preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
        $domain = substr(strrchr($from, '@'), 1) ?: 'localhost';
        $mid = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        $h = 'From: ' . ($name !== '' ? $enc(str_replace(['"', "\r", "\n"], '', $name)) . ' ' : '') . "<$from>\r\n";
        $h .= 'To: ' . implode(', ', $to) . "\r\n";
        if ($cc) $h .= 'Cc: ' . implode(', ', $cc) . "\r\n";
        if (!empty($reply['reply_to']) && filter_var($reply['reply_to'], FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $reply['reply_to'])) {
            $rn = trim(str_replace(['"', "\r", "\n"], '', (string)($reply['reply_name'] ?? '')));
            $h .= 'Reply-To: ' . ($rn !== '' ? $enc($rn) . ' ' : '') . '<' . $reply['reply_to'] . ">\r\n";
        }
        $h .= 'Subject: ' . $enc($subject) . "\r\n";
        // Envoi en nombre (newsletter) : lien de désabonnement reconnu par les messageries
        if (!empty($reply['list_unsubscribe']) && preg_match('~^https?://[^\s<>"]{3,900}$~', (string)$reply['list_unsubscribe'])) {
            $h .= 'List-Unsubscribe: <' . $reply['list_unsubscribe'] . ">, <mailto:$from?subject=unsubscribe>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nPrecedence: bulk\r\n";
        }
        $h .= 'Date: ' . date('r') . "\r\nMessage-ID: $mid\r\nMIME-Version: 1.0\r\n";
        if (!empty($reply['message_id']) && preg_match('/^<[^<>\s]{3,250}>$/', $reply['message_id'])) {
            $h .= 'In-Reply-To: ' . $reply['message_id'] . "\r\n";
            $refs = trim(preg_replace('/\s+/', ' ', preg_replace('/[^<>@\w.\-+=$\s]/', '', (string)($reply['references'] ?? ''))) . ' ' . $reply['message_id']);
            $h .= 'References: ' . substr($refs, -900) . "\r\n";
        }
        $text = trim(html_entity_decode(strip_tags(preg_replace(['~<br\s*/?>~i', '~</(p|div|tr|h\d|li)>~i'], "\n", $html)), ENT_QUOTES, 'UTF-8'));
        $alt = '=_a' . bin2hex(random_bytes(8));
        $altPart = "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n"
            . "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n"
            . "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n--$alt--\r\n";
        if ($files) {
            $mix = '=_m' . bin2hex(random_bytes(8));
            $body = "Content-Type: multipart/mixed; boundary=\"$mix\"\r\n\r\n--$mix\r\n" . $altPart;
            foreach ($files as $f) {
                $fn = str_replace(['"', "\r", "\n", '\\'], '', (string)$f['name']);
                $type = preg_match('~^[\w.+\-]+/[\w.+\-]+$~', (string)$f['type']) ? $f['type'] : 'application/octet-stream';
                $body .= "--$mix\r\nContent-Type: $type; name=\"" . $enc($fn) . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $enc($fn) . "\"\r\n\r\n" . chunk_split(base64_encode($f['data'])) . "\r\n";
            }
            $body .= "--$mix--\r\n";
        } else $body = $altPart;
        $raw = $h . $body;
        if ($build) return $raw; // message construit seulement (copie dans « Envoyés » d'un email parti par un autre chemin)
        $s = new MailSmtp();
        $s->send((string)$acc['smtp_host'], (int)$acc['smtp_port'], (string)$acc['smtp_sec'], (string)$acc['user'], self::open((string)($acc['pass'] ?? '')), $from, array_merge($to, $cc), $raw, self::via($acc, 'smtp'), self::peer($acc, 'smtp'));
        return $raw;
    }

    // ── Copie des emails automatiques dans « Envoyés » ──────────
    private static array $sentCopies = [];
    private static bool $sentHook = false;

    /** Met une copie de l'email dans le dossier « Envoyés » de la boîte, après l'affichage de la page (le visiteur n'attend pas) */
    public static function keepCopy(array $acc, string $raw): void
    {
        if (str_contains((string)$acc['smtp_host'], 'gmail.com')) return; // Gmail le fait déjà tout seul
        self::$sentCopies[] = [$acc, $raw];
        if (self::$sentHook) return;
        self::$sentHook = true;
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            $byAcc = [];
            foreach (self::$sentCopies as [$a, $r]) $byAcc[$a['id'] ?? $a['email']][] = [$a, $r];
            foreach ($byAcc as $list) {
                try {
                    $c = self::imap($list[0][0]);
                    $sent = array_values(array_filter($c->folders(), fn($f) => $f['role'] === 'sent'))[0]['name'] ?? null;
                    if ($sent) foreach ($list as [$a, $r]) $c->append($sent, $r);
                    $c->logout();
                } catch (Throwable $e) { error_log('Copie dans Envoyés : ' . $e->getMessage()); }
            }
            self::$sentCopies = [];
        });
    }

    // ── Analyse d'un message (MIME) ─────────────────────────────
    public static function decodeHeader(string $v): string
    {
        $v = trim($v);
        if ($v === '') return '';
        if (str_contains($v, '=?')) {
            $d = @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if ($d !== false && $d !== '') $v = $d;
        }
        return self::utf8($v, '');
    }

    public static function utf8(string $s, string $charset): string
    {
        $charset = strtolower(trim($charset, " \"'"));
        if ($charset === '' || $charset === 'utf-8' || $charset === 'utf8' || $charset === 'us-ascii') return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        if (in_array($charset, ['iso-8859-1', 'latin1', 'windows-1252', 'cp1252'], true)) return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        $r = @mb_convert_encoding($s, 'UTF-8', $charset);
        if ($r === false || $r === '') $r = @iconv($charset, 'UTF-8//IGNORE', $s);
        return $r === false ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252') : $r;
    }

    /** Découpe en-têtes / corps ; renvoie [en-têtes (clé en minuscules => valeur brute), corps] */
    public static function split(string $raw): array
    {
        $p = preg_split("/\r?\n\r?\n/", $raw, 2);
        $head = $p[0] ?? ''; $body = $p[1] ?? '';
        $head = preg_replace("/\r?\n[ \t]+/", ' ', $head);
        $h = [];
        foreach (preg_split("/\r?\n/", $head) as $l) {
            if (!str_contains($l, ':')) continue;
            [$k, $v] = explode(':', $l, 2);
            $k = strtolower(trim($k));
            if (!isset($h[$k])) $h[$k] = trim($v);
        }
        return [$h, $body];
    }

    /** Paramètres d'un en-tête (Content-Type, Content-Disposition), y compris les noms de fichiers encodés (RFC 2231) */
    public static function params(string $v): array
    {
        $parts = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $v);
        $out = ['_' => strtolower(trim(array_shift($parts)))];
        $cont = [];
        foreach ($parts as $p) {
            if (!str_contains($p, '=')) continue;
            [$k, $val] = explode('=', $p, 2);
            $k = strtolower(trim($k)); $val = trim($val, " \t\"");
            if (preg_match('/^(\w+)\*(\d+)?\*?$/', $k, $m)) { $cont[$m[1]][(int)($m[2] ?? 0)] = [$val, str_ends_with($k, '*')]; continue; }
            $out[$k] = $val;
        }
        foreach ($cont as $k => $chunks) {
            ksort($chunks); $s = ''; $cs = 'utf-8';
            foreach ($chunks as $i => [$val, $encoded]) {
                if ($encoded && $i === array_key_first($chunks) && preg_match("/^([^']*)'[^']*'(.*)$/", $val, $m)) { $cs = $m[1] ?: 'utf-8'; $val = $m[2]; }
                $s .= $encoded ? rawurldecode($val) : $val;
            }
            $out[$k] = self::utf8($s, $cs);
        }
        foreach (['name', 'filename'] as $k) if (isset($out[$k])) $out[$k] = self::decodeHeader($out[$k]);
        return $out;
    }

    public static function decodeBody(string $body, string $enc): string
    {
        $enc = strtolower(trim($enc));
        if ($enc === 'base64') return (string)base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
        if ($enc === 'quoted-printable') return quoted_printable_decode($body);
        return $body;
    }

    /** Message complet : ['headers','text','html','attachments' => [[name,type,size,cid,inline,data]]] */
    public static function parse(string $raw): array
    {
        $msg = ['text' => '', 'html' => '', 'attachments' => []];
        [$h] = self::split($raw);
        $msg['headers'] = $h;
        self::walk($raw, $msg, 0);
        return $msg;
    }

    private static function walk(string $raw, array &$msg, int $depth): void
    {
        if ($depth > 12) return;
        [$h, $body] = self::split($raw);
        $ct = self::params($h['content-type'] ?? 'text/plain; charset=us-ascii');
        $type = $ct['_'] ?: 'text/plain';
        $disp = self::params($h['content-disposition'] ?? '');
        if (str_starts_with($type, 'multipart/') && !empty($ct['boundary'])) {
            $b = preg_quote($ct['boundary'], '/');
            $chunks = preg_split("/\r?\n?--$b(?:--)?[ \t]*\r?\n?/", $body);
            array_shift($chunks); // préambule
            foreach ($chunks as $c) if (trim($c) !== '') self::walk($c, $msg, $depth + 1);
            return;
        }
        $data = self::decodeBody($body, $h['content-transfer-encoding'] ?? '');
        $name = $disp['filename'] ?? ($ct['name'] ?? '');
        $isAtt = ($disp['_'] ?? '') === 'attachment' || ($name !== '' && !in_array($type, ['text/plain', 'text/html'], true)) || $type === 'message/rfc822';
        if (!$isAtt && $type === 'text/html' && $msg['html'] === '') { $msg['html'] = self::utf8($data, $ct['charset'] ?? ''); return; }
        if (!$isAtt && $type === 'text/plain' && $msg['text'] === '') { $msg['text'] = self::utf8($data, $ct['charset'] ?? ''); return; }
        if (!$isAtt && !str_starts_with($type, 'image/')) return;
        $cid = trim((string)($h['content-id'] ?? ''), '<> ');
        $msg['attachments'][] = ['name' => $name !== '' ? $name : ($type === 'message/rfc822' ? 'message.eml' : 'piece-jointe'), 'type' => $type, 'size' => strlen($data), 'cid' => $cid,
            'inline' => $cid !== '' && ($disp['_'] ?? '') !== 'attachment', 'data' => $data];
    }

    /** Adresse(s) lisibles d'un en-tête From/To : [['name','email']] */
    public static function addresses(string $v): array
    {
        $v = self::decodeHeader($v); $out = [];
        foreach (preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $v) as $p) {
            $p = trim($p); if ($p === '') continue;
            if (preg_match('/^(.*)<([^>]+)>\s*$/', $p, $m)) $out[] = ['name' => trim($m[1], " \t\""), 'email' => trim($m[2])];
            else $out[] = ['name' => '', 'email' => trim($p, " \t<>\"")];
        }
        return $out;
    }

    /**
     * HTML d'un email rendu sans danger : scripts, formulaires, objets et événements retirés,
     * images jointes (cid:) intégrées, liens ouverts dans un nouvel onglet. Affiché ensuite dans un cadre isolé (sandbox).
     */
    public static function safeHtml(string $html, array $attachments, bool $remoteImages): string
    {
        if (trim($html) === '') return '';
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_COMPACT);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $x = new DOMXPath($doc);
        foreach ($x->query('//script|//iframe|//frame|//frameset|//object|//embed|//applet|//form|//input|//button|//textarea|//select|//meta|//link|//base|//svg|//math') as $n) $n->parentNode?->removeChild($n);
        $cids = [];
        foreach ($attachments as $a) if ($a['cid'] !== '' && str_starts_with($a['type'], 'image/') && $a['size'] < 3 * 1048576) $cids[strtolower($a['cid'])] = 'data:' . $a['type'] . ';base64,' . base64_encode($a['data']);
        foreach ($x->query('//*') as $el) {
            /** @var DOMElement $el */
            foreach (iterator_to_array($el->attributes) as $at) {
                $n = strtolower($at->name); $v = trim($at->value);
                if (str_starts_with($n, 'on') || in_array($n, ['formaction', 'action', 'srcdoc', 'xlink:href', 'ping'], true)) { $el->removeAttribute($at->name); continue; }
                if (in_array($n, ['href', 'src', 'background', 'poster', 'srcset'], true)) {
                    $lv = strtolower(preg_replace('/[\s\x00-\x1f]+/', '', $v));
                    if (str_starts_with($lv, 'cid:')) { $c = strtolower(substr($v, 4)); if (isset($cids[$c])) $el->setAttribute($at->name, $cids[$c]); else $el->removeAttribute($at->name); continue; }
                    if ($n === 'href' && (str_starts_with($lv, 'http:') || str_starts_with($lv, 'https:') || str_starts_with($lv, 'mailto:') || str_starts_with($lv, '#'))) continue;
                    if ($n !== 'href' && (str_starts_with($lv, 'data:image/') || str_starts_with($lv, 'http:') || str_starts_with($lv, 'https:'))) continue;
                    $el->removeAttribute($at->name);
                }
                if ($n === 'style' && preg_match('/expression\s*\(|javascript:|behavior\s*:|-moz-binding/i', $v)) $el->removeAttribute('style');
            }
            if (strtolower($el->nodeName) === 'a') { $el->setAttribute('target', '_blank'); $el->setAttribute('rel', 'noopener noreferrer'); }
        }
        $out = $doc->saveHTML();
        $out = preg_replace('/^<\?xml[^>]*>/', '', (string)$out);
        $img = $remoteImages ? 'data: https: http:' : 'data:';
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src ' . $img . '; style-src \'unsafe-inline\'; font-src data:"><base target="_blank">'
            . '<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;font-size:15px;line-height:1.5;color:#0f172a;margin:0;padding:14px;word-wrap:break-word}img{max-width:100%;height:auto}blockquote{border-left:3px solid #cbd5e1;margin:0;padding-left:12px;color:#475569}</style></head><body>' . $out . '</body></html>';
    }
}

/** Client IMAP minimal (lecture, drapeaux, déplacement, rangement des envoyés) */
class MailImap
{
    private $s = null;
    private int $tag = 0;
    public array $caps = [];

    public function connect(string $host, int $port, string $sec, string $via = '', string $peer = ''): void
    {
        $ctx = Mailbox::sslContext($host, $via, $peer);
        $err = 0; $msg = '';
        $this->s = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . ($via !== '' ? $via : $host) . ':' . $port, $err, $msg, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new RuntimeException(Mailbox::whyFailed($host, $port, $sec, $via, 'réception', $msg, $peer));
        stream_set_timeout($this->s, 30);
        $this->line();
        if ($sec === 'tls') {
            $this->cmd('STARTTLS');
            if (!stream_socket_enable_crypto($this->s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('Chiffrement TLS impossible.');
        }
    }

    private function line(): string
    {
        $l = fgets($this->s);
        if ($l === false) throw new RuntimeException('Le serveur de messagerie ne répond plus.');
        return $l;
    }

    private function q(string $s): string
    {
        // un retour à la ligne permettrait d'ajouter une commande IMAP : refusé
        if (preg_match('/[\r\n\x00]/', $s) || strlen($s) > 500) throw new RuntimeException('Nom de dossier invalide.');
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    /** Commande ; renvoie les réponses non étiquetées (chaque élément : texte avec les littéraux intégrés) */
    public function cmd(string $c, array $literals = []): array
    {
        $t = 'A' . (++$this->tag);
        $parts = explode("\x00LIT\x00", $c);
        fwrite($this->s, $t . ' ' . $parts[0]);
        foreach ($literals as $i => $lit) {
            fwrite($this->s, '{' . strlen($lit) . "}\r\n");
            $l = $this->line();
            if ($l[0] !== '+') throw new RuntimeException('Refus du serveur : ' . trim($l));
            fwrite($this->s, $lit . ($parts[$i + 1] ?? ''));
        }
        fwrite($this->s, "\r\n");
        $out = []; $cur = null;
        while (true) {
            $l = $this->line();
            // littéral {n} en fin de ligne : on lit exactement n octets
            while (preg_match('/\{(\d+)\}\r\n$/', $l, $m)) {
                $n = (int)$m[1]; $buf = '';
                if ($n > Mailbox::MAX_MESSAGE + 1048576) throw new RuntimeException('Message trop volumineux.');
                while (strlen($buf) < $n) { $chunk = fread($this->s, min(65536, $n - strlen($buf))); if ($chunk === false || $chunk === '') throw new RuntimeException('Lecture interrompue.'); $buf .= $chunk; }
                $l = substr($l, 0, -strlen($m[0])) . "\x01" . strlen($buf) . "\x01" . $buf . $this->line();
            }
            if (str_starts_with($l, $t . ' ')) {
                if (!preg_match('/^' . $t . ' OK/i', $l)) throw new RuntimeException(trim(preg_replace('/^' . $t . ' (NO|BAD)\s*/i', '', $l)) ?: 'Erreur du serveur');
                break;
            }
            if ($l[0] === '*') { if ($cur !== null) $out[] = $cur; $cur = $l; }
            elseif ($cur !== null) $cur .= $l;
        }
        if ($cur !== null) $out[] = $cur;
        return $out;
    }

    /** Sépare une réponse en [texte hors littéraux, [littéraux]] */
    public static function splitLit(string $l): array
    {
        $meta = ''; $lits = []; $i = 0;
        while (($p = strpos($l, "\x01", $i)) !== false && preg_match('/\G\x01(\d+)\x01/', $l, $m, 0, $p)) {
            $meta .= substr($l, $i, $p - $i) . ' {LIT' . count($lits) . '} ';
            $start = $p + strlen($m[0]);
            $lits[] = substr($l, $start, (int)$m[1]);
            $i = $start + (int)$m[1];
        }
        return [$meta . substr($l, $i), $lits];
    }

    public function login(string $user, string $pass): void
    {
        try { $r = $this->cmd('LOGIN ' . $this->q($user) . ' ' . $this->q($pass)); }
        catch (Throwable $e) { throw new RuntimeException('Identifiant ou mot de passe refusé par le serveur de messagerie.'); }
        $this->caps = [];
        try { foreach ($this->cmd('CAPABILITY') as $l) if (stripos($l, '* CAPABILITY') === 0) $this->caps = array_map('strtoupper', preg_split('/\s+/', trim(substr($l, 12)))); } catch (Throwable $e) {}
    }

    public function logout(): void { try { if ($this->s) { $this->cmd('LOGOUT'); fclose($this->s); } } catch (Throwable $e) {} $this->s = null; }

    /** Dossiers : [['name' (brut), 'label', 'role' (inbox|sent|trash|drafts|junk|'')]] */
    public function folders(): array
    {
        $out = [];
        foreach ($this->cmd('LIST "" "*"') as $l) {
            if (!preg_match('/^\* LIST \(([^)]*)\) (?:"(?:[^"\\\\]|\\\\.)*"|NIL) (.+)$/s', trim($l), $m)) continue;
            $flags = strtolower($m[1]);
            if (str_contains($flags, '\\noselect') || str_contains($flags, '\\nonexistent')) continue;
            $name = trim($m[2]);
            if (str_contains($name, "\x01")) { [, $ll] = self::splitLit($name); $name = $ll[0] ?? $name; }
            elseif ($name[0] === '"') $name = stripcslashes(substr($name, 1, -1));
            $role = strtoupper($name) === 'INBOX' ? 'inbox' : '';
            foreach (['sent', 'trash', 'drafts', 'junk', 'all', 'flagged'] as $r) if (str_contains($flags, '\\' . $r)) $role = $r;
            if ($role === '') { $ln = strtolower($name); foreach (['sent' => ['sent', 'envoy', 'éléments envoyés'], 'trash' => ['trash', 'corbeille', 'deleted'], 'drafts' => ['draft', 'brouillon'], 'junk' => ['junk', 'spam', 'indésirable']] as $r => $keys) foreach ($keys as $k) if (str_contains($ln, $k)) $role = $role ?: $r; }
            $label = @mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP') ?: $name;
            $label = ['inbox' => 'Boîte de réception', 'sent' => 'Envoyés', 'trash' => 'Corbeille', 'drafts' => 'Brouillons', 'junk' => 'Indésirables'][$role] ?? preg_replace('~^(INBOX[./]|\[Gmail\]/)~i', '', $label);
            $out[] = ['name' => $name, 'label' => $label, 'role' => $role, 'raw' => preg_replace('~^(INBOX[./]|\[Gmail\]/)~i', '', (@mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP') ?: $name))];
        }
        // Plusieurs dossiers du même type (ex. « Junk », « Spam », « INBOX.spam ») : on ajoute leur vrai nom pour les distinguer
        $cnt = array_count_values(array_column($out, 'label'));
        foreach ($out as &$f) if ($cnt[$f['label']] > 1 && $f['role'] !== '' && $f['role'] !== 'inbox' && strcasecmp($f['raw'], $f['label']) !== 0) $f['label'] .= ' (' . $f['raw'] . ')';
        unset($f);
        $order = ['inbox' => 0, 'drafts' => 1, 'sent' => 2, 'junk' => 3, 'trash' => 4, '' => 5, 'flagged' => 6, 'all' => 7];
        usort($out, fn($a, $b) => [$order[$a['role']] ?? 5, $a['label']] <=> [$order[$b['role']] ?? 5, $b['label']]);
        return $out;
    }

    public function select(string $folder, bool $readOnly = false): int
    {
        $exists = 0;
        foreach ($this->cmd(($readOnly ? 'EXAMINE ' : 'SELECT ') . $this->q($folder)) as $l) if (preg_match('/^\* (\d+) EXISTS/i', $l, $m)) $exists = (int)$m[1];
        return $exists;
    }

    public function unseen(string $folder): int
    {
        foreach ($this->cmd('STATUS ' . $this->q($folder) . ' (UNSEEN)') as $l) if (preg_match('/UNSEEN (\d+)/i', $l, $m)) return (int)$m[1];
        return 0;
    }

    /** UID des messages (les plus récents d'abord) ; $q : recherche texte facultative */
    public function search(string $q = ''): array
    {
        if ($q === '') $r = $this->cmd('UID SEARCH ALL');
        else $r = $this->cmd('UID SEARCH CHARSET UTF-8 OR OR FROM ' . "\x00LIT\x00" . ' SUBJECT ' . "\x00LIT\x00" . ' BODY ' . "\x00LIT\x00", [$q, $q, $q]);
        $uids = [];
        foreach ($r as $l) if (stripos($l, '* SEARCH') === 0) foreach (preg_split('/\s+/', trim(substr($l, 8))) as $u) if (ctype_digit($u)) $uids[] = (int)$u;
        rsort($uids);
        return $uids;
    }

    /** En-têtes d'une liste de messages */
    public function headers(array $uids): array
    {
        if (!$uids) return [];
        $out = [];
        $r = $this->cmd('UID FETCH ' . implode(',', array_map('intval', $uids)) . ' (UID FLAGS INTERNALDATE RFC822.SIZE BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE CONTENT-TYPE)])');
        foreach ($r as $l) {
            [$meta, $lits] = self::splitLit($l);
            if (!preg_match('/UID (\d+)/i', $meta, $mu)) continue;
            preg_match('/FLAGS \(([^)]*)\)/i', $meta, $mf);
            preg_match('/INTERNALDATE "([^"]+)"/i', $meta, $md);
            preg_match('/RFC822\.SIZE (\d+)/i', $meta, $ms);
            $raw = $lits[0] ?? '';
            [$h] = Mailbox::split($raw . "\r\n\r\n");
            $from = Mailbox::addresses($h['from'] ?? '');
            $flags = strtolower($mf[1] ?? '');
            $out[(int)$mu[1]] = ['uid' => (int)$mu[1], 'from' => $from[0] ?? ['name' => '', 'email' => ''], 'to' => Mailbox::addresses($h['to'] ?? ''),
                'subject' => Mailbox::decodeHeader($h['subject'] ?? ''), 'time' => strtotime($md[1] ?? ($h['date'] ?? 'now')) ?: time(),
                'seen' => str_contains($flags, '\\seen'), 'answered' => str_contains($flags, '\\answered'), 'flagged' => str_contains($flags, '\\flagged'),
                'size' => (int)($ms[1] ?? 0), 'att' => stripos($h['content-type'] ?? '', 'multipart/mixed') !== false];
        }
        $sorted = [];
        foreach ($uids as $u) if (isset($out[$u])) $sorted[] = $out[$u];
        return $sorted;
    }

    /** Message brut (marqué comme lu par le serveur) */
    public function raw(int $uid, bool $peek = false): string
    {
        $r = $this->cmd('UID FETCH ' . $uid . ' (UID BODY' . ($peek ? '.PEEK' : '') . '[])');
        foreach ($r as $l) { [, $lits] = self::splitLit($l); if ($lits) return $lits[0]; }
        throw new RuntimeException('Message introuvable (il a peut-être été déplacé).');
    }

    public function flag(int $uid, string $flag, bool $on): void
    {
        $this->cmd('UID STORE ' . $uid . ($on ? ' +' : ' -') . 'FLAGS.SILENT (' . $flag . ')');
    }

    public function move(int $uid, string $to): void
    {
        if (in_array('MOVE', $this->caps, true)) { $this->cmd('UID MOVE ' . $uid . ' ' . $this->q($to)); return; }
        $this->cmd('UID COPY ' . $uid . ' ' . $this->q($to));
        $this->flag($uid, '\\Deleted', true);
        $this->expunge($uid);
    }

    public function expunge(int $uid): void
    {
        if (in_array('UIDPLUS', $this->caps, true)) $this->cmd('UID EXPUNGE ' . $uid); else $this->cmd('EXPUNGE');
    }

    public function append(string $folder, string $raw, string $flags = '\\Seen'): void
    {
        $this->cmd('APPEND ' . $this->q($folder) . ' (' . $flags . ') ' . "\x00LIT\x00", [str_replace(["\r\n", "\n"], ["\n", "\r\n"], $raw)]);
    }
}

/** Envoi SMTP avec vérification de chaque réponse du serveur */
class MailSmtp
{
    private $s;

    private function read(): array
    {
        $all = ''; $code = 0;
        while (($l = fgets($this->s, 1024)) !== false) {
            $all .= $l; $code = (int)substr($l, 0, 3);
            if (strlen($l) < 4 || $l[3] !== '-') break;
        }
        if ($all === '') throw new RuntimeException('Le serveur d\'envoi ne répond plus.');
        return [$code, trim($all)];
    }
    private function cmd(string $c, array $ok, string $what): string
    {
        fwrite($this->s, $c . "\r\n");
        [$code, $txt] = $this->read();
        if (!in_array($code, $ok, true)) throw new RuntimeException('Envoi refusé (' . $what . ') : ' . mb_substr(preg_replace('/\s+/', ' ', $txt), 0, 200));
        return $txt;
    }

    /** Vérifie la connexion et l'identification, sans rien envoyer */
    public function check(string $host, int $port, string $sec, string $user, string $pass, string $via = '', string $peer = ''): void
    {
        $this->open($host, $port, $sec, $user, $pass, $via, $peer);
        try { $this->cmd('QUIT', [221], 'QUIT'); } catch (Throwable $e) {}
        fclose($this->s);
    }

    private function open(string $host, int $port, string $sec, string $user, string $pass, string $via = '', string $peer = ''): void
    {
        $ctx = Mailbox::sslContext($host, $via, $peer);
        $err = 0; $msg = '';
        $this->s = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . ($via !== '' ? $via : $host) . ':' . $port, $err, $msg, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new RuntimeException(Mailbox::whyFailed($host, $port, $sec, $via, 'envoi', $msg, $peer));
        stream_set_timeout($this->s, 60);
        [$c] = $this->read(); if ($c !== 220) throw new RuntimeException('Serveur d\'envoi indisponible.');
        $me = preg_replace('/[^a-z0-9.\-]/i', '', (string)parse_url(Seo::origin(), PHP_URL_HOST)) ?: 'localhost';
        $ehlo = $this->cmd('EHLO ' . $me, [250], 'EHLO');
        if ($sec === 'tls') {
            $this->cmd('STARTTLS', [220], 'STARTTLS');
            if (!stream_socket_enable_crypto($this->s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('Chiffrement TLS impossible.');
            $ehlo = $this->cmd('EHLO ' . $me, [250], 'EHLO');
        }
        if ($user !== '') {
            if (stripos($ehlo, 'AUTH') !== false && preg_match('/AUTH[ =][^\r\n]*PLAIN/i', $ehlo)) $this->cmd('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235], 'identification');
            else { $this->cmd('AUTH LOGIN', [334], 'identification'); $this->cmd(base64_encode($user), [334], 'identification'); $this->cmd(base64_encode($pass), [235], 'mot de passe'); }
        }
    }

    public function send(string $host, int $port, string $sec, string $user, string $pass, string $from, array $rcpts, string $raw, string $via = '', string $peer = ''): void
    {
        $this->open($host, $port, $sec, $user, $pass, $via, $peer);
        $this->cmd('MAIL FROM:<' . $from . '>', [250], 'expéditeur');
        foreach ($rcpts as $r) $this->cmd('RCPT TO:<' . $r . '>', [250, 251], 'destinataire ' . $r);
        $this->cmd('DATA', [354], 'DATA');
        $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $raw)); // points en début de ligne doublés
        $this->cmd(rtrim($data, "\r\n") . "\r\n.", [250], 'message');
        try { $this->cmd('QUIT', [221], 'QUIT'); } catch (Throwable $e) {}
        fclose($this->s);
    }
}
