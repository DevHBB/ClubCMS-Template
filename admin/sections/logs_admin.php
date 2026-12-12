<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Journal d'activité & Sauvegardes
 */
Auth::require('admin');
if (!class_exists('ActivityLog')) require_once (defined('CC_ROOT') ? CC_ROOT : dirname(__DIR__,2)) . '/core/ActivityLog.php';
if (!class_exists('Invoice'))     require_once (defined('CC_ROOT') ? CC_ROOT : dirname(__DIR__,2)) . '/core/Invoice.php';


$tab = $_GET['tab'] ?? 'logs';
// Les sauvegardes contiennent toute la base (mots de passe chiffrés, réglages) : réservées au super administrateur
$canBackup = Auth::isSuperAdmin();
if (!$canBackup && ($tab === 'backups' || isset($_GET['download']) || isset($_POST['backup_now']) || isset($_POST['delete_backup']) || isset($_POST['save_backup_cfg']))) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['download'])) { http_response_code(403); exit('Réservé au super administrateur'); }
    $tab = 'logs';
}

// ── Signalements des membres (une discussion n'est lisible ici QUE si un membre l'a signalée) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['report_done']) && Auth::verifyCsrf()) {
    $rid = (int)$_POST['report_done'];
    Database::run("UPDATE cc_reports SET status=IF(status='open','closed','open'), handled_by=?, handled_at=NOW() WHERE id=?", [Auth::id(), $rid]);
    adminFlash('success', 'Signalement mis à jour.');
    Helpers::redirect(u('/admin/logs?tab=reports&r=' . $rid));
}

// ── Sauvegarde BDD ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['backup_now']) && Auth::verifyCsrf()) {
    try {
        $filename = Scheduler::backup('manual');
        $sz = (int)@filesize(CC_ROOT . '/uploads/backups/' . $filename);
        adminFlash('success', 'Sauvegarde créée : ' . $filename . ' (' . round($sz/1024, 1) . ' Ko)');
    } catch(Throwable $e) {
        adminFlash('error', 'Erreur : ' . $e->getMessage());
    }
    Helpers::redirect(u('/admin/logs?tab=backups'));
}

// Télécharger une sauvegarde
if (isset($_GET['download']) && Auth::isAdmin()) {
    $fname = basename($_GET['download']);
    $fpath = CC_ROOT . '/uploads/backups/' . $fname;
    if (file_exists($fpath) && preg_match('/^backup_[\d_-]+(_[a-f0-9]{16})?\.sql$/', $fname)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        readfile($fpath); exit;
    }
}

// Supprimer une sauvegarde
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['delete_backup']) && Auth::verifyCsrf()) {
    $fname = basename($_POST['filename'] ?? '');
    $fpath = CC_ROOT . '/uploads/backups/' . $fname;
    if (preg_match('/^backup_[\d_-]+(_[a-f0-9]{16})?\.sql$/', $fname) && file_exists($fpath)) @unlink($fpath);
    try { Database::run("DELETE FROM cc_backups WHERE filename=?", [$fname]); } catch(Exception $e) {}
    adminFlash('success', 'Sauvegarde supprimée.');
    Helpers::redirect(u('/admin/logs?tab=backups'));
}

// Journal : filtres + pages
$lf = ['q' => trim((string)($_GET['q'] ?? '')), 'user' => (int)($_GET['user'] ?? 0), 'type' => in_array($_GET['type'] ?? '', ['admin', 'site', 'auth', 'system'], true) ? $_GET['type'] : '',
       'from' => (string)($_GET['from'] ?? ''), 'to' => (string)($_GET['to'] ?? '')];
