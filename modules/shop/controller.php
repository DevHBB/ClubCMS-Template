<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Module Boutique
 * Routes : /boutique, /boutique/produit/{slug}, /boutique/panier, /boutique/commande, /boutique/confirmation
 */
if (!class_exists('ActivityLog')) require_once dirname(__DIR__,2) . '/core/ActivityLog.php';
if (!class_exists('Invoice'))     require_once dirname(__DIR__,2) . '/core/Invoice.php';

$action = $segments[1] ?? 'index';
$param  = $segments[2] ?? null;

// ── Panier (session) ───────────────────────────────────────────
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

// Ajouter au panier (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'panier' && ($_POST['_action'] ?? '') === 'add') {
    if (!Auth::verifyCsrf()) Helpers::json(['error' => 'CSRF'], 403);
    $pid   = (int)$_POST['product_id'];
    $qty   = max(1, (int)($_POST['qty'] ?? 1));
    $variant = Helpers::sanitize($_POST['variant'] ?? '');
    $key   = $pid . '_' . $variant;

    $product = Database::one("SELECT * FROM cc_shop_products WHERE id = ? AND published = 1", [$pid]);
    if (!$product) Helpers::json(['error' => 'Produit introuvable'], 404);
    if ($product['stock'] !== -1 && $product['stock'] < $qty) Helpers::json(['error' => 'Stock insuffisant'], 400);

    if (isset($_SESSION['cart'][$key])) {
        $_SESSION['cart'][$key]['qty'] += $qty;
    } else {
        $_SESSION['cart'][$key] = [
            'product_id' => $pid,
            'name'       => $product['name'],
            'price'      => (float)$product['price'],
            'qty'        => $qty,
            'variant'    => $variant,
            'image'      => json_decode($product['images'] ?? '[]', true)[0] ?? null,
        ];
    }
    $cartCount = array_sum(array_column($_SESSION['cart'], 'qty'));
    Helpers::json([
        'success'    => true,
        'cart_count' => $cartCount,
        'message'    => 'Ajouté au panier !',
        'item'       => array_merge($_SESSION['cart'][$key], ['key' => $key]),
        'cart'       => array_map(fn($k,$v)=>array_merge($v,['key'=>$k]), array_keys($_SESSION['cart']), array_values($_SESSION['cart'])),
    ]);
}

// Modifier/supprimer du panier (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'panier' && ($_POST['_action'] ?? '') === 'update') {
    if (!Auth::verifyCsrf()) Helpers::json(['error' => 'CSRF'], 403);
    $key = $_POST['key'] ?? '';
    $qty = (int)($_POST['qty'] ?? 0);
    if ($qty <= 0) unset($_SESSION['cart'][$key]);
    elseif (isset($_SESSION['cart'][$key])) $_SESSION['cart'][$key]['qty'] = $qty;
    Helpers::json(['success' => true]);
}

