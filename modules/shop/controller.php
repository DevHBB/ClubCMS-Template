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
    $qty   = max(1, min(99, (int)($_POST['qty'] ?? 1)));
    $product = Database::one("SELECT * FROM cc_shop_products WHERE id = ? AND published = 1", [$pid]);
    if (!$product) Helpers::json(['error' => 'Produit introuvable'], 404);
    // Options vérifiées contre la fiche produit (+ supplément éventuel, ex. « XXL +3 »)
    $chk = Shop::checkVariant($product, Helpers::sanitize($_POST['variant'] ?? ''));
    if (isset($chk['error'])) Helpers::json(['error' => $chk['error']], 400);
    $variant = $chk[0];
    $key   = $pid . '_' . $variant;
    $inCart = 0;
    foreach ($_SESSION['cart'] as $ci) if ((int)$ci['product_id'] === $pid) $inCart += (int)$ci['qty'];
    // Stock de chaque pièce choisie (ex. haut en M + pantalon en 38)
    $smap = Shop::stockMap($product);
    foreach (Shop::picks($product, $variant) as $pl => $pv) {
        $inSize = 0;
        foreach ($_SESSION['cart'] as $ci) if ((int)$ci['product_id'] === $pid && (Shop::picks($product, (string)$ci['variant'])[$pl] ?? null) === $pv) $inSize += (int)$ci['qty'];
        $left = $smap[$pl][$pv];
        if ($left < $inSize + $qty) Helpers::json(['error' => $left > $inSize ? ucfirst(Shop::pickName($smap, $pl, $pv)) . ', il n\'en reste que ' . ($left - $inSize) . ' de plus.' : ucfirst(trim(Shop::pickName($smap, $pl, $pv), '()')) . ' : épuisé'], 400);
    }
    if ((int)$product['stock'] !== -1 && (int)$product['stock'] < $inCart + $qty) {
        Helpers::json(['error' => (int)$product['stock'] > $inCart ? 'Il n\'en reste que ' . ((int)$product['stock'] - $inCart) . ' de plus.' : 'Stock insuffisant'], 400);
    }

    if (isset($_SESSION['cart'][$key])) {
        $_SESSION['cart'][$key]['qty'] = min(99, (int)$_SESSION['cart'][$key]['qty'] + $qty);
    } else {
        $_SESSION['cart'][$key] = [
            'product_id' => $pid,
            'name'       => $product['name'],
            'price'      => round((float)$product['price'] + $chk[1], 2),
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
    elseif (isset($_SESSION['cart'][$key])) {
        $pid = (int)$_SESSION['cart'][$key]['product_id'];
        $st  = (int)Database::scalar("SELECT stock FROM cc_shop_products WHERE id=?", [$pid]);
        $others = 0;
        foreach ($_SESSION['cart'] as $k => $ci) if ($k !== $key && (int)$ci['product_id'] === $pid) $others += (int)$ci['qty'];
        if ($st !== -1 && $qty + $others > $st) Helpers::json(['error' => 'Il n\'en reste que ' . max(0, $st - $others) . '.'], 400);
        $pp = Database::one("SELECT variants, size_stock FROM cc_shop_products WHERE id=?", [$pid]) ?: [];
        $smap = Shop::stockMap($pp);
        foreach (Shop::picks($pp, (string)$_SESSION['cart'][$key]['variant']) as $pl => $pv) {
            $os = 0;
            foreach ($_SESSION['cart'] as $k => $ci) if ($k !== $key && (int)$ci['product_id'] === $pid && (Shop::picks($pp, (string)$ci['variant'])[$pl] ?? null) === $pv) $os += (int)$ci['qty'];
            if ($qty + $os > $smap[$pl][$pv]) Helpers::json(['error' => ucfirst(Shop::pickName($smap, $pl, $pv)) . ', il n\'en reste que ' . max(0, $smap[$pl][$pv] - $os) . '.'], 400);
        }
        $_SESSION['cart'][$key]['qty'] = min($qty, 99);
    }
    Helpers::json(['success' => true]);
}

// Code promo (bouton « Appliquer » / « Retirer » de la page commande)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'commande' && (isset($_POST['promo_apply']) || isset($_POST['promo_remove']))) {
    Auth::require('member');
    if (!Auth::verifyCsrf()) Helpers::json(['error' => 'CSRF'], 403);
    $keep = array_intersect_key($_POST, array_flip(['firstname','lastname','email','phone','address','city','zip','note','delivery','payment_method']));
    if (isset($_POST['promo_remove'])) { unset($_SESSION['shop_promo']); $_SESSION['shop_form'] = ['post' => $keep]; }
    else {
        // Anti-devinette : 10 essais de codes faux maximum par quart d'heure
        if (Security::tooManyAttempts('promo_try', 'u' . Auth::id(), 10, 15)) $pr = ['error' => 'Trop d\'essais de codes. Réessayez dans un quart d\'heure.'];
        else { $pr = Shop::promo((string)($_POST['promo_code'] ?? ''), Shop::cart()['subtotal']); if (isset($pr['error'])) Security::recordAttempt('promo_try', 'u' . Auth::id()); }
        if (isset($pr['error'])) $_SESSION['shop_form'] = ['error' => $pr['error'], 'post' => $keep];
        else { $_SESSION['shop_promo'] = $pr['code']; $_SESSION['shop_form'] = ['post' => $keep, 'ok' => 'Code ' . $pr['code'] . ' appliqué.']; }
    }
    Helpers::redirect(u('/boutique/commande'));
}

