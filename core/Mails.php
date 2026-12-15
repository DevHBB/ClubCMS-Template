<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Tous les emails envoyés par le site, modifiables dans Administration > Modèles d'emails.
 *
 * Chaque email a un objet et un contenu par défaut (ci-dessous). Le club peut les réécrire entièrement :
 * texte, mise en forme HTML, variables {…}. Le contenu est ensuite placé dans la présentation du club
 * (bandeau, bas de page : Mailer::template).
 *
 * Variables : remplacées par leur valeur (échappée). Celles listées dans 'html' sont des blocs déjà
 * construits par le site (tableau des articles, détails…) et sont insérées telles quelles.
 */
final class Mails
{
    /** Style d'un bouton : {accent} = couleur du bandeau des emails */
    private const BTN = 'style="display:inline-block;background:{accent};color:#ffffff;padding:13px 26px;border-radius:999px;text-decoration:none;font-weight:bold"';

    /** Groupes affichés dans l'administration */
    public const GROUPS = [
        'compte'   => 'Compte et connexion',
        'boutique' => 'Boutique',
        'resa'     => 'Réservations et planning',
        'membres'  => 'Galerie, forum, tombola, bénévoles',
        'contact'  => 'Formulaire de contact',
        'alertes'  => 'Alertes aux responsables',
    ];

    private static ?array $all = null;

