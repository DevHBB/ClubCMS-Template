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

    /** Prévient les responsables si ce réglage est activé. $html est déjà échappé par l'appelant. */
    /** Alerte du catalogue (texte modifiable dans Modèles d'emails) */
    public static function mail(string $key, array $vars, ?string $link = null, array $skip = []): void
    {
        if (!self::on($key) || !class_exists('Mails') || !Mails::has($key)) return;
        [$subject, $html] = Mails::build($key, $vars);
        self::admins($key, $subject, $html, $link, $skip);
    }

    public static function admins(string $key, string $subject, string $html, ?string $link = null, array $skip = []): void
    {
        if (!self::on($key)) return;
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