// Checkout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'commande') {
    Auth::require('member');
    if (!Auth::verifyCsrf()) Helpers::json(['error' => 'CSRF'], 403);
    if (empty($_SESSION['cart'])) Helpers::redirect(u('/boutique/panier'));

    // Panier relu en base : prix à jour, articles encore en vente, stock suffisant
    $sc = Shop::cart();
    if ($sc['errors']) {
        $_SESSION['shop_msg'] = implode(' ', $sc['errors']);
        Helpers::redirect(u('/boutique/panier'));
    }
    $cart = $sc['lines'];
    $_SESSION['cart'] = $cart;
    $user   = Auth::user();

    // Livraison : retrait au club ou envoi (selon les réglages des articles)
    $modes    = Shop::deliveryModes($sc['products']);
    $delivery = in_array($_POST['delivery'] ?? '', $modes, true) ? $_POST['delivery'] : $modes[0];
    $shipFee  = $delivery === 'shipping' ? Shop::shippingFee($sc['products'], $sc['subtotal']) : 0.0;
    // Code promo revérifié au moment de commander
    $promo = null;
    if (!empty($_SESSION['shop_promo'])) {
        $pr = Shop::promo($_SESSION['shop_promo'], $sc['subtotal']);
        if (isset($pr['error'])) {
            unset($_SESSION['shop_promo']);
            $_SESSION['shop_form'] = ['error' => $pr['error']];
            Helpers::redirect(u('/boutique/commande'));
        }
        $promo = $pr;
    }
    $discount = $promo ? $promo['discount'] : 0.0;
    $total    = round(max(0, $sc['subtotal'] - $discount) + $shipFee, 2);

    $address = [
        'firstname' => mb_substr(Helpers::sanitize($_POST['firstname'] ?? ''), 0, 80),
        'lastname'  => mb_substr(Helpers::sanitize($_POST['lastname'] ?? ''), 0, 80),
        'address'   => $delivery === 'shipping' ? mb_substr(Helpers::sanitize($_POST['address'] ?? ''), 0, 200) : '',
        'city'      => $delivery === 'shipping' ? mb_substr(Helpers::sanitize($_POST['city'] ?? ''), 0, 100) : '',
        'zip'       => $delivery === 'shipping' ? mb_substr(Helpers::sanitize($_POST['zip'] ?? ''), 0, 12) : '',
        'country'   => mb_substr(Helpers::sanitize($_POST['country'] ?? 'France'), 0, 60) ?: 'France',
        'email'     => filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: $user['email'],
        'phone'     => mb_substr(preg_replace('/[^0-9+ .()-]/', '', (string)($_POST['phone'] ?? '')), 0, 25),
        'delivery'  => $delivery,
        'shipping_fee' => $shipFee,
        'pickup'    => $delivery === 'pickup' ? Shop::pickupText($sc['products']) : '',
        'promo'     => $promo['code'] ?? '',
        'discount'  => $discount,
    ];
    $note = mb_substr(Helpers::sanitize($_POST['note'] ?? ''), 0, 1000);

    $formError = null;
    if ($address['firstname'] === '' || $address['lastname'] === '') $formError = 'Indiquez votre prénom et votre nom.';
    elseif ($delivery === 'shipping' && ($address['address'] === '' || $address['city'] === '' || $address['zip'] === '')) $formError = 'Indiquez l\'adresse complète pour l\'envoi.';
    elseif (Shop::needsSizeConfirm($sc['products']) && empty($_POST['size_ok'])) $formError = 'Merci de confirmer que vous avez vérifié votre taille.';
    elseif (empty($_POST['accept_cgv'])) $formError = 'Merci d\'accepter les conditions générales de vente.';
    if ($formError) {
        $_SESSION['shop_form'] = ['error' => $formError, 'post' => array_intersect_key($_POST, array_flip(['firstname','lastname','email','phone','address','city','zip','note','delivery','payment_method']))];
        Helpers::redirect(u('/boutique/commande'));
    }

    // Moyens de paiement réellement proposés (un autre choix envoyé à la main est ignoré)
    $allowedMethods = array_keys(Payments::methods());
    $method = in_array($_POST['payment_method'] ?? '', $allowedMethods, true) ? $_POST['payment_method'] : $allowedMethods[0];
    if ($total <= 0) $method = 'offline';

    $items = array_values($cart);
    $orderId = Database::insert(
        "INSERT INTO cc_shop_orders (user_id, status, payment_method, total, items, shipping_address, notes, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
        // Toujours « en attente » : le paiement n'est jamais considéré comme reçu sur la seule parole du navigateur.
        // Le club passe la commande en « payée » dans Admin > Boutique (les tickets de tombola sont alors attribués).
        [Auth::id(), 'pending', $method, $total,
         json_encode($items, JSON_UNESCAPED_UNICODE), json_encode($address, JSON_UNESCAPED_UNICODE), $note !== '' ? $note : null]
    );

    if ($promo) Database::run("UPDATE cc_shop_promos SET used = used + 1 WHERE code=?", [$promo['code']]);
    unset($_SESSION['shop_promo']);

    // Décrémente le stock (et celui de la taille si elle est suivie)
    foreach ($cart as $item) {
        Shop::takeStock((int)$item['product_id'], (int)$item['qty']);
        Shop::moveStocks((int)$item['product_id'], (string)$item['variant'], -(int)$item['qty']); // une unité de chaque pièce choisie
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
        $offInfo = trim((string)Config::get('shop_offline_info', ''));
        $invoiceNote = $method === 'offline'
            ? "<p style='background:#fff7ed;border-left:4px solid #f97316;padding:.875rem;border-radius:6px;color:#9a3412;margin:1rem 0'><strong>Paiement par virement / sur place :</strong> votre commande sera traitée dès réception du règlement." . ($offInfo !== '' ? '<br>' . nl2br(htmlspecialchars($offInfo)) : '') . "</p>"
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
<p style='color:#374151'><strong>" . ($delivery === 'pickup' ? 'Retrait :</strong> ' . htmlspecialchars($address['pickup']) : 'Envoi à :</strong> ' . htmlspecialchars($address['address'] . ', ' . $address['zip'] . ' ' . $address['city'])) . "</p>
<table style='width:100%;border-collapse:collapse;margin:1rem 0;font-size:.9rem'>
  <thead><tr style='background:#f8fafc'><th style='padding:.5rem .75rem;text-align:left'>Article</th><th style='padding:.5rem .75rem;text-align:center'>Qté</th><th style='padding:.5rem .75rem;text-align:right'>Prix</th></tr></thead>
  <tbody>{$itemsHtml}</tbody>
  <tfoot>" . ($discount > 0 ? "<tr><td colspan='2' style='padding:.4rem .75rem'>Code " . htmlspecialchars($promo['code']) . "</td><td style='padding:.4rem .75rem;text-align:right'>-" . Helpers::price($discount) . "</td></tr>" : '') . ($shipFee > 0 ? "<tr><td colspan='2' style='padding:.4rem .75rem'>Frais d'envoi</td><td style='padding:.4rem .75rem;text-align:right'>" . Helpers::price($shipFee) . "</td></tr>" : '') . "<tr style='font-weight:700'><td colspan='2' style='padding:.6rem .75rem;border-top:2px solid #e2e8f0'>Total</td><td style='padding:.6rem .75rem;border-top:2px solid #e2e8f0;text-align:right'>" . Helpers::price($total) . "</td></tr></tfoot>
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
            . '<p>' . ($delivery === 'pickup' ? 'Retrait au club' : 'Envoi postal') . ($note !== '' ? ' - Message : « ' . Notify::e($note) . ' »' : '') . '</p>'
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
  // L'administrateur voit aussi les articles pas encore publiés (brouillons)
  $shopAdmin = Auth::check() && (Auth::isSuperAdmin() || (class_exists('Perm') && Perm::can('shop')));
  $pubSql    = $shopAdmin ? '1=1' : 'published = 1';
  $activeCat  = (int)($_GET['cat'] ?? 0);
  ?>
  <?php if ($categories): ?>
  <div class="shop-filters">
    <a href="<?=u('/boutique')?>" class="filter-btn <?= !$activeCat ? 'active' : '' ?>">
      Tout voir
    </a>
    <?php foreach ($categories as $c):
      $nbC = (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_products WHERE $pubSql AND category_id=?",[$c['id']]);
      if ($nbC === 0) continue;
      $isActive = $activeCat === (int)$c['id'];
    ?>
      <a href="<?=u('/boutique?cat='.$c['id'])?>"
         class="filter-btn <?= $isActive ? 'active' : '' ?>"
         style="<?= $isActive ? 'background:'.Helpers::e($c['color']??'var(--color-primary)').';border-color:'.Helpers::e($c['color']??'var(--color-primary)').'!important' : '' ?>">
        <?= Shop::catIcon($c['icon'] ?? '', 14) ?> <?= Helpers::e($c['name']) ?>
        <span style="opacity:.7;font-size:.8em">(<?=$nbC?>)</span>
      </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <!-- Produits -->
  <?php
  $where  = $activeCat ? "AND category_id = $activeCat" : '';
  $total  = (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_products WHERE $pubSql $where");
  $drafts = $shopAdmin ? (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_products WHERE published = 0") : 0;
  $pager  = Helpers::paginate($total, 12);
  $products = Database::all(
      "SELECT * FROM cc_shop_products WHERE $pubSql $where ORDER BY id DESC LIMIT ? OFFSET ?",
      [$pager['perPage'], $pager['offset']]
  );
  ?>
  <?php if ($drafts): ?><div class="shop-draft-note"><?= Theme::icon('eye', 15) ?> Les articles marqués « Brouillon » ne sont visibles que par vous (administrateur).</div><?php endif; ?>
  <?php
    // Bandeau d'infos utiles (selon les réglages de la boutique)
    $gMode = Config::get('delivery_global_mode', 'both');
    $online = array_filter(array_keys(Payments::methods()), fn($m) => $m !== 'offline');
    $perks = [];
    $perks[] = ['box', $gMode === 'shipping' ? 'Envoi postal' : ($gMode === 'pickup' ? 'Retrait au club' : 'Retrait au club ou envoi'), $gMode !== 'shipping' ? Shop::pickupText([]) : 'Livré chez vous'];
    $perks[] = ['lock', $online ? 'Paiement sécurisé' : 'Paiement au club', $online ? 'En ligne' . (isset(Payments::methods()['offline']) ? ' ou au club' : '') : 'Espèces, chèque ou virement'];
    $perks[] = ['heart', 'Soutenez le club', trim((string)Config::get('shop_policy_note', '')) ?: 'Chaque achat aide le club'];
    // « À la une » : le dernier article, en grand, sur la première page sans filtre
    $hero = (!$activeCat && $pager['page'] === 1 && $products) ? $products[0] : null;
    $rest = $hero ? array_slice($products, 1) : $products;
  ?>
  <?php if ($hero):
    $hImgs = json_decode($hero['images'] ?? '[]', true) ?: [];
    $hUrl  = u('/boutique/produit/' . Helpers::e($hero['slug']));
    $hChips = Shop::sizeChips($hero); if (Shop::soldOut($hero)) $hero['stock'] = 0;
  ?>
  <a class="shop-feat" href="<?= $hUrl ?>">
    <div class="shop-feat-img">
      <?php if ($hImgs): ?><img src="<?= asset(Helpers::e($hImgs[0])) ?>" alt="<?= Helpers::e($hero['name']) ?>"><?php else: ?><div class="product-img-placeholder"><?= Theme::icon('tag', 28) ?></div><?php endif; ?>
      <?php if (empty($hero['published'])): ?><span class="product-stock-badge draft">Brouillon</span><?php endif; ?>
    </div>
    <div class="shop-feat-body">
      <span class="shop-feat-kicker"><?= !empty($hero['preorder_note']) ? 'Précommande' : 'À la une' ?></span>
      <h2><?= Helpers::e($hero['name']) ?></h2>
      <?php if ($hero['description']): ?><p><?= Helpers::e(Helpers::excerpt(Shop::plain((string)$hero['description']), 220)) ?></p><?php endif; ?>
      <?php if ($hChips): ?><div class="shop-chips"><?php foreach ($hChips as $ch): ?><span class="<?= $ch['out'] ? 'out' : '' ?>"><?= Helpers::e($ch['t']) ?></span><?php endforeach; ?></div><?php endif; ?>
      <div class="shop-feat-foot">
        <span class="shop-feat-price"><?= Helpers::price((float)$hero['price']) ?></span>
        <span class="shop-feat-cta"><?= (int)$hero['stock'] === 0 ? 'Épuisé' : ($hChips ? 'Choisir ma taille' : 'Voir l\'article') ?> <?= Theme::icon('arrow', 16) ?></span>
      </div>
    </div>
  </a>
  <?php endif; ?>

  <div class="shop-perks">
    <?php foreach ($perks as [$ic, $t, $sub]): ?>
    <div><span><?= Theme::icon($ic, 18) ?></span><p><b><?= Helpers::e($t) ?></b><small><?= Helpers::e($sub) ?></small></p></div>
    <?php endforeach; ?>
  </div>

  <?php if ($rest): ?><?php if ($hero): ?><h2 class="shop-h2">Tous les articles</h2><?php endif; ?>
  <div class="products-grid">
    <?php foreach ($rest as $p):
      $images = json_decode($p['images'] ?? '[]', true);
      $img    = $images[0] ?? null;
      $chips  = Shop::sizeChips($p);
      $pUrl   = u('/boutique/produit/'.Helpers::e($p['slug']));
      if (Shop::soldOut($p)) $p['stock'] = 0; // une pièce manquante = article épuisé
    ?>
    <div class="product-card card">
      <a href="<?= $pUrl ?>" class="product-image-link">
        <?php if ($img): ?>
          <img src="<?=asset(Helpers::e($img))?>" alt="<?= Helpers::e($p['name']) ?>" class="product-img" loading="lazy">
        <?php else: ?>
          <div class="product-img-placeholder"><?=Theme::icon('tag',18)?></div>
        <?php endif; ?>
        <?php if (empty($p['published'])): ?>
          <span class="product-stock-badge draft">Brouillon</span>
        <?php elseif ($p['stock'] === 0): ?>
          <span class="product-stock-badge">Épuisé</span>
        <?php elseif (!empty($p['preorder_note'])): ?>
          <span class="product-stock-badge pre">Précommande</span>
        <?php elseif ($p['stock'] !== -1 && $p['stock'] <= 5): ?>
          <span class="product-stock-badge low">Plus que <?= $p['stock'] ?></span>
        <?php endif; ?>
      </a>
      <div class="product-body">
        <h3 class="product-name"><a href="<?= $pUrl ?>"><?= Helpers::e($p['name']) ?></a></h3>
        <?php if ($chips): ?><div class="shop-chips sm"><?php foreach ($chips as $ch): ?><span class="<?= $ch['out'] ? 'out' : '' ?>"><?= Helpers::e($ch['t']) ?></span><?php endforeach; ?></div>
        <?php elseif ($p['description']): ?>
          <p class="product-desc"><?= Helpers::e(Helpers::excerpt(Shop::plain((string)$p['description']), 70)) ?></p>
        <?php endif; ?>
        <div class="product-footer">
          <span class="product-price"><?= Helpers::price((float)$p['price']) ?></span>
          <?php if ($p['stock'] !== 0 && json_decode($p['variants'] ?? '[]', true)): ?>
            <a class="btn-add-cart" href="<?= $pUrl ?>" style="text-decoration:none">Choisir</a>
          <?php elseif ($p['stock'] !== 0): ?>
            <button class="btn-add-cart"
              onclick="addToCart(<?= (int)$p['id'] ?>, <?= Helpers::js($p['name']) ?>, this)"
              data-id="<?= $p['id'] ?>">
              Ajouter
            </button>
          <?php else: ?>
            <span class="out-of-stock">Épuisé</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (empty($products)): ?>
    <div class="empty-state">
      <div class="empty-icon"><?=Theme::icon('cart',18)?></div>
      <p>Aucun produit disponible pour le moment.</p>
    </div>
  <?php endif; ?>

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
$shopAdmin = Auth::check() && (Auth::isSuperAdmin() || (class_exists('Perm') && Perm::can('shop')));
$p = Database::one("SELECT * FROM cc_shop_products WHERE slug = ?" . ($shopAdmin ? '' : ' AND published = 1'), [$param]);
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
    <div class="product-gallery" id="pg">
      <?php $nImg = count($images); ?>
      <div class="product-main-img pg-stage">
        <?php if ($images): ?>
          <!-- Photos : glisser au doigt / au pavé tactile, flèches, clic = plein écran -->
          <div class="pg-track" id="pg-track" tabindex="0" aria-label="Photos du produit">
            <?php foreach ($images as $i => $img): ?>
              <button type="button" class="pg-slide" data-i="<?= $i ?>" aria-label="Agrandir la photo <?= $i + 1 ?>">
                <img src="<?=asset(Helpers::e($img))?>" alt="<?= Helpers::e($p['name']) ?><?= $nImg > 1 ? ' - photo ' . ($i + 1) : '' ?>" class="pmi-img" <?= $i ? 'loading="lazy"' : 'id="main-product-img"' ?> draggable="false">
              </button>
            <?php endforeach; ?>
          </div>
          <?php if ($nImg > 1): ?>
            <button type="button" class="pg-nav prev" aria-label="Photo précédente"><?= Theme::icon('left', 22) ?></button>
            <button type="button" class="pg-nav next" aria-label="Photo suivante"><?= Theme::icon('right', 22) ?></button>
            <span class="pg-count"><b id="pg-cur">1</b> / <?= $nImg ?></span>
          <?php endif; ?>
        <?php else: ?>
          <div class="product-img-placeholder big"><?=Theme::icon('tag',18)?></div>
        <?php endif; ?>
      </div>
      <?php if ($nImg > 1): ?>
      <div class="product-thumbnails">
        <?php foreach ($images as $i => $img): ?>
          <button type="button" class="pg-thumb<?= $i ? '' : ' on' ?>" data-i="<?= $i ?>" aria-label="Photo <?= $i + 1 ?>"><img src="<?=asset(Helpers::e($img))?>" alt="" class="thumb-img" loading="lazy"></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($images): ?>
    <div class="pg-lb" id="pg-lb" hidden>
      <button type="button" class="pg-lb-x" aria-label="Fermer"><?= Theme::icon('close', 24) ?></button>
      <div class="pg-lb-track">
        <?php foreach ($images as $img): ?><div class="pg-lb-slide"><img src="<?=asset(Helpers::e($img))?>" alt="" loading="lazy" draggable="false"></div><?php endforeach; ?>
      </div>
      <?php if ($nImg > 1): ?>
      <button type="button" class="pg-nav prev" aria-label="Photo précédente"><?= Theme::icon('left', 26) ?></button>
      <button type="button" class="pg-nav next" aria-label="Photo suivante"><?= Theme::icon('right', 26) ?></button>
      <span class="pg-count"><b class="pg-lb-cur">1</b> / <?= $nImg ?></span>
      <?php endif; ?>
    </div>
    <script>
    (function(){
      var pg = document.getElementById('pg'), tr = document.getElementById('pg-track'), lb = document.getElementById('pg-lb');
      if (!pg || !tr) return;
      var ltr = lb.querySelector('.pg-lb-track'), thumbs = pg.querySelectorAll('.pg-thumb'), n = tr.children.length;
      function idx(t){ return Math.round(t.scrollLeft / Math.max(1, t.clientWidth)); }
      function go(t, i){ i = (i + n) % n; t.scrollTo({left: i * t.clientWidth, behavior: 'smooth'}); }
      function sync(){
        var i = idx(tr), c = document.getElementById('pg-cur'); if (c) c.textContent = i + 1;
        thumbs.forEach(function(b, k){ b.classList.toggle('on', k === i); });
        var ac = pg.querySelector('.pg-thumb.on'); if (ac) ac.scrollIntoView({block: 'nearest', inline: 'nearest'});
      }
      var tm; tr.addEventListener('scroll', function(){ clearTimeout(tm); tm = setTimeout(sync, 60); }, {passive: true});
      pg.querySelector('.pg-stage').addEventListener('click', function(e){
        var b = e.target.closest('.pg-nav'); if (b) { go(tr, idx(tr) + (b.classList.contains('next') ? 1 : -1)); return; }
        var s = e.target.closest('.pg-slide'); if (s && !moved) openLb(+s.dataset.i);
      });
      thumbs.forEach(function(b){ b.addEventListener('click', function(){ go(tr, +b.dataset.i); }); });
      tr.addEventListener('keydown', function(e){ if (e.key === 'ArrowRight') go(tr, idx(tr) + 1); if (e.key === 'ArrowLeft') go(tr, idx(tr) - 1); });
      // Glisser à la souris (ordinateur)
      var down = false, sx = 0, sl = 0, moved = false;
      tr.addEventListener('pointerdown', function(e){ if (e.pointerType !== 'mouse' || n < 2) return; down = true; moved = false; sx = e.clientX; sl = tr.scrollLeft; tr.classList.add('drag'); });
      window.addEventListener('pointermove', function(e){ if (!down) return; var d = e.clientX - sx; if (Math.abs(d) > 5) moved = true; tr.scrollLeft = sl - d; });
      window.addEventListener('pointerup', function(e){ if (!down) return; down = false; tr.classList.remove('drag'); var d = e.clientX - sx;
        go(tr, Math.abs(d) > tr.clientWidth / 6 ? Math.round(sl / tr.clientWidth) + (d < 0 ? 1 : -1) : Math.round(sl / tr.clientWidth));
        setTimeout(function(){ moved = false; }, 0); });
      // Plein écran
      function lbSync(){ var c = lb.querySelector('.pg-lb-cur'); if (c) c.textContent = idx(ltr) + 1; }
      ltr.addEventListener('scroll', function(){ clearTimeout(tm); tm = setTimeout(lbSync, 60); }, {passive: true});
      function openLb(i){ lb.hidden = false; document.body.style.overflow = 'hidden'; ltr.scrollLeft = i * ltr.clientWidth; lbSync(); lb.querySelector('.pg-lb-x').focus(); }
      function closeLb(){ go(tr, idx(ltr)); lb.hidden = true; document.body.style.overflow = ''; }
      lb.addEventListener('click', function(e){
        var b = e.target.closest('.pg-nav'); if (b) { go(ltr, idx(ltr) + (b.classList.contains('next') ? 1 : -1)); return; }
        if (e.target.closest('.pg-lb-x') || e.target.classList.contains('pg-lb-slide')) closeLb();
      });
      document.addEventListener('keydown', function(e){ if (lb.hidden) return;
        if (e.key === 'Escape') closeLb(); if (e.key === 'ArrowRight') go(ltr, idx(ltr) + 1); if (e.key === 'ArrowLeft') go(ltr, idx(ltr) - 1); });
    })();
    </script>
    <?php endif; ?>

    <!-- Infos -->
    <div class="product-detail-info">
      <h1 class="product-detail-name"><?= Helpers::e($p['name']) ?></h1>
      <div class="product-detail-price" id="pd-price" data-base="<?= (float)$p['price'] ?>"><?= Helpers::price((float)$p['price']) ?></div>

      <?php if ($p['stock'] === 0): ?>
        <div class="alert alert-warning">Rupture de stock</div>
      <?php elseif ($p['stock'] !== -1): ?>
        <p class="stock-info"><?= $p['stock'] ?> en stock</p>
      <?php endif; ?>

      <?php if ($p['description']): ?>
        <div class="product-description"><?= Shop::rich((string)$p['description']) ?></div>
      <?php endif; ?>

      <?php if (!empty($p['preorder_note'])): ?>
        <div class="pd-preorder"><?= Theme::icon('calendar', 16) ?> <span><strong>Précommande</strong> - <?= Helpers::e($p['preorder_note']) ?></span></div>
      <?php endif; ?>

      <?php
        // Guide du produit (texte et/ou image), sinon guide général si le produit a des tailles
        $own = trim((string)($p['size_guide'] ?? '')) !== '' || !empty($p['size_guide_img']);
        $pieceGuides = false; foreach ($variants as $vg0) if (Shop::groupGuide($vg0)) $pieceGuides = true;
        $useGlobal = $variants && !$pieceGuides;
        $sizeGuide = $own ? trim((string)($p['size_guide'] ?? '')) : ($useGlobal ? trim((string)Config::get('shop_size_guide', '')) : '');
        $sizeImg   = $own ? (string)($p['size_guide_img'] ?? '') : ($useGlobal ? (string)Config::get('shop_size_guide_img', '') : '');
      ?>
      <?php if ($sizeGuide !== '' || $sizeImg !== ''): ?>
        <details class="pd-guide"><summary><?= Theme::icon('info', 15) ?> Guide des tailles</summary><div>
          <?php if ($sizeImg !== ''): ?><a href="<?= asset(Helpers::e($sizeImg)) ?>" target="_blank" rel="noopener" class="pd-guide-img"><img src="<?= asset(Helpers::e($sizeImg)) ?>" alt="Guide des tailles" loading="lazy"><small>Agrandir</small></a><?php endif; ?>
          <?php if ($sizeGuide !== ''): ?><div><?= nl2br(Helpers::e($sizeGuide)) ?></div><?php endif; ?>
        </div></details>
      <?php endif; ?>

      <?php if ($variants): ?>
      <div class="product-variants" id="product-variants">
        <?php $pStock = Shop::stockMap($p);
        foreach ($variants as $vi => $variantGroup):
          $vtype    = $variantGroup['type'] ?? 'select';
          $label    = $variantGroup['label'] ?? 'Option';
          $required = !empty($variantGroup['required']) || isset($pStock[$label]); // pièce suivie en stock = obligatoire
          $gGuide   = in_array($vtype, ['select', 'multi'], true) ? Shop::groupGuide($variantGroup) : null;
        ?>
        <div class="variant-group" data-label="<?=Helpers::e($label)?>" data-type="<?=$vtype?>" data-required="<?=$required?'1':'0'?>">
          <label style="font-weight:600;font-size:.875rem;display:flex;align-items:center;gap:.35rem;margin-bottom:.4rem">
            <?= Helpers::e($label) ?>
            <?php if($required): ?><span style="color:#ef4444;font-size:.75rem">*</span><?php endif; ?>
            <span class="variant-selected-val" style="color:var(--color-primary);font-weight:400;font-size:.82rem;margin-left:.2rem"></span>
          </label>
          <?php if ($gGuide): // guide propre à cette pièce ?>
          <details class="pd-guide pd-guide-sm"><summary><?= Theme::icon('info', 14) ?> Guide des tailles : <?= Helpers::e(mb_strtolower($label)) ?></summary><div>
            <?php if ($gGuide['img'] !== ''): ?><a href="<?= asset(Helpers::e($gGuide['img'])) ?>" target="_blank" rel="noopener" class="pd-guide-img"><img src="<?= asset(Helpers::e($gGuide['img'])) ?>" alt="Guide des tailles <?= Helpers::e($label) ?>" loading="lazy"><small>Agrandir</small></a><?php endif; ?>
            <?php if ($gGuide['text'] !== ''): ?><div><?= nl2br(Helpers::e($gGuide['text'])) ?></div><?php endif; ?>
          </div></details>
          <?php endif; ?>

          <?php if($vtype === 'select'): ?>
          <div class="variant-options" data-mode="single">
            <?php $pieceTotal = isset($pStock[$label][Shop::TOTAL]) ? (int)$pStock[$label][Shop::TOTAL] : null; ?>
            <?php foreach ($variantGroup['options'] as $opt): $left = Shop::optLeft($pStock, $label, (string)$opt); $out = $left !== null && $left <= 0; $few = $pieceTotal === null && $left !== null && $left > 0 && $left <= 3; ?>
            <button type="button" class="variant-btn<?= $out ? ' is-out' : '' ?>" <?= $out ? 'disabled aria-label="' . Helpers::e($opt) . ' épuisé"' : '' ?>
              onclick="variantClick(this,'single')" data-v="<?= Helpers::e($opt) ?>"><?= Helpers::e($opt) ?><?php if ($few): ?><small class="vb-few"><?= $left ?> restant<?= $left > 1 ? 's' : '' ?></small><?php endif; ?></button>
            <?php endforeach; ?>
            <?php if ($pieceTotal !== null && $pieceTotal > 0 && $pieceTotal <= 3): ?><small class="vb-piece-few">Plus que <?= $pieceTotal ?> en stock</small><?php endif; ?>
          </div>

          <?php elseif($vtype === 'multi'): ?>
          <div class="variant-options" data-mode="multi">
            <?php foreach ($variantGroup['options'] as $opt): ?>
            <button type="button" class="variant-btn"
              onclick="variantClick(this,'multi')" data-v="<?= Helpers::e($opt) ?>"><?= Helpers::e($opt) ?></button>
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

      <?php
        // Une pièce dont toutes les options sont épuisées rend l'article entier indisponible
        $pieceOut = '';
        $pm1 = Shop::stockMap($p);
        foreach ($variants ?: [] as $vg1) if (($vg1['type'] ?? 'select') === 'select' && Shop::pieceOut($pm1, $vg1)) $pieceOut = (string)$vg1['label'];
      ?>
      <?php if (empty($p['published'])): ?>
        <button class="btn btn-primary btn-add-cart-full" disabled>Brouillon : pas encore en vente</button>
        <p class="pd-policy">Cet article n'est visible que par vous. Publiez-le dans Admin &gt; Boutique pour le mettre en vente.</p>
      <?php elseif ($p['stock'] === 0 || $pieceOut !== ''): ?>
        <button class="btn btn-primary btn-add-cart-full" disabled>Épuisé</button>
        <?php if ($pieceOut !== '' && $p['stock'] !== 0): ?><p class="pd-policy"><?= Helpers::e($pieceOut) ?> : plus en stock, l'article ne peut pas être vendu incomplet.</p><?php endif; ?>
      <?php else: ?>
      <button class="btn btn-primary btn-add-cart-full" id="add-to-cart-btn"
              onclick="addToCartFull(<?= (int)$p['id'] ?>)">
        Ajouter au panier
      </button>
      <?php endif; ?>
      <?php $pDel = $p['delivery_mode'] ?? 'both'; $gDel = Config::get('delivery_global_mode', 'both'); ?>
      <p class="product-delivery"><?= Theme::icon('box', 15) ?>
        <?php if ($pDel === 'pickup' || $gDel === 'pickup'): ?>Retrait au club : <?= Helpers::e(Shop::pickupText([$p])) ?>
        <?php elseif ($pDel === 'shipping' || $gDel === 'shipping'): ?>Envoi postal
        <?php else: ?>Retrait au club ou envoi postal<?php endif; ?></p>
      <?php if (trim((string)Config::get('shop_policy_note', '')) !== ''): ?><p class="pd-policy"><?= Helpers::e(Config::get('shop_policy_note')) ?></p><?php endif; ?>
    </div>
  </div>
</div>

<?php elseif ($action === 'panier'): ?>
<!-- ═══════════════════════════════════════ PANIER -->
<div class="container" style="padding:2.5rem 1.5rem;max-width:900px">
  <h1 style="font-family:var(--font-heading);font-size:2rem;letter-spacing:.05em;margin-bottom:2rem">Mon panier</h1>
  <?php if (!empty($_SESSION['shop_msg'])): ?><div class="alert alert-error" style="margin-bottom:1.25rem"><?= Helpers::e($_SESSION['shop_msg']) ?></div><?php unset($_SESSION['shop_msg']); endif; ?>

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
          <?php $pre = Database::scalar("SELECT preorder_note FROM cc_shop_products WHERE id=?", [(int)$item['product_id']]); if ($pre): ?>
            <div class="cart-item-variant">Précommande - <?= Helpers::e($pre) ?></div>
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
<?php
$sc = Shop::cart();
if ($sc['errors']) { $_SESSION['shop_msg'] = implode(' ', $sc['errors']); Helpers::redirect(u('/boutique/panier')); }
$ff = $_SESSION['shop_form'] ?? []; unset($_SESSION['shop_form']);
$formError = $ff['error'] ?? null; $fp = $ff['post'] ?? []; $formOk = $ff['ok'] ?? null;
$promo = null;
if (!empty($_SESSION['shop_promo'])) { $promo = Shop::promo($_SESSION['shop_promo'], $sc['subtotal']); if (isset($promo['error'])) { $formError = $formError ?: $promo['error']; unset($_SESSION['shop_promo']); $promo = null; } }
$hasPromos = (bool)Database::scalar("SELECT COUNT(*) FROM cc_shop_promos WHERE active=1");
$fv = fn($k, $d = '') => Helpers::e((string)($fp[$k] ?? $d));
$modes   = Shop::deliveryModes($sc['products']);
$delSel  = in_array($fp['delivery'] ?? '', $modes, true) ? $fp['delivery'] : $modes[0];
$fee     = Shop::shippingFee($sc['products'], $sc['subtotal']);
$freeAb  = (float)Config::get('delivery_free_above', '0');
?>
<div class="container" style="padding:2.5rem 1.5rem;max-width:900px">
  <h1 style="font-family:var(--font-heading);font-size:2rem;letter-spacing:.05em;margin-bottom:2rem">Finaliser la commande</h1>

  <?php if ($formError): ?><div class="alert alert-error" style="margin-bottom:1.25rem"><?= Helpers::e($formError) ?></div><?php endif; ?>
  <?php if ($formOk): ?><div class="alert alert-success" style="margin-bottom:1.25rem"><?= Helpers::e($formOk) ?></div><?php endif; ?>

  <div class="checkout-grid">
    <div class="checkout-form">
      <form method="post" id="checkout-form">
        <?= Auth::csrfField() ?>
        <div class="card" style="padding:1.5rem;margin-bottom:1.5rem">
          <h3 style="margin-bottom:1rem;font-size:1rem;font-weight:700;display:flex;align-items:center;gap:.5rem"><?= Theme::icon('box', 18) ?> Réception</h3>
          <div class="cc-pay">
            <?php if (in_array('pickup', $modes, true)): ?>
            <label class="cc-pay-opt">
              <input type="radio" name="delivery" value="pickup" <?= $delSel === 'pickup' ? 'checked' : '' ?>>
              <span class="cc-pay-ico"><?= Theme::icon('flag', 20) ?></span>
              <span class="cc-pay-txt"><strong>Retrait au club - gratuit</strong><small><?= Helpers::e(Shop::pickupText($sc['products'])) ?></small></span>
            </label>
            <?php endif; ?>
            <?php if (in_array('shipping', $modes, true)): ?>
            <label class="cc-pay-opt">
              <input type="radio" name="delivery" value="shipping" <?= $delSel === 'shipping' ? 'checked' : '' ?>>
              <span class="cc-pay-ico"><?= Theme::icon('box', 20) ?></span>
              <span class="cc-pay-txt"><strong>Envoi postal - <?= $fee > 0 ? Helpers::price($fee) : 'offert' ?></strong>
                <small><?= $fee > 0 && $freeAb > 0 ? 'Offert dès ' . Helpers::price($freeAb) . ' d\'achat' : 'Envoyé à l\'adresse ci-dessous' ?></small></span>
            </label>
            <?php endif; ?>
          </div>
        </div>

        <div class="card" style="padding:1.5rem;margin-bottom:1.5rem">
          <h3 style="margin-bottom:1rem;font-size:1rem;font-weight:700">Vos coordonnées</h3>
          <div class="form-row">
            <div class="form-group"><label>Prénom</label><input type="text" name="firstname" value="<?= $fv('firstname', $u['firstname'] ?? '') ?>" required maxlength="80" autocomplete="given-name"></div>
            <div class="form-group"><label>Nom</label><input type="text" name="lastname" value="<?= $fv('lastname', $u['lastname'] ?? '') ?>" required maxlength="80" autocomplete="family-name"></div>
            <div class="form-group"><label>Email</label><input type="email" name="email" value="<?= $fv('email', $u['email'] ?? '') ?>" required autocomplete="email"></div>
            <div class="form-group"><label>Téléphone <small style="font-weight:400;text-transform:none">(conseillé)</small></label><input type="tel" name="phone" value="<?= $fv('phone', $u['phone'] ?? '') ?>" maxlength="25" autocomplete="tel"></div>
          </div>
          <div class="form-row" id="ship-fields">
            <div class="form-group" style="grid-column:1/-1"><label>Adresse</label><input type="text" name="address" value="<?= $fv('address', $u['address'] ?? '') ?>" maxlength="200" autocomplete="street-address"></div>
            <div class="form-group"><label>Code postal</label><input type="text" name="zip" value="<?= $fv('zip', $u['zip'] ?? '') ?>" maxlength="12" autocomplete="postal-code"></div>
            <div class="form-group"><label>Ville</label><input type="text" name="city" value="<?= $fv('city', $u['city'] ?? '') ?>" maxlength="100" autocomplete="address-level2"></div>
          </div>
          <div class="form-group" style="margin-top:.5rem"><label>Un message pour le club ? <small style="font-weight:400;text-transform:none">(facultatif)</small></label>
            <textarea name="note" rows="2" maxlength="1000" placeholder="Ex : je passe le récupérer samedi au roulage"><?= $fv('note') ?></textarea></div>
        </div>

        <?php $payMethods = Payments::methods(); $pmFirst = array_key_first($payMethods); ?>
        <div class="card" style="padding:1.5rem;margin-bottom:1.5rem">
          <h3 style="margin-bottom:1rem;font-size:1rem;font-weight:700;display:flex;align-items:center;gap:.5rem"><?= Theme::icon('pay', 18) ?> Mode de paiement</h3>
          <div class="cc-pay">
            <?php foreach ($payMethods as $pmKey => $pmLabel): ?>
            <label class="cc-pay-opt">
              <input type="radio" name="payment_method" value="<?= Helpers::e($pmKey) ?>" <?= $pmKey === (isset($payMethods[$fp['payment_method'] ?? '']) ? $fp['payment_method'] : $pmFirst) ? 'checked' : '' ?>>
              <span class="cc-pay-ico"><?= Theme::icon($pmKey === 'offline' ? 'receipt' : 'pay', 20) ?></span>
              <span class="cc-pay-txt"><strong><?= Helpers::e($pmLabel) ?></strong>
                <small><?= $pmKey === 'helloasso' ? 'Plateforme des associations françaises, paiement sécurisé 3-D Secure'
                         : ($pmKey === 'stripe' ? 'Visa, Mastercard, Apple Pay, Google Pay - paiement sécurisé 3-D Secure'
                         : ($pmKey === 'paypal' ? 'Avec votre compte PayPal ou une carte bancaire'
                         : (trim((string)Config::get('shop_offline_info', '')) ?: 'Règlement à remettre au club (espèces, chèque ou virement)'))) ?></small></span>
            </label>
            <?php endforeach; ?>
          </div>
          <?php if (count(array_filter(array_keys($payMethods), [Payments::class, 'isOnline']))): ?>
          <p class="cc-pay-note"><?= Theme::icon('shield', 15) ?> Vos coordonnées bancaires sont saisies uniquement sur la page sécurisée du prestataire : le site ne les voit jamais.</p>
          <?php endif; ?>
        </div>

        <?php if (Shop::needsSizeConfirm($sc['products'])): ?>
        <label class="cc-cgv">
          <input type="checkbox" name="size_ok" value="1" required>
          <span>J'ai vérifié ma taille avec le guide des tailles. Je sais qu'aucun échange de taille n'est possible.</span>
        </label>
        <?php endif; ?>
        <label class="cc-cgv">
          <input type="checkbox" name="accept_cgv" value="1" required>
          <span>J'ai lu et j'accepte les <a href="<?= u('/cgv') ?>" target="_blank" rel="noopener">conditions générales de vente</a>.</span>
        </label>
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
          .co-promo{border-top:1px solid var(--color-border);margin-top:.75rem;padding-top:.75rem}
          .co-promo-row{display:flex;gap:.5rem;margin-top:.3rem}
          .co-promo-row input{flex:1;min-width:0;text-transform:uppercase}
          .co-promo-rm{background:none;border:0;padding:0;margin-top:.3rem;color:var(--color-muted);font-size:.78rem;text-decoration:underline;cursor:pointer}
          .cc-cgv{display:flex;gap:.6rem;align-items:flex-start;margin:0 0 1.25rem;font-size:.9rem;text-transform:none;letter-spacing:normal;font-weight:400;cursor:pointer}
          .cc-cgv input{width:18px;height:18px;flex:none;margin-top:.1rem;accent-color:var(--color-primary,#e3122d)}
          .cc-cgv a{color:var(--color-primary,#e3122d);font-weight:600}
          #ship-fields[hidden]{display:none}
          .cc-pay-note{display:flex;gap:.45rem;align-items:center;margin:.9rem 0 0;font-size:.8rem;color:var(--color-muted,#64748b)}
        </style>
      </form>
    </div>

    <!-- Récapitulatif -->
    <div class="checkout-summary card" style="padding:1.5rem;align-self:start;position:sticky;top:80px">
      <h3 style="margin-bottom:1rem;font-size:1rem;font-weight:700">Récapitulatif</h3>
      <?php foreach ($sc['lines'] as $item): ?>
        <div style="display:flex;justify-content:space-between;gap:.75rem;margin-bottom:.5rem;font-size:.875rem">
          <span><?= Helpers::e($item['name']) ?> ×<?= (int)$item['qty'] ?><?php if ($item['variant']): ?><br><small style="color:var(--color-muted)"><?= Helpers::e($item['variant']) ?></small><?php endif; ?></span>
          <span style="white-space:nowrap"><?= Helpers::price($item['price'] * $item['qty']) ?></span>
        </div>
      <?php endforeach; ?>
      <?php if ($hasPromos || $promo): ?>
      <div class="co-promo">
        <?php if ($promo): ?>
          <div style="display:flex;justify-content:space-between;font-size:.875rem;color:var(--color-success,#16a34a);font-weight:600"><span>Code <?= Helpers::e($promo['code']) ?> (<?= Helpers::e($promo['label']) ?>)</span><span>-<?= Helpers::price($promo['discount']) ?></span></div>
          <button type="submit" form="checkout-form" name="promo_remove" value="1" formnovalidate class="co-promo-rm">Retirer le code</button>
        <?php else: ?>
          <label for="promo_code" style="font-size:.78rem">Code promo</label>
          <div class="co-promo-row"><input type="text" id="promo_code" name="promo_code" form="checkout-form" maxlength="40" autocomplete="off" placeholder="Votre code">
          <button type="submit" form="checkout-form" name="promo_apply" value="1" formnovalidate class="btn btn-ghost btn-sm">Appliquer</button></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div id="sum-ship" style="display:<?= $delSel === 'shipping' ? 'flex' : 'none' ?>;justify-content:space-between;font-size:.875rem;color:var(--color-muted);margin-top:.5rem">
        <span>Envoi</span><span><?= $fee > 0 ? Helpers::price($fee) : 'offert' ?></span>
      </div>
      <div style="border-top:1px solid var(--color-border);margin-top:1rem;padding-top:1rem;display:flex;justify-content:space-between;font-weight:700;font-size:1.05rem">
        <span>Total</span><?php $sub = max(0, $sc['subtotal'] - ($promo['discount'] ?? 0)); ?><span id="sum-total" data-sub="<?= $sub ?>" data-fee="<?= $fee ?>"><?= Helpers::price($sub + ($delSel === 'shipping' ? $fee : 0)) ?></span>
      </div>
      <script>
      (function(){
        var f = document.getElementById('checkout-form'); if (!f) return;
        function sync(){
          var r = f.querySelector('input[name=delivery]:checked'), ship = r && r.value === 'shipping';
          var box = document.getElementById('ship-fields'); box.hidden = !ship;
          box.querySelectorAll('input').forEach(function(i){ i.required = ship; });
          document.getElementById('sum-ship').style.display = ship ? 'flex' : 'none';
          var t = document.getElementById('sum-total');
          var v = parseFloat(t.dataset.sub) + (ship ? parseFloat(t.dataset.fee) : 0);
          t.textContent = v.toFixed(2).replace('.', ',') + '\u00a0€';
        }
        f.addEventListener('change', function(e){ if (e.target.name === 'delivery') sync(); });
        sync();
      })();
      </script>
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
      var selected = [...g.querySelectorAll('.variant-btn.selected')].map(function(b){ return b.dataset.v || b.textContent.trim(); });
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
function pdPrice() {
  var el = document.getElementById('pd-price'); if (!el) return;
  var tot = parseFloat(el.dataset.base) || 0;
  document.querySelectorAll('.variant-btn.selected').forEach(function(b){
    var m = (b.dataset.v || '').match(/\+\s*(\d+(?:[.,]\d{1,2})?)\s*(?:€|eur|euros?)?\s*$/i);
    if (m) tot += parseFloat(m[1].replace(',', '.'));
  });
  el.textContent = tot.toFixed(2).replace('.', ',') + '\u00a0€';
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
    if (lbl) lbl.textContent = '\u2014 ' + (btn.dataset.v || btn.textContent.trim());
  }
  pdPrice();
}
function selectVariant(btn, group) {}
function selectVariantBtn(btn, group) {}
function toggleVariantMulti(btn) {}
function updateCart(key, qty) {
  fetch('<?=u('/boutique/panier')?>', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
    body: `_action=update&key=${encodeURIComponent(key)}&qty=${qty}&csrf_token=<?= Auth::getCsrfToken() ?>`
  }).then(r => r.json()).then(function(d){
    if (d && d.error) { Toast.show(d.error, 'error'); return; }
    location.reload();
  });
}
</script>

<style>
.shop-hero{background:linear-gradient(135deg,var(--color-primary),color-mix(in srgb,var(--color-primary) 70%,#000));padding:3rem 0;color:#fff;margin-bottom:2rem}
.shop-wrap{padding-bottom:4rem}
.shop-filters{display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:2rem}
.filter-btn{padding:.4rem 1rem;border-radius:99px;border:1.5px solid var(--color-border);font-size:.875rem;font-weight:500;color:var(--color-muted);transition:all .2s;text-decoration:none;display:inline-block}
.filter-btn:hover,.filter-btn.active{background:var(--color-primary);color:#fff;border-color:var(--color-primary)}
.products-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:1.4rem}
.product-card{padding:0;overflow:hidden;border-radius:18px;border:1px solid var(--color-border);transition:transform .25s,box-shadow .25s;display:flex;flex-direction:column}
.product-card:hover{transform:translateY(-4px);box-shadow:0 18px 40px -18px rgba(15,23,42,.35)}
.product-card .product-body{display:flex;flex-direction:column;flex:1}.product-card .product-footer{margin-top:auto;padding-top:.75rem}
.product-image-link{display:block;position:relative;aspect-ratio:4/5;overflow:hidden;background:var(--color-surface)}
.product-stock-badge.pre{background:var(--color-primary)}
/* Vitrine */
.shop-feat{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,1fr);gap:0;border-radius:24px;overflow:hidden;background:#0f172a;color:#fff;text-decoration:none;margin-bottom:1.5rem;box-shadow:0 30px 60px -30px rgba(15,23,42,.6);transition:transform .3s}
.shop-feat:hover{transform:translateY(-3px)}
.shop-feat-img{position:relative;min-height:340px;background:#1e293b;overflow:hidden}
.shop-feat-img img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;transition:transform .6s}
.shop-feat:hover .shop-feat-img img{transform:scale(1.04)}
.shop-feat-body{padding:clamp(1.5rem,4vw,3rem);display:flex;flex-direction:column;justify-content:center;gap:.9rem;background:radial-gradient(circle at 100% 0,color-mix(in srgb,var(--color-primary) 35%,transparent),transparent 60%)}
.shop-feat-kicker{align-self:flex-start;font-size:.72rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase;background:var(--color-primary);padding:.3rem .75rem;border-radius:99px}
.shop-feat h2{font-family:var(--font-heading);font-size:clamp(2rem,4.5vw,3.4rem);line-height:.95;letter-spacing:.02em;margin:0;text-transform:uppercase}
.shop-feat p{color:rgba(255,255,255,.75);line-height:1.6;margin:0;font-size:.95rem}
.shop-feat-foot{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-top:.5rem}
.shop-feat-price{font-size:2rem;font-weight:800}
.shop-feat-cta{display:inline-flex;align-items:center;gap:.5rem;background:#fff;color:#0f172a;font-weight:800;padding:.8rem 1.3rem;border-radius:99px}
.shop-chips{display:flex;flex-wrap:wrap;gap:.35rem}
.shop-chips span{min-width:2.2rem;text-align:center;padding:.3rem .55rem;border-radius:8px;border:1.5px solid rgba(255,255,255,.35);font-size:.8rem;font-weight:700}
.shop-chips span.out{opacity:.4;text-decoration:line-through}
.shop-chips.sm{margin:.2rem 0 .1rem}.shop-chips.sm span{border-color:var(--color-border);color:var(--color-muted);font-size:.72rem;padding:.15rem .45rem;min-width:1.8rem}
.shop-perks{display:grid;grid-template-columns:repeat(3,1fr);gap:.75rem;margin-bottom:2.25rem}
.shop-perks>div{display:flex;gap:.75rem;align-items:center;background:var(--color-surface,#fff);border:1px solid var(--color-border);border-radius:14px;padding:.85rem 1rem}
.shop-perks>div>span{width:40px;height:40px;border-radius:12px;display:grid;place-items:center;flex:none;background:color-mix(in srgb,var(--color-primary) 12%,transparent);color:var(--color-primary)}
.shop-perks p{margin:0;display:flex;flex-direction:column;min-width:0}.shop-perks b{font-size:.9rem}.shop-perks small{color:var(--color-muted);font-size:.78rem;overflow-wrap:anywhere}
.shop-h2{font-family:var(--font-heading);font-size:1.6rem;letter-spacing:.04em;text-transform:uppercase;margin:0 0 1rem}
@media(max-width:760px){.shop-feat{grid-template-columns:1fr}.shop-feat-img{min-height:0;aspect-ratio:1}.shop-feat-price{font-size:1.6rem}
  .shop-perks{gap:.5rem}.shop-perks>div{flex-direction:column;text-align:center;padding:.7rem .4rem;gap:.4rem}.shop-perks>div>span{width:34px;height:34px}
  .shop-perks b{font-size:.74rem;line-height:1.25}.shop-perks small{display:none}
  .products-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:.75rem}.product-card .product-body{padding:.75rem}
  .product-name{font-size:.85rem}.product-price{font-size:.95rem}.product-footer{flex-wrap:wrap;gap:.4rem}.btn-add-cart{padding:.35rem .65rem;font-size:.75rem}
  .shop-chips.sm span{min-width:1.5rem;font-size:.66rem;padding:.1rem .3rem}}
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
.product-thumbnails{display:flex;gap:.5rem;overflow-x:auto;scrollbar-width:none;padding-bottom:2px}
.product-thumbnails::-webkit-scrollbar{display:none}
.pg-thumb{flex:none;padding:0;border:2px solid transparent;border-radius:var(--radius-sm);background:none;cursor:pointer;opacity:.6;transition:opacity .2s,border-color .2s;line-height:0}
.pg-thumb:hover{opacity:1}.pg-thumb.on{border-color:var(--color-primary);opacity:1}
.thumb-img{width:64px;height:64px;border-radius:calc(var(--radius-sm) - 2px);object-fit:cover}
.pg-stage{position:relative}
.pg-track{display:flex;width:100%;height:100%;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;overscroll-behavior-x:contain;outline:none}
.pg-track::-webkit-scrollbar{display:none}.pg-track.drag{scroll-snap-type:none;cursor:grabbing}
.pg-slide{flex:0 0 100%;height:100%;scroll-snap-align:center;padding:0;border:0;background:none;cursor:zoom-in}
.pg-slide img{user-select:none;-webkit-user-drag:none}
.pg-nav{position:absolute;top:50%;transform:translateY(-50%);width:42px;height:42px;border-radius:50%;border:0;background:rgba(255,255,255,.92);color:#0f172a;display:grid;place-items:center;cursor:pointer;box-shadow:0 4px 14px rgba(0,0,0,.18);transition:transform .15s;z-index:2}
.pg-nav:hover{transform:translateY(-50%) scale(1.07)}.pg-nav.prev{left:.6rem}.pg-nav.next{right:.6rem}
.pg-count{position:absolute;bottom:.6rem;right:.6rem;background:rgba(15,23,42,.72);color:#fff;font-size:.75rem;border-radius:99px;padding:.2rem .6rem;z-index:2}
.pg-lb{position:fixed;inset:0;z-index:2000;background:rgba(5,8,15,.95)}
.pg-lb[hidden]{display:none}
.pg-lb-track{display:flex;height:100%;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none}
.pg-lb-track::-webkit-scrollbar{display:none}
.pg-lb-slide{flex:0 0 100%;height:100%;display:grid;place-items:center;scroll-snap-align:center;padding:3.5rem 1rem}
.pg-lb-slide img{max-width:100%;max-height:100%;object-fit:contain;user-select:none}
.pg-lb .pg-nav{background:rgba(255,255,255,.14);color:#fff;width:50px;height:50px}.pg-lb .pg-nav.prev{left:1rem}.pg-lb .pg-nav.next{right:1rem}
.pg-lb-x{position:absolute;top:.8rem;right:.8rem;z-index:3;width:46px;height:46px;border-radius:50%;border:0;background:rgba(255,255,255,.14);color:#fff;display:grid;place-items:center;cursor:pointer}
.pg-lb .pg-count{bottom:1.2rem;right:50%;transform:translateX(50%)}
@media(hover:none){.pg-stage .pg-nav{width:36px;height:36px;opacity:.85}}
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
.variant-btn.is-out{opacity:.4;text-decoration:line-through;cursor:not-allowed}
.vb-few{display:block;font-size:.65rem;font-weight:500;opacity:.75;line-height:1.1}
.pd-preorder{display:flex;gap:.5rem;align-items:flex-start;background:color-mix(in srgb,var(--color-primary) 8%,transparent);border-radius:10px;padding:.7rem .9rem;margin:1rem 0;font-size:.88rem}
.pd-guide{margin:1rem 0;border:1px solid var(--color-border);border-radius:10px}
.pd-guide summary{cursor:pointer;padding:.65rem .9rem;font-weight:600;font-size:.88rem;display:flex;gap:.4rem;align-items:center;list-style:none}
.pd-guide summary::-webkit-details-marker{display:none}
.pd-guide>div{padding:0 .9rem .8rem;font-size:.86rem;line-height:1.6;color:var(--color-muted)}
.vb-piece-few{display:block;width:100%;margin-top:.35rem;font-size:.75rem;font-weight:600;color:#b45309}
.pd-guide-sm{margin:.1rem 0 .55rem;border-radius:8px}.pd-guide-sm summary{padding:.45rem .7rem;font-size:.8rem;font-weight:600;color:var(--color-primary)}
.pd-guide-img{display:block;margin-bottom:.6rem;text-decoration:none}
.pd-guide-img img{display:block;max-width:100%;height:auto;border-radius:8px;border:1px solid var(--color-border)}
.pd-guide-img small{display:block;text-align:right;color:var(--color-primary);font-weight:600;margin-top:.2rem}
.product-stock-badge.draft{background:#0f172a;color:#fff}
.shop-draft-note{display:flex;gap:.4rem;align-items:center;font-size:.85rem;background:#f1f5f9;border-radius:10px;padding:.6rem .9rem;margin-bottom:1rem;color:#334155}
.pd-policy{margin-top:.5rem;font-size:.8rem;color:var(--color-muted)}
.product-delivery{display:flex;align-items:center;gap:.4rem;margin-top:.85rem;font-size:.85rem;color:var(--color-muted)}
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
