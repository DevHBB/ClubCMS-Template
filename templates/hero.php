<?php
/**
 * ClubCMS — Bannière d'accueil du nouveau design (Holeshot / Night Race)
 * Variables attendues (définies dans modules/home/controller.php) : $heroSub, $heroBtn1L/U, $heroBtn2L/U
 */
$thStyle  = Theme::style();
$thCenter = Theme::center();
$thLines  = Theme::titleLines();
$thOutl   = Theme::get('outline_last') === '1';
$thEmb    = Theme::emblemUrl();
$thBg     = Theme::get('hero_bg');
$thCd     = Theme::countdown();
$thSlots  = Theme::get('events') === '1' ? Theme::nextSlots((int)Theme::get('events_count')) : [];
$thClub   = Config::get('club_name', '');
$thMonths = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
$thDays   = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];

// ── Élément central ───────────────────────────────────────────
ob_start();
if ($thCenter === 'plate'):
  $plateText = Theme::get('plate_text');
  $plateSub  = Theme::get('plate_sub');
  $useEmb    = Theme::get('plate_mode') === 'emblem' && $thEmb; ?>
  <div class="th-plate" data-tilt>
    <svg viewBox="0 0 400 460" aria-hidden="true">
      <defs>
        <linearGradient id="thPg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#fff"/><stop offset="1" stop-color="#d9dde2"/></linearGradient>
        <linearGradient id="thGloss" x1="0" y1="0" x2="1" y2="0"><stop offset=".3" stop-color="#fff" stop-opacity="0"/><stop offset=".5" stop-color="#fff" stop-opacity=".5"/><stop offset=".7" stop-color="#fff" stop-opacity="0"/></linearGradient>
        <clipPath id="thPc"><path d="M60 40 Q200 -6 340 40 L376 300 Q380 380 300 420 Q200 470 100 420 Q20 380 24 300Z"/></clipPath>
      </defs>
      <path d="M60 46 Q200 0 340 46 L376 306 Q380 386 300 426 Q200 476 100 426 Q20 386 24 306Z" fill="#8f979f"/>
      <path d="M60 40 Q200 -6 340 40 L376 300 Q380 380 300 420 Q200 470 100 420 Q20 380 24 300Z" fill="url(#thPg)"/>
      <path d="M60 40 Q200 -6 340 40 L346 70 Q200 26 54 70Z" fill="var(--accent)"/>
      <path d="M34 372 Q200 342 366 372 L362 398 Q200 370 38 398Z" fill="var(--accent)"/>
      <?php if ($useEmb): ?>
        <image href="<?= Helpers::e($thEmb) ?>" x="62" y="80" width="276" height="250" preserveAspectRatio="xMidYMid meet"/>
      <?php else: ?>
        <text x="200" y="<?= $plateSub ? 290 : 310 ?>" text-anchor="middle" class="th-plate-num" font-size="<?= mb_strlen($plateText) > 2 ? 170 : 230 ?>" fill="#0b1b28"><?= Helpers::e($plateText) ?></text>
        <?php if ($plateSub): ?><text x="200" y="345" text-anchor="middle" class="th-plate-sub" font-size="22" letter-spacing="7" fill="#0b1b28"><?= Helpers::e(mb_strtoupper($plateSub)) ?></text><?php endif; ?>
      <?php endif; ?>
      <circle cx="90" cy="70" r="7" fill="#9aa3ad"/><circle cx="310" cy="70" r="7" fill="#9aa3ad"/>
      <g fill="#6b4a2f" opacity=".45"><circle cx="352" cy="250" r="8"/><circle cx="364" cy="268" r="4"/><circle cx="50" cy="330" r="6"/></g>
      <rect class="th-gloss" x="-400" y="0" width="400" height="460" fill="url(#thGloss)" clip-path="url(#thPc)"/>
    </svg>
  </div>
<?php elseif ($thCenter === 'wheel'): ?>
  <div class="th-wheel">
    <svg viewBox="0 0 600 600" aria-hidden="true">
      <g class="th-spin">
        <circle cx="300" cy="300" r="262" fill="#151515"/>
        <g class="th-knobs" fill="#1f1f1f"></g>
        <circle cx="300" cy="300" r="232" fill="#101010"/>
        <circle cx="300" cy="300" r="214" fill="none" stroke="#c9ccd1" stroke-width="16"/>
        <circle cx="300" cy="300" r="204" fill="none" stroke="#6d7177" stroke-width="3"/>
        <g class="th-spokes" stroke="#b9bcc1" stroke-width="2.6"></g>
        <circle cx="300" cy="300" r="92" fill="none" stroke="var(--accent)" stroke-width="22" stroke-dasharray="18 10"/>
        <circle cx="300" cy="300" r="70" fill="#1b1b1b" stroke="#333" stroke-width="2"/>
        <circle cx="300" cy="300" r="40" fill="var(--accent)"/>
        <circle cx="300" cy="300" r="16" fill="#0a0a0a"/>
        <g fill="#0a0a0a"><circle cx="300" cy="262" r="5"/><circle cx="338" cy="300" r="5"/><circle cx="300" cy="338" r="5"/><circle cx="262" cy="300" r="5"/></g>
        <g fill="#5b3f29"><path d="M100 160 q30 -10 50 10 q-30 20 -50 -10Z"/><circle cx="470" cy="420" r="14"/><circle cx="492" cy="440" r="6"/><path d="M420 90 q30 4 40 24 q-30 0 -40 -24Z"/></g>
      </g>
    </svg>
  </div>
