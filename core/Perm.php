<?php
/**
 * ClubCMS — Rôles et accès à l'administration
 * Le super administrateur choisit, pour chaque rôle (et si besoin pour une personne précise),
 * les parties de l'administration accessibles. Le super administrateur a toujours tout.
 */
class Perm
{
    /** Parties de l'administration qui peuvent être données ou retirées */
    public const SECTIONS = [
        'Général' => [
            'essentiel' => ["L'essentiel", 'Réglages rapides : inscriptions, réservations, emails…'],
            'users'     => ['Membres', 'Voir, valider, modifier et supprimer les comptes'],
            'licences'  => ['Licences', 'Consulter les licences et justificatifs'],
        ],
        'Contenu' => [
            'pages'     => ['Accueil et pages', "Page d'accueil, pages, en-têtes de pages"],
            'articles'  => ['Articles', 'Écrire, modifier, publier des articles'],
            'menu'      => ['Menu', 'Liens du menu et du pied de page'],
            'seo'       => ['Référencement Google', 'Titres et descriptions pour Google'],
            'legal'     => ['Mentions légales', 'CGU, CGV, confidentialité…'],
            'contact'   => ['Contact et boîte mail', 'Messages du site, boîte mail du club, page contact'],
        ],
        'Modules' => [
            'planning'  => ['Planning', 'Créneaux, réservations, inscriptions'],
            'benevole'  => ['Bénévoles', 'Missions, tâches et documents des bénévoles'],
            'forum'     => ['Forum', 'Modérer les sujets et messages'],
            'shop'      => ['Boutique', 'Produits, commandes, paiements'],
            'invoices'  => ['Factures', 'Voir et créer les factures'],
            'results'   => ['Résultats', 'Résultats des courses'],
            'videos'    => ['Vidéos', 'Vidéos du site'],
            'gallery'   => ['Galerie', 'Albums, photos, photos proposées par les membres'],
            'tombola'   => ['Tombola', 'Tombolas et tirages'],
            'polls'     => ['Sondages', 'Créer des sondages et voir les résultats'],
        ],
        'Communication' => [
            'social'    => ['Réseaux sociaux', 'Publier, commentaires, messages Facebook / Instagram'],
            'whatsapp'  => ['WhatsApp', 'Messages WhatsApp du club'],
            'mails'     => ['Modèles emails', 'Textes des emails automatiques'],
            'newsletter'=> ['Newsletter', 'Écrire et envoyer la newsletter'],
            'popup'     => ['Pop-up annonces', "Annonces affichées à l'ouverture du site"],
        ],
        'Suivi' => [
            'logs'      => ['Journal', "Qui a modifié quoi (les sauvegardes restent au super administrateur)"],
        ],
    ];
    /** Rôles réglables (le super administrateur a toujours tout ; les membres n'ont jamais accès à l'administration) */
    public const ROLES = ['admin' => 'Administrateur', 'coach' => 'Coach', 'benevole' => 'Bénévole'];
    /** Parties réservées au super administrateur, jamais données à un autre rôle */
    public const SUPER_ONLY = ['config', 'update', 'modules', 'roles'];
    /** Sections de l'administration rattachées à une autre permission */
    private const ALIAS = ['pageheaders' => 'pages'];

    /** Le contrôleur a vérifié l'accès à la section en cours (les vérifications internes de la section le savent) */
    public static bool $granted = false;
    private static ?array $mine = null;

    public static function keys(): array
    {
        $k = [];
        foreach (self::SECTIONS as $items) $k = array_merge($k, array_keys($items));
        return $k;
    }

    public static function label(string $key): string
    {
        foreach (self::SECTIONS as $items) if (isset($items[$key])) return $items[$key][0];
        return $key;
    }

    public static function defaults(): array
    {
        return ['admin' => self::keys(), 'coach' => ['planning', 'licences'], 'benevole' => []];
    }