$lpage = max(0, (int)($_GET['p'] ?? 0)); $lper = 50;
// Export (tableur) des lignes filtrées
if ($tab !== 'backups' && isset($_GET['export'])) {
    [$all] = ActivityLog::search($lf, 5000);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="journal-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v; // pas de formule exécutée à l'ouverture dans un tableur
    fputcsv($out, ['Date', 'Qui', 'Email', 'Action', 'Détails', 'Adresse IP'], ';');
    foreach ($all as $l) fputcsv($out, array_map($cell, [$l['created_at'], trim(($l['firstname'] ?? '') . ' ' . ($l['lastname'] ?? '')) ?: 'Visiteur', $l['user_email'] ?? '', ActivityLog::sentence($l), (string)$l['details'], (string)$l['ip']]), ';');
    fclose($out); exit;
}
[$logs, $ltotal] = class_exists('ActivityLog') ? ActivityLog::search($lf, $lper, $lpage * $lper) : [[], 0];
$lusers = Database::all("SELECT DISTINCT u.id, u.firstname, u.lastname FROM cc_activity_log l JOIN cc_users u ON u.id=l.user_id WHERE u.role IN ('admin','superadmin','coach','editor') OR l.action LIKE 'admin:%' ORDER BY u.firstname LIMIT 100");
$backups = [];
$backupDir = CC_ROOT . '/uploads/backups/';
if (is_dir($backupDir)) {
    foreach (array_reverse(glob($backupDir . 'backup_*.sql')) as $f) {
        $backups[] = ['filename'=>basename($f),'size'=>filesize($f),'date'=>filemtime($f)];
    }
}

$pageTitle = 'Journal';
ob_start();
?>
<div class="page-head"><h1>Journal</h1></div>

<div style="display:flex;gap:.35rem;margin-bottom:1.5rem">
  <a href="<?=u('/admin/logs')?>"             class="btn <?=!in_array($tab, ['backups', 'reports'], true)?'btn-primary':'btn-ghost'?>">Journal d'activité</a>
<?php $nRep = class_exists('Community') ? Community::openReports() : 0; ?>
  <a href="<?=u('/admin/logs?tab=reports')?>" class="btn <?=$tab==='reports'?'btn-primary':'btn-ghost'?>">Signalements<?=$nRep ? ' (' . $nRep . ')' : ''?></a>
<?php if ($canBackup): ?><a href="<?=u('/admin/logs?tab=backups')?>" class="btn <?=$tab==='backups'?'btn-primary':'btn-ghost'?>">Sauvegardes</a><?php endif; ?>
</div>

<?php if ($tab === 'reports'): include __DIR__ . '/reports_view.php'; else: ?>

<?php if($tab==='backups'): ?>
<!-- Sauvegardes -->
<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1rem;flex-wrap:wrap;gap:.75rem">
  <div>
    <strong>Sauvegardes de la base de données</strong>
    <div style="font-size:.78rem;color:#64748b;margin-top:.2rem">Les fichiers sont stockés dans <code>uploads/backups/</code> (accès direct interdit).
      Sauvegarde automatique : <strong><?=['daily'=>'tous les jours','weekly'=>'chaque semaine'][Config::get('backup_freq','off')] ?? 'désactivée'?></strong>
      - <a href="<?=u('/admin/config?tab=automation')?>">modifier</a></div>
  </div>
  <form method="post">
    <?=Auth::csrfField()?>
    <button type="submit" name="backup_now" class="btn btn-primary" onclick="return confirm('Créer une sauvegarde maintenant ?')">Sauvegarder maintenant</button>
  </form>
