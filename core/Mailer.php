<?php
/**
 * ClubCMS — Système d'envoi d'emails
 * SMTP natif PHP sans dépendance externe
 */

class Mailer {

    // ── Envoi principal ──────────────────────────────────────────
    public static function send(string $to, string $toName, string $subject, string $bodyHtml, string $replyTo = '', string $replyName = '', array $files = []): bool {
        // Pièces jointes : [['name','type','data']] (ex. facture PDF)
        $files = array_values(array_filter($files, fn($f) => is_array($f) && isset($f['data']) && (string)($f['name'] ?? '') !== ''));
        if ($replyTo !== '' && (!filter_var($replyTo, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n,;]/', $replyTo))) $replyTo = '';
        // Enregistrer dans la queue BDD
        try {
            Database::insert(
                "INSERT INTO cc_mail_queue (to_email, to_name, subject, body_html) VALUES (?, ?, ?, ?)",
                [$to, $toName, $subject, $bodyHtml]
            );
        } catch(Exception $e) {}

        // Adresse de destination : une seule adresse valide, sans retour à la ligne (pas d'injection d'en-têtes)
        self::$lastRoute = ''; self::$lastError = '';
        $to = trim((string)$to);
        if (preg_match('/[\r\n,;]/', $to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
        $toName = preg_replace('/[\r\n]+/', ' ', (string)$toName);

        // 1) La boîte mail reliée (Contact > Boîte mail) : un seul réglage pour recevoir ET envoyer
        if (!Config::get('mail_host') && class_exists('Mailbox') && ($acc = self::siteAccount())) {
            try {
                $rp = $replyTo !== '' ? ['reply_to' => $replyTo, 'reply_name' => $replyName] : [];
                if (self::$unsubscribe !== '') $rp['list_unsubscribe'] = self::$unsubscribe;
                $raw = Mailbox::send($acc, [$to], [], $subject, $bodyHtml, $files, $rp);
                self::$lastRoute = 'box';
                if (self::$keepCopy) Mailbox::keepCopy($acc, $raw); // trace dans « Envoyés »
                try { Database::run("UPDATE cc_mail_queue SET status='sent', sent_at=NOW() WHERE to_email=? AND status='pending' ORDER BY id DESC LIMIT 1", [$to]); } catch (Throwable $e) {}
                return true;
            } catch (Throwable $e) { self::$lastError = $e->getMessage(); error_log('Mailer boîte reliée : ' . $e->getMessage()); }
        }

        // 2) Un autre serveur d'envoi réglé à part (réglage avancé)
        if (Config::get('mail_host')) {
            try {
                if (self::sendSmtp($to, $toName, $subject, $bodyHtml, $files)) { self::$lastRoute = 'smtp'; self::copyToBox($to, $subject, $bodyHtml, $files); return true; }
                self::$lastError = self::$lastError ?: 'le serveur ' . Config::get('mail_host') . ' a refusé l\'envoi';
            } catch(Throwable $e) {
                error_log('Mailer SMTP error: ' . $e->getMessage());
            }
        }

        // Envoi de secours (facultatif, activé par défaut) : par le serveur de l'hébergeur, fonction mail() de PHP
        if (Config::get('mail_fallback', '1') !== '1') return false;
        if (!function_exists('mail')) return false;
        try {
            $host     = preg_replace('/^www\./', '', parse_url(class_exists('Seo') ? Seo::origin() : (defined('CC_URL') ? CC_URL : ''), PHP_URL_HOST) ?: 'localhost');
            $from     = Config::get('mail_from_email') ?: ('noreply@' . $host);   // adresse du domaine du site : moins de spam
            $fromName = Config::get('mail_from_name') ?: Config::get('club_name', 'Club');
            $reply    = $replyTo !== '' ? $replyTo : Config::get('club_email', '');
            $enc      = fn($s) => '=?UTF-8?B?' . base64_encode((string)$s) . '?=';  // accents corrects dans l'objet et le nom
            [$ctype, $body] = self::mimeBody($bodyHtml, $files);
            $headers  = "MIME-Version: 1.0\r\n"
                      . $ctype
                      . "From: " . $enc($fromName) . " <$from>\r\n"
                      . ($reply && filter_var($reply, FILTER_VALIDATE_EMAIL) ? "Reply-To: <$reply>\r\n" : '')
                      . "X-Mailer: ClubCMS";
            // « -f » (adresse de retour) seulement si l'adresse d'envoi a été réglée : certains hébergeurs refusent une adresse inconnue
            $ok = Config::get('mail_from_email')
                ? @mail($to, $enc($subject), $body, $headers, '-f' . $from)
                : @mail($to, $enc($subject), $body, $headers);
            if ($ok) {
                self::$lastRoute = 'fallback';
                self::copyToBox($to, $subject, $bodyHtml, $files);
                try { Database::run("UPDATE cc_mail_queue SET status='sent', sent_at=NOW() WHERE to_email=? AND status='pending' ORDER BY id DESC LIMIT 1", [$to]); } catch (Throwable $e) {}
            }
            return (bool)$ok;
        } catch (Throwable $e) {}
        return false;
    }

    /** Mettre une copie des emails automatiques dans « Envoyés » (coupé pour les envois en nombre, ex. newsletter) */
    public static bool $keepCopy = true;
    /** Lien de désabonnement (newsletter) : ajouté en en-tête « List-Unsubscribe », que Gmail, iCloud et Outlook attendent pour les envois en nombre */
    public static string $unsubscribe = '';

    /** Email parti par un autre chemin que la boîte : on en garde quand même une copie dans ses « Envoyés » si une boîte est reliée */
    private static function copyToBox(string $to, string $subject, string $html, array $files = []): void
    {
        if (!self::$keepCopy || !class_exists('Mailbox') || !($acc = self::siteAccount())) return;
        try { Mailbox::keepCopy($acc, Mailbox::send($acc, [$to], [], $subject, $html, $files, [], true)); } catch (Throwable $e) {}
    }

    /** Corps MIME (HTML seul, ou HTML + pièces jointes) : [en-tête Content-Type…, corps] */
    private static function mimeBody(string $html, array $files): array
    {
        if (!$files) return ["Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n", chunk_split(base64_encode($html))];
        $b = 'b' . bin2hex(random_bytes(12));
        $body = "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html));
        foreach ($files as $f) {
            $name = preg_replace('/[^\w.\- ]+/u', '_', (string)$f['name']);
            $type = preg_match('~^[\w.+-]+/[\w.+-]+$~', (string)($f['type'] ?? '')) ? $f['type'] : 'application/octet-stream';
            $body .= "--$b\r\nContent-Type: $type; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$name\"\r\n\r\n" . chunk_split(base64_encode((string)$f['data']));
        }
        return ["Content-Type: multipart/mixed; boundary=\"$b\"\r\n", $body . "--$b--\r\n"];
    }

    /** Par où le dernier email est réellement parti : 'box', 'smtp', 'fallback' ou '' (échec) */
    public static string $lastRoute = '';
    /** Raison de l'échec de la boîte / du serveur avant un éventuel envoi de secours */
    public static string $lastError = '';

    /** Boîte mail qui envoie les emails du site : celle choisie, sinon la première reliée */
    public static function siteAccount(): ?array
    {
        try {
            $list = Mailbox::accounts();
            if (!$list) return null;
            $id = (string)Config::get('mail_via', '');
            foreach ($list as $a) if ($id !== '' && $a['id'] === $id) return $a;
            return $id === 'none' ? null : $list[0];
        } catch (Throwable $e) { return null; }
    }

    /** Comment partent les emails en ce moment (texte pour l'administration) */
    public static function route(): string
    {
        if (Config::get('mail_host')) return 'le serveur d\'envoi ' . Config::get('mail_host');
        if (class_exists('Mailbox') && ($a = self::siteAccount())) return 'la boîte mail ' . $a['email'];
        if (Config::get('mail_fallback', '1') === '1') return 'le serveur de l\'hébergeur (envoi de secours)';
        return '';
    }

    // ── SMTP natif ───────────────────────────────────────────────
    private static function sendSmtp(string $to, string $toName, string $subject, string $bodyHtml, array $files = []): bool {
        $host    = Config::get('mail_host');
        $port    = (int) Config::get('mail_port', 587);
        $user    = Config::get('mail_user');
        $pass    = Config::get('mail_pass');
        $from    = Config::get('mail_from_email');
        $fromName= Config::get('mail_from_name', 'ClubCMS');

        try {
            $errno = 0; $errstr = '';
            if (!in_array($port, [25, 465, 587, 2525], true) || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', (string)$host)) return false;
            $prefix = ($port === 465) ? 'ssl://' : '';
            $socket = fsockopen($prefix . $host, $port, $errno, $errstr, 10);
            if (!$socket) return false;

            $self_response = fgets($socket, 515);

            $send = fn($cmd) => fwrite($socket, $cmd . "\r\n");
            $read = fn() => fgets($socket, 515);

            $send("EHLO " . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
            while ($line = $read()) { if (substr($line, 3, 1) === ' ') break; }

            if ($port === 587) {
                $send("STARTTLS");
                $read();
                stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                $send("EHLO " . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
                while ($line = $read()) { if (substr($line, 3, 1) === ' ') break; }
            }

            $send("AUTH LOGIN");    $read();
            $send(base64_encode($user)); $read();
            $send(base64_encode($pass)); $read();

            $send("MAIL FROM: <$from>"); $read();
            $send("RCPT TO: <$to>");     $read();
            $send("DATA");               $read();

            $boundary = md5(uniqid());
            $message  = $files ? self::buildRaw($from, $fromName, $to, $toName, $subject, $bodyHtml, $files) : self::buildEmail($from, $fromName, $to, $toName, $subject, $bodyHtml, $boundary);

            $send($message . "\r\n.");
            $read();
            $send("QUIT");
            fclose($socket);

            Database::run("UPDATE cc_mail_queue SET status='sent', sent_at=NOW() WHERE to_email=? AND status='pending' ORDER BY id DESC LIMIT 1", [$to]);
            return true;

        } catch (Exception $e) {
            return false;
        }
    }

    private static function buildRaw(string $from, string $fromName, string $to, string $toName, string $subject, string $html, array $files): string {
        [$ctype, $body] = self::mimeBody($html, $files);
        return "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$from>\r\nTo: =?UTF-8?B?" . base64_encode($toName) . "?= <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMIME-Version: 1.0\r\nDate: " . date('r') . "\r\n" . $ctype . "\r\n" . $body;
    }

    private static function buildEmail(string $from, string $fromName, string $to, string $toName, string $subject, string $html, string $boundary): string {
        $lines  = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$from>\r\n";
        $lines .= "To: =?UTF-8?B?" . base64_encode($toName) . "?= <$to>\r\n";
        $lines .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
        $lines .= "MIME-Version: 1.0\r\n";
        $lines .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
        $lines .= "Date: " . date('r') . "\r\n\r\n";
        $lines .= "--$boundary\r\n";
        $lines .= "Content-Type: text/plain; charset=UTF-8\r\n\r\n";
        $lines .= strip_tags($html) . "\r\n\r\n";
        $lines .= "--$boundary\r\n";
        $lines .= "Content-Type: text/html; charset=UTF-8\r\n\r\n";
        $lines .= $html . "\r\n\r\n";
        $lines .= "--$boundary--";
        return $lines;
    }

    // ── Template HTML ────────────────────────────────────────────
    /**
     * Mise en page des emails du club : bandeau (logo + couleur), contenu, pied de page dans la même carte.
     * Réglable dans Paramètres > Emails > « Apparence des emails ».
     */
    public static function template(string $title, string $content, array $opt = []): string {
        $e       = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $club    = (string)Config::get('club_name', 'ClubCMS');
        $color   = (string)(Config::get('email_header_color', '') ?: Config::get('primary_color', '#1d4ed8'));
        if (!preg_match('/^#[0-9a-f]{3,8}$/i', $color)) $color = '#1d4ed8';
        $base    = self::baseUrl();
        $logoRel = (string)(Config::get('email_logo', '') ?: Config::get('logo', ''));
        $logoRel = preg_match('~^assets/[\w./-]+$~', $logoRel) && !str_contains($logoRel, '..') ? $logoRel : '';
        $logoH   = max(40, min(140, (int)Config::get('email_logo_height', 80)));
        $logoHtml = $logoRel !== ''
            ? "<img src=\"" . $e($base . '/' . $logoRel) . "\" alt=\"" . $e($club) . "\" style=\"display:block;margin:0 auto;max-height:{$logoH}px;max-width:240px;height:auto;border:0\">"
            : "<span style=\"color:#fff;font-size:22px;font-weight:bold\">" . $e($club) . "</span>";
        // Pied de page : texte du club (HTML simple autorisé), sinon nom du club + adresse + site
        $foot = trim((string)Config::get('email_footer', ''));
        if ($foot !== '') {
            $foot = str_replace('{annee}', date('Y'), $foot);
            $foot = class_exists('Security') ? Security::cleanHtml(strip_tags($foot, '<a><strong><b><em><i><br><span><u>')) : $e(strip_tags($foot));
        } else {
            $addr = trim(implode(' ', array_filter([(string)Config::get('contact_address', ''), (string)Config::get('contact_city', '')])));
            $host = (string)parse_url($base, PHP_URL_HOST);
            $foot = '<strong style="color:#374151">' . $e($club) . '</strong>'
                . ($addr !== '' ? '<br>' . $e($addr) : '')
                . ($host !== '' ? '<br><a href="' . $e($base) . '" style="color:' . $e($color) . ';text-decoration:none">' . $e(preg_replace('/^www\./', '', $host)) . '</a>' : '');
        }
        $foot = preg_replace('/<a (?![^>]*\bstyle=)/i', '<a style="color:' . $e($color) . '" ', $foot);
        $unsub = !empty($opt['unsubscribe']) ? '<br><a href="' . $e($opt['unsubscribe']) . '" style="color:#9ca3af;font-size:11px">Se désabonner</a>' : '';

        $layout = trim((string)(array_key_exists('layout', $opt) ? $opt['layout'] : Config::get('email_layout', ''))); // 'layout' : aperçu avant d'enregistrer
        if ($layout === '' || !str_contains($layout, '{contenu}')) $layout = self::DEFAULT_LAYOUT;
        else $layout = self::safeLayout($layout);
        // Remplacement en une passe : un {…} écrit dans le contenu n'est pas remplacé une seconde fois
        return strtr($layout, [
            '{titre}' => $e($title), '{couleur}' => $color, '{logo}' => $logoHtml, '{contenu}' => $content,
            '{bas_de_page}' => $foot . $unsub, '{club_name}' => $e($club), '{site_url}' => $e($base), '{annee}' => date('Y'),
        ]);
    }

    /** Mise en page commune par défaut (modifiable dans Modèles d'emails > Présentation commune) */
    public const DEFAULT_LAYOUT = "<!DOCTYPE html>
<html lang=\"fr\">
<head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">
<title>{titre}</title></head>
<body style=\"margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif\">
<table width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" bgcolor=\"#f1f5f9\" role=\"presentation\">
<tr><td align=\"center\" style=\"padding:28px 12px\">
<table width=\"600\" cellpadding=\"0\" cellspacing=\"0\" role=\"presentation\" style=\"max-width:600px;width:100%;background:#ffffff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;border-collapse:separate\">
  <!-- Bandeau : logo sur la couleur du club -->
  <tr><td style=\"background:{couleur};padding:26px 32px;text-align:center\">{logo}</td></tr>
  <!-- Contenu de l'email -->
  <tr><td style=\"padding:34px 34px 26px;color:#1f2937;font-size:15px;line-height:1.6\">{contenu}</td></tr>
  <!-- Séparation -->
  <tr><td style=\"padding:0 34px\"><div style=\"border-top:1px solid #e5e7eb;height:1px;line-height:1px\">&nbsp;</div></td></tr>
  <!-- Bas de page -->
  <tr><td style=\"padding:18px 34px 24px;text-align:center;color:#6b7280;font-size:12.5px;line-height:1.6\">{bas_de_page}</td></tr>
</table>
</td></tr></table>
</body></html>";

    /** Mise en page écrite par le club : on retire ce qui pourrait exécuter du code */
    public static function safeLayout(string $html): string
    {
        $html = preg_replace('~<\s*(script|iframe|object|embed|applet|form|frame|frameset|base|link|svg|math)\b[^>]*>.*?<\s*/\s*\1\s*>~is', '', $html);
        $html = preg_replace('~<\s*/?\s*(script|iframe|object|embed|applet|form|frame|frameset|base|link|svg|math)\b[^>]*>~i', '', $html);
        $html = preg_replace('~\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $html);
        $html = preg_replace('~(href|src|background)\s*=\s*(["\']?)\s*(javascript|vbscript|data(?!:image/(png|jpe?g|gif|webp);))\s*:~i', '$1=$2#', $html);
        return preg_replace('~<meta\b(?![^>]*\b(charset|name\s*=\s*["\']?viewport))[^>]*>~i', '', $html);
    }

    /** Email écrit à la main depuis la boîte du club : mis dans la mise en page du club si l'option est active */
    public static function wrapManual(string $subject, string $html): string {
        return Config::get('email_wrap_mailbox', '1') === '1' ? self::template($subject, $html) : $html;
    }

    // ── URL de base ──────────────────────────────────────────────
    private static function baseUrl(): string {
        // Adresse du site fiable (réglage « site_url » ou adresse apprise), jamais l'en-tête Host d'un inconnu
        if (class_exists('Seo')) return Seo::origin();
        if (defined('CC_URL')) return rtrim(CC_URL, '/');
        $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
        return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    /** Compte activé par un responsable du club */
    public static function sendActivated(string $email, string $firstname): void {
        Mails::send('account_activated', $email, $firstname ?: 'membre', []);
    }

    // ── Emails du catalogue (textes modifiables : core/Mails.php) ──
    public static function sendWelcome(int $userId, string $email, string $firstname, string $token, bool $needsVerif, string $mode = ''): void {
        $name = $firstname ?: 'nouveau membre';
        if ($mode === 'admin') { Mails::send('register_pending', $email, $name, []); return; }
        if ($needsVerif) Mails::send('welcome', $email, $name, ['verify_url' => self::baseUrl() . u('/verify-email?token=' . rawurlencode($token))]);
        else Mails::send('welcome_active', $email, $name, []);
    }

    public static function sendPasswordReset(string $email, string $firstname, string $token): void {
        Mails::send('reset_pass', $email, $firstname ?: 'membre', ['reset_url' => self::baseUrl() . u('/reset-password?token=' . rawurlencode($token))]);
    }

    /** Email avec pièce jointe (facture PDF) : même chemin que les autres, copie dans « Envoyés » comprise */
    public static function sendWithAttachment(string $to, string $name, string $subject, string $html, string $attachData, string $attachName): void {
        self::send($to, $name, $subject, $html, '', '', [['name' => $attachName, 'type' => 'application/pdf', 'data' => $attachData]]);
    }

    public static function sendForumReply(array $topic, string $email, string $name): void {
        Mails::send('forum_reply', $email, $name, ['topic_title' => (string)$topic['title'], 'topic_url' => self::baseUrl() . u('/forum/' . $topic['slug'])]);
    }

    public static function sendNewGalleryCategory(string $email, string $name, array $folder): void {
        Mails::send('gallery_new', $email, $name, ['folder_name' => (string)$folder['name'], 'folder_url' => self::baseUrl() . u('/galerie/' . $folder['slug'])]);
    }
}
