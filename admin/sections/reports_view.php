<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Signalements des membres (onglet du Journal)
 * Les messages privés et les groupes ne sont JAMAIS lisibles par l'équipe, sauf la discussion qu'un membre a signalée.
 */
$kinds = ['pm' => 'Message privé', 'group' => 'Groupe', 'club' => 'Discussion du club'];
$rid = (int)($_GET['r'] ?? 0);
$rep = $rid ? Database::one("SELECT r.*, u.firstname, u.lastname, h.firstname AS hf, h.lastname AS hl FROM cc_reports r LEFT JOIN cc_users u ON u.id=r.reporter_id LEFT JOIN cc_users h ON h.id=r.handled_by WHERE r.id=?", [$rid]) : null;
if ($rep):
    if (class_exists('ActivityLog')) ActivityLog::log('report_view', 'report', $rid, ['Signalé par' => trim($rep['firstname'] . ' ' . $rep['lastname']), 'Type' => $kinds[$rep['kind']] ?? $rep['kind']]);
    $conv = Community::reportConversation($rep);
    $gname = $rep['kind'] === 'group' ? (string)Database::scalar("SELECT name FROM cc_pm_groups WHERE id=?", [(int)$rep['target_id']]) : '';
?>
<p style="margin:0 0 1rem"><a href="<?=u('/admin/logs?tab=reports')?>"><?=Theme::icon('left', 14)?> Tous les signalements</a></p>
<div class="rp-card">
  <div class="rp-top">
    <div>
      <span class="rp-k"><?=Helpers::e($kinds[$rep['kind']] ?? $rep['kind'])?><?=$gname !== '' ? ' « ' . Helpers::e($gname) . ' »' : ''?></span>
      <h2>Signalé par <?=Helpers::e(trim($rep['firstname'] . ' ' . $rep['lastname']) ?: 'un membre')?></h2>
      <small><?=Helpers::e(Helpers::dateTimeFormat($rep['created_at']))?></small>
    </div>
    <form method="post"><?=Auth::csrfField()?><button class="btn <?=$rep['status'] === 'open' ? 'btn-primary' : 'btn-ghost'?>" name="report_done" value="<?=$rid?>"><?=$rep['status'] === 'open' ? Theme::icon('check', 15) . ' Marquer comme traité' : 'Rouvrir'?></button></form>
  </div>
  <?php if (trim((string)$rep['reason']) !== ''): ?><blockquote class="rp-why"><?=nl2br(Helpers::e($rep['reason']))?></blockquote><?php endif; ?>
  <?php if ($rep['status'] !== 'open'): ?><p class="rp-done"><?=Theme::icon('check', 14)?> Traité<?=$rep['hf'] ? ' par ' . Helpers::e($rep['hf'] . ' ' . $rep['hl']) : ''?> le <?=Helpers::e(Helpers::dateTimeFormat($rep['handled_at']))?></p><?php endif; ?>
  <?php if ($conv['people']): ?><p class="rp-ppl"><b>Participants :</b> <?=Helpers::e(implode(', ', array_map(fn($p) => trim($p['firstname'] . ' ' . $p['lastname']), $conv['people'])))?></p><?php endif; ?>
  <p class="rp-note"><?=Theme::icon('lock', 14)?> Cette lecture est notée dans le journal. Les autres conversations restent privées.</p>
  <div class="rp-msgs">
    <?php if (!$conv['msgs']): ?><p style="color:#94a3b8;text-align:center">Aucun message.</p><?php endif; ?>
    <?php $lastD = ''; foreach ($conv['msgs'] as $m): $d = substr($m['at'], 0, 10); if ($d !== $lastD): $lastD = $d; ?><div class="rp-day"><?=Helpers::e(Helpers::dateFormat($d))?></div><?php endif; ?>
      <?php if ($m['sys']): ?><div class="rp-sys"><?=Helpers::e($m['name'] . ' ' . $m['body'])?></div>
      <?php else: ?><div class="rp-m<?=(int)$m['uid'] === (int)$rep['reporter_id'] ? ' rep' : ''?>"><b><?=Helpers::e($m['name'])?> <small><?=substr($m['at'], 11, 5)?></small></b><span><?=Helpers::e($m['body'])?></span></div><?php endif; ?>
    <?php endforeach; ?>
  </div>
