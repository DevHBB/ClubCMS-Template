<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Facturation : toutes les factures (filtres, totaux, export comptable, archive PDF),
 * vérification d'une facture (vraie / modifiée / fausse), remise à zéro des données de test.
 * Conservation légale des factures : 10 ans.
 */
Auth::require('admin');
if (!class_exists('ActivityLog')) require_once dirname(__DIR__,2) . '/core/ActivityLog.php';
if (!class_exists('Invoice'))     require_once dirname(__DIR__,2) . '/core/Invoice.php';

// Migrations
try { Database::run("CREATE TABLE IF NOT EXISTS cc_invoices (
    id INT AUTO_INCREMENT PRIMARY KEY, invoice_number VARCHAR(30) NOT NULL UNIQUE,
    order_id INT NOT NULL, user_id INT DEFAULT NULL,
    status ENUM('draft','issued','paid','cancelled','refunded') DEFAULT 'issued',
    subtotal_ht DECIMAL(10,2) NOT NULL DEFAULT 0.00, tva_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    tva_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00, total_ttc DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    billing_info JSON DEFAULT NULL, items JSON NOT NULL, notes TEXT DEFAULT NULL,
    issued_at DATETIME DEFAULT CURRENT_TIMESTAMP, paid_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)"); } catch(Exception $e) {}

Invoice::syncAll();
$tab = in_array($_GET['tab'] ?? '', ['list', 'verify', 'reset', 'settings'], true) ? $_GET['tab'] : 'list';
if ($tab === 'reset' && !Auth::isSuperAdmin()) $tab = 'list';
$methods = ['helloasso' => 'HelloAsso', 'stripe' => 'Carte (Stripe)', 'paypal' => 'PayPal', 'sumup' => 'SumUp', 'offline' => 'Sur place / virement', 'gift' => 'Offert', 'free' => 'Gratuit'];
Invoice::ensureVersions();
$stLbl = Invoice::STATUS;

// ── Une facture (PDF) ──
if (isset($_GET['pdf']) && (int)$_GET['pdf']) {
    try { Invoice::generatePdf((int)$_GET['pdf'], ($_GET['dl'] ?? '') === '1' ? 'D' : 'I'); }
    catch (Throwable $e) { error_log('Facture : ' . $e->getMessage()); adminFlash('error', 'La facture n\'a pas pu être créée : ' . $e->getMessage()); Helpers::redirect(u('/admin/invoices')); }
    exit;
}

// ── Réglages : mentions légales et options des factures ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_invoice_settings'])) {
    $txt = fn($k, $max = 300) => mb_substr(trim(strip_tags((string)($_POST[$k] ?? ''))), 0, $max);
    foreach (['invoice_legal_name' => 150, 'invoice_legal_form' => 120, 'invoice_rna' => 20, 'invoice_vat_number' => 30, 'invoice_payment_terms' => 300,
              'invoice_discount_text' => 200, 'invoice_penalty_text' => 300, 'invoice_warranty' => 500, 'invoice_footer' => 500] as $k => $max) Config::set($k, $txt($k, $max), 'invoice');
    Config::set('invoice_address', mb_substr(trim(strip_tags((string)($_POST['invoice_address'] ?? ''))), 0, 400), 'invoice');
    Config::set('shop_siret', $txt('shop_siret', 30), 'shop');
    $vm = (string)($_POST['invoice_vat_mention'] ?? '293B');
    Config::set('invoice_vat_mention', isset(Invoice::VAT_MENTIONS[$vm]) ? $vm : ($vm === 'custom' ? ($txt('invoice_vat_custom', 200) ?: '293B') : '293B'), 'invoice');
    Config::set('invoice_nature', in_array($_POST['invoice_nature'] ?? '', ['goods', 'services', 'both'], true) ? $_POST['invoice_nature'] : 'goods', 'invoice');
    Config::set('invoice_due_days', (string)max(0, min(90, (int)($_POST['invoice_due_days'] ?? 0))), 'invoice');
    foreach (['invoice_pro_fee', 'invoice_vat_debits', 'invoice_show_validator', 'invoice_show_ref'] as $k) Config::set($k, !empty($_POST[$k]) ? '1' : '0', 'invoice');
    ActivityLog::log('invoice_settings', 'invoice', 0, []);
    adminFlash('success', 'Réglages des factures enregistrés. Ils s\'appliquent aux prochaines factures et versions ; les versions déjà archivées ne changent pas.');
    Helpers::redirect(u('/admin/invoices?tab=settings'));
}

// ── Une version archivée (PDF figé) ──
if (isset($_GET['version']) && (int)$_GET['version']) {
    $v = Database::one("SELECT v.*, i.invoice_number FROM cc_invoice_versions v JOIN cc_invoices i ON i.id=v.invoice_id WHERE v.id=?", [(int)$_GET['version']]);
    $path = $v && preg_match('/^[\w.-]+\.pdf$/', (string)$v['file']) ? Invoice::versionsDir() . '/' . $v['file'] : '';
    if (!$v || !is_file($path)) { adminFlash('error', 'Cette version est introuvable sur le serveur.'); Helpers::redirect(u('/admin/invoices' . ($v ? '?detail=' . (int)$v['invoice_id'] : ''))); }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (($_GET['dl'] ?? '') === '1' ? 'attachment' : 'inline') . '; filename="facture-' . preg_replace('/[^\w-]+/', '-', $v['invoice_number']) . '-v' . (int)$v['version'] . '-' . $v['status'] . '.pdf"');
    header('Cache-Control: private, no-cache');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

// ── Générer la facture d'une commande ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gen_invoice'])) {
    $invId = Invoice::createForOrder((int)$_POST['order_id']);
    if ($invId) Invoice::syncStatus((int)$_POST['order_id'], (string)Database::scalar("SELECT status FROM cc_shop_orders WHERE id=?", [(int)$_POST['order_id']]));
    adminFlash($invId ? 'success' : 'error', $invId ? 'Facture créée.' : 'La facture n\'a pas pu être créée.');
    Helpers::redirect(u('/admin/invoices'));
}