// Checkout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'commande') {
    Auth::require('member');
    if (!Auth::verifyCsrf()) Helpers::json(['error' => 'CSRF'], 403);
    if (empty($_SESSION['cart'])) Helpers::redirect(u('/boutique/panier'));

    $cart   = $_SESSION['cart'];
    $total  = array_sum(array_map(fn($i) => $i['price'] * $i['qty'], $cart));
    // Moyens de paiement réellement proposés (un autre choix envoyé à la main est ignoré)
    $allowedMethods = array_keys(Payments::methods());
    $method = in_array($_POST['payment_method'] ?? '', $allowedMethods, true) ? $_POST['payment_method'] : $allowedMethods[0];
    if ($total <= 0) $method = 'offline';
    $user   = Auth::user();

    $address = [
        'firstname' => Helpers::sanitize($_POST['firstname'] ?? ''),
        'lastname'  => Helpers::sanitize($_POST['lastname'] ?? ''),
        'address'   => Helpers::sanitize($_POST['address'] ?? ''),
        'city'      => Helpers::sanitize($_POST['city'] ?? ''),
        'zip'       => Helpers::sanitize($_POST['zip'] ?? ''),
        'country'   => Helpers::sanitize($_POST['country'] ?? 'France'),
        'email'     => Helpers::sanitize($_POST['email'] ?? $user['email']),
    ];

    $items = array_values($cart);
    $orderId = Database::insert(
        "INSERT INTO cc_shop_orders (user_id, status, payment_method, total, items, shipping_address, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())",
        // Toujours « en attente » : le paiement n'est jamais considéré comme reçu sur la seule parole du navigateur.
        // Le club passe la commande en « payée » dans Admin > Boutique (les tickets de tombola sont alors attribués).
        [Auth::id(), 'pending', $method, $total,
         json_encode($items), json_encode($address)]
    );

    // Décrémente le stock
    foreach ($cart as $item) {
        Database::run(
            "UPDATE cc_shop_products SET stock = GREATEST(stock - ?, 0) WHERE id = ? AND stock != -1",
            [$item['qty'], $item['product_id']]
        );
        // Tickets de tombola : attribués quand la commande est marquée « payée » (Helpers::tombolaFromOrder)
    }

    // Générer la facture (pour toutes les commandes)
    $invId     = null;
    $invNumber = null;
    $pdfData   = null;
    try {
        $invId = Invoice::createForOrder($orderId);
        if ($invId) {
            $invRow    = Database::one("SELECT invoice_number FROM cc_invoices WHERE id=?", [$invId]);
            $invNumber = $invRow['invoice_number'] ?? null;
            // Générer le PDF en mémoire
            $pdfData = Invoice::generatePdfString($invId);
        }
    } catch(Exception $e) {
        error_log('Invoice error: ' . $e->getMessage());
    }

    // Email confirmation + facture en pièce jointe
    try {
        $club  = Config::get('club_name', 'Mon Club');
        $invoiceNote = $method === 'offline'
            ? "<p style='background:#fff7ed;border-left:4px solid #f97316;padding:.875rem;border-radius:6px;color:#9a3412;margin:1rem 0'><strong>Paiement par virement / sur place :</strong> votre commande sera traitée dès réception du règlement.</p>"
            : "<p style='background:#eff6ff;border-left:4px solid #3b82f6;padding:.875rem;border-radius:6px;color:#1e3a8a;margin:1rem 0'>Paiement en ligne : vous recevrez un second email dès que le paiement sera confirmé. S'il n'a pas abouti, vous pouvez le relancer depuis « Mes commandes ».</p>";
        $invoiceRef = $invNumber ? "<p style='color:#374151'><strong>Facture :</strong> " . htmlspecialchars($invNumber) . "</p>" : '';
        
        $itemsHtml = '';
        foreach ($items as $it) {
            $variantLine = !empty($it['variant'])
                ? '<br><span style="font-size:.78rem;color:#6b7280;font-style:italic">' . htmlspecialchars($it['variant']) . '</span>'
                : '';
            $itemsHtml .= '<tr>'
                . '<td style="padding:.4rem .75rem;border-bottom:1px solid #f1f5f9">'
                    . htmlspecialchars($it['name']) . $variantLine
                . '</td>'
                . '<td style="padding:.4rem .75rem;border-bottom:1px solid #f1f5f9;text-align:center">×' . (int)$it['qty'] . '</td>'
                . '<td style="padding:.4rem .75rem;border-bottom:1px solid #f1f5f9;text-align:right;font-weight:600">' . Helpers::price($it['price'] * $it['qty']) . '</td>'
                . '</tr>';
        }

        $emailBody = "
<h2 style='color:#111827;margin-top:0'>Commande confirmée</h2>
<p style='color:#374151'>Bonjour <strong>" . htmlspecialchars((string)$user['firstname']) . "</strong>,</p>
<p style='color:#374151'>Votre commande <strong>#{$orderId}</strong> a bien été enregistrée.</p>
{$invoiceNote}
{$invoiceRef}
<table style='width:100%;border-collapse:collapse;margin:1rem 0;font-size:.9rem'>
  <thead><tr style='background:#f8fafc'><th style='padding:.5rem .75rem;text-align:left'>Article</th><th style='padding:.5rem .75rem;text-align:center'>Qté</th><th style='padding:.5rem .75rem;text-align:right'>Prix</th></tr></thead>
  <tbody>{$itemsHtml}</tbody>
  <tfoot><tr style='font-weight:700'><td colspan='2' style='padding:.6rem .75rem;border-top:2px solid #e2e8f0'>Total</td><td style='padding:.6rem .75rem;border-top:2px solid #e2e8f0;text-align:right'>" . Helpers::price($total) . "</td></tr></tfoot>
</table>
" . ($pdfData ? "<p style='color:#64748b;font-size:.875rem'>Votre facture est jointe à cet email.</p>" : '') . "
<p style='color:#94a3b8;font-size:.8rem;margin-top:1.5rem'>Merci de votre confiance — {$club}</p>";

        // Envoyer avec pièce jointe si PDF disponible (si l'email de confirmation est activé)
        if (class_exists('Notify') && !Notify::on('member_order')) {
            // email client désactivé dans L'essentiel
        } elseif ($pdfData && class_exists('Mailer')) {
            Mailer::sendWithAttachment(
                $user['email'], $user['firstname'],
                "Commande #{$orderId} confirmée — {$club}",
                Mailer::template("Confirmation de commande", $emailBody),
                $pdfData,
                "facture-{$invNumber}.pdf"
            );
        } else {
            Mailer::send($user['email'], $user['firstname'],
                "Commande #{$orderId} confirmée — {$club}",
                Mailer::template("Confirmation de commande", $emailBody)
            );
        }

        // Prévenir les responsables (si activé dans L'essentiel)
        $pmLbl = ['helloasso' => 'HelloAsso', 'stripe' => 'Stripe', 'paypal' => 'PayPal', 'offline' => 'sur place / virement'][$method] ?? $method;
        Notify::admins('admin_order', 'Nouvelle commande #' . $orderId . ' - ' . Helpers::price($total),
            '<p>Nouvelle commande de <strong>' . Notify::e($user['firstname'] . ' ' . $user['lastname']) . '</strong>.</p>'
            . '<p>Montant : <strong>' . Helpers::price($total) . '</strong> - Paiement : ' . Notify::e($pmLbl) . (Payments::isOnline($method) ? ' (en attente de confirmation du paiement)' : '') . '</p>'
            . ($invNumber ? '<p>Facture : ' . Notify::e($invNumber) . '</p>' : ''),
            '/admin/shop?tab=orders');
    } catch(Exception $e) {
        error_log('Email confirmation error: ' . $e->getMessage());
    }

    // Journal d'activité
    ActivityLog::log('order_placed', 'order', $orderId, [
        'total'   => $total,
        'method'  => $method,
        'items'   => count($items),
    ]);

    // Vide le panier
    $_SESSION['cart'] = [];

    // Paiement en ligne : direction la page sécurisée du prestataire (montant fixé par le serveur)
    if (Payments::isOnline($method)) {
        $payUrl = Payments::start($orderId);
        if ($payUrl) { header('Location: ' . $payUrl, true, 303); exit; }
        Helpers::redirect(u('/boutique/paiement?order=' . $orderId . '&r=error'));
    }

    Helpers::redirect(u('/boutique/confirmation?order=' . $orderId));
}

// Relancer le paiement d'une commande en attente (propriétaire uniquement)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'payer') {
    Auth::require('member');
    $oid = (int)($_POST['order'] ?? 0);
    $o = $oid ? Database::one("SELECT * FROM cc_shop_orders WHERE id=? AND user_id=?", [$oid, Auth::id()]) : null;
    if (!$o || $o['status'] !== 'pending') Helpers::redirect(u('/membre/commandes'));
    $want = $_POST['payment_method'] ?? $o['payment_method'];
    if (Payments::isOnline($want) && isset(Payments::methods()[$want]) && $want !== $o['payment_method']) {
        Database::run("UPDATE cc_shop_orders SET payment_method=?, payment_id=NULL WHERE id=? AND status='pending'", [$want, $oid]);
    }
    if (Security::tooManyAttempts('pay_start', 'u' . Auth::id(), 15, 10)) Helpers::redirect(u('/boutique/paiement?order=' . $oid . '&r=error'));
    Security::recordAttempt('pay_start', 'u' . Auth::id());
    $payUrl = Payments::start($oid);
    if ($payUrl) { header('Location: ' . $payUrl, true, 303); exit; }
    Helpers::redirect(u('/boutique/paiement?order=' . $oid . '&r=error'));
}

// Retour du prestataire de paiement : le serveur vérifie lui-même auprès de HelloAsso / Stripe / PayPal
$payOrder = null;
if ($action === 'paiement') {
    Auth::require('member');
    $oid = (int)($_GET['order'] ?? 0);
    $payOrder = $oid ? Database::one("SELECT * FROM cc_shop_orders WHERE id=? AND user_id=?", [$oid, Auth::id()]) : null;
    if (!$payOrder) Helpers::redirect(u('/membre/commandes'));
    if ($payOrder['status'] === 'pending' && Payments::isOnline((string)$payOrder['payment_method']) && $payOrder['payment_id']) {
        if (Payments::verify($oid)) $payOrder['status'] = 'paid';
    }
}

