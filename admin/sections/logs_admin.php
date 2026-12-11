<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Journal d'activité & Sauvegardes
 */
Auth::require('admin');
if (!class_exists('ActivityLog')) require_once (defined('CC_ROOT') ? CC_ROOT : dirname(__DIR__,2)) . '/core/ActivityLog.php';
if (!class_exists('Invoice'))     require_once (defined('CC_ROOT') ? CC_ROOT : dirname(__DIR__,2)) . '/core/Invoice.php';


$tab = $_GET['tab'] ?? 'logs';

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

$logs = class_exists('ActivityLog') ? ActivityLog::recent(100) : [];
$backups = [];
$backupDir = CC_ROOT . '/uploads/backups/';
if (is_dir($backupDir)) {
    foreach (array_reverse(glob($backupDir . 'backup_*.sql')) as $f) {
        $backups[] = ['filename'=>basename($f),'size'=>filesize($f),'date'=>filemtime($f)];
    }
}

$pageTitle = 'Logs & Sauvegardes';
ob_start();
?>
<div class="page-head"><h1>Logs & Sauvegardes</h1></div>

<div style="display:flex;gap:.35rem;margin-bottom:1.5rem">
  <a href="<?=u('/admin/logs')?>"             class="btn <?=$tab!=='backups'?'btn-primary':'btn-ghost'?>">Journal d'activité</a>
  <a href="<?=u('/admin/logs?tab=backups')?>" class="btn <?=$tab==='backups'?'btn-primary':'btn-ghost'?>">Sauvegardes</a>
</div>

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
<?php if(empty($logs)): ?>
<div style="background:#f8fafc;border-radius:12px;padding:2rem;text-align:center;color:#94a3b8">Aucune activité enregistrée.</div>
<?php else: ?>
<div class="ac">
  <div class="ac-header"><h2>100 dernières actions</h2></div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Date</th><th>Utilisateur</th><th>Action</th><th>Entité</th><th>IP</th><th>Détails</th></tr></thead>
    <tbody>
    <?php foreach($logs as $log): ?>
    <tr>
      <td style="font-size:.75rem;white-space:nowrap"><?=(new DateTime($log['created_at']))->format('d/m H:i:s')?></td>
      <td style="font-size:.78rem"><?=$log['firstname']?Helpers::e($log['firstname'].' '.$log['lastname']):'<span style="color:#94a3b8">Visiteur</span>'?></td>
      <td><code style="font-size:.75rem;background:#f1f5f9;padding:.1rem .35rem;border-radius:4px"><?=Helpers::e($log['action'])?></code></td>
      <td style="font-size:.78rem"><?=$log['entity']?Helpers::e($log['entity']).' #'.$log['entity_id']:''?></td>
      <td style="font-size:.72rem;color:#94a3b8"><?=Helpers::e($log['ip']??'')?></td>
      <td style="font-size:.72rem;color:#64748b;max-width:200px;overflow:hidden;text-overflow:ellipsis">
        <?php if($log['details']): $d=json_decode($log['details'],true); if (is_array($d)) echo Helpers::e(implode(', ',array_map(fn($k,$v)=>"$k: ".(is_scalar($v) || $v === null ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE)),array_keys($d),array_values($d)))); endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