<?php elseif ($thCenter === 'image'): ?>
  <div class="th-img" data-tilt><img src="<?= asset(Theme::get('center_image')) ?>" alt=""></div>
<?php elseif ($thCenter === 'logo' && $thEmb): ?>
  <div class="th-img th-img-logo" data-tilt><img src="<?= Helpers::e($thEmb) ?>" alt="<?= Helpers::e($thClub) ?>"></div>
<?php endif;
$thCenterHtml = ob_get_clean();

// ── Titre (taille adaptée à la ligne la plus longue) ──────────
$thTl = max(4, max(array_map('mb_strlen', $thLines ?: ['xxxx'])));
$thTitle = '';
foreach ($thLines as $i => $l) {
    $o = ($thOutl && $i === count($thLines) - 1 && count($thLines) > 1) ? ' class="o"' : '';
    $thTitle .= '<span' . $o . '><i>' . Helpers::e($l) . '</i></span>';
}

// ── Boutons ───────────────────────────────────────────────────
$thBtns = '';
if ($heroBtn1L) $thBtns .= '<a class="th-btn th-btn-1" href="' . u($heroBtn1U) . '">' . Helpers::e($heroBtn1L) . '<i>' . Theme::icon($thStyle === 'nightrace' ? 'arrow' : 'plus', 16) . '</i></a>';
if ($heroBtn2L) $thBtns .= '<a class="th-btn th-btn-2" href="' . u($heroBtn2U) . '">' . Helpers::e($heroBtn2L) . '</a>';

// ── Compte à rebours ──────────────────────────────────────────
$thCdHtml = '';
if ($thCd) {
    $thCdHtml = '<div class="th-count" data-cd="' . ($thCd['ts'] * 1000) . '">'
      . '<div class="th-count-lbl">' . Helpers::e($thCd['label']) . '<b>' . Helpers::e($thCd['place'] ?: date('d/m', $thCd['ts'])) . '</b></div>'
      . '<div class="th-u"><b data-k="d">00</b><small>Jours</small></div><div class="th-u"><b data-k="h">00</b><small>Heures</small></div>'
      . '<div class="th-u"><b data-k="m">00</b><small>Min</small></div><div class="th-u"><b data-k="s">00</b><small>Sec</small></div></div>';
}

// ── Cartes prochains créneaux ─────────────────────────────────
$thEvHtml = '';
if ($thSlots) {
    $thEvHtml .= '<div class="th-events"><div class="th-ev-track">';
    foreach ($thSlots as $k => $s) {
        $ts = strtotime($s['date_start']);
        $places = '';
        if ((int)$s['max_participants'] > 0) {
            $left = (int)$s['max_participants'] - (int)$s['booked'];
            $places = $left > 0 ? $left . ' place' . ($left > 1 ? 's' : '') . ' restante' . ($left > 1 ? 's' : '') : 'Complet';
        } else {
            $places = date('H\hi', $ts);
        }
        $thEvHtml .= '<a class="th-ev' . ($k === 0 ? ' on' : '') . '" href="' . u('/planning') . '">'
          . '<div class="th-ev-day">' . date('d', $ts) . '</div>'
          . '<div class="th-ev-mo">' . $thMonths[(int)date('n', $ts)] . ' · ' . $thDays[(int)date('w', $ts)] . '</div>'
          . '<p>' . Helpers::e($s['title']) . '</p><div class="th-ev-pl">' . Helpers::e($places) . '</div></a>';
    }
    $thEvHtml .= '</div>';
    if (count($thSlots) > 1) {
        $thEvHtml .= '<div class="th-ev-nav"><button type="button" data-ev="-1" aria-label="Précédent">' . Theme::icon('left', 16) . '</button><button type="button" data-ev="1" aria-label="Suivant">' . Theme::icon('right', 16) . '</button></div>';
    }
    $thEvHtml .= '</div>';
}

$thBgHtml = $thBg ? '<div class="th-hero-photo" style="background-image:url(\'' . Helpers::e(asset($thBg)) . '\');opacity:' . ((int)Theme::get('hero_bg_opacity') / 100) . '"></div>' : '';
?>

