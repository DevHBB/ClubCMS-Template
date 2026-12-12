<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Rôles et accès (super administrateur uniquement)
 * Choisir, pour chaque rôle et si besoin pour une personne, les parties de l'administration accessibles.
 */
Auth::require('superadmin');

$roleKeys = array_keys(Perm::ROLES);

// ── Enregistrer le tableau des rôles ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_matrix'])) {
    $m = [];
    foreach ($roleKeys as $r) $m[$r] = array_values(array_filter((array)($_POST['p'][$r] ?? []), 'is_string'));
    Perm::saveMatrix($m);
    adminFlash('success', 'Accès des rôles enregistrés.');
    Helpers::redirect(u('/admin/roles'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_matrix'])) {
    Perm::saveMatrix(Perm::defaults());
    adminFlash('success', "Accès des rôles remis comme à l'origine.");
    Helpers::redirect(u('/admin/roles'));
}
// ── Accès d'une personne ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_user'])) {
    $uid = (int)$_POST['save_user'];
    $who = Database::one("SELECT id, firstname, lastname, role FROM cc_users WHERE id=?", [$uid]);
    if (!$who || !isset(Perm::ROLES[$who['role']])) {
        adminFlash('error', 'Personne introuvable ou rôle non réglable.');
    } else {
        $custom = ($_POST['mode'] ?? '') === 'custom';
        Perm::setUser($uid, $custom ? array_values(array_filter((array)($_POST['u'] ?? []), 'is_string')) : null);
        adminFlash('success', trim($who['firstname'] . ' ' . $who['lastname']) . ($custom ? ' : accès personnalisés enregistrés.' : ' : accès remis comme son rôle.'));
    }
    Helpers::redirect(u('/admin/roles?tab=people') . '#u' . $uid);
}

$tab = ($_GET['tab'] ?? '') === 'people' ? 'people' : 'roles';
$matrix = Perm::matrix();
$staff = Perm::staff();
$nCustom = count(array_filter($staff, fn($s) => $s['admin_perms'] !== null && $s['admin_perms'] !== ''));
$I = fn($n, $s = 16) => Theme::icon($n, $s);

$pageTitle = 'Rôles et accès';
ob_start();
?>
<div class="page-head"><h1>Rôles et accès</h1></div>

<div class="ro-intro">
  <?=$I('lock', 18)?>
  <div>Choisissez ce que chaque rôle peut ouvrir dans l'administration. Une partie décochée disparaît du menu et ne s'ouvre plus, même avec le lien.
    <br><strong>Vous (super administrateur) gardez toujours tout.</strong> Réglages, mises à jour, modules et cette page restent réservés au super administrateur. Les membres n'ont jamais accès à l'administration.</div>
</div>

<div class="ro-tabs">
  <a href="<?=u('/admin/roles')?>" class="btn <?=$tab === 'roles' ? 'btn-primary' : 'btn-ghost'?>">Par rôle</a>
  <a href="<?=u('/admin/roles?tab=people')?>" class="btn <?=$tab === 'people' ? 'btn-primary' : 'btn-ghost'?>">Par personne<?=$nCustom ? ' (' . $nCustom . ')' : ''?></a>
</div>

<?php if ($tab === 'roles'): ?>
<form method="post" class="ro-card">
  <?=Auth::csrfField()?>
  <div class="ro-head"><span></span><?php foreach (Perm::ROLES as $r => $rl): ?><b><?=Helpers::e($rl)?></b><?php endforeach; ?></div>
  <?php foreach (Perm::SECTIONS as $group => $items): ?>
    <div class="ro-group"><?=Helpers::e($group)?></div>
    <?php foreach ($items as $key => [$lab, $desc]): ?>
    <div class="ro-row">
      <div class="ro-lab"><strong><?=Helpers::e($lab)?></strong><small><?=Helpers::e($desc)?></small></div>
      <?php foreach (Perm::ROLES as $r => $rl): ?>
      <label class="ro-ck"><input type="checkbox" name="p[<?=$r?>][]" value="<?=$key?>" <?=in_array($key, $matrix[$r] ?? [], true) ? 'checked' : ''?>><span><?=$r === 'admin' ? 'Admin' : Helpers::e($rl)?></span></label>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  <?php endforeach; ?>
  <div class="ro-foot">
    <button class="btn btn-primary" name="save_matrix" value="1">Enregistrer</button>
    <button class="btn btn-ghost" name="reset_matrix" value="1" formnovalidate onclick="return confirm('Remettre les accès des rôles comme à l\'origine ?')">Rétablir par défaut</button>
  </div>
  <p class="ro-note">Un coach peut aussi ouvrir « Bénévoles » si vous lui en donnez l'accès depuis la page Bénévoles. Les personnes ayant des accès personnalisés (onglet « Par personne ») ne suivent pas ce tableau.</p>
</form>

<?php else: ?>
<?php if (!$staff): ?>
<div class="ro-empty">Aucun administrateur, coach ou bénévole pour l'instant. Donnez un rôle à un membre depuis la page Membres.</div>
<?php else: ?>
<p class="ro-note" style="margin:0 0 .8rem">Par défaut, chaque personne a les accès de son rôle. Vous pouvez en donner plus ou moins à une personne précise.</p>
<div class="ro-people">
<?php foreach ($staff as $s):
    $own = json_decode((string)($s['admin_perms'] ?? ''), true);
    $custom = is_array($own);
    $cur = Perm::forUser($s);
    $name = trim($s['firstname'] . ' ' . $s['lastname']) ?: $s['email'];
