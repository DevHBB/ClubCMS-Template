<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Espace Membre
 * Routes : /membre, /membre/profil, /membre/licence, /membre/carte, /membre/commandes
 */

ob_start(); // Nécessaire pour header() dans export RGPD
Auth::require('member');
$user = Auth::user();
if (!$user) {
    // Session invalide - déconnecter proprement sans boucle
    session_destroy();
    header('Location: ' . u('/login'));
    exit;
}
// ── Facture d'une de mes commandes (PDF) ──────────────────────
if (isset($_GET['facture'])) {
    $invId = (int)Database::scalar("SELECT i.id FROM cc_invoices i JOIN cc_shop_orders o ON o.id=i.order_id WHERE i.order_id=? AND o.user_id=?", [(int)$_GET['facture'], Auth::id()]);
    if (!$invId) {
        // Commande sans facture (ancienne commande, ou facture pas encore créée) : on la crée
        $own = (int)Database::scalar("SELECT id FROM cc_shop_orders WHERE id=? AND user_id=?", [(int)$_GET['facture'], Auth::id()]);
        $invId = $own ? (int)Invoice::createForOrder($own) : 0;
    }
    if (!$invId) { http_response_code(404); exit('Facture introuvable'); }
    try {
        Invoice::generatePdf($invId, 'D');
    } catch (Throwable $e) {
        error_log('Facture ' . $invId . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        while (ob_get_level()) ob_end_clean();
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><div style="font-family:system-ui,sans-serif;max-width:520px;margin:12vh auto;padding:0 20px;color:#0f172a">'
            . '<h1 style="font-size:1.3rem">La facture n\'a pas pu être créée</h1><p style="color:#475569">Réessayez dans un instant. Si le problème continue, contactez le club.</p>'
            . (Perm::anyAccess() ? '<p style="background:#fef2f2;color:#991b1b;padding:10px 12px;border-radius:8px;font-size:.85rem">Détail pour les responsables : ' . htmlspecialchars($e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')') . '</p>' : '')
            . '<p><a href="' . htmlspecialchars(u('/membre/commandes')) . '">Retour à mes commandes</a></p></div>';
    }
    exit;
}
// ── Export RGPD ───────────────────────────────────────────────
if (isset($_GET['export_rgpd'])) {
    $uid = Auth::id();
    $data = [
        'compte'      => Database::one("SELECT id,firstname,lastname,email,phone,birthdate,address,city,zip,role,status,created_at FROM cc_users WHERE id=?", [$uid]),
        'commandes'   => Database::all("SELECT * FROM cc_shop_orders WHERE user_id=?", [$uid]),
        'messages_prives' => (function () use ($uid) { try { return Database::all("SELECT p.created_at, IF(p.from_id=?, 'envoyé', 'reçu') sens, CONCAT(u.firstname,' ',u.lastname) avec, p.body FROM cc_pm p LEFT JOIN cc_users u ON u.id=IF(p.from_id=?, p.to_id, p.from_id) WHERE p.from_id=? OR p.to_id=? ORDER BY p.id", [$uid, $uid, $uid, $uid]); } catch (Throwable $e) { return []; } })(),
        'discussion_club' => (function () use ($uid) { try { return Database::all("SELECT created_at, body FROM cc_member_chat WHERE user_id=? AND deleted=0 ORDER BY id", [$uid]); } catch (Throwable $e) { return []; } })(),
        'reservations'=> Database::all("SELECT s.title,s.date_start,b.status,b.created_at FROM cc_planning_bookings b JOIN cc_planning_slots s ON s.id=b.slot_id WHERE b.user_id=?", [$uid]),
        'forum'       => Database::all("SELECT t.title,p.content,p.created_at FROM cc_forum_posts p JOIN cc_forum_topics t ON t.id=p.topic_id WHERE p.user_id=?", [$uid]),
    ];
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="mes-donnees-'.date('Y-m-d').'.json"');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Annuler demande de suppression ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_delete']) && Auth::verifyCsrf()) {
    try { 
        Database::run("DELETE FROM cc_config WHERE `key`=? AND `group`='delete_requests'", 
            ['delete_request_'.Auth::id()]);
    } catch(Exception $e) {
        // Fallback si DELETE ne fonctionne pas
        Config::set('delete_request_'.Auth::id(), '', 'delete_requests');
    }
    $_SESSION['flash'] = ['type'=>'success','msg'=>'Votre demande de suppression a été annulée.'];
    Helpers::redirect(u('/membre/confidentialite'));
}

// ── Demande suppression compte ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_delete']) && Auth::verifyCsrf()) {
    $reason = Helpers::sanitize($_POST['delete_reason'] ?? '');
    Config::set('delete_request_' . Auth::id(), json_encode([
        'user_id' => Auth::id(), 'name' => $user['firstname'].' '.$user['lastname'],
        'email' => $user['email'], 'reason' => $reason, 'requested_at' => date('Y-m-d H:i:s'),
    ]), 'delete_requests');
    try {
        Mails::send('delete_request', (string)Config::get('club_email'), 'Responsable', ['member' => $user['firstname'].' '.$user['lastname'], 'email' => (string)$user['email'], 'reason' => $reason !== '' ? $reason : '(non précisé)']);
    } catch(Exception $e) {}
    $_SESSION['flash'] = ['type'=>'success','msg'=>'Votre demande a été envoyée. Un administrateur la traitera sous 30 jours.'];
    Helpers::redirect(u('/membre/confidentialite'));
}


$action = $segments[1] ?? 'dashboard';

// ── Membres du club, messages, notifications ──────────────────
$communityHtml = '';
if (in_array($action, ['annuaire', 'messages', 'notifications'], true)) require __DIR__ . '/community.php';
$cc = Community::counts((int)$user['id']);

// ── TÉLÉCHARGEMENT CARTE PDF — avant tout output HTML ─────────
if ($action === 'carte' && ($param === 'telecharger')) {
    if (!$user['member_card_hash']) {
        $hash = Helpers::memberCardHash($user['id']);
        Database::run("UPDATE cc_users SET member_card_hash=?, member_card_generated_at=NOW() WHERE id=?", [$hash, $user['id']]);
        $user['member_card_hash'] = $hash;
    }
    define('CARD_DOWNLOAD_MODE', true);
    include CC_ROOT . '/modules/members/card.php';
    exit;
}

// ── Traitement POST ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) {
    Helpers::json(['error' => 'CSRF invalide'], 403);
}

// Mise à jour du profil
// ── Sauvegarder les critères depuis le profil ──────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'profil' && isset($_POST['save_criteria'])) {
    $regCritSettings = json_decode(Config::get('registration_criteria','{}'),true)??[];
    foreach ($regCritSettings as $cid => $s) {
        if (!($s['display']??0)) continue;
        $val = trim($_POST['crit_'.$cid] ?? '');
        if ($val === '__other__') $val = trim($_POST['crit_'.$cid.'_other'] ?? '');
        if ($val !== '') {
            try {
                Database::run(
                    "INSERT INTO cc_planning_criteria_values (user_id,criteria_id,value) VALUES (?,?,?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)",
                    [Auth::id(), (int)$cid, $val]
                );
            } catch(Exception $e) {}
        } else {
            try { Database::run("DELETE FROM cc_planning_criteria_values WHERE user_id=? AND criteria_id=?", [Auth::id(), (int)$cid]); } catch(Exception $e) {}
        }
    }
    $_SESSION['flash'] = ['type'=>'success','msg'=>'Vos informations ont été mises à jour.'];
    Helpers::redirect(u('/membre/profil'));
}

