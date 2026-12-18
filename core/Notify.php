<?php
/**
 * ClubCMS — Emails automatiques, chacun activable ou non (Admin > L'essentiel)
 *
 *  Pour les responsables (« Me prévenir… ») : admin_register, admin_booking, admin_order, admin_paid, admin_gallery, admin_contact
 *  Pour les membres : member_welcome, member_booking, member_order
 */
class Notify
{
    /** Réglages proposés, avec leur valeur par défaut */
    public const DEFAULTS = [
        'admin_register' => '1',
        'admin_booking'  => '0',
        'admin_order'    => '1',
        'admin_paid'     => '1',
        'admin_stock'    => '1',
        'admin_gallery'  => '1',
        'admin_contact'  => '1',
        'admin_booking_pending' => '1', // réservation qui attend une validation
        'admin_whatsapp' => '1',        // message WhatsApp reçu
        'member_welcome' => '1',
        'member_booking' => '1',
        'member_order'   => '1',
    ];

    public static function on(string $key): bool
    {
        try { return Config::get('notif_' . $key, self::DEFAULTS[$key] ?? '1') === '1'; } catch (Throwable $e) { return true; }
    }

    /** Adresses qui reçoivent les « Me prévenir » (plusieurs possibles, séparées par une virgule) */
    public static function recipients(): array
    {
        $raw = (string)Config::get('notify_emails', '');
        if (trim($raw) === '') $raw = (string)Config::get('club_email', '');
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) as $e) {
            $e = strtolower(trim($e));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) $out[$e] = $e;
        }
        return array_values($out);
    }

    /** Type de notification sur l'appareil (chaque responsable choisit les siens : Administration › Mes notifications) */
    private const PUSH = ['admin_booking' => 'booking', 'admin_order' => 'order', 'admin_paid' => 'paid', 'admin_stock' => 'stock',
        'admin_register' => 'register', 'admin_contact' => 'contact', 'admin_gallery' => 'gallery', 'admin_whatsapp' => 'whatsapp'];

    /** Alerte du catalogue (texte modifiable dans Modèles d'emails) : email aux adresses « Me prévenir » + notification sur les appareils des responsables */
    public static function mail(string $key, array $vars, ?string $link = null, array $skip = []): void
    {
        if (!class_exists('Mails') || !Mails::has($key)) return;
        // Réservation à valider : prévenue même si « à chaque réservation » est coupé
        $pending = $key === 'admin_booking' && str_starts_with((string)($vars['state'] ?? ''), 'à valider');
        $email = self::on($key) || ($pending && self::on('admin_booking_pending'));
        [$subject, $html] = Mails::build($key, $vars);
        // Notification sur l'appareil : selon les choix personnels de chaque responsable (indépendant des emails)
        if (class_exists('Push')) {
            $text = html_entity_decode(strip_tags(str_replace(['</p>', '<br>'], ' ', $html)), ENT_QUOTES, 'UTF-8');
            if ($pending) Push::toStaff('booking_pending', 'À valider : ' . (string)($vars['slot_title'] ?? $subject), $text, $link ?: '/admin/planning', 'booking_pending');
            if (isset(self::PUSH[$key])) Push::toStaff(self::PUSH[$key], $subject, $text, $link ?: '/admin');
        }
        if ($email) self::admins($key, $subject, $html, $link, $skip, true);
    }

    /** Prévient les responsables si ce réglage est activé. $html est déjà échappé par l'appelant. */
    public static function admins(string $key, string $subject, string $html, ?string $link = null, array $skip = [], bool $checked = false): void
    {
        if (!$checked && !self::on($key)) return;
        $skip = array_map('strtolower', $skip);
        $to = array_values(array_filter(self::recipients(), fn($e) => !in_array($e, $skip, true)));
        if (!$to) return;
        if ($link) {
            $url = (class_exists('Seo') ? Seo::origin() : '') . u($link);
            $html .= '<p style="margin-top:1.25rem"><a href="' . htmlspecialchars($url) . '" style="display:inline-block;background:#e3122d;color:#fff;padding:.65rem 1.3rem;border-radius:999px;text-decoration:none;font-weight:700">Voir dans l\'administration</a></p>';
        }
        $html .= '<p style="color:#94a3b8;font-size:.78rem;margin-top:1.5rem">Vous recevez cet email car « Me prévenir » est activé dans Administration › L\'essentiel.</p>';
        foreach ($to as $email) {
            try { Mailer::send($email, 'Responsable', $subject, Mailer::template($subject, $html)); } catch (Throwable $e) {}
        }
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }
}
