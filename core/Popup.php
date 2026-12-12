<?php
/**
 * ClubCMS — Pop-up d'annonce du site (réglages, conditions d'affichage, rendu)
 */
class Popup
{
    /** Palettes proposées : nom => [couleur principale, fond, texte] */
    public const PRESETS = [
        'club'       => ['Couleurs du club', null, '#ffffff', '#1e293b'],
        'sombre'     => ['Sombre',           '#f59e0b', '#111827', '#f8fafc'],
        'noel'       => ['Noël',             '#c0392b', '#fff8f0', '#3b1d17'],
        'hiver'      => ['Hiver',            '#1565c0', '#eef6ff', '#0f2744'],
        'halloween'  => ['Halloween',        '#e67e22', '#1a0a00', '#fde7cf'],
        'valentin'   => ['Saint-Valentin',   '#e91e63', '#fff0f5', '#4a0f26'],
        'paques'     => ['Pâques',           '#7cb342', '#f9fff0', '#2b3a12'],
        'ete'        => ['Été',              '#f39c12', '#fffbea', '#3d2a00'],
        'rentree'    => ['Rentrée',          '#795548', '#f5f0eb', '#2e201b'],
        'fete'       => ['Fête du club',     '#9c27b0', '#faf0ff', '#2d0a36'],
        'promo'      => ['Promotion',        '#2e7d32', '#f0fff4', '#0f2e12'],
        'course'     => ['Course',           '#e3122d', '#0b0b0f', '#ffffff'],
    ];

    public static function defaults(): array
    {
        return [
            'enabled' => 0, 'start' => '', 'end' => '',
            'audience' => 'all', 'pages' => 'all', 'paths' => '',
            'trigger' => 'delay', 'delay' => 1, 'scroll' => 40,
            'freq' => 'session', 'overlay_close' => 1, 'overlay' => 55,
            'preset' => 'club', 'accent' => '', 'bg' => '#ffffff', 'text' => '#1e293b',
            'badge' => '', 'band' => 1, 'icon' => '',
            'title' => '', 'title_size' => 'm', 'title_font' => 'heading', 'title_upper' => 0, 'title_color' => '', 'align' => 'center',
            'message' => '', 'image' => '', 'image_pos' => 'top',
            'btn_text' => '', 'btn_url' => '', 'btn_newtab' => 0, 'btn2_text' => '', 'btn2_url' => '', 'btn_shape' => 'pill',
            'close_text' => 'Fermer',
            'countdown' => 0, 'countdown_end' => '', 'countdown_label' => '',
            'position' => 'center', 'width' => 'm', 'radius' => 20, 'animation' => 'zoom',
            'version' => 0,
        ];
    }

    /** Réglages enregistrés (avec reprise des anciens réglages la première fois) */
    public static function config(): array
    {
        $d = self::defaults();
        $saved = json_decode((string)Config::get('popup_cfg', ''), true);
        if (is_array($saved)) return array_merge($d, array_intersect_key($saved, $d));
        // anciens réglages (avant la refonte)
        if (Config::get('popup_title', '') === '' && Config::get('popup_message', '') === '') return $d;
        $old = ['noel' => 'noel', 'halloween' => 'halloween', 'valentin' => 'valentin', 'paques' => 'paques', 'noel_soldes' => 'hiver', 'ete' => 'ete', 'rentree' => 'rentree', 'anniversaire' => 'fete', 'promo' => 'promo'];
        $p = $old[Config::get('popup_theme', '')] ?? 'club';
        $c = array_merge($d, [
            'enabled' => (int)Config::get('popup_enabled', 0), 'preset' => $p,
            'accent' => self::PRESETS[$p][1] ?? '', 'bg' => Config::get('popup_bg_custom', '') ?: self::PRESETS[$p][2], 'text' => Config::get('popup_text_custom', '') ?: self::PRESETS[$p][3],
            'title' => (string)Config::get('popup_title', ''), 'message' => (string)Config::get('popup_message', ''),
            'btn_text' => (string)Config::get('popup_btn_text', ''), 'btn_url' => (string)Config::get('popup_btn_url', ''),
            'freq' => (int)Config::get('popup_show_once', 1) ? 'session' : 'always', 'overlay_close' => (int)Config::get('popup_overlay_close', 1),
            'countdown' => (int)Config::get('popup_show_countdown', 0), 'countdown_end' => (string)Config::get('popup_countdown_end', ''),
            'badge' => $p === 'club' ? '' : self::PRESETS[$p][0],
        ]);
        return $c;
    }