</div>
<?php else:
    $reps = Database::all("SELECT r.*, u.firstname, u.lastname FROM cc_reports r LEFT JOIN cc_users u ON u.id=r.reporter_id ORDER BY r.status='open' DESC, r.id DESC LIMIT 200");
?>
<p class="rp-note" style="margin-bottom:1rem"><?=Theme::icon('lock', 14)?> Les messages entre membres sont privés. Une discussion n'apparaît ici que si un membre clique sur « Signaler » dedans.</p>
<?php if (!$reps): ?>
<div class="rp-empty"><?=Theme::icon('shield', 28)?><p>Aucun signalement.</p></div>
<?php else: ?>
<div class="rp-list">
  <?php foreach ($reps as $r): ?>
  <a class="rp-row<?=$r['status'] === 'open' ? ' open' : ''?>" href="<?=u('/admin/logs?tab=reports&r=' . (int)$r['id'])?>">
    <span class="rp-dot"></span>
    <span class="rp-t"><b><?=Helpers::e($kinds[$r['kind']] ?? $r['kind'])?></b> — signalé par <?=Helpers::e(trim($r['firstname'] . ' ' . $r['lastname']) ?: 'un membre')?><small><?=Helpers::e(Helpers::dateTimeFormat($r['created_at']))?><?=trim((string)$r['reason']) !== '' ? ' · ' . Helpers::e(mb_strimwidth($r['reason'], 0, 90, '…')) : ''?></small></span>
    <span class="rp-s"><?=$r['status'] === 'open' ? 'À traiter' : 'Traité'?></span>
  </a>
  <?php endforeach; ?>
</div>
<?php endif; endif; ?>
<style>
.rp-note{display:flex;align-items:center;gap:.4rem;font-size:.8rem;color:#64748b;margin:.5rem 0}
.rp-empty{text-align:center;padding:2.5rem 1rem;color:#94a3b8;background:#fff;border:1px solid #e2e8f0;border-radius:14px}
.rp-empty p{margin:.4rem 0 0;font-weight:700;color:#334155}
.rp-list{display:flex;flex-direction:column;background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden}
.rp-row{display:flex;align-items:center;gap:.8rem;padding:.85rem 1rem;border-bottom:1px solid #f1f5f9;color:inherit;text-decoration:none}
.rp-row:last-child{border-bottom:0}.rp-row:hover{background:#f8fafc;text-decoration:none}
.rp-dot{width:10px;height:10px;border-radius:50%;background:#cbd5e1;flex:none}.rp-row.open .rp-dot{background:#ef4444}
.rp-t{flex:1;min-width:0;font-size:.9rem}.rp-t small{display:block;color:#64748b;font-size:.78rem;margin-top:.1rem}
.rp-s{font-size:.75rem;font-weight:700;color:#64748b;white-space:nowrap}.rp-row.open .rp-s{color:#dc2626}
.rp-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:1.1rem 1.2rem}
.rp-top{display:flex;justify-content:space-between;gap:1rem;flex-wrap:wrap;align-items:flex-start}
.rp-top h2{margin:.2rem 0 .1rem;font-size:1.1rem}.rp-top small{color:#64748b}
.rp-k{font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:var(--color-primary)}
.rp-why{margin:1rem 0 0;padding:.75rem 1rem;background:#fef3c7;border-radius:10px;color:#78350f;font-size:.9rem}
.rp-done{color:#15803d;font-size:.85rem;display:flex;align-items:center;gap:.35rem}
.rp-ppl{font-size:.88rem;margin:.75rem 0 0}
.rp-msgs{margin-top:1rem;display:flex;flex-direction:column;gap:.4rem;background:#f8fafc;border-radius:12px;padding:1rem;max-height:70vh;overflow-y:auto}
.rp-day{align-self:center;font-size:.72rem;font-weight:700;color:#94a3b8;margin:.5rem 0 .2rem;text-transform:uppercase}
.rp-m{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:.5rem .75rem;max-width:min(85%,640px)}
.rp-m.rep{align-self:flex-end;border-color:color-mix(in srgb,var(--color-primary) 40%,#e2e8f0)}
.rp-m b{display:block;font-size:.78rem}.rp-m b small{font-weight:400;color:#94a3b8;margin-left:.3rem}
.rp-m span{display:block;font-size:.9rem;white-space:pre-wrap;overflow-wrap:anywhere}
.rp-sys{align-self:center;font-size:.75rem;color:#64748b}
</style>
