<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Sondages (pages publiques)
 *   /sondages            : sondages en cours (et terminés dont les résultats sont publics)
 *   /sondage/adresse     : page d'un sondage
 *   /sondage/adresse?embed=1 : version à intégrer (iframe), aussi sur un autre site
 * Le vote passe par /sondage-vote (traité dans index.php, avant le contrôle de session : jeton signé du formulaire).
 */
Poll::ensure();
$slug = strtolower(trim((string)($action ?? ''), '/'));

// ── Liste ──
if ($module === 'sondages' || $slug === '' || $slug === 'index') {
    $polls = Database::all("SELECT * FROM cc_polls WHERE status='published' AND listed=1 ORDER BY (closed_at IS NULL AND (ends_at IS NULL OR ends_at > NOW())) DESC, COALESCE(ends_at, '2999-01-01') ASC, id DESC LIMIT 60");
    $polls = array_values(array_filter($polls, fn($p) => Poll::state($p) !== 'scheduled' && ($p['audience'] !== 'members' || Auth::check() || Poll::state($p) === 'open')));
    $pageTitle = 'Sondages — ' . Config::get('club_name', '');
    ob_start(); ?>
<div class="gallery-hero"><div class="container"><h1 class="forum-title">Sondages</h1><p class="forum-subtitle">Donnez votre avis au club</p></div></div>
<div class="container" style="max-width:860px;margin:0 auto;padding:2rem 1rem 3rem">
<?php if (!$polls): ?>
  <div class="pl-empty">Aucun sondage pour le moment.</div>
<?php else: ?>
  <div class="pl-list">
  <?php foreach ($polls as $p): $st = Poll::state($p); $n = Poll::voters((int)$p['id']); $done = Poll::hasVoted($p); ?>
    <a class="pl-card" href="<?=Helpers::e(Poll::url($p))?>">
      <span class="pl-st pl-st-<?=$st?>"><?=Helpers::e(Poll::stateLabel($st))?></span>
      <b><?=Helpers::e($p['title'])?></b>
      <?php if (trim((string)$p['description']) !== ''): ?><span class="pl-d"><?=Helpers::e(Helpers::excerpt((string)$p['description'], 140))?></span><?php endif; ?>
      <span class="pl-m">
        <?php if ($st === 'open' && $p['ends_at']): ?><span>Jusqu'au <?=Helpers::e(Poll::when((string)$p['ends_at']))?></span><?php endif; ?>
        <?php if ($p['results_mode'] !== 'never'): ?><span><?=$n?> participant<?=$n > 1 ? 's' : ''?></span><?php endif; ?>
        <?php if ($p['audience'] === 'members'): ?><span>Membres</span><?php endif; ?>
        <span class="pl-go"><?=$done || $st === 'closed' ? 'Voir' : 'Répondre'?> <?=Theme::icon('right', 14)?></span>
      </span>
    </a>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
</div>
<style>
.pl-empty{text-align:center;padding:3.5rem 1rem;color:#94a3b8;background:#f8fafc;border-radius:16px;border:2px dashed #e2e8f0}
.pl-list{display:grid;gap:.8rem}
.pl-card{display:flex;flex-direction:column;gap:.35rem;padding:1.15rem 1.25rem;border:1.5px solid #e2e8f0;border-radius:16px;background:#fff;color:#0f172a;text-decoration:none;transition:border-color .15s,transform .15s,box-shadow .15s}
.pl-card:hover{border-color:var(--color-primary);transform:translateY(-2px);box-shadow:0 12px 28px -18px rgba(15,23,42,.4)}
.pl-card b{font-size:1.08rem;line-height:1.3}
.pl-d{color:#64748b;font-size:.9rem;line-height:1.5}
.pl-m{display:flex;flex-wrap:wrap;gap:.3rem .9rem;align-items:center;font-size:.8rem;color:#64748b;margin-top:.2rem}
.pl-go{margin-left:auto;display:inline-flex;align-items:center;gap:.25rem;font-weight:700;color:var(--color-primary)}
.pl-st{align-self:flex-start;font-size:.72rem;font-weight:700;border-radius:999px;padding:.18rem .6rem;background:#f1f5f9;color:#475569}
.pl-st-open{background:color-mix(in srgb,var(--color-primary) 12%,#fff);color:var(--color-primary)}
</style>
<?php
    $content = ob_get_clean();
    include CC_ROOT . '/templates/layout.php';
    return;
}

$p = Poll::find($slug);
$preview = $p && $p['status'] !== 'published' && Perm::can('polls');
if (!$p || ($p['status'] !== 'published' && !$preview)) { http_response_code(404); include CC_ROOT . '/templates/404.php'; exit; }

$notice = null; $justVoted = false;
if (isset($_GET['merci'])) { $notice = $p['thanks'] ?: 'Merci, votre réponse est enregistrée.'; $justVoted = Poll::hasVoted($p); }
if (isset($_GET['err'])) $notice = mb_substr((string)$_GET['err'], 0, 200);

// ── Version à intégrer (iframe) : page seule, intégrable partout ──
if (isset($_GET['embed']) || $param === 'embed') {
    header_remove('X-Frame-Options');
    header("Content-Security-Policy: frame-ancestors *; base-uri 'self'; object-src 'none'");
    header('X-Robots-Tag: noindex');
    $pc = Helpers::e((string)Config::get('primary_color', '#1d4ed8'));
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . Helpers::e($p['title']) . '</title>'
        . '<style>:root{--color-primary:' . $pc . '}html,body{margin:0;background:transparent}body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;-webkit-font-smoothing:antialiased}</style></head><body>'
        . Poll::render($p, 'embed', $justVoted ? ($p['thanks'] ?: 'Merci, votre réponse est enregistrée.') : $notice, $justVoted)
        . '<script>document.addEventListener("click",function(e){var a=e.target.closest("a[href]");if(a&&!a.target){a.target="_blank";a.rel="noopener";}});</script>'
        . '</body></html>';
    exit;
}

// ── Page du sondage ──
$pageTitle = $p['title'] . ' — ' . Config::get('club_name', '');
$pageDescription = Helpers::excerpt((string)($p['description'] ?: $p['title']), 155);
ob_start(); ?>
<div class="gallery-hero"><div class="container"><h1 class="forum-title"><?=Helpers::e($p['title'])?></h1><?php if (trim((string)$p['description']) !== ''): ?><p class="forum-subtitle"><?=nl2br(Helpers::e($p['description']))?></p><?php endif; ?></div></div>
<div class="container" style="max-width:820px;margin:0 auto;padding:2rem 1rem 3rem">
  <?php if ($preview): ?><div style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;border-radius:12px;padding:.7rem 1rem;margin:0 auto 1rem;max-width:720px;font-size:.88rem">Aperçu : ce sondage n'est pas encore publié, seuls les responsables le voient.</div><?php endif; ?>
  <?=Poll::render($p, 'page', $notice, $justVoted)?>
  <p style="text-align:center;margin:0"><a href="<?=u('/sondages')?>" style="font-size:.88rem;color:#64748b">Tous les sondages</a></p>
</div>
<?php
$content = ob_get_clean();
include CC_ROOT . '/templates/layout.php';