render_checkout:

$pageTitle = 'Boutique — ' . Config::get('club_name');
ob_start();?>
<?php if ($action === 'index'): ?>
<!-- ═══════════════════════════════════════ CATALOGUE -->
<div class="shop-hero">
  <div class="container">
    <?php $ph_t=Config::get('ph_boutique_title',''); $ph_s=Config::get('ph_boutique_subtitle',''); ?>
    <h1 class="forum-title"><?=$ph_t?Helpers::e($ph_t):'Boutique'?></h1>
    <?php if($ph_s): ?><p class="forum-subtitle"><?=Helpers::e($ph_s)?></p>
    <?php else: ?><p class="forum-subtitle"><?=Helpers::e(Config::get('club_name'))?> — Articles officiels</p><?php endif; ?>
  </div>
</div>

<div class="container shop-wrap">
  <!-- Filtres catégories -->
  <?php
  $categories = Database::all("SELECT * FROM cc_shop_categories ORDER BY `order` ASC");
  $activeCat  = (int)($_GET['cat'] ?? 0);
  ?>
  <?php if ($categories): ?>
  <div class="shop-filters">
    <a href="<?=u('/boutique')?>" class="filter-btn <?= !$activeCat ? 'active' : '' ?>">
      Tout voir
    </a>
    <?php foreach ($categories as $c):
      $nbC = (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_products WHERE published=1 AND category_id=?",[$c['id']]);
      if ($nbC === 0) continue;
      $isActive = $activeCat === (int)$c['id'];
    ?>
      <a href="<?=u('/boutique?cat='.$c['id'])?>"
         class="filter-btn <?= $isActive ? 'active' : '' ?>"
         style="<?= $isActive ? 'background:'.Helpers::e($c['color']??'var(--color-primary)').';border-color:'.Helpers::e($c['color']??'var(--color-primary)').'!important' : '' ?>">
        <?= $c['icon'] ? Helpers::e($c['icon']).' ' : '' ?><?= Helpers::e($c['name']) ?>
        <span style="opacity:.7;font-size:.8em">(<?=$nbC?>)</span>
      </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <!-- Produits -->
  <?php
  $where  = $activeCat ? "AND category_id = $activeCat" : '';
  $total  = (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_products WHERE published = 1 $where");
  $pager  = Helpers::paginate($total, 12);
  $products = Database::all(
      "SELECT * FROM cc_shop_products WHERE published = 1 $where ORDER BY id DESC LIMIT ? OFFSET ?",
      [$pager['perPage'], $pager['offset']]
  );
  ?>
  <div class="products-grid">
    <?php foreach ($products as $p):
      $images = json_decode($p['images'] ?? '[]', true);
      $img    = $images[0] ?? null;
    ?>
    <div class="product-card card">
      <a href="<?=u('/boutique/produit/'.Helpers::e($p['slug']))?>" class="product-image-link">
        <?php if ($img): ?>
          <img src="<?=asset(Helpers::e($img))?>" alt="<?= Helpers::e($p['name']) ?>" class="product-img" loading="lazy">
        <?php else: ?>
          <div class="product-img-placeholder"><?=Theme::icon('tag',18)?></div>
        <?php endif; ?>
        <?php if ($p['stock'] === 0): ?>
          <span class="product-stock-badge">Épuisé</span>
        <?php elseif ($p['stock'] !== -1 && $p['stock'] <= 5): ?>
          <span class="product-stock-badge low">Plus que <?= $p['stock'] ?></span>
        <?php endif; ?>
      </a>
      <div class="product-body">
        <h3 class="product-name"><a href="<?=u('/boutique/produit/'.Helpers::e($p['slug']))?>"><?= Helpers::e($p['name']) ?></a></h3>
        <?php if ($p['description']): ?>
          <p class="product-desc"><?= Helpers::e(Helpers::excerpt($p['description'], 70)) ?></p>
        <?php endif; ?>
        <div class="product-footer">
          <span class="product-price"><?= Helpers::price((float)$p['price']) ?></span>
          <?php if ($p['stock'] !== 0): ?>
            <button class="btn-add-cart"
              onclick="addToCart(<?= (int)$p['id'] ?>, <?= Helpers::js($p['name']) ?>, this)"
              data-id="<?= $p['id'] ?>"
              <?= $p['stock'] === 0 ? 'disabled' : '' ?>>
              Ajouter
            </button>
          <?php else: ?>
            <span class="out-of-stock">Épuisé</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>

    <?php if (empty($products)): ?>
      <div class="empty-state" style="grid-column:1/-1">
        <div class="empty-icon"><?=Theme::icon('cart',18)?></div>
        <p>Aucun produit disponible pour le moment.</p>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($pager['pages'] > 1): ?>
  <div class="pagination">
    <?php for ($i = 1; $i <= $pager['pages']; $i++): ?>
      <a href="<?=u('/boutique?page='.$i.($activeCat?'&cat='.$activeCat:''))?>" class="page-btn <?= $i === $pager['page'] ? 'active' : '' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>

<?php elseif ($action === 'produit' && $param): ?>
<!-- ═══════════════════════════════════════ FICHE PRODUIT -->
<?php
$p = Database::one("SELECT * FROM cc_shop_products WHERE slug = ? AND published = 1", [$param]);
if (!$p) { http_response_code(404); include CC_ROOT . '/templates/404.php'; exit; }
$images   = json_decode($p['images'] ?? '[]', true);
$variants = json_decode($p['variants'] ?? '[]', true);
$pageTitle = Helpers::e($p['name']) . ' — Boutique — ' . Config::get('club_name');
?>
<div class="container" style="padding:2.5rem 1.5rem">
  <nav class="breadcrumb-inline">
    <a href="<?=u('/boutique')?>">Boutique</a> › <?= Helpers::e($p['name']) ?>
  </nav>

  <div class="product-detail">
    <!-- Images -->
    <div class="product-gallery">
      <div class="product-main-img">
        <?php if ($images): ?>
          <img src="<?=asset(Helpers::e($images[0]))?>" alt="<?= Helpers::e($p['name']) ?>" id="main-product-img" class="pmi-img">
        <?php else: ?>
          <div class="product-img-placeholder big"><?=Theme::icon('tag',18)?></div>
        <?php endif; ?>
      </div>
      <?php if (count($images) > 1): ?>
      <div class="product-thumbnails">
        <?php foreach ($images as $img): ?>
          <img src="<?=asset(Helpers::e($img))?>" alt="" class="thumb-img" onclick="document.getElementById('main-product-img').src='<?=asset(Helpers::e($img))?>">
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Infos -->
    <div class="product-detail-info">
      <h1 class="product-detail-name"><?= Helpers::e($p['name']) ?></h1>
      <div class="product-detail-price"><?= Helpers::price((float)$p['price']) ?></div>

      <?php if ($p['stock'] === 0): ?>
        <div class="alert alert-warning">Rupture de stock</div>
      <?php elseif ($p['stock'] !== -1): ?>
        <p class="stock-info"><?= $p['stock'] ?> en stock</p>
      <?php endif; ?>

      <?php if ($p['description']): ?>
        <div class="product-description"><?= nl2br(Helpers::e($p['description'])) ?></div>
      <?php endif; ?>

      <?php if ($variants): ?>
      <div class="product-variants" id="product-variants">
        <?php foreach ($variants as $vi => $variantGroup):
          $vtype    = $variantGroup['type'] ?? 'select';
          $required = !empty($variantGroup['required']);
          $label    = $variantGroup['label'] ?? 'Option';
        ?>
        <div class="variant-group" data-label="<?=Helpers::e($label)?>" data-type="<?=$vtype?>" data-required="<?=$required?'1':'0'?>">
          <label style="font-weight:600;font-size:.875rem;display:flex;align-items:center;gap:.35rem;margin-bottom:.4rem">
            <?= Helpers::e($label) ?>
            <?php if($required): ?><span style="color:#ef4444;font-size:.75rem">*</span><?php endif; ?>
            <span class="variant-selected-val" style="color:var(--color-primary);font-weight:400;font-size:.82rem;margin-left:.2rem"></span>
          </label>

          <?php if($vtype === 'select'): ?>
          <div class="variant-options" data-mode="single">
            <?php foreach ($variantGroup['options'] as $opt): ?>
            <button type="button" class="variant-btn"
              onclick="variantClick(this,'single')"><?= Helpers::e($opt) ?></button>
            <?php endforeach; ?>
          </div>

          <?php elseif($vtype === 'multi'): ?>
          <div class="variant-options" data-mode="multi">
            <?php foreach ($variantGroup['options'] as $opt): ?>
            <button type="button" class="variant-btn"
              onclick="variantClick(this,'multi')"><?= Helpers::e($opt) ?></button>
            <?php endforeach; ?>
          </div>
          <div style="font-size:.72rem;color:#94a3b8;margin-top:.3rem">Plusieurs choix possibles</div>

          <?php elseif($vtype === 'textarea'): ?>
          <textarea rows="3" placeholder="Votre <?=Helpers::e(strtolower($label))?>…"
            style="width:100%;border:1.5px solid #e2e8f0;border-radius:8px;padding:.6rem .875rem;font-family:inherit;font-size:.875rem;resize:vertical;box-sizing:border-box;margin-top:.2rem"
            data-variant-free="<?=Helpers::e($label)?>"></textarea>

          <?php else: // text ?>
          <input type="text" placeholder="Votre <?=Helpers::e(strtolower($label))?>…"
            style="width:100%;border:1.5px solid #e2e8f0;border-radius:8px;padding:.6rem .875rem;font-family:inherit;font-size:.875rem;box-sizing:border-box;margin-top:.2rem"
            data-variant-free="<?=Helpers::e($label)?>">
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="product-qty-row">
        <label>Quantité</label>
        <div class="qty-control">
          <button type="button" onclick="changeQty(-1)">−</button>
          <input type="number" id="qty-input" value="1" min="1" <?= $p['stock'] !== -1 ? 'max="'.$p['stock'].'"' : '' ?>>
          <button type="button" onclick="changeQty(1)">+</button>
        </div>
      </div>

      <button class="btn btn-primary btn-add-cart-full" id="add-to-cart-btn"
              onclick="addToCartFull(<?= $p['id'] ?>)"
              <?= $p['stock'] === 0 ? 'disabled' : '' ?>>
        Ajouter au panier
      </button>

      <?php if ($p['stock'] === 0): ?>
        <button class="btn btn-primary btn-add-cart-full" disabled>Épuisé</button>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php elseif ($action === 'panier'): ?>
<!-- ═══════════════════════════════════════ PANIER -->
<div class="container" style="padding:2.5rem 1.5rem;max-width:900px">
  <h1 style="font-family:var(--font-heading);font-size:2rem;letter-spacing:.05em;margin-bottom:2rem">Mon panier</h1>

  <?php if (empty($_SESSION['cart'])): ?>
    <div class="empty-state">
      <div class="empty-icon"><?=Theme::icon('cart',18)?></div>
      <p>Votre panier est vide.</p>
      <a href="<?=u('/boutique')?>" class="btn btn-primary">Continuer les achats</a>
    </div>
  <?php else:
    $total = 0;
  ?>
    <div class="cart-items">
      <?php foreach ($_SESSION['cart'] as $key => $item): $total += $item['price'] * $item['qty']; ?>
      <div class="cart-item" id="cart-item-<?= Helpers::e($key) ?>">
        <div class="cart-item-img">
          <?php if ($item['image']): ?>
            <img src="<?=asset(Helpers::e($item['image']))?>" alt="">
          <?php else: ?>
            <div style="background:var(--color-surface);display:flex;align-items:center;justify-content:center;height:100%;font-size:1.5rem"><?=Theme::icon('tag',20)?></div>
          <?php endif; ?>
        </div>
        <div class="cart-item-info">
          <div class="cart-item-name"><?= Helpers::e($item['name']) ?></div>
          <?php if ($item['variant']): ?>
            <div class="cart-item-variant"><?= Helpers::e($item['variant']) ?></div>
          <?php endif; ?>
          <div class="cart-item-price"><?= Helpers::price($item['price']) ?></div>
        </div>
        <div class="cart-item-qty">
          <div class="qty-control sm">
            <button onclick="updateCart(<?= Helpers::js((string)$key) ?>, <?= (int)$item['qty'] - 1 ?>)">−</button>
            <span><?= $item['qty'] ?></span>
            <button onclick="updateCart(<?= Helpers::js((string)$key) ?>, <?= (int)$item['qty'] + 1 ?>)">+</button>
          </div>
        </div>
        <div class="cart-item-subtotal"><?= Helpers::price($item['price'] * $item['qty']) ?></div>
        <button class="cart-remove" onclick="updateCart(<?= Helpers::js((string)$key) ?>, 0)">✕</button>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="cart-summary">
      <div class="cart-total">
        <span>Total</span>
        <strong id="cart-total-val"><?= Helpers::price($total) ?></strong>
      </div>
      <div class="cart-actions">
        <a href="<?=u('/boutique')?>" class="btn btn-ghost">← Continuer</a>
        <a href="<?=u('/boutique/commande')?>" class="btn btn-primary">Commander →</a>
      </div>
    </div>
  <?php endif; ?>
</div>

<?php elseif ($action === 'commande'): ?>
<!-- ═══════════════════════════════════════ CHECKOUT -->
<?php Auth::require('member'); $u = Auth::user(); ?>
<?php if (empty($_SESSION['cart'])): Helpers::redirect(u('/boutique')); endif; ?>
<div class="container" style="padding:2.5rem 1.5rem;max-width:900px">
  <h1 style="font-family:var(--font-heading);font-size:2rem;letter-spacing:.05em;margin-bottom:2rem">Finaliser la commande</h1>

  <?php if (isset($formError)): ?><div class="alert alert-error"><?= Helpers::e($formError) ?></div><?php endif; ?>

  <div class="checkout-grid">
    <div class="checkout-form">
      <form method="post" id="checkout-form">
        <?= Auth::csrfField() ?>
        <div class="card" style="padding:1.5rem;margin-bottom:1.5rem">
          <h3 style="margin-bottom:1rem;font-size:1rem;font-weight:700">Adresse de livraison</h3>
          <div class="form-row">
            <div class="form-group"><label>Prénom</label><input type="text" name="firstname" value="<?= Helpers::e($u['firstname'] ?? '') ?>" required></div>
            <div class="form-group"><label>Nom</label><input type="text" name="lastname" value="<?= Helpers::e($u['lastname'] ?? '') ?>" required></div>
            <div class="form-group" style="grid-column:span 2"><label>Email</label><input type="email" name="email" value="<?= Helpers::e($u['email']) ?>" required></div>
            <div class="form-group" style="grid-column:span 2"><label>Adresse</label><input type="text" name="address" value="<?= Helpers::e($u['address'] ?? '') ?>" required></div>
            <div class="form-group"><label>Ville</label><input type="text" name="city" value="<?= Helpers::e($u['city'] ?? '') ?>" required></div>
            <div class="form-group"><label>Code postal</label><input type="text" name="zip" value="<?= Helpers::e($u['zip'] ?? '') ?>" required></div>
          </div>
        </div>

        <?php $payMethods = Payments::methods(); $pmFirst = array_key_first($payMethods); ?>
        <div class="card" style="padding:1.5rem;margin-bottom:1.5rem">
          <h3 style="margin-bottom:1rem;font-size:1rem;font-weight:700;display:flex;align-items:center;gap:.5rem"><?= Theme::icon('pay', 18) ?> Mode de paiement</h3>
          <div class="cc-pay">
            <?php foreach ($payMethods as $pmKey => $pmLabel): ?>
            <label class="cc-pay-opt">
              <input type="radio" name="payment_method" value="<?= Helpers::e($pmKey) ?>" <?= $pmKey === $pmFirst ? 'checked' : '' ?>>
              <span class="cc-pay-ico"><?= Theme::icon($pmKey === 'offline' ? 'receipt' : 'pay', 20) ?></span>
              <span class="cc-pay-txt"><strong><?= Helpers::e($pmLabel) ?></strong>
                <small><?= $pmKey === 'helloasso' ? 'Plateforme des associations françaises, paiement sécurisé 3-D Secure'
                         : ($pmKey === 'stripe' ? 'Visa, Mastercard, Apple Pay, Google Pay - paiement sécurisé 3-D Secure'
                         : ($pmKey === 'paypal' ? 'Avec votre compte PayPal ou une carte bancaire'
                         : 'Règlement à remettre au club (espèces, chèque ou virement)')) ?></small></span>
            </label>
            <?php endforeach; ?>
          </div>
          <?php if (count(array_filter(array_keys($payMethods), [Payments::class, 'isOnline']))): ?>
          <p class="cc-pay-note"><?= Theme::icon('shield', 15) ?> Vos coordonnées bancaires sont saisies uniquement sur la page sécurisée du prestataire : le site ne les voit jamais.</p>
          <?php endif; ?>
        </div>

        <div style="display:flex;justify-content:flex-end">
          <button type="submit" class="btn btn-primary" style="font-size:1rem;padding:.9rem 2.5rem;display:inline-flex;align-items:center;gap:.5rem">
            <?= Theme::icon('check', 18) ?> Confirmer la commande
          </button>
        </div>
        <style>
          .cc-pay{display:grid;gap:.6rem}
          .cc-pay-opt{display:flex;align-items:center;gap:.85rem;padding:.9rem 1rem;text-transform:none;letter-spacing:normal;font-size:.95rem;font-weight:400;margin:0;border:2px solid var(--color-border,#e2e8f0);border-radius:14px;cursor:pointer;transition:border-color .15s,background .15s}
          .cc-pay-opt:hover{border-color:var(--color-primary,#e3122d)}
          .cc-pay-opt:has(input:checked){border-color:var(--color-primary,#e3122d);background:color-mix(in srgb,var(--color-primary,#e3122d) 7%,transparent)}
          .cc-pay-opt input{accent-color:var(--color-primary,#e3122d);width:18px;height:18px;flex:none}
          .cc-pay-ico{display:grid;place-items:center;width:38px;height:38px;border-radius:10px;background:color-mix(in srgb,var(--color-primary,#e3122d) 12%,transparent);color:var(--color-primary,#e3122d);flex:none}
          .cc-pay-txt{display:flex;flex-direction:column;line-height:1.35}
          .cc-pay-txt strong{font-weight:700}.cc-pay-txt small{color:var(--color-muted,#64748b);font-size:.8rem;text-transform:none;letter-spacing:normal}
          .cc-pay-note{display:flex;gap:.45rem;align-items:center;margin:.9rem 0 0;font-size:.8rem;color:var(--color-muted,#64748b)}
        </style>
      </form>
    </div>

    <!-- Récapitulatif -->
    <div class="checkout-summary card" style="padding:1.5rem;align-self:start;position:sticky;top:80px">
      <h3 style="margin-bottom:1rem;font-size:1rem;font-weight:700">Récapitulatif</h3>
      <?php $total = 0; foreach ($_SESSION['cart'] as $item): $total += $item['price'] * $item['qty']; ?>
        <div style="display:flex;justify-content:space-between;margin-bottom:.5rem;font-size:.875rem">
          <span><?= Helpers::e($item['name']) ?> ×<?= $item['qty'] ?></span>
          <span><?= Helpers::price($item['price'] * $item['qty']) ?></span>
        </div>
      <?php endforeach; ?>
      <div style="border-top:1px solid var(--color-border);margin-top:1rem;padding-top:1rem;display:flex;justify-content:space-between;font-weight:700;font-size:1.05rem">
        <span>Total</span><span><?= Helpers::price($total) ?></span>
      </div>
    </div>
  </div>
</div>

<?php elseif ($action === 'paiement' && $payOrder): ?>
<!-- ═══════════════════════════════════════ RETOUR DE PAIEMENT -->
<?php $pst = $payOrder['status']; $pr = $_GET['r'] ?? ''; $pm = Payments::methods(); ?>
<div class="container" style="padding:4rem 1.5rem;max-width:620px;text-align:center">
  <?php if (in_array($pst, ['paid', 'shipped'], true)): ?>
    <div style="display:inline-grid;place-items:center;width:84px;height:84px;border-radius:50%;background:color-mix(in srgb,var(--color-success,#16a34a) 15%,transparent);color:var(--color-success,#16a34a);margin-bottom:1.25rem"><?= Theme::icon('check', 42) ?></div>
    <h1 style="font-family:var(--font-heading);font-size:2.2rem;letter-spacing:.06em;color:var(--color-success);margin-bottom:.5rem">Paiement confirmé</h1>
    <p style="color:var(--color-muted);margin-bottom:2rem">Merci ! Le paiement de la commande #<?= (int)$payOrder['id'] ?> (<?= Helpers::price((float)$payOrder['total']) ?>) a bien été reçu. Un email de confirmation vous a été envoyé.</p>
  <?php elseif ($pst === 'pending'): ?>
    <div style="display:inline-grid;place-items:center;width:84px;height:84px;border-radius:50%;background:color-mix(in srgb,#f59e0b 15%,transparent);color:#d97706;margin-bottom:1.25rem"><?= Theme::icon($pr === 'ok' ? 'clock' : 'alert', 42) ?></div>
    <h1 style="font-family:var(--font-heading);font-size:2rem;letter-spacing:.06em;margin-bottom:.5rem"><?= $pr === 'ok' ? 'Paiement en cours de confirmation' : ($pr === 'cancel' ? 'Paiement annulé' : 'Paiement non abouti') ?></h1>
    <p style="color:var(--color-muted);margin-bottom:1.5rem"><?= $pr === 'ok'
        ? 'Le prestataire n\'a pas encore confirmé le paiement. Rechargez cette page dans quelques instants : la commande passera automatiquement en « payée ».'
        : 'Votre commande #' . (int)$payOrder['id'] . ' (' . Helpers::price((float)$payOrder['total']) . ') est enregistrée mais n\'est pas encore réglée. Vous pouvez relancer le paiement.' ?></p>
    <?php $onl = array_values(array_filter(array_keys($pm), [Payments::class, 'isOnline'])); if ($onl): ?>
    <form method="post" action="<?= u('/boutique/payer') ?>" style="display:flex;gap:.6rem;justify-content:center;flex-wrap:wrap;margin-bottom:1rem">
      <?= Auth::csrfField() ?><input type="hidden" name="order" value="<?= (int)$payOrder['id'] ?>">
      <?php foreach ($onl as $k): ?>
        <button type="submit" name="payment_method" value="<?= Helpers::e($k) ?>" class="btn <?= $k === $payOrder['payment_method'] ? 'btn-primary' : 'btn-ghost' ?>" style="display:inline-flex;gap:.45rem;align-items:center"><?= Theme::icon('pay', 16) ?> Payer avec <?= Helpers::e($k === 'helloasso' ? 'HelloAsso' : ($k === 'stripe' ? 'Stripe' : 'PayPal')) ?></button>
      <?php endforeach; ?>
    </form>
    <?php endif; ?>
  <?php else: ?>
    <h1 style="font-family:var(--font-heading);font-size:2rem;margin-bottom:.5rem">Commande #<?= (int)$payOrder['id'] ?></h1>
    <p style="color:var(--color-muted);margin-bottom:2rem">Cette commande est <?= $pst === 'refunded' ? 'remboursée' : 'annulée' ?>.</p>
  <?php endif; ?>
  <div style="display:flex;gap:1rem;justify-content:center;flex-wrap:wrap">
    <a href="<?=u('/membre/commandes')?>" class="btn btn-ghost">Voir mes commandes</a>
    <a href="<?=u('/boutique')?>" class="btn btn-ghost">Retour à la boutique</a>
  </div>
</div>

<?php elseif ($action === 'confirmation'): ?>
<!-- ═══════════════════════════════════════ CONFIRMATION -->
<div class="container" style="padding:4rem 1.5rem;max-width:600px;text-align:center">
  <div style="font-size:4rem;margin-bottom:1.5rem"><?=Theme::icon('star',54)?></div>
  <h1 style="font-family:var(--font-heading);font-size:2.5rem;letter-spacing:.08em;color:var(--color-success);margin-bottom:.5rem">Commande confirmée !</h1>
  <p style="color:var(--color-muted);margin-bottom:2rem">
    Merci pour votre commande #<?= (int)($_GET['order'] ?? 0) ?>.<br>
    Un email de confirmation vous a été envoyé.
  </p>
  <div style="display:flex;gap:1rem;justify-content:center;flex-wrap:wrap">
    <a href="<?=u('/membre/commandes')?>" class="btn btn-primary">Voir mes commandes</a>
    <a href="<?=u('/boutique')?>" class="btn btn-ghost">Continuer les achats</a>
  </div>
</div>
<?php endif; ?>

<script>
function addToCart(id, name, btn) {
  btn.disabled = true;
  btn.textContent = '…';
  fetch('<?=u('/boutique/panier')?>', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
    body: `_action=add&product_id=${id}&qty=1&csrf_token=<?= Auth::getCsrfToken() ?>`
  }).then(r => r.json()).then(data => {
    if (data.success) {
      btn.textContent = '✓ Ajouté';
      btn.style.background = 'var(--color-success)';
      setTimeout(() => { btn.textContent = 'Ajouter'; btn.style.background = ''; btn.disabled = false; }, 2000);
      Toast.show('Ajouté au panier !', 'success');
      if (typeof cpAdd === 'function' && data.cart) {
        var mapped = data.cart.map(function(it){ return {key:it.key,name:it.name,price:it.price,qty:it.qty,image:it.image||'',variant:it.variant||''}; });
        cpAdd(mapped);
      }
    } else Toast.show(data.error || 'Erreur', 'error');
  });
}
function addToCartFull(id) {
  const qty = document.getElementById('qty-input')?.value || 1;
  // Vérifier que chaque groupe de variantes a une sélection
  const groups = document.querySelectorAll('.variant-group');
  let missing = [];
  groups.forEach(function(g) {
    if (g.dataset.required !== '1') return;
    var label  = (g.dataset.label || 'Option').trim();
    var type   = g.dataset.type || 'select';
    var selBtn = g.querySelector('.variant-btn.selected');
    var free   = g.querySelector('[data-variant-free]');
    if (type === 'text' || type === 'textarea') {
      if (!free || !free.value.trim()) missing.push(label);
    } else {
      if (!selBtn) missing.push(label);
    }
  });
  if (missing.length > 0) {
    Toast.show('Veuillez choisir : ' + missing.join(', '), 'error');
    missing.forEach(function(m) {
      document.querySelectorAll('.variant-group').forEach(function(g) {
        if (g.querySelector('label') && g.querySelector('label').textContent.trim() === m) {
          g.querySelector('.variant-options').style.outline = '2px solid #ef4444';
          g.querySelector('.variant-options').style.borderRadius = '8px';
          setTimeout(function() { g.querySelector('.variant-options').style.outline = ''; }, 2000);
        }
      });
    });
    return;
  }
  // Collecter toutes les variantes
  var variantParts = [];
  document.querySelectorAll('.variant-group').forEach(function(g) {
    var label = g.dataset.label || '';
    var type  = g.dataset.type  || 'select';
    if (type === 'text' || type === 'textarea') {
      var free = g.querySelector('[data-variant-free]');
      if (free && free.value.trim()) variantParts.push(label + ': ' + free.value.trim());
    } else {
      var selected = [...g.querySelectorAll('.variant-btn.selected')].map(function(b){ return b.textContent.trim(); });
      if (selected.length) variantParts.push(label + ': ' + selected.join(', '));
    }
  });
  var variant = variantParts.join(' | ');
  fetch('<?=u('/boutique/panier')?>', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
    body: `_action=add&product_id=${id}&qty=${qty}&variant=${encodeURIComponent(variant)}&csrf_token=<?= Auth::getCsrfToken() ?>`
  }).then(r => r.json()).then(data => {
    if (data.success) {
      Toast.show('Ajouté au panier !', 'success');
      if (typeof cpAdd === 'function' && data.cart) {
        var mapped = data.cart.map(function(it){ return {key:it.key,name:it.name,price:it.price,qty:it.qty,image:it.image||'',variant:it.variant||''}; });
        cpAdd(mapped);
      }
    } else Toast.show(data.error || 'Erreur', 'error');
  });
}
function changeQty(delta) {
  const input = document.getElementById('qty-input');
  if (input) input.value = Math.max(1, (parseInt(input.value) || 1) + delta);
}
function variantClick(btn, mode) {
  var opts  = btn.closest('.variant-options');
  var group = btn.closest('.variant-group');
  var lbl   = group ? group.querySelector('.variant-selected-val') : null;
  if (mode === 'multi') {
    btn.classList.toggle('selected');
    if (opts) opts.style.outline = '';
    var sel = opts ? [].slice.call(opts.querySelectorAll('.variant-btn.selected')).map(function(b){ return b.textContent.trim(); }) : [];
    if (lbl) lbl.textContent = sel.length ? '\u2014 ' + sel.join(', ') : '';
  } else {
    if (opts) {
      [].forEach.call(opts.querySelectorAll('.variant-btn'), function(b){ b.classList.remove('selected'); });
      opts.style.outline = '';
    }
    btn.classList.add('selected');
    if (lbl) lbl.textContent = '\u2014 ' + btn.textContent.trim();
  }
}
function selectVariant(btn, group) {}
function selectVariantBtn(btn, group) {}
function toggleVariantMulti(btn) {}
function updateCart(key, qty) {
  fetch('<?=u('/boutique/panier')?>', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
    body: `_action=update&key=${encodeURIComponent(key)}&qty=${qty}&csrf_token=<?= Auth::getCsrfToken() ?>`
  }).then(r => r.json()).then(function(){ cpQty ? null : location.reload(); });
}
</script>

<style>
.shop-hero{background:linear-gradient(135deg,var(--color-primary),color-mix(in srgb,var(--color-primary) 70%,#000));padding:3rem 0;color:#fff;margin-bottom:2rem}
.shop-wrap{padding-bottom:4rem}
.shop-filters{display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:2rem}
.filter-btn{padding:.4rem 1rem;border-radius:99px;border:1.5px solid var(--color-border);font-size:.875rem;font-weight:500;color:var(--color-muted);transition:all .2s;text-decoration:none;display:inline-block}
.filter-btn:hover,.filter-btn.active{background:var(--color-primary);color:#fff;border-color:var(--color-primary)}
.products-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:1.25rem}
.product-card{padding:0;overflow:hidden}
.product-image-link{display:block;position:relative;aspect-ratio:1;overflow:hidden;background:var(--color-surface)}
.product-img{width:100%;height:100%;object-fit:cover;transition:transform .3s}
.product-card:hover .product-img{transform:scale(1.04)}
.product-img-placeholder{display:flex;align-items:center;justify-content:center;height:100%;font-size:3rem;color:var(--color-muted)}
.product-img-placeholder.big{height:320px;font-size:5rem;background:var(--color-surface);border-radius:var(--radius-md)}
.product-stock-badge{position:absolute;top:.5rem;right:.5rem;background:#000;color:#fff;font-size:.7rem;font-weight:700;padding:.2rem .5rem;border-radius:4px}
.product-stock-badge.low{background:var(--color-warning)}
.product-body{padding:1rem}
.product-name{font-weight:700;margin-bottom:.2rem;font-size:.95rem}
.product-name a{color:var(--color-text);text-decoration:none}
.product-name a:hover{color:var(--color-primary)}
.product-desc{font-size:.8rem;color:var(--color-muted);margin-bottom:.5rem}
.product-footer{display:flex;align-items:center;justify-content:space-between;margin-top:.75rem}
.product-price{font-size:1.1rem;font-weight:700;color:var(--color-primary)}
.btn-add-cart{background:var(--color-primary);color:#fff;border:none;padding:.4rem .85rem;border-radius:var(--radius-sm);font-size:.8rem;font-weight:600;cursor:pointer;transition:all .2s}
.btn-add-cart:hover:not(:disabled){opacity:.9;transform:translateY(-1px)}
.btn-add-cart:disabled{background:var(--color-border);color:var(--color-muted);cursor:not-allowed}
.out-of-stock{font-size:.8rem;color:var(--color-error);font-weight:600}
/* Produit detail */
.breadcrumb-inline{font-size:.85rem;color:var(--color-muted);margin-bottom:2rem}
.breadcrumb-inline a{color:var(--color-muted);text-decoration:none}
.product-detail{display:grid;grid-template-columns:1fr 1fr;gap:3rem;align-items:start}
.product-gallery .product-main-img{border-radius:var(--radius-md);overflow:hidden;background:var(--color-surface);aspect-ratio:1;margin-bottom:.75rem}
.pmi-img{width:100%;height:100%;object-fit:cover}
.product-thumbnails{display:flex;gap:.5rem;flex-wrap:wrap}
.thumb-img{width:64px;height:64px;border-radius:var(--radius-sm);object-fit:cover;cursor:pointer;border:2px solid transparent;transition:border-color .2s}
.thumb-img:hover{border-color:var(--color-primary)}
.product-detail-name{font-family:var(--font-heading);font-size:2rem;letter-spacing:.05em;margin-bottom:.5rem}
.product-detail-price{font-size:2rem;font-weight:700;color:var(--color-primary);margin-bottom:1rem}
.stock-info{color:var(--color-success);font-size:.875rem;font-weight:600;margin-bottom:1rem}
.product-description{color:var(--color-muted);line-height:1.7;font-size:.9rem;margin:1rem 0}
.product-variants{margin:1.25rem 0}
.variant-group{margin-bottom:.75rem}
.variant-group label{font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--color-muted);display:block;margin-bottom:.4rem}
.variant-options{display:flex;flex-wrap:wrap;gap:.4rem}
.variant-btn{padding:.35rem .85rem;border:1.5px solid var(--color-border);border-radius:var(--radius-sm);background:#fff;cursor:pointer;font-size:.85rem;transition:all .2s;line-height:1.4}
.variant-btn:hover,.variant-btn.selected{border-color:var(--color-primary);color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 8%,transparent)}
.variant-multi-btn.selected{border-color:var(--color-primary);color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 12%,transparent);font-weight:600}
.variant-group{margin-bottom:.875rem}
.variant-group label{display:block;font-size:.85rem;font-weight:600;color:#374151;margin-bottom:.4rem}
.variant-options{display:flex;flex-wrap:wrap;gap:.4rem}
.product-qty-row{display:flex;align-items:center;gap:1rem;margin:1.25rem 0}
.product-qty-row label{font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--color-muted);white-space:nowrap}
.qty-control{display:flex;align-items:center;border:1.5px solid var(--color-border);border-radius:var(--radius-sm);overflow:hidden}
.qty-control button{width:36px;height:36px;background:#fff;border:none;cursor:pointer;font-size:1.1rem;transition:background .2s}
.qty-control button:hover{background:var(--color-surface)}
.qty-control input{width:48px;text-align:center;border:none;border-left:1.5px solid var(--color-border);border-right:1.5px solid var(--color-border);height:36px;font-family:var(--font-body);font-size:.9rem}
.qty-control.sm{transform:scale(.85)}
.btn-add-cart-full{width:100%;justify-content:center;font-size:1rem;padding:.85rem}
/* Panier */
.cart-items{display:flex;flex-direction:column;gap:.75rem;margin-bottom:1.5rem}
.cart-item{display:flex;align-items:center;gap:1rem;background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-sm);padding:.875rem 1rem}
.cart-item-img{width:64px;height:64px;border-radius:var(--radius-sm);overflow:hidden;flex-shrink:0;background:var(--color-surface)}
.cart-item-img img{width:100%;height:100%;object-fit:cover}
.cart-item-info{flex:1;min-width:0}
.cart-item-name{font-weight:600;font-size:.9rem}
.cart-item-variant{font-size:.78rem;color:var(--color-muted)}
.cart-item-price{font-size:.8rem;color:var(--color-muted);margin-top:.15rem}
.cart-item-subtotal{font-weight:700;font-size:1rem;min-width:80px;text-align:right}
.cart-remove{background:none;border:none;cursor:pointer;color:var(--color-muted);font-size:.9rem;padding:.25rem;transition:color .2s}
.cart-remove:hover{color:var(--color-error)}
.cart-summary{background:#fff;border:1px solid var(--color-border);border-radius:var(--radius-md);padding:1.5rem}
.cart-total{display:flex;justify-content:space-between;font-size:1.25rem;margin-bottom:1.25rem}
.cart-actions{display:flex;justify-content:space-between;gap:1rem}
/* Checkout */
.checkout-grid{display:grid;grid-template-columns:1fr 340px;gap:2rem;align-items:start}
.payment-methods{display:flex;flex-direction:column;gap:.75rem}
.payment-method{display:flex;align-items:center;gap:.75rem;padding:.75rem 1rem;border:1.5px solid var(--color-border);border-radius:var(--radius-sm);cursor:pointer;transition:border-color .2s}
.payment-method:has(input:checked){border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 5%,transparent)}
.pm-label{font-weight:500;font-size:.9rem}
.btn-ghost{display:inline-flex;align-items:center;gap:.4rem;padding:.65rem 1.5rem;border-radius:var(--radius-sm);font-weight:600;font-size:.9rem;cursor:pointer;border:1.5px solid var(--color-border);background:#fff;color:var(--color-text);font-family:var(--font-body);transition:all .2s;text-decoration:none}
.btn-ghost:hover{border-color:var(--color-primary);color:var(--color-primary)}
@media(max-width:900px){.product-detail,.checkout-grid{grid-template-columns:1fr}.checkout-summary{position:static!important}}
@media(max-width:600px){.cart-item-subtotal,.cart-item-qty{display:none}}
</style>

<?php
$content = ob_get_clean();
include CC_ROOT . '/templates/layout.php';