// ── Filtres ──
$f = [
    'year'   => preg_match('/^\d{4}$/', $_GET['year'] ?? '') ? $_GET['year'] : '',
    'month'  => preg_match('/^(0?[1-9]|1[0-2])$/', $_GET['month'] ?? '') ? (int)$_GET['month'] : 0,
    'status' => in_array($_GET['status'] ?? '', ['paid', 'issued', 'cancelled', 'refunded'], true) ? $_GET['status'] : '',
    'q'      => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80),
];
$where = []; $args = [];
if ($f['year'])   { $where[] = 'YEAR(i.issued_at)=?'; $args[] = (int)$f['year']; }
if ($f['month'])  { $where[] = 'MONTH(i.issued_at)=?'; $args[] = $f['month']; }
if ($f['status']) { $where[] = 'i.status=?'; $args[] = $f['status']; }
if ($f['q'] !== '') {
    $where[] = "(i.invoice_number LIKE ? OR CONCAT_WS(' ', u.firstname, u.lastname) LIKE ? OR u.email LIKE ? OR i.billing_info LIKE ? OR i.order_id = ?)";
    $like = '%' . addcslashes($f['q'], '%_\\') . '%';
    array_push($args, $like, $like, $like, $like, (int)ltrim($f['q'], '#'));
}
$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$base = "FROM cc_invoices i LEFT JOIN cc_users u ON i.user_id=u.id LEFT JOIN cc_shop_orders o ON o.id=i.order_id" . $sqlWhere;
$qs = http_build_query(array_filter($f));

// ── Export comptable (tableur) ──
if (($_GET['export'] ?? '') === 'csv') {
    $rows = Database::all("SELECT i.*, u.firstname, u.lastname, u.email, o.payment_method $base ORDER BY i.issued_at, i.id", $args);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="factures-' . ($f['year'] ?: 'toutes') . ($f['month'] ? '-' . str_pad((string)$f['month'], 2, '0', STR_PAD_LEFT) : '') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    $n = fn($v) => number_format((float)$v, 2, ',', '');
    fputcsv($out, ['N° facture', 'Date', 'Client', 'Email', 'Commande', 'Total HT', 'TVA', 'Total TTC', 'Statut', 'Payée le', 'Paiement', 'Référence d\'authenticité'], ';');
    foreach ($rows as $r) {
        $b = json_decode($r['billing_info'] ?? '{}', true) ?: [];
        fputcsv($out, array_map($cell, [$r['invoice_number'], date('d/m/Y', strtotime($r['issued_at'])), trim(($b['name'] ?? '') ?: ($r['firstname'] . ' ' . $r['lastname'])),
            $b['email'] ?? $r['email'] ?? '', '#' . $r['order_id'], $n($r['subtotal_ht']), $n($r['tva_amount']), $n($r['total_ttc']), $stLbl[$r['status']] ?? $r['status'],
            $r['paid_at'] ? date('d/m/Y', strtotime($r['paid_at'])) : '', $methods[$r['payment_method'] ?? ''] ?? (string)$r['payment_method'], Invoice::ref($r)]), ';');
    }
    fclose($out);
    exit;
}

// ── Archive : toutes les factures du filtre en PDF dans un .zip ──
if (($_GET['export'] ?? '') === 'zip') {
    if (!class_exists('ZipArchive')) { adminFlash('error', 'Le serveur ne sait pas créer de fichier .zip (extension PHP « zip » absente).'); Helpers::redirect(u('/admin/invoices?' . $qs)); }
    @set_time_limit(300);
    $ids = Database::all("SELECT i.id, i.invoice_number $base ORDER BY i.issued_at, i.id LIMIT 3000", $args);
    $tmp = tempnam(sys_get_temp_dir(), 'ccinv');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    foreach ($ids as $r) {
        try { $zip->addFromString('facture-' . preg_replace('/[^\w\-]+/', '-', $r['invoice_number']) . '.pdf', (string)Invoice::generatePdf((int)$r['id'], 'S')); } catch (Throwable $e) { error_log('Archive facture ' . $r['id'] . ' : ' . $e->getMessage()); }
    }
    if (!$ids) $zip->addFromString('aucune-facture.txt', "Aucune facture pour ce filtre.\n");
    $zip->close();
    ActivityLog::log('invoices_archive', 'invoice', 0, ['count' => count($ids)]);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="factures-' . ($f['year'] ?: 'toutes') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

// ── Vérifier une facture ──
$check = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_invoice'])) {
    $tab = 'verify';
    $fl = $_FILES['invoice_pdf'] ?? null;
    if (!$fl || $fl['error'] !== UPLOAD_ERR_OK || $fl['size'] > 10 * 1024 * 1024) $check = ['state' => 'error', 'message' => 'Choisissez un fichier PDF (10 Mo au plus).'];
    else {
        $data = (string)file_get_contents($fl['tmp_name']);
        $check = !str_starts_with($data, '%PDF') ? ['state' => 'error', 'message' => "Ce fichier n'est pas un PDF."] : Invoice::verify($data);
        ActivityLog::log('invoice_verified', 'invoice', (int)($check['invoice']['id'] ?? 0), ['state' => $check['state']]);
    }
}