</div>
<?php if(empty($backups)): ?>
<div style="background:#f8fafc;border-radius:12px;padding:2rem;text-align:center;color:#94a3b8">Aucune sauvegarde.</div>
<?php else: ?>
<div class="at-wrap"><table class="at">
  <thead><tr><th>Fichier</th><th>Taille</th><th>Date</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($backups as $b): ?>
  <tr>
    <td><code style="font-size:.78rem"><?=Helpers::e($b['filename'])?></code></td>
    <td><?=round($b['size']/1024,1)?> Ko</td>
    <td><?=date('d/m/Y H:i',$b['date'])?></td>
    <td style="display:flex;gap:.35rem">
      <a href="<?=u('/admin/logs?tab=backups')?>&download=<?=urlencode($b['filename'])?>" class="btn btn-primary btn-sm"><?=Theme::icon('download',14)?> Télécharger</a>
      <form method="post" onsubmit="return confirm('Supprimer cette sauvegarde ?')" style="margin:0">
        <?=Auth::csrfField()?><input type="hidden" name="filename" value="<?=Helpers::e($b['filename'])?>">
        <button type="submit" name="delete_backup" class="btn btn-sm" style="background:#fee2e2;color:#dc2626;border:1.5px solid #fecaca" aria-label="Supprimer"><?=Theme::icon('trash',14)?></button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>

<?php else: ?>
<!-- Journal d'activité -->
<?php
  $qs = fn(array $o) => u('/admin/logs') . (str_contains(u('/admin/logs'), '?') ? '&' : '?') . http_build_query(array_filter(array_merge($lf, ['p' => $lpage], $o), fn($v) => $v !== '' && $v !== 0 && $v !== null));
  $roleN = ['superadmin' => 'Super admin', 'admin' => 'Admin', 'coach' => 'Coach', 'editor' => 'Rédacteur', 'member' => 'Membre'];
  $fieldN = ['ids' => 'Élément n°', 'champs' => 'Champs', 'reglages' => 'Réglages modifiés', 'fichiers' => 'Fichiers', 'resultat' => 'Résultat', 'refuse' => 'Refusé', 'email' => 'Email', 'methode' => 'Méthode', 'statut' => 'Statut', 'autres_champs' => 'Autres champs'];
?>
<form class="lg-f" method="get" action="<?=Helpers::e(u('/admin/logs'))?>">
  <?php $rp = parse_url(u('/admin/logs')); parse_str($rp['query'] ?? '', $rq); foreach ($rq as $k => $v): ?><input type="hidden" name="<?=Helpers::e($k)?>" value="<?=Helpers::e($v)?>"><?php endforeach; ?>
  <input type="search" name="q" value="<?=Helpers::e($lf['q'])?>" placeholder="Rechercher (nom, email, titre, IP…)">
  <select name="type"><option value="">Tout</option><?php foreach (['admin' => 'Administration', 'site' => 'Site (membres, visiteurs)', 'auth' => 'Connexions', 'system' => 'Automatique'] as $k => $v): ?><option value="<?=$k?>" <?=$lf['type'] === $k ? 'selected' : ''?>><?=$v?></option><?php endforeach; ?></select>
  <select name="user"><option value="">Toutes les personnes</option><?php foreach ($lusers as $lu): ?><option value="<?=(int)$lu['id']?>" <?=$lf['user'] === (int)$lu['id'] ? 'selected' : ''?>><?=Helpers::e(trim($lu['firstname'] . ' ' . $lu['lastname']))?></option><?php endforeach; ?></select>
  <label>Du <input type="date" name="from" value="<?=Helpers::e($lf['from'])?>"></label><label>au <input type="date" name="to" value="<?=Helpers::e($lf['to'])?>"></label>
  <button class="btn btn-primary btn-sm">Filtrer</button>
  <a class="btn btn-ghost btn-sm" href="<?=Helpers::e($qs(['export' => 1, 'p' => 0]))?>">Exporter (tableur)</a>