    /** Tous les emails : clé => [group, label, when, subject, body, vars => [nom => description], html => [...], sample => [...]] */
    public static function all(): array
    {
        if (self::$all !== null) return self::$all;
        $b = self::BTN;
        $p = fn(string $s) => '<p>' . $s . '</p>';
        $hi = '<p>Bonjour <strong>{firstname}</strong>,</p>';
        $m = [
            // ── Compte et connexion ─────────────────────────────
            'welcome' => ['compte', 'Bienvenue : confirmer son email', 'Après l\'inscription, quand l\'adresse email doit être confirmée.',
                'Bienvenue chez {club_name} !',
                "<h2>Bienvenue chez {club_name} !</h2>\n$hi\n" . $p('Votre compte a bien été créé. Pour l\'activer, confirmez votre adresse email :') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{verify_url}\" $b>Confirmer mon adresse email</a></p>\n<p style=\"color:#6b7280;font-size:13px\">Ce lien est valable 24 heures.</p>",
                ['verify_url' => 'Lien de confirmation'], [], ['verify_url' => '{site_url}/verify-email?token=exemple']],
            'welcome_active' => ['compte', 'Bienvenue : compte déjà actif', 'Après l\'inscription, quand le compte est actif tout de suite.',
                'Bienvenue chez {club_name} !',
                "<h2>Bienvenue chez {club_name} !</h2>\n$hi\n" . $p('Votre compte a bien été créé, vous pouvez vous connecter dès maintenant.') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{login_url}\" $b>Me connecter</a></p>",
                ['login_url' => 'Lien de connexion'], [], []],
            'register_pending' => ['compte', 'Demande d\'inscription reçue', 'Après l\'inscription, quand le club valide les comptes à la main.',
                'Votre demande d\'inscription - {club_name}',
                "<h2>Demande d'inscription reçue</h2>\n$hi\n" . $p('Votre demande de compte chez {club_name} a bien été reçue. Un responsable du club va la vérifier : vous recevrez un email dès que votre compte sera activé.'),
                [], [], []],
            'account_activated' => ['compte', 'Compte activé par le club', 'Quand un responsable valide un compte en attente.',
                'Votre compte est activé - {club_name}',
                "<h2>Votre compte est activé</h2>\n$hi\n" . $p('Bonne nouvelle : le club a validé votre compte. Vous pouvez maintenant vous connecter.') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{login_url}\" $b>Me connecter</a></p>",
                ['login_url' => 'Lien de connexion'], [], []],
            'reset_pass' => ['compte', 'Mot de passe oublié', 'Quand un membre demande à réinitialiser son mot de passe.',
                'Réinitialisation de votre mot de passe - {club_name}',
                "<h2>Mot de passe oublié</h2>\n$hi\n" . $p('Vous avez demandé à réinitialiser votre mot de passe.') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{reset_url}\" $b>Choisir un nouveau mot de passe</a></p>\n<p style=\"color:#6b7280;font-size:13px\">Ce lien est valable <strong>1 heure</strong>. Si vous n'avez rien demandé, ignorez cet email.</p>",
                ['reset_url' => 'Lien pour choisir un nouveau mot de passe'], [], ['reset_url' => '{site_url}/reset-password?token=exemple']],
            'login_code' => ['compte', 'Code de connexion (double authentification)', 'À la connexion sur un nouvel appareil, si la double authentification est active.',
                'Code de connexion : {code} - {club_name}',
                "$hi\n" . $p('Voici votre code de connexion :') . "\n<p style=\"font-size:32px;font-weight:800;letter-spacing:.35em;margin:8px 0 16px\">{code}</p>\n<p style=\"color:#6b7280\">Il est valable 10 minutes. Si vous n'êtes pas à l'origine de cette connexion, changez votre mot de passe : quelqu'un le connaît.</p>",
                ['code' => 'Code à 6 chiffres'], [], ['code' => '482913']],
            'twofa_changed' => ['compte', 'Double authentification activée / désactivée', 'Quand un membre change ce réglage de sécurité.',
                'Sécurité de votre compte - {club_name}',
                "$hi\n" . $p('La double authentification par email vient d\'être <strong>{state}</strong> sur votre compte.') . "\n<p style=\"color:#6b7280\">Si ce n'est pas vous, changez immédiatement votre mot de passe et prévenez le club.</p>",
                ['state' => '« activée » ou « désactivée »'], [], ['state' => 'activée']],
            'license_expiring' => ['compte', 'Licence bientôt expirée', '30 jours puis 7 jours avant la fin de la licence (rappels automatiques).',
                'Votre licence expire bientôt - {club_name}',
                "$hi\n" . $p('Votre licence expire le <strong>{expiry_date}</strong> (dans {days} jours). Pensez à la renouveler auprès de la FFM, puis à déposer la nouvelle sur votre espace membre.') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{license_url}\" $b>Mettre à jour ma licence</a></p>",
                ['expiry_date' => 'Date de fin', 'days' => 'Nombre de jours restants', 'license_url' => 'Lien vers l\'espace licence'], [], ['expiry_date' => '15/01/2027', 'days' => '30']],
            'license_expired' => ['compte', 'Licence expirée', 'Le lendemain de la fin de la licence.',
                'Votre licence a expiré - {club_name}',
                "$hi\n" . $p('Votre licence a expiré le <strong>{expiry_date}</strong>. Pensez à la renouveler auprès de la FFM puis à déposer la nouvelle sur votre espace membre pour continuer à rouler.') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{license_url}\" $b>Mettre à jour ma licence</a></p>",
                ['expiry_date' => 'Date de fin', 'license_url' => 'Lien vers l\'espace licence'], [], ['expiry_date' => '14/12/2026']],

            // ── Boutique ────────────────────────────────────────
            'order' => ['boutique', 'Commande confirmée', 'Juste après une commande (avec la facture en pièce jointe si elle existe).',
                'Commande #{order_id} confirmée - {club_name}',
                "<h2>Commande confirmée</h2>\n$hi\n" . $p('Votre commande <strong>#{order_id}</strong> a bien été enregistrée.') . "\n{payment_info}\n" . $p('<strong>{delivery}</strong>') . "\n{items}\n{invoice_note}\n<p style=\"color:#94a3b8;font-size:13px;margin-top:24px\">Merci de votre confiance - {club_name}</p>",
                ['order_id' => 'Numéro de commande', 'total' => 'Montant total', 'delivery' => 'Retrait ou adresse d\'envoi', 'items' => 'Tableau des articles', 'payment_info' => 'Consignes de paiement (paiement sur place / virement)', 'invoice_note' => 'Mention de la facture jointe'],
                ['items', 'payment_info', 'invoice_note'], ['order_id' => '1042', 'total' => '45,00 €', 'delivery' => 'Retrait : au club, le samedi matin', 'items' => self::sampleItems(), 'payment_info' => '', 'invoice_note' => '<p style="color:#64748b;font-size:14px">Votre facture est jointe à cet email.</p>']],
            'order_paid' => ['boutique', 'Paiement reçu', 'Quand un paiement en ligne est confirmé.',
                'Paiement reçu - commande #{order_id}',
                "$hi\n" . $p('Nous avons bien reçu votre paiement de <strong>{total}</strong> pour la commande <strong>#{order_id}</strong>. Merci !'),
                ['order_id' => 'Numéro de commande', 'total' => 'Montant'], [], ['order_id' => '1042', 'total' => '45,00 €']],
            'order_status' => ['boutique', 'Commande : changement d\'étape', 'Quand vous passez une commande en « Payée », « Remise au client » ou « Expédiée ».',
                'Commande #{order_id} {status} - {club_name}',
                "$hi\n" . $p('Votre commande <strong>#{order_id}</strong> ({total}) est maintenant <strong>{status}</strong>.') . "\n{details}",
                ['order_id' => 'Numéro de commande', 'total' => 'Montant', 'status' => 'Nouvelle étape (payée, remise au client…)', 'details' => 'Précisions (retrait, suivi du colis…)'],
                ['details'], ['order_id' => '1042', 'total' => '45,00 €', 'status' => 'payée', 'details' => '<p>Elle est en cours de préparation.</p>']],
            'order_shipped' => ['boutique', 'Commande expédiée (avec suivi)', 'Quand vous ajoutez un numéro de suivi et marquez la commande expédiée.',
                'Commande #{order_id} expédiée - {club_name}',
                "<h2>Votre commande est en route</h2>\n$hi\n" . $p('Votre commande <strong>#{order_id}</strong> vient d\'être expédiée ({carrier}).') . "\n" . $p('Numéro de suivi : <strong>{tracking}</strong>') . "\n{tracking_link}",
                ['order_id' => 'Numéro de commande', 'carrier' => 'Transporteur', 'tracking' => 'Numéro de suivi', 'tracking_link' => 'Bouton « Suivre mon colis »'],
                ['tracking_link'], ['order_id' => '1042', 'carrier' => 'Colissimo', 'tracking' => '6A12345678901', 'tracking_link' => '<p><a href="#">Suivre mon colis</a></p>']],
            'order_cancelled' => ['boutique', 'Commande annulée par le club', 'Quand vous annulez (ou remboursez) une commande.',
                '{cancel_title} - commande #{order_id}',
                "<h2>{cancel_title}</h2>\n$hi\n" . $p('Votre commande <strong>#{order_id}</strong> a été annulée. Voici le récapitulatif :') . "\n{items}\n{refund}\n<p style=\"color:#64748b;font-size:14px;margin-top:16px\">Pour toute question, contactez-nous à <a href=\"mailto:{club_email}\">{club_email}</a>.</p>",
                ['order_id' => 'Numéro de commande', 'cancel_title' => '« Commande annulée » ou « Commande annulée et remboursée »', 'total' => 'Montant', 'items' => 'Tableau des articles', 'refund' => 'Information sur le remboursement', 'club_email' => 'Email du club'],
                ['items', 'refund'], ['order_id' => '1042', 'cancel_title' => 'Commande annulée', 'total' => '45,00 €', 'items' => self::sampleItems(), 'refund' => '']],
            'order_expired' => ['boutique', 'Commande annulée (paiement non finalisé)', 'Quand un paiement en ligne n\'a pas été terminé dans le délai prévu.',
                'Commande #{order_id} annulée - {club_name}',
                "$hi\n" . $p('Le paiement de votre commande <strong>#{order_id}</strong> ({total}) n\'a pas été finalisé. La commande a donc été annulée et les articles remis en vente.') . "\n" . $p('Aucune somme n\'a été prélevée. Vous pouvez repasser commande quand vous le souhaitez.'),
                ['order_id' => 'Numéro de commande', 'total' => 'Montant'], [], ['order_id' => '1042', 'total' => '45,00 €']],

            // ── Réservations et planning ────────────────────────
            'booking_ok' => ['resa', 'Réservation confirmée', 'Quand un membre réserve un créneau validé automatiquement.',
                'Réservation confirmée - {slot_title}',
                "<h2>Réservation confirmée</h2>\n$hi\n" . $p('Votre réservation pour <strong>{slot_title}</strong> est confirmée.') . "\n" . $p('{slot_date}') . "\n{details}",
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Date et heure', 'details' => 'Informations données à la réservation'],
                ['details'], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 à 09:00', 'details' => '']],
            'booking_pending' => ['resa', 'Demande de réservation reçue (à valider)', 'Quand un membre réserve un créneau validé à la main par le club.',
                'Demande d\'inscription reçue - {slot_title}',
                "<h2>Demande en cours d'examen</h2>\n$hi\n" . $p('Votre demande d\'inscription pour <strong>{slot_title}</strong> ({slot_date}) a bien été reçue.') . "\n" . $p('Elle sera examinée par un responsable. Vous recevrez un email de confirmation ou de refus.') . "\n{details}",
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Date et heure', 'details' => 'Informations données à la réservation'],
                ['details'], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 à 09:00', 'details' => '']],
            'booking_wait' => ['resa', 'Liste d\'attente', 'Quand le créneau est complet et que le membre est placé en liste d\'attente.',
                'Liste d\'attente - {slot_title}',
                "$hi\n" . $p('Le créneau <strong>{slot_title}</strong> ({slot_date}) est complet : vous êtes inscrit(e) en <strong>liste d\'attente</strong>.') . "\n" . $p('Nous vous préviendrons par email si une place se libère.') . "\n{details}",
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Date et heure', 'details' => 'Informations données à la réservation'], ['details'], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 à 09:00', 'details' => '']],
            'booking_validated' => ['resa', 'Réservation validée par le club', 'Quand un responsable accepte une demande de réservation.',
                'Inscription confirmée - {slot_title}',
                "<h2>Inscription confirmée</h2>\n$hi\n" . $p('Votre inscription pour <strong>{slot_title}</strong> ({slot_date}) a été <strong>confirmée</strong> par le club.'),
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Date et heure'], [], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 à 09:00']],
            'booking_cancelled' => ['resa', 'Réservation annulée par le club', 'Quand un responsable annule ou refuse une réservation.',
                'Inscription annulée - {slot_title}',
                "<h2>Inscription annulée</h2>\n$hi\n" . $p('Votre inscription pour <strong>{slot_title}</strong> ({slot_date}) a été <strong>annulée</strong>.') . "\n" . $p('Si vous pensez qu\'il s\'agit d\'une erreur, contactez le club.'),
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Date et heure'], [], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 à 09:00']],
            'booking_promoted' => ['resa', 'Place libérée (sortie de liste d\'attente)', 'Quand une place se libère et que le premier de la liste d\'attente est inscrit.',
                'Place libérée - {slot_title}',
                "<h2>Une place s'est libérée !</h2>\n$hi\n" . $p('Bonne nouvelle : une place s\'est libérée pour <strong>{slot_title}</strong> ({slot_date}).') . "\n" . $p('Votre inscription est maintenant <strong>confirmée</strong>.'),
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Date et heure'], [], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 à 09:00']],
            'slot_moved' => ['resa', 'Créneau déplacé', 'Quand vous changez la date ou l\'heure d\'un créneau qui a des inscrits.',
                'Changement : {slot_title} - {club_name}',
                "$hi\n" . $p('Le créneau <strong>{slot_title}</strong> auquel vous êtes inscrit(e) a changé : il a maintenant lieu le <strong>{slot_date}</strong>.'),
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Nouvelle date et heure'], [], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 09:00 - 12:00']],
            'slot_deleted' => ['resa', 'Créneau annulé', 'Quand vous supprimez un créneau qui a des inscrits.',
                'Annulation : {slot_title} - {club_name}',
                "$hi\n" . $p('Le créneau <strong>{slot_title}</strong> du {slot_date} est annulé.'),
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Date et heure'], [], ['slot_title' => 'Roulage adultes', 'slot_date' => 'samedi 19/12/2026 09:00 - 12:00']],
            'slot_reminder' => ['resa', 'Rappel la veille', 'La veille d\'un créneau réservé (rappel automatique).',
                'Rappel : {slot_title} demain - {club_name}',
                "<h2>À demain sur la piste !</h2>\n$hi\n" . $p('Petit rappel : vous êtes inscrit(e) à <strong>{slot_title}</strong>, {slot_date}.') . "\n" . $p('Pensez à votre licence, votre équipement et à vérifier la météo. En cas d\'empêchement, annulez votre réservation pour libérer la place.') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{planning_url}\" $b>Voir le planning</a></p>",
                ['slot_title' => 'Nom du créneau', 'slot_date' => 'Quand (demain …)', 'planning_url' => 'Lien vers le planning'], [], ['slot_title' => 'Roulage adultes', 'slot_date' => 'demain samedi 19 décembre de 09h00 à 12h00']],

            // ── Galerie, forum, tombola, bénévoles ──────────────
            'forum_reply' => ['membres', 'Nouvelle réponse sur le forum', 'Quand quelqu\'un répond à une discussion lancée par le membre.',
                'Nouvelle réponse - {topic_title}',
                "<h2>Nouvelle réponse sur votre discussion</h2>\n$hi\n" . $p('Quelqu\'un a répondu à votre discussion : <strong>{topic_title}</strong>') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{topic_url}\" $b>Voir la réponse</a></p>",
                ['topic_title' => 'Titre de la discussion', 'topic_url' => 'Lien vers la discussion'], [], ['topic_title' => 'Sortie du dimanche']],
            'gallery_new' => ['membres', 'Nouvel album photos', 'Quand vous publiez un nouvel album et choisissez de prévenir les membres.',
                'Nouvel album : {folder_name} - {club_name}',
                "<h2>Nouvel album photos</h2>\n$hi\n" . $p('Un nouvel album photos a été ajouté : <strong>{folder_name}</strong>') . "\n<p style=\"text-align:center;margin:26px 0\"><a href=\"{folder_url}\" $b>Voir les photos</a></p>",
                ['folder_name' => 'Nom de l\'album', 'folder_url' => 'Lien vers l\'album'], [], ['folder_name' => 'Course de Cabannes 2026']],
            'gallery_published' => ['membres', 'Photos proposées : publiées', 'Quand vous acceptez des photos proposées par un membre.',
                'Vos photos sont en ligne - {club_name}',
                "$hi\n" . $p('Merci ! {count} de vos photos ont été publiées dans l\'album <strong>{folder_name}</strong>.') . "\n<p><a href=\"{folder_url}\">Voir l'album</a></p>",
                ['count' => 'Nombre de photos', 'folder_name' => 'Nom de l\'album', 'folder_url' => 'Lien vers l\'album'], [], ['count' => '6', 'folder_name' => 'Course de Cabannes 2026']],
            'gallery_rejected' => ['membres', 'Photos proposées : non retenues', 'Quand vous refusez des photos proposées par un membre.',
                'Votre proposition de photos - {club_name}',
                "$hi\n" . $p('Merci pour votre envoi. Ces photos n\'ont pas été retenues pour la galerie.') . "\n{note}",
                ['note' => 'Votre message (si vous en avez écrit un)'], ['note'], ['note' => '<p><em>Photos trop floues, désolé !</em></p>']],
            'tombola_win' => ['membres', 'Gagnant de la tombola', 'Quand le tirage désigne un gagnant.',
                'Vous avez gagné la tombola - {tombola_name}',
                "<h2>Félicitations {firstname} !</h2>\n" . $p('Vous avez remporté la tombola <strong>{tombola_name}</strong>. Contactez-nous pour récupérer votre lot !'),
                ['tombola_name' => 'Nom de la tombola'], [], ['tombola_name' => 'Tombola de Noël']],
            'volunteer_reminder' => ['membres', 'Rappel bénévole', 'La veille d\'un événement où le bénévole est inscrit.',
                'Rappel bénévole - {event_title}',
                "<h2>Rappel : c'est demain !</h2>\n$hi\n" . $p('Vous participez à <strong>{event_title}</strong> le {event_date}.') . "\n" . $p('Merci pour votre aide !'),
                ['event_title' => 'Événement', 'event_date' => 'Date et heure'], [], ['event_title' => 'Course régionale', 'event_date' => '20/12/2026 08:00']],

            // ── Formulaire de contact ───────────────────────────
            'contact_message' => ['contact', 'Message reçu par le formulaire', 'Envoyé dans la boîte mail du club à chaque message du formulaire de contact (« Répondre » écrit au visiteur).',
                'Message du site : {subject}',
                "<p style=\"color:#64748b;font-size:13px;margin-top:0\">Message envoyé depuis le formulaire de contact du site. Cliquez sur « Répondre » pour écrire directement à {name}.</p>\n" . $p('<strong>De :</strong> {name} &lt;{email}&gt;') . "\n{phone}\n" . $p('<strong>Sujet :</strong> {subject}') . "\n<div style=\"background:#f8fafc;padding:16px;border-radius:8px;white-space:pre-wrap\">{message}</div>",
                ['name' => 'Nom du visiteur', 'email' => 'Son email', 'phone' => 'Ligne « Téléphone » (si donné)', 'subject' => 'Sujet', 'message' => 'Son message'],
                ['phone'], ['name' => 'Paul Durand', 'email' => 'paul@exemple.fr', 'phone' => '<p><strong>Téléphone :</strong> 06 11 22 33 44</p>', 'subject' => 'Licence enfant', 'message' => "Bonjour,\nje voudrais inscrire mon fils de 8 ans."]],

            // ── Alertes aux responsables ────────────────────────
            'admin_order' => ['alertes', 'Nouvelle commande', 'À chaque commande (si « Me prévenir » est activé dans L\'essentiel).',
                'Nouvelle commande #{order_id} - {total}',
                $p('Nouvelle commande de <strong>{customer}</strong>.') . "\n" . $p('{delivery}') . "\n" . $p('Montant : <strong>{total}</strong> - Paiement : {payment}') . "\n{details}",
                ['order_id' => 'Numéro', 'customer' => 'Client', 'total' => 'Montant', 'delivery' => 'Retrait ou envoi (+ message du client)', 'payment' => 'Moyen de paiement', 'details' => 'Facture'],
                ['details'], ['order_id' => '1042', 'customer' => 'Paul Durand', 'total' => '45,00 €', 'delivery' => 'Retrait au club', 'payment' => 'sur place / virement', 'details' => '']],
            'admin_paid' => ['alertes', 'Commande payée en ligne', 'Quand un paiement en ligne est confirmé.',
                'Commande #{order_id} payée en ligne',
                $p('Le paiement de la commande <strong>#{order_id}</strong> ({total}) a été vérifié et encaissé. La commande est passée en « payée ».'),
                ['order_id' => 'Numéro', 'total' => 'Montant'], [], ['order_id' => '1042', 'total' => '45,00 €']],
            'admin_stock' => ['alertes', 'Stock bas', 'Quand un article (ou une taille) passe sous le seuil d\'alerte.',
                '{stock_title} : {product}',
                $p('<strong>{product}</strong> : {stock_state}') . "\n" . $p('Pensez à recommander auprès du fournisseur.'),
                ['product' => 'Article (et taille)', 'stock_title' => '« Bientôt épuisé » ou « Épuisé »', 'stock_state' => 'Quantité restante'], [], ['product' => 'Maillot 2027 (M)', 'stock_title' => 'Bientôt épuisé', 'stock_state' => 'il n\'en reste que 2.']],
            'admin_booking' => ['alertes', 'Nouvelle réservation', 'À chaque réservation d\'un créneau.',
                'Nouvelle réservation : {slot_title}',
                $p('<strong>{who}</strong> a réservé <strong>{slot_title}</strong> ({slot_date}).') . "\n" . $p('Réservation {state}.'),
                ['who' => 'Qui', 'slot_title' => 'Créneau', 'slot_date' => 'Date', 'state' => 'confirmée / à valider / en liste d\'attente'], [], ['who' => 'Paul Durand', 'slot_title' => 'Roulage adultes', 'slot_date' => '19/12/2026 09:00', 'state' => 'confirmée']],
            'admin_register' => ['alertes', 'Nouvelle inscription', 'À chaque création de compte.',
                'Nouvelle inscription : {member}',
                $p('<strong>{member}</strong> ({email}) vient de créer un compte{via}.') . "\n" . $p('{account_state}'),
                ['member' => 'Nom', 'email' => 'Email', 'via' => '« avec Google… » si connexion externe', 'account_state' => 'État du compte'], [], ['member' => 'Paul Durand', 'email' => 'paul@exemple.fr', 'via' => '', 'account_state' => 'Le compte est déjà actif.']],
            'admin_contact' => ['alertes', 'Nouveau message de contact', 'À chaque message du formulaire, pour les autres adresses d\'alerte que la boîte du club.',
                'Nouveau message : {subject}',
                $p('<strong>De :</strong> {name} &lt;{email}&gt;') . "\n{phone}\n" . $p('<strong>Sujet :</strong> {subject}') . "\n<div style=\"background:#f8fafc;padding:16px;border-radius:8px;white-space:pre-wrap\">{message}</div>\n{warning}",
                ['name' => 'Nom', 'email' => 'Email', 'phone' => 'Téléphone', 'subject' => 'Sujet', 'message' => 'Message', 'warning' => 'Avertissement si le message n\'a pas pu arriver dans la boîte'],
                ['phone', 'warning'], ['name' => 'Paul Durand', 'email' => 'paul@exemple.fr', 'phone' => '', 'subject' => 'Licence enfant', 'message' => 'Bonjour…', 'warning' => '']],
            'admin_gallery' => ['alertes', 'Photos proposées par un membre', 'Quand un membre propose des photos pour la galerie.',
                'Galerie : nouvelle proposition de photos',
                $p('<strong>{member}</strong> propose {count} photo(s) {album}.'),
                ['member' => 'Membre', 'count' => 'Nombre de photos', 'album' => 'Pour quel album'], [], ['member' => 'Paul Durand', 'count' => '6', 'album' => 'pour un album existant']],
            'admin_whatsapp' => ['alertes', 'Nouveau message WhatsApp', 'Quand quelqu\'un écrit au numéro WhatsApp du club (si les messages arrivent dans l\'administration).',
                'WhatsApp : message de {name}',
                $p('<strong>{name}</strong> ({phone}) vous a écrit sur WhatsApp :') . "\n<div style=\"background:#f0fdf4;padding:16px;border-radius:8px;white-space:pre-wrap\">{message}</div>\n" . $p('<span style="color:#64748b;font-size:13px">Vous pouvez répondre depuis l\'administration pendant 24 h.</span>'),
                ['name' => 'Nom WhatsApp', 'phone' => 'Numéro', 'message' => 'Message'], [], ['name' => 'Paul', 'phone' => '+33 6 12 34 56 78', 'message' => 'Bonjour, la piste est ouverte samedi ?']],
            'volunteer_joined' => ['alertes', 'Nouveau bénévole inscrit', 'Quand un bénévole s\'inscrit à un événement.',
                'Bénévole inscrit - {event_title}',
                "<h2>Nouveau bénévole</h2>\n" . $p('<strong>{member}</strong> participe à <strong>{event_title}</strong>.'),
                ['member' => 'Bénévole', 'event_title' => 'Événement'], [], ['member' => 'Paul Durand', 'event_title' => 'Course régionale']],
            'delete_request' => ['alertes', 'Demande de suppression de compte (RGPD)', 'Quand un membre demande la suppression de son compte.',
                'Demande de suppression - {member}',
                $p('<strong>{member}</strong> ({email}) demande la suppression de son compte.') . "\n" . $p('Motif : {reason}'),
                ['member' => 'Membre', 'email' => 'Email', 'reason' => 'Motif donné'], [], ['member' => 'Paul Durand', 'email' => 'paul@exemple.fr', 'reason' => 'Je déménage.']],
        ];
        $out = [];
        foreach ($m as $k => [$g, $label, $when, $subject, $body, $vars, $html, $sample]) {
            $out[$k] = ['group' => $g, 'label' => $label, 'when' => $when, 'subject' => $subject, 'body' => $body,
                'vars' => ['firstname' => 'Prénom du destinataire'] + $vars + self::AUTO, 'html' => $html, 'sample' => $sample];
            if ($g === 'alertes' || $k === 'contact_message') unset($out[$k]['vars']['firstname']);
        }
        return self::$all = $out;
    }

    /** Variables disponibles dans tous les emails */
    public const AUTO = ['club_name' => 'Nom du club', 'site_url' => 'Adresse du site', 'club_email' => 'Email du club', 'accent' => 'Couleur du bandeau (pour vos boutons)'];

    public static function has(string $key): bool { return isset(self::all()[$key]); }

    /** Objet et contenu (avant mise en page) d'un email, avec les textes du club s'ils ont été modifiés */
    public static function build(string $key, array $vars, bool $useDefault = false): array
    {
        $d = self::all()[$key] ?? null;
        if (!$d) return ['', ''];
        [$subject, $body] = $useDefault ? ['', ''] : self::custom($key);
        $customBody = $body !== '';
        return self::render($key, $subject !== '' ? $subject : $d['subject'], $customBody ? $body : $d['body'], $vars, $customBody);
    }

    /** Remplace les variables d'un objet et d'un contenu donnés ; $clean : texte écrit par le club, nettoyé */
    public static function render(string $key, string $subject, string $body, array $vars, bool $clean = true): array
    {
        $d = self::all()[$key] ?? ['html' => []];
        $origin = class_exists('Seo') ? Seo::origin() : '';
        $accent = (string)(Config::get('email_header_color', '') ?: Config::get('primary_color', '#1d4ed8'));
        $vars += [
            'club_name' => (string)Config::get('club_name', ''), 'site_url' => $origin, 'club_email' => (string)Config::get('club_email', ''),
            'accent' => preg_match('/^#[0-9a-f]{3,8}$/i', $accent) ? $accent : '#1d4ed8',
            'login_url' => $origin . u('/login'), 'license_url' => $origin . u('/membre/licence'), 'planning_url' => $origin . u('/planning'),
        ];
        $txt = []; $htm = [];
        foreach ($vars as $k => $v) {
            $v = (string)$v;
            $txt['{' . $k . '}'] = in_array($k, $d['html'], true) ? trim(html_entity_decode(strip_tags($v), ENT_QUOTES, 'UTF-8')) : $v;
            $htm['{' . $k . '}'] = in_array($k, $d['html'], true) ? $v : nl2br(htmlspecialchars($v, ENT_QUOTES, 'UTF-8'), false);
        }
        $subject = trim(preg_replace('/\s+/', ' ', strtr($subject, $txt)));
        $body = strtr($body, $htm);
        // Titres sans style : présentation par défaut (les messageries ignorent les feuilles de style)
        $body = str_replace(['<h2>', '<h3>'], ['<h2 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:#111827">', '<h3 style="margin:18px 0 10px;font-size:17px;color:#111827">'], $body);
        // Le texte écrit par le club est nettoyé (pas de script) ; les textes d'origine restent tels quels
        if ($clean && class_exists('Security')) $body = Security::cleanHtml($body);
        return [$subject, $body];
    }

    /** Deux textes identiques, aux espaces et retours à la ligne près */
    public static function sameText(string $a, string $b): bool { return self::norm($a) === self::norm($b); }

    /** Textes enregistrés par le club : [objet, contenu] ('' = texte d'origine) */
    public static function custom(string $key): array
    {
        $subject = trim((string)Config::get('mail_tpl_subject_' . $key, ''));
        $body    = trim((string)Config::get('mail_tpl_body_' . $key, ''));
        // Textes d'exemple de l'ancienne page (enregistrés sans être modifiés) : ignorés
        if ($body !== '' && isset(self::LEGACY[$key]) && self::norm($body) === self::norm(self::LEGACY[$key][1])) {
            $body = '';
            $club = (string)Config::get('club_name', 'Mon Club');
            if (self::norm($subject) === self::norm(str_replace('{club}', $club, self::LEGACY[$key][0]))) $subject = '';
        }
        return [$subject, $body];
    }

    private static function norm(string $s): string { return preg_replace('/\s+/', ' ', trim(str_replace("\r", '', $s))); }

    /** Exemples affichés par l'ancienne page « Modèles d'emails » (avant 3.9.23) */
    private const LEGACY = [
        'welcome'     => ["Bienvenue chez {club} !", "<h2>Bienvenue {firstname} !</h2>\n<p>Votre compte sur <strong>{club_name}</strong> a été créé avec succès.</p>\n<p><a href=\"{verify_url}\">Cliquez ici pour vérifier votre email</a></p>"],
        'order'       => ["Votre commande est confirmée — {club}", "<h2>Commande confirmée</h2>\n<p>Bonjour {firstname}, votre commande #{order_id} pour un total de {total} a bien été reçue.</p>"],
        'forum_reply' => ["Nouvelle réponse à votre sujet — {club}", "<h2>Nouvelle réponse</h2>\n<p>Bonjour {firstname}, quelqu'un a répondu à votre sujet <strong>{topic_title}</strong>.</p>\n<p><a href=\"{topic_url}\">Voir la réponse</a></p>"],
        'gallery_new' => ["Nouvelle galerie publiée — {club}", "<h2>Nouvelle galerie</h2>\n<p>Bonjour {firstname}, un nouvel album <strong>{folder_name}</strong> vient d'être publié.</p>\n<p><a href=\"{folder_url}\">Voir les photos</a></p>"],
        'booking_ok'  => ["Réservation confirmée — {club}", "<h2>Réservation confirmée</h2>\n<p>Bonjour {firstname}, votre inscription pour <strong>{slot_title}</strong> le {slot_date} est confirmée.</p>"],
        'booking_wait'=> ["Liste d'attente — {club}", "<h2>Liste d'attente</h2>\n<p>Bonjour {firstname}, vous êtes sur liste d'attente pour <strong>{slot_title}</strong>. Vous serez notifié si une place se libère.</p>"],
        'reset_pass'  => ["Réinitialisation de votre mot de passe — {club}", "<h2>Réinitialisation du mot de passe</h2>\n<p>Bonjour {firstname}, <a href=\"{reset_url}\">cliquez ici</a> pour choisir un nouveau mot de passe. Ce lien expire dans 1 heure.</p>"],
    ];

    /** Envoie un email du catalogue, dans la présentation du club */
    public static function send(string $key, string $to, string $toName, array $vars, array $opt = []): bool
    {
        if (!self::has($key) || $to === '') return false;
        [$subject, $body] = self::build($key, $vars + ['firstname' => $toName]);
        $ok = Mailer::send($to, $toName, $subject, Mailer::template($subject, $body), (string)($opt['reply_to'] ?? ''), (string)($opt['reply_name'] ?? ''), (array)($opt['files'] ?? []));
        self::notifyMember($key, $to, $vars);
        return $ok;
    }

    /** Ces emails donnent aussi une notification au membre (espace membre + son téléphone s'il l'a activée) : [type, texte, lien] */
    private const MEMBER_NOTIF = [
        'booking_ok'         => ['booking', 'Réservation confirmée : {slot_title}, {slot_date}', '/membre/reservations'],
        'booking_pending'    => ['booking', 'Demande de réservation reçue, le club va la valider : {slot_title}, {slot_date}', '/membre/reservations'],
        'booking_wait'       => ['booking', "Vous êtes en liste d'attente : {slot_title}, {slot_date}", '/membre/reservations'],
        'booking_validated'  => ['booking', 'Réservation validée par le club : {slot_title}, {slot_date}', '/membre/reservations'],
        'booking_cancelled'  => ['booking', 'Réservation annulée : {slot_title}, {slot_date}', '/membre/reservations'],
        'booking_promoted'   => ['booking', "Une place s'est libérée, vous êtes inscrit : {slot_title}, {slot_date}", '/membre/reservations'],
        'slot_reminder'      => ['booking', 'Rappel : {slot_title}, {slot_date}', '/membre/reservations'],
        'gallery_published'  => ['info', 'Vos photos sont en ligne dans l\'album « {folder_name} »', '{folder_url}'],
        'gallery_rejected'   => ['info', "Votre proposition de photos n'a pas été retenue.", '/galerie'],
        'forum_reply'        => ['message', 'Nouvelle réponse sur le forum : {topic_title}', '{topic_url}'],
        'tombola_win'        => ['info', 'Vous avez gagné la tombola « {tombola_name} » !', '/tombola'],
        'license_expiring'   => ['licence', 'Votre licence expire le {expiry_date}.', '/membre/licence'],
        'license_expired'    => ['licence', 'Votre licence a expiré le {expiry_date}.', '/membre/licence'],
        'volunteer_reminder' => ['info', 'Rappel bénévole : {event_title}, {event_date}', '/benevole'],
    ];

    private static function notifyMember(string $key, string $to, array $vars): void
    {
        if (!isset(self::MEMBER_NOTIF[$key]) || !class_exists('Community')) return;
        try {
            $uid = (int)Database::scalar("SELECT id FROM cc_users WHERE email=? LIMIT 1", [$to]);
            if (!$uid) return;
            [$type, $text, $url] = self::MEMBER_NOTIF[$key];
            $map = [];
            foreach ($vars as $k => $v) if (is_scalar($v)) $map['{' . $k . '}'] = trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES, 'UTF-8'));
            $text = trim(preg_replace('/\s+/', ' ', strtr($text, $map)), ' ,');
            // Lien du site : on garde seulement le chemin
            $url = strtr($url, $map);
            $origin = class_exists('Seo') ? Seo::origin() : '';
            if ($origin !== '' && str_starts_with($url, $origin)) $url = substr($url, strlen($origin));
            if (preg_match('~[?&]route=([^&]+)(.*)$~', $url, $m)) $url = '/' . ltrim(urldecode($m[1]), '/') . ($m[2] !== '' ? '?' . ltrim($m[2], '&') : '');
            if (!preg_match('~^/[a-zA-Z0-9/_\-?=&.%]*$~', $url)) $url = '/membre/notifications';
            Community::notify($uid, $type, $text, $url);
        } catch (Throwable $e) {}
    }

    /** Valeurs d'exemple (aperçu et email de test) */
    public static function sample(string $key): array
    {
        $d = self::all()[$key] ?? null;
        if (!$d) return [];
        $u = class_exists('Auth') && Auth::check() ? Auth::user() : [];
        $s = $d['sample'] + ['firstname' => $u['firstname'] ?? 'Paul'];
        $origin = class_exists('Seo') ? Seo::origin() : '';
        foreach ($s as $k => $v) $s[$k] = str_replace('{site_url}', $origin, (string)$v);
        foreach (['topic_url' => '/forum', 'folder_url' => '/galerie'] as $k => $path) if (isset($d['vars'][$k])) $s[$k] = $origin . u($path);
        return $s;
    }

    /** Tableau d'articles (commande, annulation) */
    public static function itemsTable(array $rows, array $totals): string
    {
        $h = "<table style='width:100%;border-collapse:collapse;margin:16px 0;font-size:14px'><thead><tr style='background:#f8fafc'><th style='padding:8px 12px;text-align:left'>Article</th><th style='padding:8px 12px;text-align:center'>Qté</th><th style='padding:8px 12px;text-align:right'>Prix</th></tr></thead><tbody>";
        foreach ($rows as [$name, $qty, $price]) $h .= "<tr><td style='padding:8px 12px;border-bottom:1px solid #f1f5f9'>{$name}</td><td style='padding:8px 12px;text-align:center;border-bottom:1px solid #f1f5f9'>{$qty}</td><td style='padding:8px 12px;text-align:right;border-bottom:1px solid #f1f5f9'>{$price}</td></tr>";
        $h .= '</tbody><tfoot>';
        $last = count($totals) - 1;
        foreach (array_values($totals) as $i => [$label, $amount]) {
            $st = $i === $last ? 'font-weight:700;border-top:2px solid #e2e8f0;padding:10px 12px' : 'padding:6px 12px';
            $h .= "<tr><td colspan='2' style='{$st}'>{$label}</td><td style='{$st};text-align:right'>{$amount}</td></tr>";
        }
        return $h . '</tfoot></table>';
    }

    private static function sampleItems(): string
    {
        return self::itemsTable([['Maillot 2027<br><small style="color:#64748b">Taille : M</small>', 1, '40,00 €'], ['Autocollant club', 2, '5,00 €']], [['Total', '45,00 €']]);
    }
}