// ── Remise à zéro (données de test) : commandes, factures et tout ce qui en dépend ──
$resetCounts = function (): array {
    $c = [];
    foreach (['orders' => "SELECT COUNT(*) FROM cc_shop_orders", 'invoices' => "SELECT COUNT(*) FROM cc_invoices",
              'tombola' => "SELECT COUNT(*) FROM cc_tombola_participants WHERE order_id IS NOT NULL",
              'promos' => "SELECT COALESCE(SUM(used),0) FROM cc_shop_promos", 'live' => "SELECT COUNT(*) FROM cc_shop_orders WHERE status IN ('pending','paid','shipped')"] as $k => $q) {
        try { $c[$k] = (int)Database::scalar($q); } catch (Throwable $e) { $c[$k] = 0; }
    }
    return $c;
};
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_shop']) && Auth::isSuperAdmin()) {
    if (trim((string)($_POST['confirm_word'] ?? '')) !== 'EFFACER') { adminFlash('error', 'Tapez EFFACER en majuscules pour confirmer.'); Helpers::redirect(u('/admin/invoices?tab=reset')); }
    @set_time_limit(300);
    // 1. Sauvegarde complète d'abord (Journal et sauvegardes) : tout peut être restauré
    try { $bk = Scheduler::backup('avant-remise-a-zero'); } catch (Throwable $e) { adminFlash('error', 'Sauvegarde impossible, rien n\'a été effacé : ' . $e->getMessage()); Helpers::redirect(u('/admin/invoices?tab=reset')); }
    $before = $resetCounts();
    // 2. Stock : les commandes encore en cours rendent leurs articles (les annulées l'ont déjà fait)
    if (!empty($_POST['restock'])) foreach (Database::all("SELECT * FROM cc_shop_orders WHERE status IN ('pending','paid','shipped')") as $o) { try { Shop::restock($o); } catch (Throwable $e) {} }
    // 3. Tout ce qui dépend des commandes
    Shop::ensureLog();
    $q = [
        "DELETE FROM cc_tombola_participants WHERE order_id IS NOT NULL",
        "DELETE FROM cc_notifications WHERE type='order' OR url LIKE '%/membre/commandes%'",
        "UPDATE cc_shop_promos SET used=0",
        "DELETE FROM cc_invoice_prints", "DELETE FROM cc_shop_order_log", "DELETE FROM cc_invoice_versions", "ALTER TABLE cc_invoice_versions AUTO_INCREMENT=1",
        "DELETE FROM cc_invoices", "DELETE FROM cc_shop_orders",
        "ALTER TABLE cc_invoices AUTO_INCREMENT=1", "ALTER TABLE cc_shop_orders AUTO_INCREMENT=1",
        "ALTER TABLE cc_invoice_prints AUTO_INCREMENT=1", "ALTER TABLE cc_shop_order_log AUTO_INCREMENT=1",
    ];
    foreach ($q as $sql) { try { Database::run($sql); } catch (Throwable $e) {} }
    // Versions archivées : déplacées (pas effacées) dans un sous-dossier daté, au cas où
    $vdir = Invoice::versionsDir(); $keep = $vdir . '/_remise-' . date('Ymd-His');
    foreach (glob($vdir . '/*.pdf') ?: [] as $fpdf) { if (!is_dir($keep)) @mkdir($keep, 0755); @rename($fpdf, $keep . '/' . basename($fpdf)); }
    ActivityLog::log('shop_reset', 'shop', 0, $before + ['backup' => $bk]);
    adminFlash('success', 'Remise à zéro faite : ' . $before['orders'] . ' commande(s) et ' . $before['invoices'] . ' facture(s) effacées. La prochaine commande sera la #1 et la prochaine facture la ' . date('Y') . '-0001. Sauvegarde faite juste avant (Journal et sauvegardes).');
    Helpers::redirect(u('/admin/invoices'));
}