</form>
<?php if (empty($logs)): ?>
<div style="background:#f8fafc;border-radius:12px;padding:2rem;text-align:center;color:#94a3b8"><?=array_filter($lf) ? 'Aucune action ne correspond.' : 'Aucune activité enregistrée pour l\'instant : chaque modification (administration, site, connexions) apparaîtra ici.'?></div>
<?php else: ?>
<p class="lg-n"><?=number_format($ltotal, 0, ',', ' ')?> action<?=$ltotal > 1 ? 's' : ''?></p>
<div class="lg">
  <?php foreach ($logs as $log): $d = json_decode((string)$log['details'], true) ?: []; $a = (string)$log['action'];
    $kind = str_starts_with($a, 'admin:') ? 'admin' : (str_starts_with($a, 'site:') ? 'site' : (str_starts_with($a, 'auth_') ? 'auth' : 'sys'));
    $bad = str_contains($a, 'failed') || str_contains($a, 'blocked') || !empty($d['refuse']) || str_starts_with((string)($d['resultat'] ?? ''), 'Erreur');
    $who = trim(($log['firstname'] ?? '') . ' ' . ($log['lastname'] ?? '')); ?>
  <details class="lg-r <?=$kind?><?=$bad ? ' bad' : ''?>">
    <summary>
      <span class="lg-t"><?=Helpers::e(date('d/m/Y', strtotime($log['created_at'])))?><b><?=Helpers::e(date('H:i:s', strtotime($log['created_at'])))?></b></span>
      <span class="lg-w"><?php if ($who !== ''): ?><b><?=Helpers::e($who)?></b><small><?=Helpers::e($roleN[$log['role'] ?? ''] ?? '')?></small><?php else: ?><b class="lg-anon"><?=!empty($d['email']) ? Helpers::e($d['email']) : 'Visiteur'?></b><?php endif; ?></span>
      <span class="lg-a"><i class="lg-k <?=$kind?>"><?=['admin' => 'Admin', 'site' => 'Site', 'auth' => 'Connexion', 'sys' => 'Auto'][$kind]?></i><?=Helpers::e(ActivityLog::sentence($log))?>
        <?php if (!empty($d['champs'])): $first = array_slice($d['champs'], 0, 2, true); ?><small><?=Helpers::e(implode(' · ', array_map(fn($v) => is_scalar($v) ? (string)$v : '', $first)))?></small><?php endif; ?>
        <?php if (!empty($d['reglages'])): ?><small><?=count($d['reglages'])?> réglage<?=count($d['reglages']) > 1 ? 's' : ''?> modifié<?=count($d['reglages']) > 1 ? 's' : ''?></small><?php endif; ?></span>
    </summary>
    <div class="lg-d">
      <?php foreach ($d as $k => $v): if (in_array($k, ['ou', 'quoi', 'bouton'], true)) continue; ?>
        <?php if ($k === 'reglages' && is_array($v)): ?>
          <div class="lg-kv"><span>Réglages modifiés</span><div><?php foreach ($v as $ck => $cv): ?><div class="lg-ch"><code><?=Helpers::e($ck)?></code> <del><?=Helpers::e((string)($cv[0] ?? '') === '' ? '(vide)' : (string)$cv[0])?></del> → <ins><?=Helpers::e((string)($cv[1] ?? '') === '' ? '(vide)' : (string)$cv[1])?></ins></div><?php endforeach; ?></div></div>
        <?php elseif (is_array($v)): ?>
          <div class="lg-kv"><span><?=Helpers::e($fieldN[$k] ?? $k)?></span><div><?php foreach ($v as $ck => $cv): ?><div><code><?=Helpers::e((string)$ck)?></code> <?=Helpers::e(is_scalar($cv) ? (string)$cv : json_encode($cv, JSON_UNESCAPED_UNICODE))?></div><?php endforeach; ?></div></div>
        <?php else: ?>
          <div class="lg-kv"><span><?=Helpers::e($fieldN[$k] ?? $k)?></span><div><?=Helpers::e((string)$v)?></div></div>
        <?php endif; ?>
      <?php endforeach; ?>
      <div class="lg-kv"><span>Adresse IP</span><div><?=Helpers::e((string)$log['ip'])?><?php if (!empty($d['bouton'])): ?> · action technique : <code><?=Helpers::e($d['bouton'])?></code><?php endif; ?></div></div>
    </div>
  </details>
  <?php endforeach; ?>