<?php if ($thStyle === 'nightrace'): ?>
<section class="th-hero th-hero-nr<?= $thCenter === 'none' ? ' no-center' : '' ?>">
  <?= $thBgHtml ?>
  <?php if (Theme::get('hazard') === '1'): ?><div class="th-hazard"></div><?php endif; ?>
  <?php if (Theme::get('ghost') === '1'): $gt = Theme::get('ghost_text') ?: (Config::get('club_sport') ?: $thClub); ?>
    <div class="th-ghost" aria-hidden="true"><?= str_repeat(Helpers::e($gt) . ' ', 4) ?></div>
  <?php endif; ?>
  <?php if ($thCenter !== 'none'): ?><div class="th-slab"></div><?php endif; ?>
  <div class="th-hero-txt">
    <div class="th-kick"><?php if (Theme::get('tag')): ?><b><?= Helpers::e(Theme::get('tag')) ?></b><?php endif; ?><?= Helpers::e(Theme::get('kicker') ?: $thClub) ?></div>
    <h1 class="th-title" style="--tl:<?= $thTl ?>"><?= $thTitle ?></h1>
    <?php if ($heroSub): ?><p class="th-lead"><?= Helpers::e($heroSub) ?></p><?php endif; ?>
    <?= $thCdHtml ?>
    <?php if ($thBtns): ?><div class="th-acts"><?= $thBtns ?></div><?php endif; ?>
  </div>
  <div class="th-hero-center">
    <?= $thCenterHtml ?>
    <?php if (Theme::get('tag_big')): ?><div class="th-tag"><small><?= Helpers::e(Theme::get('tag_small')) ?></small><b><?= Helpers::e(Theme::get('tag_big')) ?></b></div><?php endif; ?>
  </div>
  <?php if ($thEvHtml): ?><div class="th-hero-events"><?= $thEvHtml ?></div><?php endif; ?>
</section>

<?php else: ?>
<section class="th-hero th-hero-hs<?= $thCenter === 'none' ? ' no-center' : '' ?>">
  <?= $thBgHtml ?>
  <?php if (Theme::get('tracks') === '1'): ?>
  <svg class="th-tracks" viewBox="0 0 1440 900" preserveAspectRatio="none" aria-hidden="true">
    <defs><pattern id="thTread" width="26" height="14" patternUnits="userSpaceOnUse"><path d="M2 2h9l-3 10H0z M15 2h9l-3 10h-8z" fill="#fff"/></pattern></defs>
    <path d="M-50 760 C 300 560, 600 900, 900 560 S 1300 200, 1500 300" stroke="url(#thTread)" stroke-width="44" fill="none"/>
    <path d="M-50 200 C 200 380, 520 120, 760 300 S 1200 700, 1500 640" stroke="url(#thTread)" stroke-width="30" fill="none" opacity=".6"/>
  </svg>
  <?php endif; ?>
  <?php if (Theme::get('dust') === '1'): ?><canvas class="th-dust"></canvas><?php endif; ?>
  <div class="th-hero-grid">
    <div class="th-hero-txt">
      <?php if (Theme::get('kicker')): ?><div class="th-kick"><?= Helpers::e(Theme::get('kicker')) ?></div><?php endif; ?>
      <h1 class="th-title" style="--tl:<?= $thTl ?>"><?= $thTitle ?></h1>
      <?php if ($heroSub): ?><p class="th-lead"><?= Helpers::e($heroSub) ?></p><?php endif; ?>
      <?php if ($thBtns): ?><div class="th-acts"><?= $thBtns ?></div><?php endif; ?>
      <?= $thCdHtml ?>
    </div>
    <div class="th-hero-center"><div class="th-shadow"></div><?= $thCenterHtml ?></div>
    <div class="th-hero-side">
      <?= $thEvHtml ?>
      <?php $big = Theme::lines('big'); if ($big): ?>
        <div class="th-big"><?php foreach ($big as $i => $b): ?><span<?= $i === count($big) - 1 && count($big) > 1 ? ' class="o"' : '' ?>><?= Helpers::e($b) ?></span><?php endforeach; ?></div>
      <?php endif; ?>
    </div>
  </div>
  <?php if (Theme::get('badge_big')): ?>
  <div class="th-badge"><span class="th-badge-sq"><?= Theme::icon('chevron', 20) ?></span><div><small><?= Helpers::e(Theme::get('badge_small')) ?></small><b><?= Helpers::e(Theme::get('badge_big')) ?></b></div></div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php $mq = Theme::get('marquee') === '1' ? Theme::lines('marquee_text') : []; if ($mq): ?>
<div class="th-marq" aria-hidden="true"><div class="th-marq-in">
  <?php for ($r = 0; $r < 2; $r++): foreach ($mq as $m): ?>
    <span><?= Helpers::e($m) ?><svg width="26" height="26" viewBox="0 0 30 30"><path d="M4 26 L15 4 L26 26Z" fill="currentColor"/></svg></span>
  <?php endforeach; endfor; ?>
</div></div>
<?php endif; ?>