// ── Détail d'une facture : toutes ses versions, dans l'ordre ──
if (isset($_GET['detail']) && (int)$_GET['detail']) {
    $inv = Database::one("SELECT i.*, u.firstname, u.lastname, u.email, o.payment_method, o.status AS order_status, o.created_at AS order_at FROM cc_invoices i LEFT JOIN cc_users u ON u.id=i.user_id LEFT JOIN cc_shop_orders o ON o.id=i.order_id WHERE i.id=?", [(int)$_GET['detail']]);
    if (!$inv) Helpers::redirect(u('/admin/invoices'));
    // Facture d'avant l'historique : sa version actuelle est archivée maintenant
    if (!Database::scalar("SELECT COUNT(*) FROM cc_invoice_versions WHERE invoice_id=?", [(int)$inv['id']])) Invoice::snapshot((int)$inv['id'], ($stLbl[$inv['status']] ?? $inv['status']) . ' — archivée à la première consultation (facture antérieure à l\'historique)', null, true);
    $vers = Invoice::versions((int)$inv['id']);
    $hist = Shop::history([(int)$inv['order_id']])[(int)$inv['order_id']] ?? [];
    $b = json_decode($inv['billing_info'] ?? '{}', true) ?: [];
    $pageTitle = 'Facture ' . $inv['invoice_number'];
    ob_start(); ?>
<div class="page-head"><div><a href="<?=u('/admin/invoices')?>" class="iv-back"><?=Theme::icon('left', 14)?> Toutes les factures</a>
  <h1>Facture <?=Helpers::e($inv['invoice_number'])?></h1>
  <div class="iv-chips"><span class="iv-st iv-st-<?=$inv['status']?>"><?=$stLbl[$inv['status']] ?? $inv['status']?></span>
    <span><?=Helpers::e(trim(($b['name'] ?? '') ?: ($inv['firstname'] . ' ' . $inv['lastname'])))?></span><span>Commande #<?=(int)$inv['order_id']?></span><span><b><?=Helpers::price($inv['total_ttc'])?></b></span><span>réf. <?=Invoice::ref($inv)?></span></div></div>
  <div class="iv-exp"><a class="btn btn-ghost btn-sm" href="<?=u('/admin/invoices?pdf=' . (int)$inv['id'])?>" target="_blank" rel="noopener"><?=Theme::icon('eye', 14)?> Version actuelle</a></div></div>

<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('clock', 16)?> Toutes les versions (<?=count($vers)?>)</h2></div>
  <div class="ac-body">
    <p class="iv-p">Chaque étape (émise, payée, annulée, remboursée…) est gardée telle qu'elle a été produite, avec son tampon. Les membres ne voient que la version actuelle ; les versions archivées restent ici, pour les responsables.</p>
    <ol class="iv-tl">
    <?php foreach (array_reverse($vers) as $i => $v): $who = $v['user_id'] ? trim($v['firstname'] . ' ' . $v['lastname']) : ''; ?>
      <li class="iv-tl-<?=Helpers::e($v['status'])?><?=$i === 0 ? ' now' : ''?>">
        <span class="iv-tl-dot"></span>
        <div class="iv-tl-c">
          <div class="iv-tl-h"><span class="iv-st iv-st-<?=Helpers::e($v['status'])?>"><?=$stLbl[$v['status']] ?? Helpers::e($v['status'])?></span><b>Version <?=(int)$v['version']?></b><?php if ($i === 0): ?><em>actuelle</em><?php endif; ?></div>
          <div class="iv-tl-d"><?=date('d/m/Y', strtotime($v['created_at']))?> à <?=date('H\hi', strtotime($v['created_at']))?><?=$who !== '' ? ' · par ' . Helpers::e($who) : ' · automatiquement'?></div>
          <?php if ($v['label']): ?><div class="iv-tl-l"><?=Helpers::e($v['label'])?></div><?php endif; ?>
          <div class="iv-tl-a"><a class="btn btn-ghost btn-sm" href="<?=u('/admin/invoices?version=' . (int)$v['id'])?>" target="_blank" rel="noopener"><?=Theme::icon('eye', 14)?> Voir</a>
            <a class="btn btn-ghost btn-sm" href="<?=u('/admin/invoices?version=' . (int)$v['id'] . '&dl=1')?>"><?=Theme::icon('download', 14)?> Télécharger</a></div>
        </div>
      </li>
    <?php endforeach; ?>
    </ol>
  </div>
</div>
<?php if ($hist): ?>
<div class="ac"><div class="ac-header"><h2><?=Theme::icon('list', 16)?> Historique de la commande #<?=(int)$inv['order_id']?></h2></div><div class="ac-body">
  <ul class="iv-oh"><?php foreach ($hist as $h): ?><li><b><?=Helpers::e(Shop::statusLabel($h['to_status']))?></b> <span><?=Helpers::e(Shop::logLine($h))?></span><?php if ($h['detail']): ?><small><?=Helpers::e($h['detail'])?></small><?php endif; ?></li><?php endforeach; ?></ul>
</div></div>
<?php endif; ?>
<style>
.iv-back{display:inline-flex;align-items:center;gap:.3rem;font-size:.82rem;color:#64748b;text-decoration:none;margin-bottom:.3rem}
.iv-chips{display:flex;flex-wrap:wrap;gap:.35rem .9rem;align-items:center;font-size:.84rem;color:#475569;margin-top:.35rem}
.iv-p{color:#475569;font-size:.88rem;line-height:1.55;margin:0 0 1rem;max-width:760px}
.iv-st{display:inline-block;border-radius:999px;padding:.15rem .55rem;font-size:.72rem;font-weight:700}
.iv-st-paid{background:#dcfce7;color:#15803d}.iv-st-issued{background:#fef3c7;color:#92400e}.iv-st-cancelled{background:#fee2e2;color:#b91c1c}.iv-st-refunded{background:#ede9fe;color:#6d28d9}
.iv-exp{display:flex;gap:.4rem;flex-wrap:wrap}
.iv-tl{list-style:none;margin:0;padding:0 0 0 .4rem;position:relative}
.iv-tl::before{content:'';position:absolute;left:11px;top:8px;bottom:8px;width:2px;background:#e2e8f0}
.iv-tl li{position:relative;display:flex;gap:1rem;padding:0 0 1.1rem}
.iv-tl-dot{flex:none;width:14px;height:14px;border-radius:50%;background:#cbd5e1;border:3px solid #fff;box-shadow:0 0 0 1.5px #cbd5e1;margin-top:.35rem;position:relative;z-index:1}
.iv-tl-paid .iv-tl-dot{background:#16a34a;box-shadow:0 0 0 1.5px #16a34a}.iv-tl-cancelled .iv-tl-dot{background:#dc2626;box-shadow:0 0 0 1.5px #dc2626}
.iv-tl-refunded .iv-tl-dot{background:#7c3aed;box-shadow:0 0 0 1.5px #7c3aed}.iv-tl-issued .iv-tl-dot{background:#d97706;box-shadow:0 0 0 1.5px #d97706}
.iv-tl-c{flex:1;min-width:0;background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:14px;padding:.8rem 1rem;display:grid;gap:.3rem}
.iv-tl li.now .iv-tl-c{background:#fff;border-color:var(--color-primary);box-shadow:0 10px 24px -18px rgba(15,23,42,.5)}
.iv-tl-h{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap}.iv-tl-h b{font-size:.92rem;color:#0f172a}.iv-tl-h em{font-style:normal;font-size:.72rem;font-weight:700;color:var(--color-primary);text-transform:uppercase;letter-spacing:.04em}
.iv-tl-d{font-size:.8rem;color:#64748b}.iv-tl-l{font-size:.86rem;color:#334155}
.iv-tl-a{display:flex;gap:.4rem;flex-wrap:wrap;margin-top:.2rem}
.iv-oh{list-style:none;margin:0;padding:0;display:grid;gap:.45rem}
.iv-oh li{display:flex;flex-wrap:wrap;gap:.2rem .6rem;align-items:baseline;font-size:.86rem;padding:.5rem .7rem;background:#f8fafc;border-radius:10px}.iv-oh span{color:#64748b}.iv-oh small{flex-basis:100%;color:#94a3b8}
</style>
<?php
    $content = ob_get_clean();
    include CC_ROOT . '/admin/layout.php';
    return;
}

// ── Données de la page ──
$years = array_column(Database::all("SELECT DISTINCT YEAR(issued_at) y FROM cc_invoices ORDER BY y DESC"), 'y');
$tot = Database::one("SELECT COUNT(*) nb,
    COALESCE(SUM(CASE WHEN i.status NOT IN ('cancelled','refunded') THEN i.total_ttc END),0) ttc,
    COALESCE(SUM(CASE WHEN i.status='paid' THEN i.total_ttc END),0) paid,
    COALESCE(SUM(CASE WHEN i.status='issued' THEN i.total_ttc END),0) due,
    COALESCE(SUM(CASE WHEN i.status IN ('cancelled','refunded') THEN 1 END),0) cancelled $base", $args);
$invoices = Database::all("SELECT i.*, u.firstname, u.lastname, u.email, o.payment_method, o.status AS order_status, (SELECT COUNT(*) FROM cc_invoice_versions v WHERE v.invoice_id=i.id) AS nver $base ORDER BY i.issued_at DESC, i.id DESC LIMIT 500", $args);
$ordersWithoutInvoice = Database::all(
    "SELECT o.id, o.total, o.created_at, o.status, u.firstname, u.lastname FROM cc_shop_orders o
     LEFT JOIN cc_invoices i ON i.order_id = o.id LEFT JOIN cc_users u ON o.user_id = u.id
     WHERE i.id IS NULL AND o.status IN ('paid','shipped') AND o.total > 0 ORDER BY o.created_at DESC LIMIT 20");
$monthNames = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

$pageTitle = 'Facturation';
ob_start();
?>
<div class="page-head"><div><h1><?=Theme::icon('receipt',18)?> Facturation</h1><p class="iv-sub">Toutes les factures du club, à garder 10 ans. Export pour le comptable, archive PDF et vérification d'une facture en cas de contrôle.</p></div></div>

<div class="iv-tabs">
  <a href="<?=u('/admin/invoices')?>" class="<?=$tab === 'list' ? 'on' : ''?>"><?=Theme::icon('list',15)?> Toutes les factures</a>
  <a href="<?=u('/admin/invoices?tab=verify')?>" class="<?=$tab === 'verify' ? 'on' : ''?>"><?=Theme::icon('shield',15)?> Vérifier une facture</a>
  <a href="<?=u('/admin/invoices?tab=settings')?>" class="<?=$tab === 'settings' ? 'on' : ''?>"><?=Theme::icon('settings',15)?> Réglages</a>
  <?php if (Auth::isSuperAdmin()): ?><a href="<?=u('/admin/invoices?tab=reset')?>" class="<?=$tab === 'reset' ? 'on' : ''?>"><?=Theme::icon('refresh',15)?> Remise à zéro</a><?php endif; ?>
</div>

<?php if ($tab === 'list'): ?>

<?php if ($ordersWithoutInvoice): ?>
<div class="iv-warn"><b><?=Theme::icon('alert',16)?> <?=count($ordersWithoutInvoice)?> commande(s) payée(s) sans facture</b>
  <?php foreach ($ordersWithoutInvoice as $o): ?>
  <div class="iv-wrow"><span>Commande #<?=$o['id']?> · <?=Helpers::e(trim($o['firstname'] . ' ' . $o['lastname']))?> · <?=Helpers::price($o['total'])?></span>
    <form method="post"><?=Auth::csrfField()?><input type="hidden" name="order_id" value="<?=$o['id']?>"><button type="submit" name="gen_invoice" class="btn btn-primary btn-sm">Créer la facture</button></form></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<form method="get" action="<?=Helpers::e(CC_BASE . '/index.php')?>" class="iv-filters ac">
  <input type="hidden" name="route" value="admin/invoices">
  <label><span>Année</span><select name="year"><option value="">Toutes</option><?php foreach ($years as $y): ?><option value="<?=$y?>" <?=$f['year'] == $y ? 'selected' : ''?>><?=$y?></option><?php endforeach; ?></select></label>
  <label><span>Mois</span><select name="month"><option value="">Tous</option><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?=$m?>" <?=$f['month'] === $m ? 'selected' : ''?>><?=ucfirst($monthNames[$m])?></option><?php endfor; ?></select></label>
  <label><span>Statut</span><select name="status"><option value="">Tous</option><option value="paid" <?=$f['status'] === 'paid' ? 'selected' : ''?>>Payées</option><option value="issued" <?=$f['status'] === 'issued' ? 'selected' : ''?>>À régler</option><option value="cancelled" <?=$f['status'] === 'cancelled' ? 'selected' : ''?>>Annulées</option><option value="refunded" <?=$f['status'] === 'refunded' ? 'selected' : ''?>>Remboursées</option></select></label>
  <label class="iv-q"><span>Rechercher</span><input type="search" name="q" value="<?=Helpers::e($f['q'])?>" placeholder="N° de facture, client, email, n° de commande"></label>
  <button type="submit" class="btn btn-primary"><?=Theme::icon('search',15)?> Filtrer</button>
  <?php if ($qs !== ''): ?><a href="<?=u('/admin/invoices')?>" class="btn btn-ghost">Effacer</a><?php endif; ?>
</form>

<div class="iv-kpis">
  <div><b><?=(int)$tot['nb']?></b><span>facture<?=(int)$tot['nb'] > 1 ? 's' : ''?><?=(int)$tot['cancelled'] ? ' dont ' . (int)$tot['cancelled'] . ' annulée' . ((int)$tot['cancelled'] > 1 ? 's' : '') . ' ou remboursée' . ((int)$tot['cancelled'] > 1 ? 's' : '') : ''?></span></div>
  <div><b><?=Helpers::price((float)$tot['ttc'])?></b><span>facturé TTC (hors annulées et remboursées)</span></div>
  <div class="ok"><b><?=Helpers::price((float)$tot['paid'])?></b><span>encaissé</span></div>
  <div class="due"><b><?=Helpers::price((float)$tot['due'])?></b><span>reste à encaisser</span></div>
</div>

<div class="ac">
  <div class="ac-header iv-head"><h2><?=$f['year'] ? 'Factures ' . ($f['month'] ? $monthNames[$f['month']] . ' ' : '') . $f['year'] : 'Toutes les factures'?></h2>
    <div class="iv-exp">
      <a class="btn btn-ghost btn-sm" href="<?=u('/admin/invoices?export=csv' . ($qs ? '&' . $qs : ''))?>"><?=Theme::icon('download',15)?> Tableur (comptable)</a>
      <a class="btn btn-ghost btn-sm" href="<?=u('/admin/invoices?export=zip' . ($qs ? '&' . $qs : ''))?>"><?=Theme::icon('download',15)?> Tous les PDF (.zip)</a>
    </div></div>
  <?php if (!$invoices): ?>
  <div class="ac-body iv-empty">Aucune facture<?=$qs ? ' pour ce filtre' : ''?>.</div>
  <?php else: ?>
  <div class="at-wrap"><table class="at iv-t">
    <thead><tr><th>N° facture</th><th>Date</th><th>Client</th><th>Paiement</th><th style="text-align:right">TTC</th><th>Statut</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $inv): $b = json_decode($inv['billing_info'] ?? '{}', true) ?: []; ?>
    <tr class="iv-<?=$inv['status']?>">
      <td><b><?=Helpers::e($inv['invoice_number'])?></b><small>Cmd #<?=(int)$inv['order_id']?> · réf. <?=Invoice::ref($inv)?></small></td>
      <td><?=date('d/m/Y', strtotime($inv['issued_at']))?></td>
      <td><?=Helpers::e(trim(($b['name'] ?? '') ?: ($inv['firstname'] . ' ' . $inv['lastname'])) ?: '-')?><small><?=Helpers::e($b['email'] ?? $inv['email'] ?? '')?></small></td>
      <td><?=Helpers::e($methods[$inv['payment_method'] ?? ''] ?? ((string)$inv['payment_method'] ?: '-'))?></td>
      <td style="text-align:right"><b><?=Helpers::price($inv['total_ttc'])?></b><?php if ((float)$inv['tva_amount'] > 0): ?><small>dont TVA <?=Helpers::price($inv['tva_amount'])?></small><?php endif; ?></td>
      <td><span class="iv-st iv-st-<?=$inv['status']?>"><?=$stLbl[$inv['status']] ?? $inv['status']?></span><?php $sd = ['paid' => 'paid_at', 'cancelled' => 'cancelled_at', 'refunded' => 'refunded_at'][$inv['status']] ?? ''; if ($sd && !empty($inv[$sd])): ?><small>le <?=date('d/m/Y', strtotime($inv[$sd]))?></small><?php endif; ?></td>
      <td class="iv-act"><a href="<?=u('/admin/invoices?detail=' . (int)$inv['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('clock',14)?> Détail<?=(int)$inv['nver'] > 1 ? ' <span class="iv-nv">' . (int)$inv['nver'] . '</span>' : ''?></a>
        <a href="<?=u('/admin/invoices?pdf=' . (int)$inv['id'])?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm"><?=Theme::icon('eye',14)?> Voir</a>
        <a href="<?=u('/admin/invoices?pdf=' . (int)$inv['id'] . '&dl=1')?>" class="btn btn-ghost btn-sm" aria-label="Télécharger"><?=Theme::icon('download',14)?></a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (count($invoices) >= 500): ?><div class="ac-body iv-empty">Les 500 plus récentes sont affichées : filtrez par année pour voir les autres (le tableur et le .zip contiennent tout).</div><?php endif; ?>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'verify'): ?>

<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('shield',16)?> Vérifier une facture</h2></div>
  <div class="ac-body">
    <p class="iv-p">Chaque facture PDF du site porte une signature cachée (comme la carte de membre) et le site garde l'empreinte de chaque fichier remis. Déposez une facture reçue d'un membre ou présentée lors d'un contrôle : le site dit si elle est <b>originale</b>, <b>modifiée</b> ou <b>fausse</b>.</p>
    <form method="post" enctype="multipart/form-data" class="iv-up"><?=Auth::csrfField()?>
      <input type="file" name="invoice_pdf" accept="application/pdf,.pdf" required>
      <button type="submit" name="verify_invoice" value="1" class="btn btn-primary"><?=Theme::icon('search',15)?> Vérifier</button>
    </form>
    <?php if ($check):
      $cls = ['original' => 'ok', 'modified' => 'warn', 'fake' => 'bad', 'unknown' => 'bad', 'error' => 'bad'][$check['state']] ?? 'bad';
      $ttl = ['original' => 'Facture authentique', 'modified' => 'Attention : fichier modifié', 'fake' => 'Facture fausse', 'unknown' => 'Pas une facture du site', 'error' => 'Fichier refusé'][$check['state']] ?? '';
      $iv = $check['invoice'] ?? null;
    ?>
    <div class="iv-res iv-res-<?=$cls?>" id="iv-res">
      <b><?=$ttl?></b><p><?=Helpers::e($check['message'])?></p>
      <?php if ($iv): $b = json_decode($iv['billing_info'] ?? '{}', true) ?: []; ?>
      <dl>
        <dt>Vraie facture</dt><dd><?=Helpers::e($iv['invoice_number'])?> du <?=date('d/m/Y', strtotime($iv['issued_at']))?></dd>
        <dt>Client</dt><dd><?=Helpers::e(trim(($b['name'] ?? '') ?: (($iv['firstname'] ?? '') . ' ' . ($iv['lastname'] ?? ''))))?></dd>
        <dt>Montant réel</dt><dd><b><?=Helpers::price($iv['total_ttc'])?></b></dd>
        <dt>Statut réel</dt><dd><?=$stLbl[$iv['status']] ?? $iv['status']?><?=$iv['paid_at'] && $iv['status'] === 'paid' ? ' le ' . date('d/m/Y', strtotime($iv['paid_at'])) : ''?></dd>
      </dl>
      <a href="<?=u('/admin/invoices?pdf=' . (int)$iv['id'])?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Ouvrir la vraie facture</a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'settings'): $S = fn($k) => Invoice::setting($k); $vm = $S('invoice_vat_mention'); ?>

<form method="post" class="ac iv-set"><?=Auth::csrfField()?>
  <div class="ac-header"><h2><?=Theme::icon('settings',16)?> Mentions légales des factures</h2></div>
  <div class="ac-body">
    <p class="iv-p">Tout ce qui est obligatoire est imprimé sur chaque facture : numéro unique, dates de facture et de vente, identité du club et du client, adresse de livraison si différente, désignation, quantités, prix HT, TVA ou mention d'exonération, totaux, réductions, échéance, escompte, pénalités de retard, nature de l'opération. Complétez ci-dessous ce qui concerne le club.</p>

    <h3 class="iv-h3">Le club (émetteur)</h3>
    <div class="iv-grid">
      <label><span>Nom légal</span><input type="text" name="invoice_legal_name" value="<?=Helpers::e($S('invoice_legal_name'))?>" maxlength="150"></label>
      <label><span>Forme juridique</span><input type="text" name="invoice_legal_form" value="<?=Helpers::e($S('invoice_legal_form'))?>" maxlength="120"></label>
      <label class="iv-w"><span>Adresse du siège</span><textarea name="invoice_address" rows="2" maxlength="400" placeholder="Rue&#10;Code postal Ville"><?=Helpers::e($S('invoice_address'))?></textarea></label>
      <label><span>SIREN ou SIRET <b class="iv-req">obligatoire</b></span><input type="text" name="shop_siret" value="<?=Helpers::e((string)Config::get('shop_siret', ''))?>" maxlength="30" placeholder="Sinon « SIRET en cours d'attribution »"></label>
      <label><span>N° RNA <em>(facultatif, W…)</em></span><input type="text" name="invoice_rna" value="<?=Helpers::e($S('invoice_rna'))?>" maxlength="20"></label>
      <label><span>N° de TVA intracommunautaire <em>(si le club en a un)</em></span><input type="text" name="invoice_vat_number" value="<?=Helpers::e($S('invoice_vat_number'))?>" maxlength="30"></label>
    </div>

    <h3 class="iv-h3">TVA</h3>
    <div class="iv-grid">
      <label class="iv-w"><span>Mention quand la facture n'a pas de TVA <b class="iv-req">obligatoire</b></span>
        <select name="invoice_vat_mention" id="iv-vm"><?php foreach (Invoice::VAT_MENTIONS as $k => $l): ?><option value="<?=$k?>" <?=$vm === $k ? 'selected' : ''?>><?=Helpers::e($l)?></option><?php endforeach; ?><option value="custom" <?=!isset(Invoice::VAT_MENTIONS[$vm]) ? 'selected' : ''?>>Autre mention…</option></select></label>
      <label class="iv-w" id="iv-vmc" <?=isset(Invoice::VAT_MENTIONS[$vm]) ? 'hidden' : ''?>><span>Mention exacte</span><input type="text" name="invoice_vat_custom" value="<?=!isset(Invoice::VAT_MENTIONS[$vm]) ? Helpers::e($vm) : ''?>" maxlength="200"></label>
      <label class="iv-chk iv-w"><input type="checkbox" name="invoice_vat_debits" value="1" <?=$S('invoice_vat_debits') === '1' ? 'checked' : ''?>> <span>Le club a opté pour le paiement de la TVA d'après les débits</span></label>
      <label><span>Nature de l'opération</span><select name="invoice_nature"><?php foreach (['goods' => 'Livraison de biens', 'services' => 'Prestation de services', 'both' => 'Les deux'] as $k => $l): ?><option value="<?=$k?>" <?=$S('invoice_nature') === $k ? 'selected' : ''?>><?=$l?></option><?php endforeach; ?></select></label>
    </div>
    <p class="iv-small">Le bon choix dépend de la situation fiscale du club (franchise en base, association non lucrative, assujettie…) : en cas de doute, demandez au trésorier ou au comptable.</p>

    <h3 class="iv-h3">Paiement</h3>
    <div class="iv-grid">
      <label class="iv-w"><span>Conditions de paiement</span><input type="text" name="invoice_payment_terms" value="<?=Helpers::e($S('invoice_payment_terms'))?>" maxlength="300"></label>
      <label><span>Échéance (jours après la facture)</span><input type="number" name="invoice_due_days" min="0" max="90" value="<?=(int)$S('invoice_due_days')?>"></label>
      <label><span>Escompte</span><input type="text" name="invoice_discount_text" value="<?=Helpers::e($S('invoice_discount_text'))?>" maxlength="200"></label>
      <label class="iv-w"><span>Pénalités de retard</span><input type="text" name="invoice_penalty_text" value="<?=Helpers::e($S('invoice_penalty_text'))?>" maxlength="300"></label>
      <label class="iv-chk iv-w"><input type="checkbox" name="invoice_pro_fee" value="1" <?=$S('invoice_pro_fee') === '1' ? 'checked' : ''?>> <span>Indemnité forfaitaire de 40 € pour les clients professionnels</span></label>
    </div>

    <h3 class="iv-h3">Options</h3>
    <div class="iv-grid">
      <label class="iv-chk iv-w"><input type="checkbox" name="invoice_show_validator" value="1" <?=$S('invoice_show_validator') === '1' ? 'checked' : ''?>> <span>Indiquer qui a validé le paiement et quand (« Paiement validé par Prénom Nom le… »)</span></label>
      <label class="iv-chk iv-w"><input type="checkbox" name="invoice_show_ref" value="1" <?=$S('invoice_show_ref') === '1' ? 'checked' : ''?>> <span>Afficher la référence des articles (à saisir dans chaque produit, Boutique › Produits)</span></label>
      <label class="iv-w"><span>Garantie légale de conformité <em>(si vous vendez des produits concernés)</em></span><input type="text" name="invoice_warranty" value="<?=Helpers::e($S('invoice_warranty'))?>" maxlength="500" placeholder="Ex. : Garantie légale de conformité de 2 ans (art. L217-3 et suivants du Code de la consommation)."></label>
      <label class="iv-w"><span>Texte libre en bas de facture <em>(facultatif)</em></span><textarea name="invoice_footer" rows="2" maxlength="500"><?=Helpers::e($S('invoice_footer'))?></textarea></label>
    </div>
    <div class="iv-save"><button type="submit" name="save_invoice_settings" value="1" class="btn btn-primary"><?=Theme::icon('save',15)?> Enregistrer</button>
      <?php $lastInv = (int)Database::scalar("SELECT MAX(id) FROM cc_invoices"); if ($lastInv): ?><a href="<?=u('/admin/invoices?pdf=' . $lastInv)?>" target="_blank" rel="noopener" class="btn btn-ghost"><?=Theme::icon('eye',15)?> Voir une facture</a><?php endif; ?></div>
  </div>
</form>
<script>document.getElementById('iv-vm').onchange=function(){ document.getElementById('iv-vmc').hidden=this.value!=='custom'; };</script>

<?php else: $rc = $resetCounts(); ?>

<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('refresh',16)?> Remise à zéro de la boutique</h2></div>
  <div class="ac-body">
    <p class="iv-p">Pour repartir de zéro après des essais : <b>toutes</b> les commandes et factures sont effacées, avec ce qui en dépend. La prochaine commande sera la <b>#1</b> et la prochaine facture la <b><?=date('Y')?>-0001</b>. Les articles, le stock, les catégories et les codes promo restent.</p>
    <ul class="iv-list">
      <li><b><?=$rc['orders']?></b> commande(s) et leur historique</li>
      <li><b><?=$rc['invoices']?></b> facture(s), leurs versions archivées et leurs empreintes</li>
      <li><b><?=$rc['tombola']?></b> ticket(s) de tombola gagné(s) par des commandes</li>
      <li>Compteurs des codes promo remis à 0 (<?=$rc['promos']?> utilisation(s))</li>
      <li>Notifications « commande » des membres</li>
    </ul>
    <p class="iv-p">Une <b>sauvegarde complète</b> est faite juste avant (Journal et sauvegardes) : tout peut être restauré. À faire seulement avant la vraie ouverture : une fois de vraies ventes faites, les factures doivent être gardées 10 ans.</p>
    <form method="post" class="iv-reset" onsubmit="return confirm('Effacer toutes les commandes et factures ? (une sauvegarde est faite avant)')"><?=Auth::csrfField()?>
      <label class="iv-chk"><input type="checkbox" name="restock" value="1" checked> <span>Remettre en stock les articles des <?=$rc['live']?> commande(s) non annulée(s)</span></label>
      <label><span>Tapez <b>EFFACER</b> pour confirmer</span><input type="text" name="confirm_word" autocomplete="off" required pattern="EFFACER" placeholder="EFFACER"></label>
      <button type="submit" name="reset_shop" value="1" class="btn btn-danger"><?=Theme::icon('trash',15)?> Tout remettre à zéro</button>
    </form>
  </div>
</div>

<?php endif; ?>

<style>
.iv-sub{color:#64748b;font-size:.9rem;margin:.25rem 0 0;max-width:760px}
.iv-tabs{display:flex;gap:.4rem;flex-wrap:wrap;margin:0 0 1.1rem}
.iv-tabs a{display:inline-flex;align-items:center;gap:.4rem;padding:.55rem .95rem;border:1.5px solid #e2e8f0;border-radius:999px;background:#fff;color:#334155;text-decoration:none;font-weight:600;font-size:.86rem}
.iv-tabs a.on{background:var(--color-primary);border-color:var(--color-primary);color:#fff}
.iv-warn{background:#fffbeb;border:1.5px solid #fde68a;border-radius:12px;padding:1rem 1.2rem;margin-bottom:1.1rem;color:#92400e;display:grid;gap:.45rem}
.iv-warn b{display:flex;align-items:center;gap:.4rem}
.iv-wrow{display:flex;justify-content:space-between;align-items:center;gap:.6rem;flex-wrap:wrap;font-size:.85rem;color:#78350f}.iv-wrow form{margin:0}
.iv-filters{display:flex;flex-wrap:wrap;gap:.7rem;align-items:flex-end;padding:1rem;margin-bottom:1rem}
.iv-filters label{display:flex;flex-direction:column;gap:.25rem;font-size:.75rem;font-weight:600;color:#64748b;margin:0}
.iv-filters select,.iv-filters input{padding:.55rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px;font:inherit;font-size:.9rem;min-height:42px;background:#fff}
.iv-q{flex:1 1 240px}.iv-q input{width:100%}
.iv-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:.8rem;margin-bottom:1rem}
.iv-kpis div{background:#fff;border:1.5px solid #e2e8f0;border-radius:12px;padding:.9rem 1rem;display:flex;flex-direction:column;gap:.15rem}
.iv-kpis b{font-size:1.3rem;color:#0f172a}.iv-kpis span{font-size:.76rem;color:#64748b}
.iv-kpis .ok b{color:#15803d}.iv-kpis .due b{color:#b45309}
.iv-head{display:flex;justify-content:space-between;align-items:center;gap:.6rem;flex-wrap:wrap}
.iv-exp{display:flex;gap:.4rem;flex-wrap:wrap}
.iv-t small{display:block;font-size:.72rem;color:#94a3b8;font-weight:400}
.iv-t tr.iv-cancelled td{opacity:.6}
.iv-st{display:inline-block;border-radius:999px;padding:.15rem .55rem;font-size:.72rem;font-weight:700}
.iv-st-paid{background:#dcfce7;color:#15803d}.iv-st-issued{background:#fef3c7;color:#92400e}.iv-st-cancelled{background:#fee2e2;color:#b91c1c}.iv-st-draft{background:#f1f5f9;color:#64748b}
.iv-st-refunded{background:#ede9fe;color:#6d28d9}.iv-nv{display:inline-grid;place-items:center;min-width:18px;height:18px;border-radius:999px;background:var(--color-primary);color:#fff;font-size:.68rem;font-weight:700;padding:0 4px}
.iv-act{white-space:nowrap;text-align:right}
.iv-empty{text-align:center;color:#94a3b8;padding:1.5rem}
.iv-p{color:#475569;font-size:.88rem;line-height:1.55;margin:0 0 1rem;max-width:760px}
.iv-up{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center}
.iv-up input[type=file]{flex:1 1 260px;padding:.55rem;border:1.5px dashed #cbd5e1;border-radius:10px;background:#f8fafc}
.iv-res{margin-top:1.1rem;border-radius:12px;padding:1rem 1.15rem;border:1.5px solid}
.iv-res b{font-size:1rem}.iv-res p{margin:.3rem 0 .6rem;font-size:.88rem}
.iv-res-ok{background:#f0fdf4;border-color:#86efac;color:#14532d}.iv-res-warn{background:#fffbeb;border-color:#fcd34d;color:#78350f}.iv-res-bad{background:#fef2f2;border-color:#fca5a5;color:#7f1d1d}
.iv-res dl{display:grid;grid-template-columns:max-content 1fr;gap:.25rem .9rem;margin:0 0 .8rem;font-size:.86rem}.iv-res dt{opacity:.7}.iv-res dd{margin:0}
.iv-list{margin:0 0 1rem;padding-left:1.2rem;color:#334155;font-size:.88rem;line-height:1.7}
.iv-reset{display:grid;gap:.8rem;max-width:460px}
.iv-reset label{display:flex;flex-direction:column;gap:.3rem;font-size:.85rem;margin:0}
.iv-reset input[type=text]{padding:.6rem .75rem;border:1.5px solid #e2e8f0;border-radius:10px;font:inherit;letter-spacing:.08em}
.iv-chk{flex-direction:row!important;align-items:center;gap:.5rem!important}
.btn-danger{background:#dc2626;color:#fff;border-color:#dc2626}
.iv-h3{font-size:.95rem;margin:1.3rem 0 .7rem;color:#0f172a}
.iv-grid{display:grid;grid-template-columns:1fr 1fr;gap:.8rem 1rem}
.iv-grid label{display:flex;flex-direction:column;gap:.3rem;font-size:.8rem;font-weight:600;color:#475569;margin:0;text-transform:none;letter-spacing:normal}
.iv-grid label em{font-weight:400;font-style:normal;color:#94a3b8}
.iv-grid input[type=text],.iv-grid input[type=number],.iv-grid select,.iv-grid textarea{padding:.6rem .75rem;border:1.5px solid #e2e8f0;border-radius:10px;font:inherit;font-size:.9rem;background:#fff;color:#0f172a;min-height:42px;width:100%;box-sizing:border-box}
.iv-grid .iv-w{grid-column:1/-1}.iv-grid label[hidden]{display:none}
.iv-grid .iv-chk{flex-direction:row;align-items:center;gap:.55rem;font-weight:500;color:#334155}
.iv-req{font-weight:700;font-size:.66rem;color:#b91c1c;background:#fee2e2;border-radius:999px;padding:.05rem .45rem;margin-left:.3rem}
.iv-small{font-size:.78rem;color:#64748b;margin:.6rem 0 0}
.iv-save{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:1.4rem}
@media (max-width:700px){.iv-grid{grid-template-columns:1fr}}
@media (max-width:820px){
  .iv-kpis{grid-template-columns:1fr 1fr}
  .iv-t thead{display:none}.iv-t tr{display:grid;grid-template-columns:1fr 1fr;gap:.2rem .8rem;padding:.75rem;border-bottom:1px solid #e2e8f0}
  .iv-t td{border:0!important;padding:.15rem 0!important;text-align:left!important}
  .iv-t td.iv-act{grid-column:1/-1;text-align:left!important}
}
</style>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
