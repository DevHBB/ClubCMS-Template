<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Tableau de bord de l'administration
 * Mêmes informations qu'avant, présentées dans l'esprit du design du site (icônes SVG, aucune emoji).
 */
$pageTitle = 'Tableau de bord';
ob_start();

// ── Données ──────────────────────────────────────────────────────
$q = function (string $sql, array $p = []) { try { return (int)Database::scalar($sql, $p); } catch (Throwable $e) { return 0; } };

$deleteRequests = [];
try {
    $delRows = Database::all("SELECT `key`, `value` FROM cc_config WHERE `key` LIKE 'delete_request_%' AND `group`='delete_requests' AND `value` != ''");
    foreach ($delRows as $row) {
        $d = json_decode($row['value'], true);
        if ($d && !empty($d['user_id'])) $deleteRequests[] = $d;
    }
} catch (Exception $e) {}

$unreadContact = 0;
try {
    Database::run("CREATE TABLE IF NOT EXISTS cc_contact_messages (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, email VARCHAR(200) NOT NULL, subject VARCHAR(300) DEFAULT '', message TEXT NOT NULL, ip VARCHAR(45) DEFAULT '', read_at DATETIME DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $unreadContact = (int)Database::scalar("SELECT COUNT(*) FROM cc_contact_messages WHERE read_at IS NULL");
} catch (Exception $e) {}

$nMembers  = $q("SELECT COUNT(*) FROM cc_users WHERE status='active'");
$nBookings = $q("SELECT COUNT(*) FROM cc_planning_bookings b JOIN cc_planning_slots s ON s.id=b.slot_id WHERE b.status='pending' AND s.date_end >= NOW()");
$nOrders   = $q("SELECT COUNT(*) FROM cc_shop_orders WHERE status IN ('pending','paid')");
$nSlots    = $q("SELECT COUNT(*) FROM cc_planning_slots WHERE date_start >= NOW() AND published=1");
$nTopics   = $q("SELECT COUNT(*) FROM cc_forum_topics WHERE created_at > DATE_SUB(NOW(),INTERVAL 7 DAY)");
$nNews     = $q("SELECT COUNT(*) FROM cc_newsletter_subscribers WHERE active=1");

$nextSlots = [];
try {
    $nextSlots = Database::all("SELECT s.id,s.title,s.date_start,s.date_end,s.max_participants,
        (SELECT COUNT(*) FROM cc_planning_bookings b WHERE b.slot_id=s.id AND b.status<>'cancelled') AS booked
        FROM cc_planning_slots s WHERE s.published=1 AND s.date_start>=NOW() ORDER BY s.date_start ASC LIMIT 5");
} catch (Throwable $e) {
    try { $nextSlots = Database::all("SELECT id,title,date_start,date_end,max_participants,0 AS booked FROM cc_planning_slots WHERE published=1 AND date_start>=NOW() ORDER BY date_start ASC LIMIT 5"); } catch (Throwable $e2) {}
}
$lastUsers  = [];
$lastOrders = [];
try { $lastUsers  = Database::all("SELECT * FROM cc_users ORDER BY created_at DESC LIMIT 6"); } catch (Throwable $e) {}
try { $lastOrders = Database::all("SELECT * FROM cc_shop_orders ORDER BY created_at DESC LIMIT 6"); } catch (Throwable $e) {}

try {
    $vst      = Stats::summary();
    $pvToday = $vst['today']; $pvWeek = $vst['week']; $pvMonth = $vst['month'];
    $pvPages = $vst['pages']; $pvDays = $vst['days'];
    $pvTotalPages = max(1, $vst['pagesMonth']);
    $hasStats = true;
} catch (Exception $e) { $hasStats = false; }

$me     = Auth::user();
$jours  = ['dimanche','lundi','mardi','mercredi','jeudi','vendredi','samedi'];
$mois   = ['','janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
$moisC  = ['','janv.','févr.','mars','avr.','mai','juin','juil.','août','sept.','oct.','nov.','déc.'];
$today  = ucfirst($jours[(int)date('w')]) . ' ' . (int)date('j') . ' ' . $mois[(int)date('n')] . ' ' . date('Y');
$hello  = (int)date('G') < 18 ? 'Bonjour' : 'Bonsoir';
$stUser = ['active' => ['Actif','ok'], 'pending' => ['En attente','wait'], 'banned' => ['Bloqué','ko'], 'inactive' => ['Inactif','mute']];
$stOrd  = ['paid' => ['Payée','ok'], 'pending' => ['En attente','wait'], 'shipped' => ['Expédiée','ok'], 'delivered' => ['Livrée','ok'], 'cancelled' => ['Annulée','mute'], 'refunded' => ['Remboursée','mute']];
$I = fn($n, $s = 18) => Theme::icon($n, $s);
?>
<style>
.db{display:grid;gap:22px}
.db-hero{position:relative;overflow:hidden;border-radius:22px;padding:30px 32px;color:#fff;isolation:isolate;
  background:radial-gradient(60% 120% at 90% 0%,color-mix(in srgb,var(--accent) 35%,transparent),transparent 60%),var(--ink)}
.db-hero::before{content:"";position:absolute;inset:0;z-index:-1;opacity:.07;background:repeating-linear-gradient(-55deg,transparent 0 22px,#fff 22px 24px);-webkit-mask:linear-gradient(90deg,transparent 35%,#000);mask:linear-gradient(90deg,transparent 35%,#000)}
.db-hero small{display:block;font-size:.72rem;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:var(--accent-hi)}
.db-hero h1{margin:8px 0 4px;font-family:var(--font-heading);font-size:clamp(2rem,4vw,3rem);line-height:.95;text-transform:uppercase;letter-spacing:.01em;color:#fff}
.db-hero p{margin:0;color:rgba(255,255,255,.65);font-size:.9rem}
.db-quick{display:flex;flex-wrap:wrap;gap:10px;margin-top:22px}
.db-quick a{display:inline-flex;align-items:center;gap:8px;height:40px;padding:0 16px;border-radius:999px;font-size:.82rem;font-weight:600;text-decoration:none!important;
  background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.16);color:#fff!important;transition:background .2s,border-color .2s}
.db-quick a:hover{background:rgba(255,255,255,.14);border-color:rgba(255,255,255,.3)}
.db-quick a.main{background:var(--accent);border-color:var(--accent);color:var(--accent-ink)!important}
.db-quick em{font-style:normal;min-width:20px;height:20px;padding:0 6px;border-radius:99px;background:var(--accent);color:var(--accent-ink);display:grid;place-items:center;font-size:.7rem}
.db-alert{display:flex;gap:14px;align-items:flex-start;padding:16px 18px;border-radius:16px;font-size:.86rem}
.db-alert .ic{flex:none;margin-top:1px}
.db-alert b{display:block;margin-bottom:3px}
.db-alert a{font-weight:700;text-decoration:none}
.db-alert.red{background:#fff5f5;border:1.5px solid #fecaca;color:#9b1c1c}.db-alert.red a{color:#dc2626}
.db-alert.blue{background:#eff6ff;border:1.5px solid #bfdbfe;color:#1e40af}.db-alert.blue a{color:#1d4ed8}
.db-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px}
.db-kpi{position:relative;display:block;padding:18px;border-radius:18px;background:#fff;border:1px solid #e5e9f0;text-decoration:none!important;color:#0f172a;transition:transform .2s,box-shadow .2s,border-color .2s;overflow:hidden}
.db-kpi:hover{transform:translateY(-3px);border-color:color-mix(in srgb,var(--accent) 45%,#e5e9f0);box-shadow:0 14px 30px rgba(15,23,42,.08)}
.db-kpi i{display:grid;place-items:center;width:40px;height:40px;border-radius:12px;background:color-mix(in srgb,var(--accent) 12%,#fff);color:var(--accent);font-style:normal}
.db-kpi b{display:block;margin-top:14px;font-family:var(--font-heading);font-size:2.4rem;line-height:1;letter-spacing:.01em}
.db-kpi span{display:block;margin-top:6px;font-size:.74rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#64748b}
.db-kpi.hot{border-color:color-mix(in srgb,var(--accent) 55%,#e5e9f0)}
.db-kpi.hot::after{content:"";position:absolute;top:14px;right:14px;width:9px;height:9px;border-radius:50%;background:var(--accent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 20%,transparent)}
.db-cols{display:grid;grid-template-columns:1fr 1fr;gap:22px}
.db-card{background:#fff;border:1px solid #e5e9f0;border-radius:18px;overflow:hidden}
.db-card-h{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:16px 20px;border-bottom:1px solid #eef1f5}
.db-card-h h2{display:flex;align-items:center;gap:10px;margin:0;font-size:.95rem;font-weight:700;color:#0f172a;flex-wrap:wrap}
.db-card-h h2 .ic{color:var(--accent)}
.db-card-h a{font-size:.78rem;font-weight:700;color:#64748b;text-decoration:none;display:inline-flex;align-items:center;gap:4px;white-space:nowrap}
.db-card-h a:hover{color:var(--accent)}
.db-empty{padding:26px 20px;color:#94a3b8;font-size:.86rem;text-align:center}
.db-row{display:flex;align-items:center;gap:14px;padding:12px 20px;border-bottom:1px solid #f3f5f8}
.db-row:last-child{border-bottom:0}
.db-date{flex:none;width:50px;text-align:center;border-radius:12px;background:var(--ink);color:#fff;padding:6px 0}
.db-date b{display:block;font-family:var(--font-heading);font-size:1.4rem;line-height:1}
.db-date small{font-size:.6rem;letter-spacing:.08em;text-transform:uppercase;color:var(--accent-hi)}
.db-row-t{flex:1;min-width:0}
.db-row-t b{display:block;font-size:.88rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.db-row-t small{display:block;color:#64748b;font-size:.76rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.db-fill{width:90px;flex:none}
.db-fill div{height:6px;border-radius:9px;background:#eef1f5;overflow:hidden}
.db-fill div i{display:block;height:100%;background:var(--accent);border-radius:9px}
.db-fill small{display:block;text-align:right;font-size:.7rem;color:#64748b;margin-top:4px}
.db-av{flex:none;width:36px;height:36px;border-radius:50%;display:grid;place-items:center;font-size:.72rem;font-weight:700;background:color-mix(in srgb,var(--accent) 14%,#fff);color:color-mix(in srgb,var(--accent) 80%,#000)}
.db-st{flex:none;font-size:.68rem;font-weight:700;padding:4px 9px;border-radius:99px;text-transform:uppercase;letter-spacing:.04em}
.db-st.ok{background:#dcfce7;color:#166534}.db-st.wait{background:#fef3c7;color:#92400e}.db-st.ko{background:#fee2e2;color:#991b1b}.db-st.mute{background:#f1f5f9;color:#64748b}
.db-num{font-weight:700;font-size:.88rem;white-space:nowrap}
.db-visits{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;padding:20px 20px 4px}
.db-visits div{border-radius:14px;background:#f6f8fb;padding:14px 16px}
.db-visits b{display:block;font-family:var(--font-heading);font-size:2rem;line-height:1;color:var(--ink)}
.db-visits span{font-size:.74rem;color:#64748b;font-weight:600}
.db-vcols{display:grid;grid-template-columns:1fr 1fr;gap:24px;padding:18px 20px 22px}
.db-vt{font-size:.8rem;font-weight:700;color:#475569;margin-bottom:12px}
.db-bar{display:flex;align-items:center;gap:10px;margin-bottom:9px;font-size:.8rem}
.db-bar span{width:110px;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#334155}
.db-bar div{flex:1;height:8px;background:#eef1f5;border-radius:99px;overflow:hidden}
.db-bar div i{display:block;height:100%;min-width:4px;background:var(--accent);border-radius:99px}
.db-bar b{width:40px;text-align:right;color:#64748b;font-weight:600}
.db-chart{display:flex;align-items:flex-end;gap:5px;height:130px;padding-top:24px}
.db-chart div{position:relative;flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;gap:5px}
.db-chart i{display:block;width:100%;border-radius:6px 6px 2px 2px;background:linear-gradient(var(--accent),color-mix(in srgb,var(--accent) 55%,#fff));opacity:.85;transition:opacity .2s}
.db-chart small{font-size:.6rem;color:#94a3b8}
.db-chart div:hover i{opacity:1}
.db-chart div::after{content:attr(data-v);position:absolute;top:-22px;left:50%;transform:translate(-50%,6px);opacity:0;pointer-events:none;white-space:nowrap;z-index:2;
  background:var(--ink);color:#fff;font-size:.7rem;font-weight:600;padding:4px 9px;border-radius:999px;transition:opacity .15s,transform .15s}
.db-chart div:hover::after{opacity:1;transform:translate(-50%,0)}
.db-chart div:nth-last-child(-n+3)::after{left:auto;right:0;transform:translate(0,6px)}.db-chart div:nth-last-child(-n+3):hover::after{transform:none}
.db-chart div:nth-child(-n+3)::after{left:0;transform:translate(0,6px)}.db-chart div:nth-child(-n+3):hover::after{transform:none}
.db-note{font-size:.72rem;color:#94a3b8;font-weight:400}
@media(max-width:1100px){.db-cols{grid-template-columns:1fr}}
@media(max-width:700px){
  .db-hero{padding:22px 20px;border-radius:18px}
  .db-kpis{grid-template-columns:1fr 1fr;gap:10px}
  .db-kpi{padding:14px}.db-kpi b{font-size:2rem}
  .db-visits{grid-template-columns:1fr 1fr 1fr;gap:8px;padding:14px}
  .db-visits div{padding:10px}.db-visits b{font-size:1.5rem}
  .db-vcols{grid-template-columns:1fr;padding:14px}
  .db-row{padding:12px 14px;gap:10px}
  .db-fill{width:64px}
  .db-quick a{height:38px;padding:0 13px}
}
</style>

<div class="db">
  <!-- Bienvenue + raccourcis -->
  <section class="db-hero">
    <small><?=Helpers::e($today)?></small>
    <h1><?=$hello?>, <?=Helpers::e($me['firstname'] ?? '')?></h1>
    <p>Voici ce qui se passe au <?=Helpers::e(Config::get('club_name', 'club'))?>.</p>
    <div class="db-quick">
      <?php if (Perm::can('planning')): ?><a class="main" href="<?=u('/admin/planning')?>"><?=$I('plus', 16)?>Nouveau créneau</a><?php endif; ?>
      <?php if (Perm::can('articles')): ?><a href="<?=u('/admin/articles')?>"><?=$I('news', 16)?>Nouvel article</a><?php endif; ?>
      <?php if ($nBookings && Perm::can('planning')): ?><a href="<?=u('/admin/planning')?>"><?=$I('check', 16)?>Réservations à confirmer <em><?=$nBookings?></em></a><?php endif; ?>
      <?php if (Perm::can('shop')): ?><a href="<?=u('/admin/shop?tab=orders')?>"><?=$I('cart', 16)?>Commandes<?php if ($nOrders): ?> <em><?=$nOrders?></em><?php endif; ?></a><?php endif; ?>
      <a href="<?=u('/')?>" target="_blank" rel="noopener"><?=$I('external', 16)?>Voir le site</a>
    </div>
  </section>

  <?php if (!empty($deleteRequests) && Perm::can('users')): ?>
  <div class="db-alert red"><?=$I('trash', 20)?>
    <div><b><?=count($deleteRequests)?> demande<?=count($deleteRequests) > 1 ? 's' : ''?> de suppression de compte en attente</b>
      <?php foreach ($deleteRequests as $dr): ?>
      <div><?=Helpers::e($dr['name'] ?? '?')?> (<?=Helpers::e($dr['email'] ?? '')?>)<?php if (!empty($dr['reason'])): ?> — <em><?=Helpers::e($dr['reason'])?></em><?php endif; ?>
        · <a href="<?=u('/admin/users')?>&search=<?=urlencode($dr['email'] ?? '')?>">Voir le membre</a></div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php $nReports = (Perm::can('logs') && class_exists('Community')) ? Community::openReports() : 0; if ($nReports): ?>
  <div class="db-alert red"><?=$I('shield', 20)?>
    <div><b><?=$nReports?> discussion<?=$nReports > 1 ? 's' : ''?> signalée<?=$nReports > 1 ? 's' : ''?> par des membres</b>
      <a href="<?=u('/admin/logs?tab=reports')?>">Voir les signalements</a></div>
  </div>
  <?php endif; ?>
  <?php $low = (Perm::can('shop') && class_exists('Shop')) ? Shop::lowStock() : []; if ($low): ?>
  <div class="db-alert blue"><?=$I('box', 20)?>
    <div><b>Stock bas : <?=Helpers::e(implode(', ', array_map(fn($l) => $l['name'] . ($l['size'] !== '' ? ' ' . $l['size'] : '') . ' (' . $l['left'] . ')', array_slice($low, 0, 6))))?><?=count($low) > 6 ? '…' : ''?></b>
      <a href="<?=u('/admin/shop')?>">Voir la boutique</a></div>
  </div>
  <?php endif; ?>
  <?php if ($unreadContact > 0 && Perm::can('contact')): ?>
  <div class="db-alert blue"><?=$I('mail', 20)?>
    <div><b><?=$unreadContact?> message<?=$unreadContact > 1 ? 's' : ''?> de contact non lu<?=$unreadContact > 1 ? 's' : ''?></b>
      <a href="<?=u('/admin/contact')?>">Lire les messages</a></div>
  </div>
  <?php endif; ?>

  <?php if (Perm::can('whatsapp') && class_exists('WhatsApp') && ($waN = WhatsApp::unread()) > 0): ?>
  <div class="db-alert blue"><?=$I('chat', 20)?>
    <div><b><?=$waN?> conversation<?=$waN > 1 ? 's' : ''?> WhatsApp non lue<?=$waN > 1 ? 's' : ''?></b>
      <a href="<?=u('/admin/whatsapp')?>">Répondre</a></div>
  </div>
  <?php endif; ?>
  <?php if (Perm::can('contact') && class_exists('Mailbox') && ($mbxN = Mailbox::unread()) > 0): ?>
  <div class="db-alert blue"><?=$I('mail', 20)?>
    <div><b><?=$mbxN?> email<?=$mbxN > 1 ? 's' : ''?> non lu<?=$mbxN > 1 ? 's' : ''?> dans la boîte mail du club</b>
      <a href="<?=u('/admin/contact?tab=mail')?>">Ouvrir la boîte mail</a></div>
  </div>
  <?php endif; ?>
  <?php if (Perm::can('social') && class_exists('Meta') && Meta::connected()): $mn = Meta::notifs(); if ($mn['n'] + $mn['c'] > 0): ?>
  <div class="db-alert blue"><?=$I('share', 20)?>
    <div><b>Réseaux sociaux</b>
      <?php if ($mn['n']): ?><div><?=$mn['n']?> conversation<?=$mn['n'] > 1 ? 's' : ''?> non lue<?=$mn['n'] > 1 ? 's' : ''?> (Messenger / Instagram) · <a href="<?=u('/admin/social?tab=messages')?>">Répondre</a></div><?php endif; ?>
      <?php if ($mn['c']): ?><div><?=$mn['c']?> nouveau<?=$mn['c'] > 1 ? 'x' : ''?> commentaire<?=$mn['c'] > 1 ? 's' : ''?> sur vos publications · <a href="<?=u('/admin/social?tab=publications')?>">Voir</a></div><?php endif; ?>
    </div>
  </div>
  <?php endif; endif; ?>

  <!-- Chiffres clés -->
  <div class="db-kpis">
    <?php foreach ([
      ['users', $nMembers, 'Membres actifs', '/admin/users', false, 'users'],
      ['check', $nBookings, 'Réservations à confirmer', '/admin/planning', $nBookings > 0, 'planning'],
      ['cart', $nOrders, 'Commandes à traiter', '/admin/shop?tab=orders', $nOrders > 0, 'shop'],
      ['calendar', $nSlots, 'Créneaux à venir', '/admin/planning', false, 'planning'],
      ['chat', $nTopics, 'Sujets cette semaine', '/admin/forum', false, 'forum'],
      ['send', $nNews, 'Abonnés newsletter', '/admin/newsletter', false, 'newsletter'],
    ] as [$ic, $v, $l, $url, $hot, $perm]): if (!Perm::can($perm)) continue; ?>
    <a class="db-kpi<?=$hot ? ' hot' : ''?>" href="<?=u($url)?>"><i><?=$I($ic, 20)?></i><b><?=number_format($v, 0, ',', ' ')?></b><span><?=$l?></span></a>
    <?php endforeach; ?>
  </div>

  <div class="db-cols">
    <!-- Prochains créneaux -->
    <?php if (Perm::can('planning')): ?>
    <section class="db-card">
      <div class="db-card-h"><h2><?=$I('calendar')?>Prochains créneaux</h2><a href="<?=u('/admin/planning')?>">Planning <?=$I('right', 14)?></a></div>
      <?php if (!$nextSlots): ?><div class="db-empty">Aucun créneau publié à venir.</div><?php endif; ?>
      <?php foreach ($nextSlots as $s): $ts = strtotime($s['date_start']); $max = (int)$s['max_participants']; $bk = (int)$s['booked']; ?>
      <div class="db-row">
        <div class="db-date"><b><?=date('d', $ts)?></b><small><?=$moisC[(int)date('n', $ts)]?></small></div>
        <div class="db-row-t"><b><?=Helpers::e($s['title'])?></b><small><?=ucfirst($jours[(int)date('w', $ts)])?> · <?=date('H\hi', $ts)?><?php if (!empty($s['date_end'])): ?> – <?=date('H\hi', strtotime($s['date_end']))?><?php endif; ?></small></div>
        <?php if ($max > 0): ?>
        <div class="db-fill"><div><i style="width:<?=min(100, round($bk / $max * 100))?>%"></i></div><small><?=$bk?> / <?=$max?></small></div>
        <?php else: ?><span class="db-st mute"><?=$bk?> inscrit<?=$bk > 1 ? 's' : ''?></span><?php endif; ?>
      </div>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <!-- Derniers inscrits -->
    <?php if (Perm::can('users')): ?>
    <section class="db-card">
      <div class="db-card-h"><h2><?=$I('users')?>Derniers inscrits</h2><?php if (Perm::can('users')): ?><a href="<?=u('/admin/users')?>">Tous les membres <?=$I('right', 14)?></a><?php endif; ?></div>
      <?php if (!$lastUsers): ?><div class="db-empty">Aucun membre pour l'instant.</div><?php endif; ?>
      <?php foreach ($lastUsers as $u): $st = $stUser[$u['status']] ?? [ucfirst((string)$u['status']), 'mute']; ?>
      <div class="db-row">
        <span class="db-av"><?=Helpers::avatar($u)?></span>
        <div class="db-row-t"><b><?=Helpers::e(trim($u['firstname'] . ' ' . $u['lastname']))?></b><small><?=Helpers::e($u['email'])?> · <?=Helpers::dateFormat($u['created_at'])?></small></div>
        <span class="db-st <?=$st[1]?>"><?=Helpers::e($st[0])?></span>
      </div>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>
  </div>

  <!-- Dernières commandes -->
  <?php if (Perm::can('shop')): ?>
  <section class="db-card">
    <div class="db-card-h"><h2><?=$I('cart')?>Dernières commandes</h2><?php if (Perm::can('shop')): ?><a href="<?=u('/admin/shop?tab=orders')?>">Toutes les commandes <?=$I('right', 14)?></a><?php endif; ?></div>
    <?php if (!$lastOrders): ?><div class="db-empty">Aucune commande pour l'instant.</div><?php endif; ?>
    <?php foreach ($lastOrders as $o): $st = $stOrd[$o['status']] ?? [ucfirst((string)$o['status']), 'mute']; ?>
    <div class="db-row">
      <span class="db-av"><?=$I('receipt', 16)?></span>
      <div class="db-row-t"><b>Commande n° <?=(int)$o['id']?></b><small><?=Helpers::dateFormat($o['created_at'])?></small></div>
      <span class="db-num"><?=Helpers::price((float)$o['total'])?></span>
      <span class="db-st <?=$st[1]?>"><?=Helpers::e($st[0])?></span>
    </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php if ($hasStats): ?>
  <!-- Visites -->
  <section class="db-card">
    <div class="db-card-h"><h2><?=$I('chart')?>Visiteurs du site <span class="db-note">visiteurs uniques par jour · robots, actualisations et équipe du club exclus · sans cookie</span></h2></div>
    <div class="db-visits">
      <div><b><?=number_format($pvToday, 0, ',', ' ')?></b><span>Visiteurs aujourd'hui · <?=number_format($vst['pagesToday'], 0, ',', ' ')?> page<?=$vst['pagesToday'] > 1 ? 's' : ''?> vue<?=$vst['pagesToday'] > 1 ? 's' : ''?></span></div>
      <div><b><?=number_format($pvWeek, 0, ',', ' ')?></b><span>7 derniers jours</span></div>
      <div><b><?=number_format($pvMonth, 0, ',', ' ')?></b><span>30 derniers jours</span></div>
    </div>
    <div class="db-vcols">
      <div>
        <div class="db-vt">Pages les plus visitées (30 jours)</div>
        <?php if (!$pvPages): ?><div class="db-empty" style="padding:10px 0;text-align:left">Pas encore de visites.</div><?php endif; ?>
        <?php foreach ($pvPages as $pv): $pct = round($pv['total'] / $pvTotalPages * 100); ?>
        <div class="db-bar"><span><?=Helpers::e($pv['page'])?></span><div><i style="width:<?=$pct?>%"></i></div><b><?=(int)$pv['total']?></b></div>
        <?php endforeach; ?>
      </div>
      <div>
        <div class="db-vt">Visiteurs des 14 derniers jours</div>
        <?php if (array_sum(array_column($pvDays, 'total')) > 0): $maxV = max(array_column($pvDays, 'total')); ?>
        <div class="db-chart">
          <?php foreach ($pvDays as $d): $h = $d['total'] > 0 ? max(4, round($d['total'] / $maxV * 100)) : 1; $dd = new DateTime($d['date']); ?>
          <div data-v="<?=$dd->format('d/m')?> · <?=(int)$d['total']?> visiteur<?=$d['total'] > 1 ? 's' : ''?>"><i style="height:<?=$h?>%"></i><small><?=$dd->format('d/m')?></small></div>
          <?php endforeach; ?>
        </div>
        <?php else: ?><div class="db-empty" style="padding:10px 0;text-align:left">Pas encore de visites.</div><?php endif; ?>
      </div>
    </div>
  </section>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