    /** Accès de chaque rôle (réglés par le super administrateur, sinon ceux d'origine) */
    public static function matrix(): array
    {
        $saved = json_decode((string)Config::get('role_perms', ''), true);
        // Nouvelle partie (sondages) : donnée une fois aux administrateurs quand les accès ont déjà été réglés
        if (is_array($saved) && isset($saved['admin']) && is_array($saved['admin']) && Config::get('perm_polls_init', '') !== '1') {
            if (!in_array('polls', $saved['admin'], true)) { $saved['admin'][] = 'polls'; Config::set('role_perms', json_encode($saved), 'security'); }
            Config::set('perm_polls_init', '1', 'security');
        }
        $out = self::defaults();
        if (is_array($saved)) foreach (self::ROLES as $r => $_) if (isset($saved[$r]) && is_array($saved[$r])) $out[$r] = array_values(array_intersect($saved[$r], self::keys()));
        return $out;
    }

    public static function saveMatrix(array $m): void
    {
        $clean = [];
        foreach (self::ROLES as $r => $_) $clean[$r] = array_values(array_intersect((array)($m[$r] ?? []), self::keys()));
        Config::set('role_perms', json_encode($clean), 'security');
        self::$mine = null;
    }

    /** Accès d'une personne : ceux de son rôle, ou une liste à elle si le super administrateur l'a réglée */
    public static function forUser(?array $u): array
    {
        if (!$u) return [];
        $role = (string)($u['role'] ?? '');
        if ($role === 'superadmin') return array_merge(self::keys(), self::SUPER_ONLY);
        if (!isset(self::ROLES[$role])) return [];
        $own = json_decode((string)($u['admin_perms'] ?? ''), true);
        if (is_array($own)) return array_values(array_intersect($own, self::keys()));
        return self::matrix()[$role] ?? [];
    }

    /** Accès de la personne connectée */
    public static function mine(): array
    {
        if (self::$mine !== null) return self::$mine;
        if (!Auth::check()) return self::$mine = [];
        $u = Auth::user();
        if ($u && !array_key_exists('admin_perms', $u)) {
            try { $u['admin_perms'] = Database::scalar("SELECT admin_perms FROM cc_users WHERE id=?", [Auth::id()]); } catch (Throwable $e) { $u['admin_perms'] = null; }
        }
        // le rôle vient toujours de la session vérifiée (et non d'un cache)
        $u['role'] = Auth::role();
        return self::$mine = self::forUser($u);
    }

    public static function can(string $section): bool
    {
        if (Auth::role() === 'superadmin') return true;
        $section = self::ALIAS[$section] ?? $section;
        if (in_array($section, self::SUPER_ONLY, true)) return false;
        $mine = self::mine();
        if ($section === 'dashboard' || $section === 'rteupload' || $section === 'notifications') return (bool)$mine; // tableau de bord / envoi d'images de l'éditeur : dès qu'on a un accès
        if ($section === 'benevole' && Auth::role() === 'coach' && Auth::canAccessBenevole()) return true; // accès donné dans la page Bénévoles
        return in_array($section, $mine, true);
    }

    /** Peut entrer dans l'administration (au moins une partie) */
    public static function anyAccess(): bool
    {
        return Auth::role() === 'superadmin' || (bool)self::mine() || (Auth::role() === 'coach' && Auth::canAccessBenevole());
    }

    /** Personnes ayant un rôle réglable (pour les accès personnalisés) */
    public static function staff(): array
    {
        try {
            return Database::all("SELECT id, firstname, lastname, email, role, admin_perms FROM cc_users WHERE role IN ('admin','coach','benevole') ORDER BY FIELD(role,'admin','coach','benevole'), firstname, lastname LIMIT 300");
        } catch (Throwable $e) { return []; }
    }

    public static function setUser(int $uid, ?array $keys): void
    {
        Database::run("UPDATE cc_users SET admin_perms=? WHERE id=? AND role IN ('admin','coach','benevole')",
            [$keys === null ? null : json_encode(array_values(array_intersect($keys, self::keys()))), $uid]);
    }
}