// ── Comptes Google / Facebook / Discord reliés ─────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'profil' && isset($_POST['oauth_unlink'])) {
    $prov = (string)$_POST['oauth_unlink'];
    if (class_exists('OAuth') && isset(OAuth::PROVIDERS[$prov])) {
        Database::run("DELETE FROM cc_user_identities WHERE user_id=? AND provider=?", [$user['id'], $prov]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Compte ' . OAuth::PROVIDERS[$prov]['label'] . ' détaché. Pour vous connecter, utilisez votre email et votre mot de passe (« Mot de passe oublié » si vous n\'en avez pas).'];
    }
    Helpers::redirect(u('/membre/profil'));
}

// ── Double authentification (facultative) ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'profil' && isset($_POST['twofa_action'])) {
    $row = Database::one("SELECT password, twofa_enabled FROM cc_users WHERE id=?", [$user['id']]);
    $act = $_POST['twofa_action'];
    if ($act === 'forget_devices') {
        Auth::forgetDevices((int)$user['id']);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Les appareils de confiance devront de nouveau saisir un code.'];
    } elseif (Security::tooManyAttempts('pwd_confirm', (string)$user['id'], 6, 15)) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Trop de tentatives. Réessayez dans 15 minutes.'];
    } elseif (!$row || !password_verify((string)($_POST['current_password'] ?? ''), (string)$row['password'])) {
        Security::recordAttempt('pwd_confirm', (string)$user['id']);
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Mot de passe incorrect.'];
    } else {
        $on = $act === 'enable' ? 1 : 0;
        Database::run("UPDATE cc_users SET twofa_enabled=? WHERE id=?", [$on, $user['id']]);
        Auth::forgetDevices((int)$user['id']);
        if (class_exists('ActivityLog')) ActivityLog::log($on ? '2fa_enabled' : '2fa_disabled', 'user', (int)$user['id'], []);
        try {
            Mails::send('twofa_changed', (string)$user['email'], (string)$user['firstname'], ['state' => $on ? 'activée' : 'désactivée']);
        } catch (Throwable $e) {}
        $_SESSION['flash'] = ['type' => 'success', 'msg' => $on ? 'Double authentification activée : un code vous sera demandé à chaque connexion sur un nouvel appareil.' : 'Double authentification désactivée.'];
    }
    Helpers::redirect(u('/membre/profil'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'profil') {
    $fields = [
        'firstname' => Helpers::sanitize($_POST['firstname'] ?? ''),
        'lastname'  => Helpers::sanitize($_POST['lastname'] ?? ''),
        'phone'     => Helpers::sanitize($_POST['phone'] ?? ''),
        'birthdate' => ($_POST['birthdate'] ?? '') ?: null,
        'address'   => Helpers::sanitize($_POST['address'] ?? ''),
        'city'      => Helpers::sanitize($_POST['city'] ?? ''),
        'zip'       => Helpers::sanitize($_POST['zip'] ?? ''),
        'country'   => Helpers::sanitize($_POST['country'] ?? 'France'),
    ];
    if (isset($_POST['profile_form'])) {
        $fields['public_profile'] = !empty($_POST['public_profile']) ? 1 : 0;
        $fields['allow_pm'] = !empty($_POST['allow_pm']) ? 1 : 0;
        $fields['bio'] = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST['bio'] ?? '')))), 0, 300) ?: null;
        // ce que le membre accepte de montrer sur sa fiche (seulement des infos qui existent)
        $okKeys = array_merge(['bio'], array_keys(Community::cardFields(array_merge($user, $fields))));
        $fields['public_fields'] = json_encode(array_values(array_intersect(array_map('strval', (array)($_POST['show'] ?? [])), $okKeys)));
    }

    // Upload avatar
    if (!empty($_FILES['avatar']['tmp_name'])) {
        $upload = Helpers::uploadImage($_FILES['avatar'], CC_ROOT . '/assets/uploads/avatars');
        if ($upload['success']) {
            $fields['avatar'] = 'assets/uploads/avatars/' . $upload['filename'];
            // Supprime l'ancien avatar
            if ($user['avatar'] && preg_match('~^assets/uploads/avatars/[\w.-]+$~', $user['avatar']) && is_file(CC_ROOT . '/' . $user['avatar'])) {
                @unlink(CC_ROOT . '/' . $user['avatar']);
            }
        }
    }

    $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($fields)));
    Database::run(
        "UPDATE cc_users SET $sets, updated_at = NOW() WHERE id = ?",
        [...array_values($fields), $user['id']]
    );

    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Profil mis à jour avec succès.'];
    Helpers::redirect(u('/membre/profil'));
}

// Upload licence
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'licence') {
    $licenseNumber = Helpers::sanitize($_POST['license_number'] ?? '');
    $licenseExpiry = $_POST['license_expiry'] ?? null;

    $fields = [
        'license_number' => $licenseNumber,
        'license_expiry' => $licenseExpiry ?: null,
        'license_status' => 'pending',
    ];

    if (!empty($_FILES['license_file']['tmp_name'])) {
        $upload = Helpers::uploadImage(
            $_FILES['license_file'],
            CC_ROOT . '/assets/uploads/licenses',
            10,
            ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf']
        );
        if ($upload['success']) {
            $fields['license_file'] = 'assets/uploads/licenses/' . $upload['filename'];
        }
    }

    $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($fields)));
    Database::run(
        "UPDATE cc_users SET $sets WHERE id = ?",
        [...array_values($fields), $user['id']]
    );

    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Licence soumise. En attente de validation par le staff.'];
    Helpers::redirect(u('/membre/licence'));
}

// Raffraîchit les données utilisateur
if ($user) {
    $user = Database::one("SELECT * FROM cc_users WHERE id = ?", [$user['id']]) ?? $user;
}

// ── Rendu ──────────────────────────────────────────────────────
$pageTitle = 'Mon espace — ' . Config::get('club_name');
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Calcul complétion profil
function profileCompletion(array $u): int {
    $fields = ['firstname','lastname','phone','birthdate','address','city','zip','avatar'];
    $filled = 0;
    foreach ($fields as $f) { if (!empty($u[$f])) $filled++; }
    return (int)round(($filled / count($fields)) * 100);
}
$completion = profileCompletion($user);