    /** Nettoie les réglages reçus du formulaire */
    public static function clean(array $in, array $cur): array
    {
        $d = self::defaults();
        $hex = fn($v, $def = '') => preg_match('/^#[0-9a-fA-F]{6}$/', (string)$v) ? strtolower($v) : $def;
        $one = fn($v, array $ok, $def) => in_array((string)$v, $ok, true) ? (string)$v : $def;
        $txt = fn($k, $n = 200) => mb_substr(trim(strip_tags((string)($in[$k] ?? ''))), 0, $n);
        $url = function ($k) use ($in) {
            $u = trim((string)($in[$k] ?? ''));
            return ($u === '' || preg_match('~^(https?://|/|#|mailto:|tel:)~i', $u)) ? mb_substr($u, 0, 500) : '';
        };
        $dt = fn($k) => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', (string)($in[$k] ?? '')) ? (string)$in[$k] : '';
        $c = [
            'enabled' => !empty($in['enabled']) ? 1 : 0, 'start' => $dt('start'), 'end' => $dt('end'),
            'audience' => $one($in['audience'] ?? '', ['all', 'guests', 'members'], 'all'),
            'pages' => $one($in['pages'] ?? '', ['all', 'home', 'list'], 'all'),
            'paths' => implode("\n", array_slice(array_filter(array_map(fn($l) => preg_replace('~[^a-zA-Z0-9/_\-*.]~', '', trim($l)), explode("\n", (string)($in['paths'] ?? '')))), 0, 30)),
            'trigger' => $one($in['trigger'] ?? '', ['delay', 'scroll', 'exit'], 'delay'),
            'delay' => max(0, min(120, (int)($in['delay'] ?? 1))), 'scroll' => max(5, min(100, (int)($in['scroll'] ?? 40))),
            'freq' => $one($in['freq'] ?? '', ['always', 'session', 'day', 'week', 'once'], 'session'),
            'overlay_close' => !empty($in['overlay_close']) ? 1 : 0, 'overlay' => max(0, min(90, (int)($in['overlay'] ?? 55))),
            'preset' => $one($in['preset'] ?? '', array_keys(self::PRESETS), 'club'),
            'accent' => $hex($in['accent'] ?? ''), 'bg' => $hex($in['bg'] ?? '', '#ffffff'), 'text' => $hex($in['text'] ?? '', '#1e293b'),
            'badge' => $txt('badge', 60), 'band' => !empty($in['band']) ? 1 : 0, 'icon' => $txt('icon', 8),
            'title' => $txt('title', 160), 'title_size' => $one($in['title_size'] ?? '', ['s', 'm', 'l', 'xl'], 'm'),
            'title_font' => $one($in['title_font'] ?? '', ['heading', 'body'], 'heading'), 'title_upper' => !empty($in['title_upper']) ? 1 : 0,
            'title_color' => $hex($in['title_color'] ?? ''), 'align' => $one($in['align'] ?? '', ['center', 'left'], 'center'),
            'message' => mb_substr(trim(strip_tags((string)($in['message'] ?? ''))), 0, 2000),
            'image' => $cur['image'] ?? '', 'image_pos' => $one($in['image_pos'] ?? '', ['top', 'side', 'bg'], 'top'),
            'btn_text' => $txt('btn_text', 60), 'btn_url' => $url('btn_url'), 'btn_newtab' => !empty($in['btn_newtab']) ? 1 : 0,
            'btn2_text' => $txt('btn2_text', 60), 'btn2_url' => $url('btn2_url'), 'btn_shape' => $one($in['btn_shape'] ?? '', ['pill', 'round', 'square'], 'pill'),
            'close_text' => $txt('close_text', 40),
            'countdown' => !empty($in['countdown']) ? 1 : 0, 'countdown_end' => $dt('countdown_end'), 'countdown_label' => $txt('countdown_label', 80),
            'position' => $one($in['position'] ?? '', ['center', 'bottom', 'corner', 'bar'], 'center'),
            'width' => $one($in['width'] ?? '', ['s', 'm', 'l'], 'm'), 'radius' => max(0, min(32, (int)($in['radius'] ?? 20))),
            'animation' => $one($in['animation'] ?? '', ['zoom', 'slide', 'fade', 'none'], 'zoom'),
        ];
        if (!empty($in['image_remove'])) $c['image'] = '';
        $c['version'] = time();
        return array_merge($d, $c);
    }

