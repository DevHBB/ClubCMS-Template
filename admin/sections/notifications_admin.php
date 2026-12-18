<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Administration › Mes notifications
 * Chaque responsable choisit les notifications qu'il reçoit sur ses appareils.
 * Le super administrateur peut aussi régler celles des autres responsables.
 */
$pageTitle = 'Mes notifications';
$me = (int)Auth::id();
$api = u('/membre/notifications');
$isSuper = Auth::isSuperAdmin();
$staff = [];
$editUid = $me;
if ($isSuper) {
    Push::ensureTable();
    $staff = Database::all("SELECT u.id, u.firstname, u.lastname, u.role, u.admin_perms, (SELECT COUNT(*) FROM cc_push_subs p WHERE p.user_id=u.id) AS devices
                            FROM cc_users u WHERE u.status='active' AND u.role IN ('superadmin','admin','coach','benevole') ORDER BY FIELD(u.role,'superadmin','admin','coach','benevole'), u.firstname, u.lastname LIMIT 300");
    $staff = array_values(array_filter($staff, fn($s) => $s['role'] === 'superadmin' || Perm::forUser($s)));
    $want = (int)($_GET['user'] ?? 0);
    foreach ($staff as $s) if ((int)$s['id'] === $want) $editUid = $want;
}
$roleLbl = ['superadmin' => 'Super administrateur', 'admin' => 'Administrateur', 'coach' => 'Coach', 'benevole' => 'Bénévole'];
ob_start(); ?>
<div class="page-head"><div><h1>Mes notifications</h1><p class="nt-sub">Ce qui arrive sur votre téléphone ou votre ordinateur, comme un SMS. Les emails « Me prévenir » se règlent dans <a href="<?=u('/admin/essentiel')?>">L'essentiel</a>.</p></div></div>

<?php if (!Push::available()): ?>
<div class="alert alert-warning">Les notifications demandent l'application du site (Paramètres › Application installable) et un serveur avec OpenSSL et cURL.</div>
<?php else: ?>
<?=Push::widget('admin')?>
<?=Push::devices($me, $api)?>

<div class="nt-grid">
  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('bell', 16)?> Ce que je reçois</h2></div>
    <div class="ac-body"><?=Push::prefsForm($me, 'staff', $api)?></div>
  </div>
  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('user', 16)?> Pour mon compte de membre</h2></div>
    <div class="ac-body"><p class="nt-p">Vos propres réservations, commandes, etc.</p><?=Push::prefsForm($me, 'member', $api)?></div>
  </div>
</div>

<?php if ($isSuper && count($staff) > 1): ?>
<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('users', 16)?> Notifications des responsables</h2></div>
  <div class="ac-body">
    <p class="nt-p">Choisissez une personne pour régler ses notifications à sa place. Elle doit quand même les activer sur son appareil (bouton en haut de cette page, chez elle). Chacun ne reçoit que ce qui concerne ses accès.</p>
    <div class="nt-staff">
      <?php foreach ($staff as $s): if ((int)$s['id'] === $me) continue; ?>
      <a href="<?=u('/admin/notifications?user=' . (int)$s['id'])?>#regler" class="nt-person <?=(int)$s['id'] === $editUid ? 'on' : ''?>">
        <span class="nt-av"><?=Helpers::e(mb_strtoupper(mb_substr((string)$s['firstname'], 0, 1)))?></span>
        <span class="nt-pn"><b><?=Helpers::e(trim($s['firstname'] . ' ' . $s['lastname']))?></b><small><?=Helpers::e($roleLbl[$s['role']] ?? $s['role'])?> · <?=(int)$s['devices'] ? (int)$s['devices'] . ' appareil' . ((int)$s['devices'] > 1 ? 's' : '') . ' activé' . ((int)$s['devices'] > 1 ? 's' : '') : 'pas encore activé'?></small></span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php if ($editUid !== $me): $eu = array_values(array_filter($staff, fn($s) => (int)$s['id'] === $editUid))[0]; ?>
    <div class="nt-edit" id="regler">
      <h3>Notifications de <?=Helpers::e(trim($eu['firstname'] . ' ' . $eu['lastname']))?></h3>
      <?=Push::prefsForm($editUid, 'staff', $api)?>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<style>
.nt-sub{color:#64748b;font-size:.9rem;margin:.25rem 0 0}
.nt-grid{display:grid;grid-template-columns:3fr 2fr;gap:1.25rem;align-items:start}
.nt-p{color:#64748b;font-size:.84rem;margin:0 0 .8rem;line-height:1.5}
.nt-staff{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:.5rem}
.nt-person{display:flex;align-items:center;gap:.65rem;padding:.65rem .8rem;border:1.5px solid #e2e8f0;border-radius:12px;text-decoration:none;color:#0f172a;background:#fff}
.nt-person:hover{border-color:#cbd5e1}.nt-person.on{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 5%,#fff)}
.nt-av{flex:none;width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:#f1f5f9;font-weight:700;color:#334155}
.nt-pn{min-width:0;display:flex;flex-direction:column}.nt-pn b{font-size:.88rem}.nt-pn small{font-size:.74rem;color:#64748b}
.nt-edit{margin-top:1.1rem;padding-top:1.1rem;border-top:1px dashed #e2e8f0}
.nt-edit h3{font-size:.95rem;margin:0 0 .7rem}
@media (max-width:900px){.nt-grid{grid-template-columns:1fr}}
</style>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