ob_start();
?>
<div class="member-wrap container">

  <!-- Sidebar -->
  <aside class="member-sidebar">
    <div class="member-avatar-block">
      <?php if ($user['avatar']): ?>
        <img src="<?=asset(Helpers::e($user['avatar']))?>" class="member-avatar-img" alt="">
      <?php else: ?>
        <div class="member-avatar-placeholder">
          <?= Helpers::e(Helpers::initials($user)) ?>
        </div>
      <?php endif; ?>
      <div class="member-name"><?= Helpers::e(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?></div>
      <span class="role-badge role-<?= Helpers::e($user['role']) ?>"><?= Auth::ROLE_LABELS[$user['role']] ?? Helpers::e(ucfirst($user['role'])) ?></span>
    </div>

    <!-- Complétion profil -->
    <div class="profile-completion">
      <div class="completion-label">
        <span>Profil complété</span>
        <strong><?= $completion ?>%</strong>
      </div>
      <div class="completion-bar">
        <div class="completion-fill" style="width:<?= $completion ?>%"></div>
      </div>
    </div>

    <nav class="member-nav">
      <a href="<?=u('/membre')?>" class="member-nav-item <?= $action === 'dashboard' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('home',18)?></span> Tableau de bord
      </a>
      <a href="<?=u('/membre/profil')?>" class="member-nav-item <?= $action === 'profil' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('user',18)?></span> Mon profil
      </a>
      <a href="<?=u('/membre/licence')?>" class="member-nav-item <?= $action === 'licence' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('file',18)?></span> Ma licence
        <?php
        $lstatus = $user['license_status'] ?? 'none';
        if ($lstatus === 'valid'):   ?><span class="mnav-badge green">✓ Valide</span>
        <?php elseif ($lstatus === 'pending'): ?><span class="mnav-badge yellow">Attente</span>
        <?php elseif ($lstatus === 'expired'): ?><span class="mnav-badge red">Expirée</span>
        <?php elseif ($lstatus === 'rejected'): ?><span class="mnav-badge red">Refusée</span>
        <?php endif; ?>
      </a>
      <a href="<?=u('/membre/carte')?>" class="member-nav-item <?= $action === 'carte' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('card',18)?></span> Carte membre
      </a>
      <a href="<?=u('/membre/commandes')?>" class="member-nav-item <?= $action === 'commandes' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('box',18)?></span> Mes commandes
      </a>
      <a href="<?=u('/membre/confidentialite')?>" class="member-nav-item <?= $action === 'confidentialite' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('lock',18)?></span> Mes données
      </a>
      <a href="<?=u('/membre/reservations')?>" class="member-nav-item <?= $action === 'reservations' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('calendar',18)?></span> Mes réservations
      </a>
      <a href="<?=u('/membre/notifications')?>" class="member-nav-item <?= $action === 'notifications' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('bell',18)?></span> Notifications<?php if ($cc['notif']): ?><span class="mnav-count"><?= $cc['notif'] > 99 ? '99+' : $cc['notif'] ?></span><?php endif; ?>
      </a>
      <?php if (Community::enabled()): ?>
      <div class="mnav-sep">Le club</div>
      <a href="<?=u('/membre/messages')?>" class="member-nav-item <?= $action === 'messages' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('chat',18)?></span> Messages<?php if ($cc['pm'] + $cc['club']): ?><span class="mnav-count<?= $cc['pm'] ? '' : ' soft' ?>"><?= ($cc['pm'] ?: $cc['club']) > 99 ? '99+' : ($cc['pm'] ?: $cc['club']) ?></span><?php endif; ?>
      </a>
      <a href="<?=u('/membre/annuaire')?>" class="member-nav-item <?= $action === 'annuaire' ? 'active' : '' ?>">
        <span class="mnav-icon"><?=Theme::icon('users',18)?></span> Membres du club
      </a>
      <?php endif; ?>
    </nav>
  </aside>

  <!-- Contenu principal -->
  <div class="member-content">

    <?php if ($flash): ?>
      <div class="alert alert-<?= $flash['type'] ?>"><?= Helpers::e($flash['msg']) ?></div>
    <?php endif; ?>

    <?php if ($action === 'dashboard'): ?>
      <!-- TABLEAU DE BORD -->
      <h2 class="page-heading">Bonjour <?= Helpers::e($user['firstname'] ?? 'Membre') ?></h2>

      <?php
      // Tableau de bord : ce qui est utile tout de suite (prochain roulage, dernière commande, licence, messages)
      $nextRes = Database::one("SELECT s.title, s.date_start FROM cc_planning_bookings b JOIN cc_planning_slots s ON b.slot_id=s.id
          WHERE b.user_id=? AND s.date_start >= NOW() AND b.status IN ('confirmed','pending') ORDER BY s.date_start ASC LIMIT 1", [$user['id']]);
      $lastOrd = Database::one("SELECT id, status, total, created_at, shipping_address FROM cc_shop_orders WHERE user_id=? ORDER BY created_at DESC LIMIT 1", [$user['id']]);
      $licSt   = (string)($user['license_status'] ?? '');
      $licExp  = !empty($user['license_expiry']) ? strtotime($user['license_expiry']) : 0;
      $unreadM = Community::enabled() ? (int)$cc['pm'] : 0;
      ?>
      <div class="dash-cards">
        <a class="dash-card" href="<?= u($nextRes ? '/membre/reservations' : '/planning') ?>">
          <span class="dc-ic"><?= Theme::icon('calendar', 20) ?></span>
          <span class="dc-t">Prochain rendez-vous</span>
          <?php if ($nextRes): ?>
            <b><?= Helpers::e($nextRes['title']) ?></b><small><?= Helpers::dateTimeFormat($nextRes['date_start']) ?></small>
          <?php else: ?>
            <b>Aucune réservation</b><small class="dc-go">Voir le planning →</small>
          <?php endif; ?>
        </a>
        <a class="dash-card" href="<?= u('/membre/commandes') ?>">
          <span class="dc-ic"><?= Theme::icon('box', 20) ?></span>
          <span class="dc-t">Ma dernière commande</span>
          <?php if ($lastOrd): ?>
            <b>#<?= (int)$lastOrd['id'] ?> - <?= Helpers::e(Shop::statusLabel($lastOrd['status'], (json_decode($lastOrd['shipping_address'] ?? '{}', true) ?: [])['delivery'] ?? '')) ?></b>
            <small><?= Helpers::price((float)$lastOrd['total']) ?> · <?= Helpers::dateFormat($lastOrd['created_at']) ?></small>
          <?php else: ?>
            <b>Aucune commande</b><small class="dc-go">Voir la boutique →</small>
          <?php endif; ?>
        </a>
        <a class="dash-card<?= $licSt === 'expired' || $licSt === 'rejected' || ($licSt === 'valid' && $licExp && $licExp < time() + 30 * 86400) ? ' warn' : '' ?>" href="<?= u('/membre/licence') ?>">
          <span class="dc-ic"><?= Theme::icon('card', 20) ?></span>
          <span class="dc-t">Ma licence</span>
          <b><?= match ($licSt) { 'valid' => 'Valide', 'pending' => 'En cours de vérification', 'expired' => 'Expirée', 'rejected' => 'Refusée', default => 'Non renseignée' } ?></b>
          <small><?= $licSt === 'valid' && $licExp ? 'Jusqu\'au ' . date('d/m/Y', $licExp) : ($licSt === '' || $licSt === 'rejected' || $licSt === 'expired' ? 'L\'ajouter →' : '') ?></small>
        </a>
        <?php if (Community::enabled()): ?>
        <a class="dash-card<?= $unreadM ? ' hot' : '' ?>" href="<?= u('/membre/messages') ?>">
          <span class="dc-ic"><?= Theme::icon('chat', 20) ?></span>
          <span class="dc-t">Messages</span>
          <b><?= $unreadM ? $unreadM . ' non lu' . ($unreadM > 1 ? 's' : '') : 'Rien de nouveau' ?></b>
          <small class="dc-go">Ouvrir →</small>
        </a>
        <?php endif; ?>
      </div>

      <?php if ($completion < 100): ?>
      <div class="alert alert-info" style="margin-top:1.5rem">
        <span>Votre profil est complété à <strong><?= $completion ?>%</strong>. <a href="<?=u('/membre/profil')?>" style="white-space:nowrap">Compléter mon profil →</a></span>
      </div>
      <?php endif; ?>

      <!-- Prochaines réservations -->
      <?php
      $reservations = Database::all(
          "SELECT b.*, s.title, s.date_start, s.date_end, s.type
           FROM cc_planning_bookings b
           JOIN cc_planning_slots s ON b.slot_id = s.id
           WHERE b.user_id = ? AND s.date_start >= NOW() AND b.status = 'confirmed'
           ORDER BY s.date_start ASC LIMIT 3",
          [$user['id']]
      );
      ?>
      <?php if ($reservations): ?>
      <div class="dashboard-section">
        <h3 class="section-heading">Prochaines réservations</h3>
        <div class="reservation-list">
          <?php foreach ($reservations as $r): ?>
          <div class="reservation-item">
            <div class="res-date"><?= Helpers::dateTimeFormat($r['date_start']) ?></div>
            <div class="res-title"><?= Helpers::e($r['title']) ?></div>
            <div class="res-type">
              <span class="badge badge-<?= match($r['type']) { 'training' => 'primary', 'event' => 'warning', default => 'muted' } ?>">
                <?= match($r['type']) { 'open' => 'Libre', 'training' => 'Entraînement', 'event' => 'Événement', default => $r['type'] } ?>
              </span>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

    <?php elseif ($action === 'profil'): ?>
      <!-- PROFIL -->
      <h2 class="page-heading">Mon profil</h2>
      <div class="card">
        <form method="post" enctype="multipart/form-data">
          <?= Auth::csrfField() ?>
          <div class="form-section">
            <h3 class="form-section-title">Avatar</h3>
            <div class="avatar-upload-wrap">
              <div class="avatar-preview" id="avatar-preview">
                <?php if ($user['avatar']): ?>
                  <img src="<?=asset(Helpers::e($user['avatar']))?>" alt="" id="avatar-img">
                <?php else: ?>
                  <div class="avatar-initials" id="avatar-initials">
                    <?= Helpers::e(Helpers::initials($user)) ?>
                  </div>
                <?php endif; ?>
              </div>
              <div>
                <label class="btn-upload" for="avatar-input">Changer la photo</label>
                <input type="file" id="avatar-input" name="avatar" accept="image/*" style="display:none"
                       onchange="previewAvatar(this)">
                <p style="color:var(--color-muted);font-size:.8rem;margin-top:.3rem">JPG, PNG, WEBP — 5 Mo max</p>
              </div>
            </div>
          </div>

          <div class="form-section">
            <h3 class="form-section-title">Informations personnelles</h3>
            <div class="form-row">
              <div class="form-group">
                <label>Prénom *</label>
                <input type="text" name="firstname" value="<?= Helpers::e($user['firstname'] ?? '') ?>" required>
              </div>
              <div class="form-group">
                <label>Nom *</label>
                <input type="text" name="lastname" value="<?= Helpers::e($user['lastname'] ?? '') ?>" required>
              </div>
              <div class="form-group">
                <label>Téléphone</label>
                <input type="tel" name="phone" value="<?= Helpers::e($user['phone'] ?? '') ?>">
              </div>
              <div class="form-group">
                <label>Date de naissance</label>
                <input type="date" name="birthdate" value="<?= Helpers::e($user['birthdate'] ?? '') ?>">
              </div>
            </div>
          </div>

          <div class="form-section">
            <h3 class="form-section-title">Adresse</h3>
            <div class="form-row">
              <div class="form-group" style="grid-column:span 2">
                <label>Adresse</label>
                <input type="text" name="address" value="<?= Helpers::e($user['address'] ?? '') ?>">
              </div>
              <div class="form-group">
                <label>Ville</label>
                <input type="text" name="city" value="<?= Helpers::e($user['city'] ?? '') ?>">
              </div>
              <div class="form-group">
                <label>Code postal</label>
                <input type="text" name="zip" value="<?= Helpers::e($user['zip'] ?? '') ?>">
              </div>
            </div>
          </div>

          <?php if (Community::enabled()): ?>
          <input type="hidden" name="profile_form" value="1">
          <div class="pub-h">Le club et moi</div>
          <label class="pub-switch">
            <span><b>Apparaître dans la liste des membres</b><small>Les autres membres voient votre nom et votre photo dans « Membres du club ».</small></span>
            <input type="checkbox" name="public_profile" value="1"<?= (int)($user['public_profile'] ?? 1) ? ' checked' : '' ?>><i></i>
          </label>
          <?php $myShow = json_decode((string)($user['public_fields'] ?? ''), true) ?: []; $myFields = Community::cardFields($user); ?>
          <div class="pub-card">
            <div class="pub-ct"><b>Ma fiche dans « Membres du club »</b><small>Quand un membre passe la souris (ou appuie) sur votre nom, il voit ce que vous cochez ici. Rien d'autre.</small></div>
            <label class="pub-bio">Mon petit mot <span>(facultatif)</span><textarea name="bio" rows="2" maxlength="300" placeholder="Ex : Pilote du dimanche, YZ 125, toujours partant pour rouler !"><?= Helpers::e($user['bio'] ?? '') ?></textarea></label>
            <div class="pub-list">
              <label><input type="checkbox" name="show[]" value="bio"<?= in_array('bio', $myShow, true) ? ' checked' : '' ?>><span>Mon petit mot</span></label>
              <?php foreach ($myFields as $k => [$l, $v, $c]): ?>
              <label><input type="checkbox" name="show[]" value="<?= Helpers::e($k) ?>"<?= in_array($k, $myShow, true) ? ' checked' : '' ?>><span><?= Helpers::e($l) ?> : <b<?= $c ? ' style="color:' . Helpers::e($c) . '"' : '' ?>><?= Helpers::e($v) ?></b></span></label>
              <?php endforeach; ?>
            </div>
            <?php if (count($myFields) === 0): ?><p class="pub-empty">Complétez votre ville, votre date de naissance ou les infos demandées à l'inscription pour pouvoir les montrer.</p><?php endif; ?>
          </div>
          <label class="pub-switch">
            <span><b>Les autres membres peuvent m'écrire</b><small>Sur « Non », personne ne peut vous envoyer de message privé (vous pouvez toujours écrire, et la discussion du club reste ouverte).</small></span>
            <input type="checkbox" name="allow_pm" value="1"<?= (int)($user['allow_pm'] ?? 1) ? ' checked' : '' ?>><i></i>
          </label>
          <?php endif; ?>

          <div class="form-actions">
            <button type="submit" class="btn btn-primary">Enregistrer</button>
          </div>
        </form>
      </div>

      <!-- Comptes reliés (Google, Facebook, Discord...) -->
      <?php if (class_exists('OAuth') && OAuth::active()):
        $linked = array_column(Database::all("SELECT provider, email FROM cc_user_identities WHERE user_id=?", [$user['id']]), 'email', 'provider'); ?>
      <div class="card" style="margin-top:1.25rem">
        <h3 class="form-section-title" style="margin:0 0 .25rem">Se connecter avec un autre compte</h3>
        <p style="margin:0 0 .9rem;color:var(--color-muted);font-size:.88rem">Reliez un compte pour vous connecter en un clic, sans mot de passe.</p>
        <div style="display:grid;gap:.5rem">
        <?php foreach (OAuth::active() as $pv): $pc = OAuth::PROVIDERS[$pv]; ?>
          <div style="display:flex;align-items:center;gap:.75rem;padding:.65rem .8rem;border:1px solid var(--color-border,#e2e8f0);border-radius:12px">
            <span style="display:grid;place-items:center;width:34px;height:34px;border-radius:9px;background:<?= $pc['color'] ?>;border:1px solid rgba(15,23,42,.1)"><?= OAuth::logo($pv, 18) ?></span>
            <span style="flex:1"><strong><?= Helpers::e($pc['label']) ?></strong><?php if (isset($linked[$pv])): ?><br><small style="color:var(--color-muted)">Relié<?= $linked[$pv] ? ' - ' . Helpers::e($linked[$pv]) : '' ?></small><?php endif; ?></span>
            <?php if (isset($linked[$pv])): ?>
              <form method="post" style="margin:0"><?= Auth::csrfField() ?><button type="submit" name="oauth_unlink" value="<?= Helpers::e($pv) ?>" class="btn btn-ghost btn-sm">Détacher</button></form>
            <?php else: ?>
              <a href="<?= u('/connexion/' . $pv) ?>" class="btn btn-primary btn-sm">Relier</a>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <!-- Sécurité : double authentification -->
      <?php $tfOn = !empty($user['twofa_enabled']); $tdCount = (int)Database::scalar("SELECT COUNT(*) FROM cc_trusted_devices WHERE user_id=? AND expires_at>NOW()", [$user['id']]); ?>
      <div class="card" style="margin-top:1.25rem">
        <div style="display:flex;gap:.9rem;align-items:flex-start;flex-wrap:wrap">
          <div style="display:grid;place-items:center;width:44px;height:44px;border-radius:12px;flex:none;background:<?= $tfOn ? 'color-mix(in srgb,#16a34a 14%,transparent);color:#16a34a' : 'color-mix(in srgb,var(--color-primary,#e3122d) 12%,transparent);color:var(--color-primary,#e3122d)' ?>"><?= Theme::icon('shield', 22) ?></div>
          <div style="flex:1;min-width:220px">
            <h3 class="form-section-title" style="margin:0 0 .25rem">Double authentification <span class="badge badge-<?= $tfOn ? 'success' : 'muted' ?>" style="vertical-align:middle;margin-left:.35rem"><?= $tfOn ? 'Activée' : 'Désactivée' ?></span></h3>
            <p style="margin:0 0 .8rem;color:var(--color-muted);font-size:.88rem">Facultatif. En plus du mot de passe, un code à 6 chiffres est envoyé par email à chaque connexion depuis un nouvel appareil. Même si quelqu'un découvre votre mot de passe, il ne pourra pas entrer.</p>
            <form method="post" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
              <?= Auth::csrfField() ?>
              <input type="hidden" name="twofa_action" value="<?= $tfOn ? 'disable' : 'enable' ?>">
              <input type="password" name="current_password" required placeholder="Votre mot de passe actuel" autocomplete="current-password" style="flex:1;min-width:200px;max-width:280px">
              <button type="submit" class="btn <?= $tfOn ? 'btn-ghost' : 'btn-primary' ?>"><?= $tfOn ? 'Désactiver' : 'Activer' ?></button>
            </form>
            <?php if ($tfOn && $tdCount): ?>
            <form method="post" style="margin-top:.7rem;font-size:.85rem;color:var(--color-muted)">
              <?= Auth::csrfField() ?><input type="hidden" name="twofa_action" value="forget_devices">
              <?= $tdCount ?> appareil<?= $tdCount > 1 ? 's' : '' ?> de confiance.
              <button type="submit" style="background:none;border:0;padding:0;color:var(--color-primary);text-decoration:underline;cursor:pointer;font:inherit">Les oublier</button>
            </form>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Section critères du profil -->
      <?php
      $regCritSettings2 = json_decode(Config::get('registration_criteria','{}'),true)??[];
      $profileCriteria  = [];
      foreach ($regCritSettings2 as $cid2 => $s2) {
          if (!($s2['display']??0)) continue;
          try {
              $cr2 = Database::one("SELECT * FROM cc_planning_criteria WHERE id=? AND active=1", [(int)$cid2]);
              if ($cr2) {
                  $cr2['reg_required'] = (int)($s2['required']??0);
                  $profileCriteria[]   = $cr2;
              }
          } catch(Exception $e) {}
      }
      // Valeurs actuelles du membre
      $memberVals2 = [];
      try {
          $rows2 = Database::all("SELECT criteria_id,value FROM cc_planning_criteria_values WHERE user_id=?", [Auth::id()]);
          foreach($rows2 as $r2) $memberVals2[$r2['criteria_id']] = $r2['value'];
      } catch(Exception $e) {}
      ?>
      <?php if(!empty($profileCriteria)): ?>
      <div class="card" style="margin-top:1.25rem">
        <h3 style="font-family:var(--font-heading);font-size:1.1rem;margin-bottom:1rem;padding-bottom:.75rem;border-bottom:1.5px solid #f1f5f9">
          Mes informations
        </h3>
        <p style="font-size:.83rem;color:#64748b;margin-bottom:1.25rem">
          Ces informations sont pré-remplies automatiquement lors de vos inscriptions aux créneaux du planning.
        </p>
        <form method="post">
          <?=Auth::csrfField()?>
          <input type="hidden" name="save_criteria" value="1">
          <?php foreach($profileCriteria as $cr3):
            $opts3   = json_decode($cr3['options']??'[]',true)??[];
            $saved3  = $memberVals2[$cr3['id']] ?? '';
            $isOther3 = $saved3 && !empty($opts3) && !array_filter($opts3,fn($o)=>$o['label']===$saved3);
          ?>
          <div style="margin-bottom:1.25rem">
            <label style="display:block;font-weight:700;font-size:.875rem;margin-bottom:.5rem;color:#374151">
              <?=Helpers::e($cr3['name'])?><?=$cr3['reg_required']?' <span style="color:#ef4444">*</span>':''?>
            </label>

            <?php if(empty($opts3)): ?>
            <input type="text" name="crit_<?=$cr3['id']?>"
              value="<?=Helpers::e($saved3)?>"
              placeholder="Votre <?=Helpers::e(strtolower($cr3['name']))?>"
              style="width:100%;border:1.5px solid #e2e8f0;border-radius:8px;padding:.6rem .875rem;font-size:.875rem;font-family:inherit;outline:none;transition:border-color .15s"
              onfocus="this.style.borderColor='var(--color-primary)'"
              onblur="this.style.borderColor='#e2e8f0'">

            <?php else: ?>
            <div style="display:flex;flex-wrap:wrap;gap:.4rem">
              <?php foreach($opts3 as $o3):
                $isSelected3 = $saved3 === $o3['label'];
              ?>
              <label style="display:inline-flex;align-items:center;gap:.35rem;padding:.45rem .875rem;border-radius:99px;border:2px solid <?=Helpers::e($o3['color']??'#6366f1')?>;cursor:pointer;font-size:.875rem;font-weight:600;transition:all .15s;background:<?=$isSelected3?Helpers::e($o3['color']??'#6366f1'):'transparent'?>;color:<?=$isSelected3?'#fff':'inherit'?>">
                <input type="radio" name="crit_<?=$cr3['id']?>" value="<?=Helpers::e($o3['label'])?>"
                  <?=$isSelected3?'checked':''?>
                  style="accent-color:<?=Helpers::e($o3['color']??'var(--color-primary)')?>;margin:0;width:14px;height:14px">
                <?=Helpers::e($o3['label'])?>
              </label>
              <?php endforeach;?>
              <?php if($cr3['allow_other']):?>
              <label style="display:inline-flex;align-items:center;gap:.35rem;padding:.45rem .875rem;border-radius:99px;border:2px solid #e2e8f0;cursor:pointer;font-size:.875rem;background:<?=$isOther3?'#f1f5f9':'transparent'?>">
                <input type="radio" name="crit_<?=$cr3['id']?>" value="__other__"
                  <?=$isOther3?'checked':''?>
                  style="margin:0;width:14px;height:14px">
                <span>Autre :</span>
                <input type="text" name="crit_<?=$cr3['id']?>_other"
                  value="<?=$isOther3?Helpers::e($saved3):''?>"
                  placeholder="Précisez…"
                  style="border:none;border-bottom:1px solid #cbd5e1;outline:none;font-size:.875rem;width:100px;background:transparent">
              </label>
              <?php endif;?>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach;?>
          <button type="submit" class="btn btn-primary" style="margin-top:.5rem">Mettre à jour</button>
        </form>
      </div>
      <?php endif;?>

    <?php elseif ($action === 'licence'): ?>
      <!-- LICENCE -->
      <h2 class="page-heading">Ma licence</h2>

      <?php
      $statusInfo = match($user['license_status']) {
        'valid'    => ['color' => 'success', 'label' => 'Licence valide', 'desc' => 'Votre licence a été validée par le staff.'],
        'pending'  => ['color' => 'warning', 'label' => 'En attente de validation', 'desc' => 'Votre licence a été soumise et est en cours d\'examen.'],
        'expired'  => ['color' => 'error',   'label' => 'Licence expirée', 'desc' => 'Votre licence a expiré. Veuillez en soumettre une nouvelle.'],
        'rejected' => ['color' => 'error',   'label' => 'Licence refusée', 'desc' => 'Votre licence a été refusée. Vérifiez les informations et réessayez.'],
        default    => ['color' => 'info',    'label' => 'Aucune licence', 'desc' => 'Soumettez votre licence pour que le staff puisse la vérifier.'],
      };
      ?>
      <div class="alert alert-<?= $statusInfo['color'] === 'success' ? 'success' : ($statusInfo['color'] === 'error' ? 'error' : 'info') ?>">
        <strong><?= $statusInfo['label'] ?></strong><br><?= $statusInfo['desc'] ?>
      </div>

      <?php if ($user['license_status'] !== 'valid'): ?>
      <div class="card" style="margin-top:1.5rem">
        <h3 class="form-section-title">Soumettre / mettre à jour ma licence</h3>
        <form method="post" enctype="multipart/form-data">
          <?= Auth::csrfField() ?>
          <div class="form-row">
            <div class="form-group">
              <label>Numéro de licence *</label>
              <input type="text" name="license_number" value="<?= Helpers::e($user['license_number'] ?? '') ?>" placeholder="Ex: FF123456" required>
            </div>
            <div class="form-group">
              <label>Date d'expiration</label>
              <input type="date" name="license_expiry" value="<?= Helpers::e($user['license_expiry'] ?? '') ?>">
            </div>
            <div class="form-group" style="grid-column:span 2">
              <label>Document justificatif (photo ou PDF)</label>
              <div class="file-upload-zone" onclick="document.getElementById('lic-file').click()">
                <input type="file" id="lic-file" name="license_file" accept="image/*,.pdf" style="display:none" onchange="showFileName(this)">
                <div class="file-upload-icon"><?=Theme::icon('file',18)?></div>
                <div class="file-upload-text" id="lic-filename">
                  <?= $user['license_file'] ? 'Fichier existant — cliquez pour remplacer' : 'Cliquez ou glissez votre fichier' ?>
                </div>
                <small style="color:var(--color-muted)">JPG, PNG, PDF — 10 Mo max</small>
              </div>
            </div>
          </div>
          <button type="submit" class="btn btn-primary">Soumettre ma licence</button>
        </form>
      </div>
      <?php endif; ?>

    <?php elseif ($action === 'carte'): ?>
      <!-- CARTE MEMBRE -->
      <?php include CC_ROOT . '/modules/members/card.php'; ?>

    <?php elseif ($action === 'commandes'): ?>
      <!-- COMMANDES -->
      <h2 class="page-heading">Mes commandes</h2>
      <?php
      $orders = Database::all(
          "SELECT * FROM cc_shop_orders WHERE user_id = ? ORDER BY created_at DESC",
          [$user['id']]
      );
      ?>
      <?php if (empty($orders)): ?>
        <div class="empty-state">
          <div class="empty-icon"><?=Theme::icon('box',18)?></div>
          <p>Aucune commande pour le moment.</p>
          <a href="<?=u('/boutique')?>" class="btn btn-primary">Voir la boutique</a>
        </div>
      <?php else: ?>
        <div class="orders-list">
          <?php foreach ($orders as $order):
            $statusLabel = match($order['status']) {
              'pending'   => ['label' => 'En attente', 'class' => 'warning'],
              'paid'      => ['label' => 'Payée', 'class' => 'success'],
              'shipped'   => ['label' => Shop::statusLabel('shipped', (json_decode($order['shipping_address'] ?? '{}', true) ?: [])['delivery'] ?? ''), 'class' => 'primary'],
              'cancelled' => ['label' => 'Annulée', 'class' => 'error'],
              'refunded'  => ['label' => 'Remboursée', 'class' => 'muted'],
              default     => ['label' => $order['status'], 'class' => 'muted'],
            };
            $items = json_decode($order['items'], true) ?? [];
          ?>
          <div class="order-card card">
            <div class="order-header">
              <div>
                <strong>Commande #<?= $order['id'] ?></strong>
                <span class="order-date"><?= Helpers::dateFormat($order['created_at'], 'd/m/Y') ?></span>
              </div>
              <div class="order-status">
                <span class="badge badge-<?= $statusLabel['class'] ?>"><?= $statusLabel['label'] ?></span>
                <strong class="order-total"><?= Helpers::price($order['total']) ?></strong>
              </div>
            </div>
            <?php $oAddr = json_decode($order['shipping_address'] ?? '{}', true) ?: []; ?>
            <div class="order-items">
              <?php foreach ($items as $item): ?>
                <span class="order-item-name"><?= Helpers::e($item['name'] ?? '') ?> ×<?= (int)($item['qty'] ?? 1) ?><?php if (!empty($item['variant'])): ?> <small style="color:var(--color-muted)">(<?= Helpers::e($item['variant']) ?>)</small><?php endif; ?></span>
              <?php endforeach; ?>
            </div>
            <?php if ($order['payment_method'] === 'gift'): ?><div style="font-size:.82rem;font-weight:600;color:var(--color-primary);margin-top:.4rem">Offert par le club</div><?php endif; ?>
            <?php if (!empty($oAddr['delivery'])): ?>
            <div style="font-size:.82rem;color:var(--color-muted);margin-top:.4rem"><?= $oAddr['delivery'] === 'pickup'
                ? 'Retrait au club : ' . Helpers::e($oAddr['pickup'] ?? '')
                : 'Envoi à ' . Helpers::e(($oAddr['address'] ?? '') . ', ' . ($oAddr['zip'] ?? '') . ' ' . ($oAddr['city'] ?? '')) . (!empty($oAddr['shipping_fee']) ? ' (frais ' . Helpers::price((float)$oAddr['shipping_fee']) . ')' : '') ?></div>
            <?php endif; ?>
            <?php if (!empty($oAddr['tracking'])): $tu = Shop::trackingUrl($oAddr['carrier'] ?? '', $oAddr['tracking']); ?>
            <div style="font-size:.82rem;margin-top:.4rem">Suivi du colis : <strong><?= Helpers::e($oAddr['tracking']) ?></strong><?php if ($tu): ?> - <a href="<?= Helpers::e($tu) ?>" target="_blank" rel="noopener" style="color:var(--color-primary);font-weight:600">suivre</a><?php endif; ?></div>
            <?php endif; ?>
            <?php if (!empty($oAddr['promo'])): ?><div style="font-size:.82rem;color:var(--color-muted);margin-top:.25rem">Code <?= Helpers::e($oAddr['promo']) ?> : -<?= Helpers::price((float)($oAddr['discount'] ?? 0)) ?></div><?php endif; ?>
            <?php if ($order['status'] === 'pending' && $order['payment_method'] === 'offline' && trim((string)Config::get('shop_offline_info', '')) !== ''): ?>
            <div style="font-size:.82rem;background:#fff7ed;color:#9a3412;border-radius:8px;padding:.5rem .7rem;margin-top:.5rem"><?= nl2br(Helpers::e(Config::get('shop_offline_info'))) ?></div>
            <?php endif; ?>
            <?php if (Database::scalar("SELECT id FROM cc_invoices WHERE order_id=?", [(int)$order['id']])): ?>
            <div style="margin-top:.5rem"><a class="btn btn-ghost btn-sm" href="<?= u('/membre/commandes?facture=' . (int)$order['id']) ?>" style="display:inline-flex;gap:.35rem;align-items:center"><?= Theme::icon('receipt', 15) ?> Facture (PDF)</a></div>
            <?php endif; ?>
            <?php if ($order['status'] === 'pending' && class_exists('Payments') && Payments::isOnline((string)$order['payment_method'])): ?>
            <div style="margin-top:.6rem"><a class="btn btn-primary btn-sm" href="<?= u('/boutique/paiement?order=' . (int)$order['id']) ?>">Payer cette commande</a></div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

    <?php elseif ($action === 'confidentialite'): ?>
<div class="member-section">
  <h2 style="font-size:1.15rem;font-weight:700;margin-bottom:1.25rem">Mes données personnelles (RGPD)</h2>

  <!-- Export -->
  <div style="border:1.5px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-bottom:1.25rem">
    <div style="background:#f0fdf4;padding:.875rem 1.25rem;border-bottom:1px solid #e2e8f0">
      <div style="font-weight:700;color:#16a34a;font-size:.9rem">Exporter mes données</div>
    </div>
    <div style="padding:1rem">
      <p style="font-size:.875rem;color:#64748b;margin-bottom:.875rem">Conformément au RGPD, vous pouvez télécharger toutes vos données (compte, commandes, réservations, forum) au format JSON.</p>
      <a href="<?=u('/membre/confidentialite?export_rgpd=1')?>" class="btn btn-primary">Télécharger mes données</a>
    </div>
  </div>

  <!-- Suppression -->
  <div style="border:1.5px solid #fecaca;border-radius:12px;overflow:hidden">
    <div style="background:#fff5f5;padding:.875rem 1.25rem;border-bottom:1px solid #fecaca">
      <div style="font-weight:700;color:#dc2626;font-size:.9rem">Demander la suppression de mon compte</div>
    </div>
    <div style="padding:1rem">
      <p style="font-size:.875rem;color:#64748b;margin-bottom:.875rem">Droit à l'oubli (RGPD art. 17) — Un administrateur traitera votre demande sous 30 jours maximum.</p>
      <?php if(Config::get('delete_request_'.Auth::id())): ?>
      <div style="background:#fef3c7;border:1.5px solid #fde68a;border-radius:8px;padding:.75rem;font-size:.875rem;color:#92400e;margin-bottom:.75rem">
        Votre demande est en cours de traitement par l'administrateur (délai max 30 jours).
      </div>
      <form method="post">
        <?=Auth::csrfField()?>
        <button type="submit" name="cancel_delete" class="btn" style="background:#e2e8f0;color:#475569;font-size:.82rem"
          onclick="return confirm('Annuler votre demande de suppression ?')">
          Annuler ma demande
        </button>
      </form>
      <?php else: ?>
      <form method="post">
        <?=Auth::csrfField()?>
        <div style="margin-bottom:.75rem">
          <label style="font-size:.82rem;font-weight:600;color:#64748b;display:block;margin-bottom:.3rem">Motif (optionnel)</label>
          <textarea name="delete_reason" rows="2" placeholder="Pourquoi souhaitez-vous supprimer votre compte ?" style="width:100%;border:1.5px solid #e2e8f0;border-radius:8px;padding:.5rem .75rem;font-family:inherit;font-size:.875rem;resize:vertical"></textarea>
        </div>
        <button type="submit" name="request_delete" class="btn" style="background:#dc2626;color:#fff"
          onclick="return confirm('Confirmer la demande de suppression de votre compte ?')">
          Demander la suppression
        </button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>

    <?php elseif ($communityHtml !== ''): ?>
      <?= $communityHtml ?>
    <?php endif; ?>
  </div><!-- .member-content -->
</div><!-- .member-wrap -->

<script>
window.addEventListener('load',function(){ var a=document.querySelector('.member-nav-item.active'), n=a&&a.parentNode; if(a&&n&&n.scrollWidth>n.clientWidth){ var r=a.getBoundingClientRect(), m=n.getBoundingClientRect(); n.scrollLeft+=r.left-m.left-(m.width-r.width)/2; } });
function previewAvatar(input) {
  if (!input.files[0]) return;
  const reader = new FileReader();
  reader.onload = e => {
    const preview = document.getElementById('avatar-preview');
    preview.innerHTML = `<img src="${e.target.result}" alt="" id="avatar-img" style="width:100%;height:100%;object-fit:cover;border-radius:50%">`;
  };
  reader.readAsDataURL(input.files[0]);
}
function showFileName(input) {
  if (input.files[0]) {
    document.getElementById('lic-filename').textContent = input.files[0].name;
  }
}
</script>

<style>
.member-wrap{display:grid;grid-template-columns:280px 1fr;gap:2rem;padding-top:2rem;padding-bottom:2rem;align-items:start}
.member-sidebar{background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md);padding:1.5rem;position:sticky;top:80px}
.member-avatar-block{text-align:center;padding-bottom:1.25rem;border-bottom:1px solid var(--color-border);margin-bottom:1.25rem}
.member-avatar-img{width:80px;height:80px;border-radius:50%;object-fit:cover;margin:0 auto .75rem;border:3px solid var(--color-primary)}
.member-avatar-placeholder{width:80px;height:80px;border-radius:50%;background:var(--color-primary);color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.6rem;font-weight:700;margin:0 auto .75rem}
.member-name{font-weight:700;margin-bottom:.25rem}
.mnav-count{margin-left:auto;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:var(--color-primary);color:#fff;font-size:.7rem;font-weight:800;display:inline-flex;align-items:center;justify-content:center}
.mnav-count.soft{background:color-mix(in srgb,var(--color-primary) 16%,#fff);color:var(--color-primary)}
.mnav-sep{font-size:.68rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--color-muted);padding:.9rem .75rem .3rem}
.pub-h{font-weight:800;font-size:.95rem;margin:1.5rem 0 .2rem}
.pub-card{margin-top:.6rem;padding:.9rem 1rem;border:1px solid var(--color-border);border-radius:var(--radius-sm);display:flex;flex-direction:column;gap:.7rem}
.pub-ct b{display:block;font-size:.92rem}.pub-ct small{display:block;color:var(--color-muted);font-size:.8rem;margin-top:.15rem}
.pub-bio{display:flex;flex-direction:column;gap:.3rem;font-size:.85rem;font-weight:600}.pub-bio span{font-weight:400;color:var(--color-muted)}
.pub-bio textarea{font:inherit;font-weight:400;border:1.5px solid var(--color-border);border-radius:var(--radius-sm);padding:.6rem .75rem;resize:vertical}
.pub-list{display:flex;flex-direction:column;gap:.35rem}
.pub-list label{display:flex;align-items:center;gap:.55rem;font-size:.88rem;cursor:pointer}
.pub-list input{width:18px;height:18px;accent-color:var(--color-primary);flex:none}
.pub-empty{font-size:.8rem;color:var(--color-muted);margin:0}
.pub-switch{display:flex;align-items:center;justify-content:space-between;gap:1rem;margin-top:.6rem;padding:.9rem 1rem;border:1px solid var(--color-border);border-radius:var(--radius-sm);cursor:pointer;position:relative}
.pub-switch b{display:block;font-size:.92rem}.pub-switch small{display:block;color:var(--color-muted);font-size:.8rem;margin-top:.15rem}
.pub-switch input{position:absolute;opacity:0}
.pub-switch i{flex:none;width:44px;height:26px;border-radius:999px;background:#cbd5e1;position:relative;transition:.2s}
.pub-switch i::after{content:'';position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:.2s}
.pub-switch input:checked+i{background:var(--color-primary)}.pub-switch input:checked+i::after{left:21px}
.pub-switch input:focus-visible+i{outline:2px solid var(--color-primary);outline-offset:2px}
.profile-completion{margin-bottom:1rem}
.completion-label{display:flex;justify-content:space-between;font-size:.8rem;color:var(--color-muted);margin-bottom:.35rem}
.completion-bar{height:5px;background:var(--color-border);border-radius:99px;overflow:hidden}
.completion-fill{height:100%;background:linear-gradient(90deg,var(--color-primary),var(--color-secondary));border-radius:99px;transition:width .5s ease}
.member-nav{display:flex;flex-direction:column;gap:.15rem}
.member-nav-item{display:flex;align-items:center;gap:.6rem;padding:.55rem .75rem;border-radius:var(--radius-sm);font-size:.9rem;color:var(--color-muted);transition:all .2s;text-decoration:none}
.member-nav-item:hover,.member-nav-item.active{background:color-mix(in srgb,var(--color-primary) 8%,transparent);color:var(--color-primary);text-decoration:none}
.member-nav-item.active{font-weight:600}
.mnav-icon{font-size:1rem;width:1.2rem;text-align:center}
.mnav-badge{margin-left:auto;font-size:.65rem;padding:.1rem .35rem;border-radius:4px;font-weight:700}
.mnav-badge.green{background:#dcfce7;color:#166534}
.mnav-badge.yellow{background:#fef3c7;color:#92400e}
.mnav-badge.red{background:#fee2e2;color:#991b1b}
.member-content{min-width:0}
.page-heading{font-family:var(--font-heading);font-size:2rem;letter-spacing:.05em;margin-bottom:1.5rem}
.dashboard-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:1rem}
.dash-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:1rem}
.dash-card{display:flex;flex-direction:column;gap:.2rem;background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md);padding:1.1rem 1.2rem;color:inherit;text-decoration:none;transition:border-color .15s,transform .15s;min-width:0}
.dash-card:hover{border-color:var(--color-primary);transform:translateY(-2px);text-decoration:none}
.dash-card .dc-ic{width:38px;height:38px;border-radius:12px;display:grid;place-items:center;background:color-mix(in srgb,var(--color-primary) 10%,transparent);color:var(--color-primary);margin-bottom:.45rem}
.dash-card .dc-t{font-size:.72rem;text-transform:uppercase;letter-spacing:.06em;color:var(--color-muted);font-weight:600}
.dash-card b{font-size:1rem;line-height:1.3;overflow-wrap:anywhere}
.dash-card small{font-size:.82rem;color:var(--color-muted)}
.dash-card .dc-go{color:var(--color-primary);font-weight:600}
.dash-card.warn{border-color:#fdba74;background:#fff7ed}
.dash-card.hot{border-color:var(--color-primary)}
@media(max-width:480px){.dash-cards{grid-template-columns:1fr 1fr;gap:.6rem}.dash-card{padding:.9rem}.dash-card b{font-size:.92rem}}
.stat-card{background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md);padding:1.25rem;text-align:center}
.stat-icon{font-size:1.75rem;margin-bottom:.4rem}
.stat-value{font-size:1.8rem;font-weight:700;font-family:var(--font-heading);letter-spacing:.05em}
.stat-label{font-size:.75rem;color:var(--color-muted);text-transform:uppercase;letter-spacing:.05em}
.dashboard-section{margin-top:2rem}
.section-heading{font-family:var(--font-heading);font-size:1.3rem;letter-spacing:.05em;margin-bottom:1rem}
.reservation-list{display:flex;flex-direction:column;gap:.5rem}
.reservation-item{display:flex;align-items:center;gap:1rem;background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-sm);padding:.75rem 1rem}
.res-date{font-size:.8rem;color:var(--color-muted);min-width:150px}
.res-title{flex:1;font-weight:500}
.form-section{margin-bottom:2rem;padding-bottom:2rem;border-bottom:1px solid var(--color-border)}
.form-section:last-of-type{border-bottom:none}
.form-section-title{font-size:1rem;font-weight:700;margin-bottom:1rem;color:var(--color-text)}
.avatar-upload-wrap{display:flex;align-items:center;gap:1.5rem;margin-bottom:1rem}
.avatar-preview{width:80px;height:80px;border-radius:50%;overflow:hidden;background:var(--color-primary);display:flex;align-items:center;justify-content:center;color:#fff;font-size:1.5rem;font-weight:700;flex-shrink:0;border:2px solid var(--color-border)}
.btn-upload{display:inline-block;padding:.5rem 1rem;border:1.5px solid var(--color-border);border-radius:var(--radius-sm);cursor:pointer;font-size:.875rem;font-weight:600;transition:all .2s}
.btn-upload:hover{border-color:var(--color-primary);color:var(--color-primary)}
.file-upload-zone{border:2px dashed var(--color-border);border-radius:var(--radius-sm);padding:1.5rem;text-align:center;cursor:pointer;transition:border-color .2s}
.file-upload-zone:hover{border-color:var(--color-primary)}
.file-upload-icon{font-size:1.8rem;margin-bottom:.3rem}
.file-upload-text{color:var(--color-muted);font-size:.875rem;margin-bottom:.2rem}
.btn{display:inline-flex;align-items:center;gap:.4rem;padding:.65rem 1.5rem;border-radius:var(--radius-sm);font-weight:600;font-size:.9rem;cursor:pointer;border:none;font-family:var(--font-body);transition:all .2s;text-decoration:none}
.btn-primary{background:var(--color-primary);color:#fff}
.btn-primary:hover{opacity:.9;text-decoration:none}
.form-actions{margin-top:1.5rem;padding-top:1.5rem;border-top:1px solid var(--color-border)}
.orders-list{display:flex;flex-direction:column;gap:1rem}
.order-card{padding:1.25rem}
.order-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem}
.order-date{color:var(--color-muted);font-size:.8rem;margin-left:.75rem}
.order-status{display:flex;align-items:center;gap:.75rem}
.order-total{font-size:1.1rem}
.order-items{display:flex;flex-wrap:wrap;gap:.5rem}
.order-item-name{background:var(--color-surface);border-radius:4px;padding:.15rem .5rem;font-size:.8rem}
.empty-state{text-align:center;padding:4rem 2rem;color:var(--color-muted)}
.empty-icon{font-size:3rem;margin-bottom:1rem}
.empty-state p{margin-bottom:1.5rem}
@media(max-width:900px){.member-wrap{grid-template-columns:1fr}.member-sidebar{position:static}.dashboard-stats{grid-template-columns:repeat(2,1fr)}}
/* Téléphone : le menu de l'espace devient une barre d'onglets qui défile, le contenu arrive tout de suite */
@media(max-width:900px){
  .member-wrap{gap:1rem;padding-top:1rem;padding-left:1rem;padding-right:1rem}
  .member-sidebar{padding:.5rem;border-radius:999px;overflow:hidden}
  .member-avatar-block,.profile-completion,.mnav-sep{display:none}
  .member-nav{display:flex;flex-direction:row;gap:.3rem;overflow-x:auto;scrollbar-width:none;-webkit-overflow-scrolling:touch;scroll-snap-type:x proximity}
  .member-nav::-webkit-scrollbar{display:none}
  .member-nav-item{flex:none;white-space:nowrap;padding:.5rem .85rem;border-radius:999px;font-size:.85rem;scroll-snap-align:start}
  .member-nav-item .mnav-badge{display:none}
  .member-nav-item .mnav-count{margin-left:.35rem}
}
@media(max-width:480px){.dashboard-stats{grid-template-columns:1fr 1fr}}
</style>

<?php
$content = ob_get_clean();
include CC_ROOT . '/templates/layout.php';