    public static function save(array $c): void
    {
        Config::set('popup_cfg', json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'popup');
        Config::set('popup_enabled', (int)$c['enabled'], 'popup'); // compatibilité
    }

    /** Doit-on l'afficher sur la page en cours ? */
    public static function shouldShow(array $c, string $route): bool
    {
        if (!$c['enabled'] || ($c['title'] === '' && $c['message'] === '' && $c['image'] === '')) return false;
        $now = date('Y-m-d\TH:i');
        if ($c['start'] !== '' && $now < $c['start']) return false;
        if ($c['end'] !== '' && $now >= $c['end']) return false;
        if ($c['audience'] === 'guests' && Auth::check()) return false;
        if ($c['audience'] === 'members' && !Auth::check()) return false;
        $route = '/' . trim($route === 'home' ? '' : $route, '/');
        if ($c['pages'] === 'home') return $route === '/';
        if ($c['pages'] === 'list') {
            foreach (array_filter(explode("\n", $c['paths'])) as $p) {
                $p = '/' . trim($p, '/');
                if (str_ends_with($p, '*') ? str_starts_with($route, rtrim($p, '*')) : $route === ($p === '/accueil' ? '/' : $p)) return true;
            }
            return false;
        }
        return true;
    }

    /** Couleurs effectives */
    public static function colors(array $c): array
    {
        $accent = $c['accent'] ?: (preg_match('/^#[0-9a-fA-F]{6}$/', (string)Config::get('primary_color', '')) ? Config::get('primary_color') : '#1d4ed8');
        return [$accent, $c['bg'], $c['text'], $c['title_color'] ?: $c['text']];
    }