</div>
<?php $pages = (int)ceil($ltotal / $lper); if ($pages > 1): ?>
<div class="lg-pg">
  <?php if ($lpage > 0): ?><a class="btn btn-ghost btn-sm" href="<?=Helpers::e($qs(['p' => $lpage - 1]))?>">Plus récentes</a><?php endif; ?>
  <span>Page <?=$lpage + 1?> / <?=$pages?></span>
  <?php if ($lpage + 1 < $pages): ?><a class="btn btn-ghost btn-sm" href="<?=Helpers::e($qs(['p' => $lpage + 1]))?>">Plus anciennes</a><?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
<style>
.lg-f{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin-bottom:1rem;background:#fff;border:1px solid #e5e9f0;border-radius:14px;padding:.7rem}
.lg-f input,.lg-f select{font:inherit;font-size:.88rem;padding:.45rem .6rem;border:1.5px solid #e2e8f0;border-radius:10px;width:auto}
.lg-f input[type=search]{flex:1;min-width:180px}.lg-f label{display:flex;gap:.3rem;align-items:center;font-size:.85rem;color:#475569;margin:0;text-transform:none;letter-spacing:normal;font-weight:600}
.lg-n{color:#64748b;font-size:.85rem;margin:.2rem 0 .5rem}
.lg{background:#fff;border:1px solid #e5e9f0;border-radius:16px;overflow:hidden}
.lg-r{border-bottom:1px solid #f1f5f9}.lg-r:last-child{border-bottom:0}
.lg-r summary{display:grid;grid-template-columns:110px 190px 1fr;gap:.8rem;align-items:center;padding:.7rem 1rem;cursor:pointer;list-style:none}
.lg-r summary::-webkit-details-marker{display:none}.lg-r summary:hover{background:#f8fafc}
.lg-r[open] summary{background:#f8fafc}
.lg-t{display:flex;flex-direction:column;font-size:.78rem;color:#94a3b8}.lg-t b{color:#334155;font-size:.88rem}
.lg-w{display:flex;flex-direction:column;min-width:0}.lg-w b{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.lg-w small{color:#94a3b8;font-size:.75rem}.lg-anon{color:#64748b;font-weight:500}
.lg-a{display:flex;flex-wrap:wrap;gap:.35rem .6rem;align-items:center;font-weight:600;color:#0f172a}.lg-a small{font-weight:400;color:#64748b;font-size:.82rem;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.lg-k{font-style:normal;font-size:.66rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;border-radius:6px;padding:.12rem .4rem}
.lg-k.admin{background:#eef2ff;color:#4338ca}.lg-k.site{background:#ecfeff;color:#0e7490}.lg-k.auth{background:#f0fdf4;color:#166534}.lg-k.sys{background:#f1f5f9;color:#475569}
.lg-r.bad .lg-a{color:#b91c1c}.lg-r.bad .lg-k{background:#fee2e2;color:#991b1b}
.lg-d{padding:.4rem 1rem 1rem 1rem;display:flex;flex-direction:column;gap:.4rem;font-size:.85rem}
.lg-kv{display:grid;grid-template-columns:150px 1fr;gap:.8rem}.lg-kv>span{color:#64748b;font-weight:600}.lg-kv code{background:#f1f5f9;border-radius:5px;padding:.05rem .35rem;font-size:.78rem}
.lg-ch{margin-bottom:.2rem}.lg-ch del{color:#b91c1c;background:#fef2f2;text-decoration:line-through;border-radius:4px;padding:0 .25rem}.lg-ch ins{color:#166534;background:#f0fdf4;text-decoration:none;border-radius:4px;padding:0 .25rem}
.lg-pg{display:flex;gap:.8rem;align-items:center;justify-content:center;margin-top:1rem;color:#64748b;font-size:.88rem}
@media (max-width:760px){.lg-r summary{grid-template-columns:1fr;gap:.25rem}.lg-t{flex-direction:row;gap:.4rem}.lg-kv{grid-template-columns:1fr;gap:.1rem}}
</style>
<?php endif; ?>

<?php endif; // signalements ?>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
