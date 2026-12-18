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
    status ENUM('draft','issued','paid','cancelled') DEFAULT 'issued',
    subtotal_ht DECIMAL(10,2) NOT NULL DEFAULT 0.00, tva_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    tva_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00, total_ttc DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    billing_info JSON DEFAULT NULL, items JSON NOT NULL, notes TEXT DEFAULT NULL,
    issued_at DATETIME DEFAULT CURRENT_TIMESTAMP, paid_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)"); } catch(Exception $e) {}

Invoice::syncAll();
$tab = in_array($_GET['tab'] ?? '', ['list', 'verify', 'reset'], true) ? $_GET['tab'] : 'list';
if ($tab === 'reset' && !Auth::isSuperAdmin()) $tab = 'list';
$methods = ['helloasso' => 'HelloAsso', 'stripe' => 'Carte (Stripe)', 'paypal' => 'PayPal', 'sumup' => 'SumUp', 'offline' => 'Sur place / virement', 'gift' => 'Offert', 'free' => 'Gratuit'];
$stLbl = ['issued' => 'À régler', 'paid' => 'Payée', 'cancelled' => 'Annulée', 'draft' => 'Brouillon'];

// ── Une facture (PDF) ──
if (isset($_GET['pdf']) && (int)$_GET['pdf']) {
    try { Invoice::generatePdf((int)$_GET['pdf'], ($_GET['dl'] ?? '') === '1' ? 'D' : 'I'); }
    catch (Throwable $e) { error_log('Facture : ' . $e->getMessage()); adminFlash('error', 'La facture n\'a pas pu être créée : ' . $e->getMessage()); Helpers::redirect(u('/admin/invoices')); }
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
    'status' => in_array($_GET['status'] ?? '', ['paid', 'issued', 'cancelled'], true) ? $_GET['status'] : '',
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
        "DELETE FROM cc_invoice_prints", "DELETE FROM cc_shop_order_log",
        "DELETE FROM cc_invoices", "DELETE FROM cc_shop_orders",
        "ALTER TABLE cc_invoices AUTO_INCREMENT=1", "ALTER TABLE cc_shop_orders AUTO_INCREMENT=1",
        "ALTER TABLE cc_invoice_prints AUTO_INCREMENT=1", "ALTER TABLE cc_shop_order_log AUTO_INCREMENT=1",
    ];
    foreach ($q as $sql) { try { Database::run($sql); } catch (Throwable $e) {} }
    ActivityLog::log('shop_reset', 'shop', 0, $before + ['backup' => $bk]);
    adminFlash('success', 'Remise à zéro faite : ' . $before['orders'] . ' commande(s) et ' . $before['invoices'] . ' facture(s) effacées. La prochaine commande sera la #1 et la prochaine facture la ' . date('Y') . '-0001. Sauvegarde faite juste avant (Journal et sauvegardes).');
    Helpers::redirect(u('/admin/invoices'));
}

// ── Données de la page ──
$years = array_column(Database::all("SELECT DISTINCT YEAR(issued_at) y FROM cc_invoices ORDER BY y DESC"), 'y');
$tot = Database::one("SELECT COUNT(*) nb,
    COALESCE(SUM(CASE WHEN i.status<>'cancelled' THEN i.total_ttc END),0) ttc,
    COALESCE(SUM(CASE WHEN i.status='paid' THEN i.total_ttc END),0) paid,
    COALESCE(SUM(CASE WHEN i.status='issued' THEN i.total_ttc END),0) due,
    COALESCE(SUM(CASE WHEN i.status='cancelled' THEN 1 END),0) cancelled $base", $args);
$invoices = Database::all("SELECT i.*, u.firstname, u.lastname, u.email, o.payment_method, o.status AS order_status $base ORDER BY i.issued_at DESC, i.id DESC LIMIT 500", $args);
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
  <label><span>Statut</span><select name="status"><option value="">Tous</option><option value="paid" <?=$f['status'] === 'paid' ? 'selected' : ''?>>Payées</option><option value="issued" <?=$f['status'] === 'issued' ? 'selected' : ''?>>À régler</option><option value="cancelled" <?=$f['status'] === 'cancelled' ? 'selected' : ''?>>Annulées</option></select></label>
  <label class="iv-q"><span>Rechercher</span><input type="search" name="q" value="<?=Helpers::e($f['q'])?>" placeholder="N° de facture, client, email, n° de commande"></label>
  <button type="submit" class="btn btn-primary"><?=Theme::icon('search',15)?> Filtrer</button>
  <?php if ($qs !== ''): ?><a href="<?=u('/admin/invoices')?>" class="btn btn-ghost">Effacer</a><?php endif; ?>
</form>

<div class="iv-kpis">
  <div><b><?=(int)$tot['nb']?></b><span>facture<?=(int)$tot['nb'] > 1 ? 's' : ''?><?=(int)$tot['cancelled'] ? ' dont ' . (int)$tot['cancelled'] . ' annulée' . ((int)$tot['cancelled'] > 1 ? 's' : '') : ''?></span></div>
  <div><b><?=Helpers::price((float)$tot['ttc'])?></b><span>facturé TTC (hors annulées)</span></div>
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
      <td><span class="iv-st iv-st-<?=$inv['status']?>"><?=$stLbl[$inv['status']] ?? $inv['status']?></span><?php if ($inv['status'] === 'paid' && $inv['paid_at']): ?><small>le <?=date('d/m/Y', strtotime($inv['paid_at']))?></small><?php endif; ?></td>
      <td class="iv-act"><a href="<?=u('/admin/invoices?pdf=' . (int)$inv['id'])?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm"><?=Theme::icon('eye',14)?> Voir</a>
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

<?php else: $rc = $resetCounts(); ?>

<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('refresh',16)?> Remise à zéro de la boutique</h2></div>
  <div class="ac-body">
    <p class="iv-p">Pour repartir de zéro après des essais : <b>toutes</b> les commandes et factures sont effacées, avec ce qui en dépend. La prochaine commande sera la <b>#1</b> et la prochaine facture la <b><?=date('Y')?>-0001</b>. Les articles, le stock, les catégories et les codes promo restent.</p>
    <ul class="iv-list">
      <li><b><?=$rc['orders']?></b> commande(s) et leur historique</li>
      <li><b><?=$rc['invoices']?></b> facture(s) et leurs empreintes</li>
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