    /** Encre lisible sur une couleur */
    public static function ink(string $hex): string
    {
        $h = ltrim($hex, '#'); if (strlen($h) !== 6) return '#ffffff';
        [$r, $g, $b] = [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#111827' : '#ffffff';
    }

    /** HTML complet du pop-up (aperçu = affiché tout de suite, sans mémoire) */
    public static function render(array $c, bool $preview = false, string $imgOverride = ''): string
    {
        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        [$accent, $bg, $text, $tcol] = self::colors($c);
        $ink = self::ink($accent);
        $img = $imgOverride !== '' ? $imgOverride : ($c['image'] !== '' ? (function_exists('asset') ? asset($c['image']) : $c['image']) : '');
        $pos = $c['position']; $isBar = $pos === 'bar';
        $w = ['s' => 360, 'm' => 460, 'l' => 620][$c['width']] + ($c['image_pos'] === 'side' && $img && !$isBar ? 220 : 0);
        $ts = ['s' => '1.1rem', 'm' => '1.45rem', 'l' => '1.9rem', 'xl' => '2.5rem'][$c['title_size']];
        $br = ['pill' => '999px', 'round' => '10px', 'square' => '2px'][$c['btn_shape']];
        $overlay = in_array($pos, ['center', 'bottom'], true);
        $cls = 'ccp ccp-' . $pos . ' ccp-a-' . $c['animation'] . ' ccp-al-' . $c['align'] . ($img ? ' ccp-img-' . $c['image_pos'] : '') . ($c['band'] ? ' ccp-band' : '');
        $key = 'ccpop_' . substr(md5($c['version'] . '|' . $c['title'] . '|' . $c['message']), 0, 12);
        ob_start(); ?>
<div id="ccpop" class="ccp-wrap<?= $overlay ? ' ccp-ov' : '' ?><?= $preview ? ' ccp-show ccp-prev' : '' ?>" style="--ccp-acc:<?= $e($accent) ?>;--ccp-ink:<?= $e($ink) ?>;--ccp-bg:<?= $e($bg) ?>;--ccp-tx:<?= $e($text) ?>;--ccp-tt:<?= $e($tcol) ?>;--ccp-w:<?= (int)$w ?>px;--ccp-r:<?= (int)$c['radius'] ?>px;--ccp-ts:<?= $ts ?>;--ccp-br:<?= $br ?>;--ccp-dim:<?= $c['overlay'] / 100 ?>" <?= $preview ? '' : 'hidden' ?>>
  <div class="<?= $cls ?>" role="dialog" aria-modal="<?= $overlay ? 'true' : 'false' ?>" aria-labelledby="ccp-t">
    <?php if ($img && $c['image_pos'] === 'bg'): ?><div class="ccp-bgimg" style="background-image:url('<?= $e($img) ?>')"></div><?php endif; ?>
    <?php if ($c['band'] && !$isBar): ?>
    <div class="ccp-hd"><span><?= $e($c['badge']) ?></span><button type="button" class="ccp-x" data-ccp-close aria-label="Fermer"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>
    <?php else: ?>
    <button type="button" class="ccp-x ccp-xf" data-ccp-close aria-label="Fermer"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
    <?php endif; ?>
    <div class="ccp-in">
      <?php if ($img && in_array($c['image_pos'], ['top', 'side'], true)): ?><div class="ccp-im"><img src="<?= $e($img) ?>" alt=""></div><?php endif; ?>
      <div class="ccp-bd">
        <?php if ($isBar && $c['badge'] !== ''): ?><span class="ccp-chip"><?= $e($c['badge']) ?></span><?php endif; ?>
        <?php if (!$c['band'] && !$isBar && $c['badge'] !== ''): ?><span class="ccp-chip"><?= $e($c['badge']) ?></span><?php endif; ?>
        <?php if ($c['icon'] !== '' && !$isBar): ?><div class="ccp-ic"><?= $e($c['icon']) ?></div><?php endif; ?>
        <?php if ($c['title'] !== ''): ?><h2 id="ccp-t" class="ccp-t" style="font-family:<?= $c['title_font'] === 'heading' ? 'var(--font-heading,inherit)' : 'inherit' ?>;text-transform:<?= $c['title_upper'] ? 'uppercase' : 'none' ?>;letter-spacing:<?= $c['title_upper'] ? '.04em' : 'normal' ?>"><?= $e($c['title']) ?></h2><?php endif; ?>
        <?php if ($c['message'] !== ''): ?><p class="ccp-m"><?= nl2br($e($c['message'])) ?></p><?php endif; ?>
        <?php if ($c['countdown'] && $c['countdown_end'] !== ''): ?>
        <div class="ccp-cd" data-end="<?= $e($c['countdown_end']) ?>">
          <?php if ($c['countdown_label'] !== ''): ?><small><?= $e($c['countdown_label']) ?></small><?php endif; ?>
          <div><?php foreach (['j' => 'jours', 'h' => 'heures', 'm' => 'min', 's' => 'sec'] as $k => $v): ?><span><b data-u="<?= $k ?>">00</b><i><?= $v ?></i></span><?php endforeach; ?></div>
        </div>
        <?php endif; ?>
        <?php if ($c['btn_text'] !== '' || $c['btn2_text'] !== ''): ?>
        <div class="ccp-bt">
          <?php if ($c['btn_text'] !== ''): ?><a class="ccp-b1" href="<?= $e($c['btn_url'] ?: '#') ?>"<?= $c['btn_newtab'] && $c['btn_url'] ? ' target="_blank" rel="noopener"' : '' ?><?= $c['btn_url'] ? '' : ' data-ccp-close' ?>><?= $e($c['btn_text']) ?></a><?php endif; ?>
          <?php if ($c['btn2_text'] !== ''): ?><a class="ccp-b2" href="<?= $e($c['btn2_url'] ?: '#') ?>"<?= $c['btn2_url'] ? '' : ' data-ccp-close' ?>><?= $e($c['btn2_text']) ?></a><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($c['close_text'] !== '' && !$isBar): ?><button type="button" class="ccp-cl" data-ccp-close><?= $e($c['close_text']) ?></button><?php endif; ?>
      </div>
    </div>
  </div>
</div>
<style>
.ccp-wrap{position:fixed;inset:0;z-index:99990;display:flex;align-items:center;justify-content:center;padding:16px;pointer-events:none}
.ccp-wrap[hidden]{display:none}
.ccp-wrap.ccp-ov{pointer-events:auto;background:rgba(0,0,0,0);transition:background .3s}
.ccp-wrap.ccp-ov.ccp-show{background:rgba(0,0,0,var(--ccp-dim))}
.ccp-wrap.ccp-ov.ccp-show:has(.ccp-bottom){align-items:flex-end}
.ccp{pointer-events:auto;position:relative;box-sizing:border-box;width:100%;max-width:var(--ccp-w);max-height:calc(100dvh - 32px);overflow:auto;background:var(--ccp-bg);color:var(--ccp-tx);border-radius:var(--ccp-r);box-shadow:0 24px 70px rgba(0,0,0,.3);font-size:15px;line-height:1.55;opacity:0;transition:opacity .3s,transform .35s cubic-bezier(.34,1.4,.64,1)}
.ccp *{box-sizing:border-box}
.ccp-show .ccp{opacity:1;transform:none}
.ccp-a-zoom{transform:scale(.88)}.ccp-a-slide{transform:translateY(40px)}.ccp-a-fade{transform:none}.ccp-a-none{transition:none;transform:none}
.ccp-bottom{border-bottom-left-radius:0;border-bottom-right-radius:0;max-width:min(var(--ccp-w),100%)}
.ccp-wrap:has(.ccp-bottom){padding-bottom:0}
.ccp-wrap:has(.ccp-corner){align-items:flex-end;justify-content:flex-end}
.ccp-corner{max-width:min(380px,100%)}
.ccp-wrap:has(.ccp-bar){align-items:flex-start;padding:0}
.ccp-bar{max-width:none;border-radius:0;background:var(--ccp-acc);color:var(--ccp-ink);box-shadow:0 4px 18px rgba(0,0,0,.18)}
.ccp-bar .ccp-in{display:flex;align-items:center;justify-content:center;padding:.6rem 3rem .6rem 1rem}
.ccp-bar .ccp-bd{display:flex;align-items:center;gap:.4rem 1rem;flex-wrap:wrap;justify-content:center;padding:0;text-align:center}
.ccp-bar .ccp-t{font-size:1rem !important;margin:0 !important;color:inherit !important}
.ccp-bar .ccp-m{margin:0;opacity:.9;font-size:.88rem}
.ccp-bar .ccp-bt{margin:0}
.ccp-bar .ccp-b1{background:var(--ccp-ink);color:var(--ccp-acc);padding:.4rem 1rem}
.ccp-bar .ccp-chip{background:rgba(255,255,255,.2);color:inherit}
.ccp-bar .ccp-cd{margin:0}
.ccp-hd{display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.65rem .75rem .65rem 1.15rem;background:var(--ccp-acc);color:var(--ccp-ink);font-size:.8rem;font-weight:700;letter-spacing:.05em;text-transform:uppercase;position:relative;z-index:1}
.ccp-x{display:flex;align-items:center;justify-content:center;width:32px;height:32px;border:0;border-radius:50%;background:rgba(127,127,127,.22);color:inherit;cursor:pointer;flex:none;transition:background .15s,transform .15s}
.ccp-x:hover{background:rgba(127,127,127,.38);transform:rotate(90deg)}
.ccp-xf{position:absolute;top:10px;right:10px;z-index:3;color:var(--ccp-tx);background:color-mix(in srgb,var(--ccp-bg) 70%,transparent)}
.ccp-bar .ccp-xf{top:50%;margin-top:-16px;color:var(--ccp-ink);background:rgba(127,127,127,.25)}
.ccp-in{position:relative;z-index:1}
.ccp-im img{display:block;width:100%;max-height:260px;object-fit:cover}
.ccp-img-side .ccp-in{display:grid;grid-template-columns:42% 1fr}
.ccp-img-side .ccp-im img{height:100%;max-height:none;min-height:220px}
.ccp-bgimg{position:absolute;inset:0;background-size:cover;background-position:center;opacity:.22;z-index:0}
.ccp-bd{padding:1.5rem 1.6rem 1.3rem}
.ccp-al-center .ccp-bd{text-align:center}
.ccp-chip{display:inline-block;background:color-mix(in srgb,var(--ccp-acc) 16%,transparent);color:var(--ccp-acc);font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;padding:.25rem .65rem;border-radius:999px;margin-bottom:.6rem}
.ccp-ic{font-size:2.6rem;line-height:1;margin-bottom:.5rem;animation:ccpBob 2s ease-in-out infinite}
.ccp-t{font-size:var(--ccp-ts);line-height:1.15;font-weight:800;color:var(--ccp-tt);margin:0 0 .55rem}
.ccp-m{margin:0 0 1rem;opacity:.85;white-space:normal}
.ccp-cd{margin:0 0 1rem}.ccp-cd small{display:block;font-size:.78rem;opacity:.75;margin-bottom:.35rem}
.ccp-cd div{display:flex;gap:.4rem;justify-content:center}.ccp-al-left .ccp-cd div{justify-content:flex-start}
.ccp-cd span{display:flex;flex-direction:column;align-items:center;min-width:54px;padding:.45rem .3rem;border-radius:10px;background:var(--ccp-acc);color:var(--ccp-ink)}
.ccp-cd b{font-size:1.35rem;line-height:1;font-variant-numeric:tabular-nums}.ccp-cd i{font-style:normal;font-size:.62rem;opacity:.8;margin-top:.2rem}
.ccp-bar .ccp-cd span{min-width:40px;padding:.2rem;background:rgba(0,0,0,.18);color:inherit}.ccp-bar .ccp-cd b{font-size:1rem}
.ccp-bt{display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:.6rem}.ccp-al-center .ccp-bt{justify-content:center}
.ccp-b1,.ccp-b2{display:inline-flex;align-items:center;justify-content:center;padding:.72rem 1.6rem;border-radius:var(--ccp-br);font-weight:700;font-size:.95rem;text-decoration:none;transition:transform .15s,box-shadow .15s,filter .15s}
.ccp-b1{background:var(--ccp-acc);color:var(--ccp-ink);box-shadow:0 6px 18px color-mix(in srgb,var(--ccp-acc) 40%,transparent)}
.ccp-b2{border:2px solid color-mix(in srgb,var(--ccp-tx) 25%,transparent);color:var(--ccp-tx)}
.ccp-b1:hover,.ccp-b2:hover{transform:translateY(-2px);filter:brightness(1.05)}
.ccp-cl{background:none;border:0;color:inherit;opacity:.55;font-size:.8rem;text-decoration:underline;cursor:pointer;padding:.25rem}
.ccp-cl:hover{opacity:.9}
@keyframes ccpBob{50%{transform:translateY(-6px)}}
@media(max-width:600px){.ccp-img-side .ccp-in{display:block}.ccp-img-side .ccp-im img{min-height:0;max-height:200px}.ccp-bd{padding:1.25rem 1.15rem 1.1rem}.ccp-corner{max-width:100%}.ccp-bt a{flex:1 1 auto}}
@media(prefers-reduced-motion:reduce){.ccp,.ccp-ic{transition:none;animation:none}}
</style>
<script>
(function(){
  var w=document.getElementById('ccpop'); if(!w) return;
  var PREV=<?= $preview ? 'true' : 'false' ?>, KEY=<?= json_encode($key) ?>, FREQ=<?= json_encode($c['freq']) ?>, TRIG=<?= json_encode($c['trigger']) ?>, DELAY=<?= (int)$c['delay'] ?>, SCROLL=<?= (int)$c['scroll'] ?>, OVC=<?= $c['overlay_close'] ? 'true' : 'false' ?>;
  function seen(){ if(PREV||FREQ==='always') return false; try{
    if(FREQ==='session') return !!sessionStorage.getItem(KEY);
    var t=+localStorage.getItem(KEY)||0; if(!t) return false;
    if(FREQ==='once') return true; return Date.now()-t < (FREQ==='day'?864e5:6048e5);
  }catch(e){return false;} }
  function remember(){ if(PREV) return; try{ if(FREQ==='session') sessionStorage.setItem(KEY,'1'); else if(FREQ!=='always') localStorage.setItem(KEY,String(Date.now())); }catch(e){} }
  var shown=false, last=null;
  function open(){ if(shown||seen()) return; shown=true; last=document.activeElement; w.hidden=false; requestAnimationFrame(function(){requestAnimationFrame(function(){w.classList.add('ccp-show'); var f=w.querySelector('.ccp-b1,.ccp-x'); if(f&&!PREV) try{f.focus({preventScroll:true});}catch(e){} });}); }
  function close(){ remember(); w.classList.remove('ccp-show'); if(PREV) return; setTimeout(function(){w.hidden=true; if(last&&last.focus) try{last.focus({preventScroll:true});}catch(e){} },300); }
  w.addEventListener('click',function(e){ var c=e.target.closest('[data-ccp-close]'); if(c){ e.preventDefault(); close(); return; } if(e.target===w&&OVC) close(); var a=e.target.closest('.ccp-b1[href],.ccp-b2[href]'); if(a) remember(); });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape'&&shown) close(); });
  var cd=w.querySelector('.ccp-cd');
  if(cd){ var end=new Date(cd.getAttribute('data-end')).getTime(); var tick=function(){ var d=Math.max(0,end-Date.now()); var v={j:Math.floor(d/864e5),h:Math.floor(d/36e5)%24,m:Math.floor(d/6e4)%60,s:Math.floor(d/1e3)%60}; cd.querySelectorAll('[data-u]').forEach(function(b){ b.textContent=String(v[b.getAttribute('data-u')]).padStart(2,'0'); }); }; tick(); setInterval(tick,1000); }
  if(PREV){ shown=true; return; }
  if(seen()) return;
  if(TRIG==='scroll'){ var onS=function(){ var h=document.documentElement; var p=(h.scrollTop||document.body.scrollTop)/Math.max(1,h.scrollHeight-h.clientHeight)*100; if(p>=SCROLL){ window.removeEventListener('scroll',onS); open(); } }; window.addEventListener('scroll',onS,{passive:true}); onS(); }
  else if(TRIG==='exit'){ if(matchMedia('(hover:hover)').matches){ document.addEventListener('mouseout',function h(e){ if(!e.relatedTarget&&e.clientY<=0){ document.removeEventListener('mouseout',h); open(); } }); } else setTimeout(open,Math.max(DELAY,15)*1000); }
  else setTimeout(open,DELAY*1000);
})();
</script>
<?php
        return ob_get_clean();
    }
}