?>
  <details class="ro-p" id="u<?=(int)$s['id']?>">
    <summary>
      <span class="ro-pn"><strong><?=Helpers::e($name)?></strong><small><?=Helpers::e($s['email'])?></small></span>
      <span class="role-badge badge-muted"><?=Helpers::e(Perm::ROLES[$s['role']])?></span>
      <span class="ro-st <?=$custom ? 'on' : ''?>"><?=$custom ? 'Personnalisé' : 'Comme son rôle'?> · <?=count($cur)?> partie<?=count($cur) > 1 ? 's' : ''?></span>
      <?=$I('chevron', 16)?>
    </summary>
    <form method="post" class="ro-pf">
      <?=Auth::csrfField()?>
      <div class="ro-mode">
        <label><input type="radio" name="mode" value="role" <?=$custom ? '' : 'checked'?>> Comme son rôle (<?=Helpers::e(Perm::ROLES[$s['role']])?>)</label>
        <label><input type="radio" name="mode" value="custom" <?=$custom ? 'checked' : ''?>> Accès personnalisés</label>
      </div>
      <div class="ro-grid">
        <?php foreach (Perm::SECTIONS as $group => $items): ?>
        <fieldset><legend><?=Helpers::e($group)?></legend>
          <?php foreach ($items as $key => [$lab]): ?>
          <label><input type="checkbox" name="u[]" value="<?=$key?>" <?=in_array($key, $cur, true) ? 'checked' : ''?>> <?=Helpers::e($lab)?></label>
          <?php endforeach; ?>
        </fieldset>
        <?php endforeach; ?>
      </div>
      <button class="btn btn-primary btn-sm" name="save_user" value="<?=(int)$s['id']?>">Enregistrer</button>
    </form>
  </details>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<style>
.ro-intro{display:flex;gap:.7rem;align-items:flex-start;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:.85rem 1rem;font-size:.86rem;color:#334155;line-height:1.5;margin-bottom:1rem}
.ro-intro svg{flex:none;margin-top:.15rem;color:var(--color-primary)}
.ro-tabs{display:flex;gap:.35rem;margin-bottom:1rem;flex-wrap:wrap}
.ro-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:.4rem 1rem 1rem}
.ro-head,.ro-row{display:grid;grid-template-columns:1fr repeat(3,96px);align-items:center;gap:.4rem}
.ro-head{position:sticky;top:0;background:#fff;z-index:2;padding:.6rem 0;border-bottom:1px solid #e2e8f0;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;color:#64748b}
.ro-head b{text-align:center}
.ro-group{font-weight:700;font-size:.78rem;color:var(--color-primary);text-transform:uppercase;letter-spacing:.05em;padding:1rem 0 .3rem}
.ro-row{padding:.55rem 0;border-bottom:1px solid #f1f5f9}
.ro-lab strong{display:block;font-size:.9rem}.ro-lab small{color:#64748b;font-size:.76rem}
.ro-ck{display:flex;justify-content:center;cursor:pointer}
.ro-ck input{width:22px;height:22px;accent-color:var(--color-primary);cursor:pointer}
.ro-ck span{display:none}
.ro-card label,.ro-pf label{text-transform:none;letter-spacing:normal;font-weight:500;margin:0;color:#1e293b}
.ro-foot{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:1rem}
.ro-note{font-size:.78rem;color:#64748b;margin:.8rem 0 0}
.ro-empty{background:#f8fafc;border-radius:12px;padding:2rem;text-align:center;color:#94a3b8}
.ro-people{display:flex;flex-direction:column;gap:.5rem}
.ro-p{background:#fff;border:1px solid #e2e8f0;border-radius:12px}
.ro-p summary{display:flex;align-items:center;gap:.6rem;padding:.75rem 1rem;cursor:pointer;list-style:none;flex-wrap:wrap}
.ro-p summary::-webkit-details-marker{display:none}
.ro-p summary>svg{margin-left:auto;color:#94a3b8;transition:transform .2s}
.ro-p[open] summary>svg{transform:rotate(180deg)}
.ro-pn{display:flex;flex-direction:column;min-width:0;flex:1 1 180px}.ro-pn small{color:#64748b;font-size:.76rem;overflow:hidden;text-overflow:ellipsis}
.ro-st{font-size:.76rem;color:#64748b;background:#f1f5f9;border-radius:999px;padding:.15rem .55rem}
.ro-st.on{background:#fef3c7;color:#92400e}
.ro-pf{padding:0 1rem 1rem;border-top:1px solid #f1f5f9}
.ro-mode{display:flex;gap:1rem;flex-wrap:wrap;padding:.8rem 0;font-size:.88rem}
.ro-mode label{display:flex;gap:.4rem;align-items:center;cursor:pointer}
.ro-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:.6rem;margin-bottom:.8rem}
.ro-grid fieldset{border:1px solid #e2e8f0;border-radius:10px;padding:.5rem .75rem;margin:0}
.ro-grid legend{font-size:.74rem;font-weight:700;text-transform:uppercase;color:#64748b;padding:0 .3rem}
.ro-grid label{display:flex;gap:.45rem;align-items:center;font-size:.86rem;padding:.22rem 0;cursor:pointer}
.ro-grid input{width:18px;height:18px;accent-color:var(--color-primary)}
.ro-pf:has(input[value=role]:checked) .ro-grid{opacity:.45;pointer-events:none}
@media(max-width:640px){
  .ro-head{display:none}
  .ro-row{grid-template-columns:1fr 1fr 1fr;gap:.35rem}
  .ro-lab{grid-column:1/-1}
  .ro-ck{min-width:0;justify-content:flex-start;align-items:center;gap:.35rem;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:.45rem .5rem}
  .ro-ck span{display:inline;font-size:.78rem;color:#334155;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .ro-ck input{width:20px;height:20px;flex:none}
  .ro-ck:has(input:checked){border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 8%,#fff)}
  .ro-foot .btn{flex:1}
}
</style>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
