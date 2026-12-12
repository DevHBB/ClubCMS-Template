<?php defined('CC_ROOT') || exit; // accès direct interdit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) { adminFlash('error','CSRF'); Helpers::redirect(u('/admin/shop')); }

// Sauvegarde produit
// Suppression article
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_product'])) {
    $pid = (int)($_POST['product_id'] ?? 0);
    if ($pid) {
        Database::run("DELETE FROM cc_shop_products WHERE id=?", [$pid]);
        adminFlash('success', 'Article supprimé.');
    }
    Helpers::redirect(u('/admin/shop'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_product'])) {
    $id = (int)($_POST['product_id'] ?? 0);
    $data = [
        'name'        => Helpers::sanitize($_POST['name'] ?? ''),
        'description' => Helpers::sanitize($_POST['description'] ?? ''),
        'price'       => (float)($_POST['price'] ?? 0),
        'stock'       => isset($_POST['unlimited']) ? -1 : (int)($_POST['stock'] ?? 0),
        'published'   => (int)($_POST['published'] ?? 0),
        'category_id' => (int)($_POST['category_id'] ?? 0) ?: null,
        // Options livraison
        'delivery_mode'   => in_array($_POST['delivery_mode']??'both',['shipping','pickup','both']) ? $_POST['delivery_mode'] : 'both',
        'shipping_price'  => (float)($_POST['shipping_price'] ?? 0),
        'pickup_info'     => Helpers::sanitize($_POST['pickup_info'] ?? ''),
    ];
    // Variants (label + type + options + required)
    $variantGroups = [];
    foreach ($_POST['variant_label'] ?? [] as $i => $label) {
        $label = trim(Helpers::sanitize($label));
        if (!$label) continue;
        $type     = in_array($_POST['variant_type'][$i] ?? '', ['select','multi','text','textarea'])
                    ? $_POST['variant_type'][$i] : 'select';
        $required = !empty($_POST['variant_required'][$i]) ? true : false;
        $opts     = [];
        if (!in_array($type, ['text','textarea'])) {
            $opts = array_values(array_filter(array_map('trim',
                explode(',', $_POST['variant_options'][$i] ?? ''))));
        }
        $variantGroups[] = [
            'label'    => $label,
            'type'     => $type,
            'options'  => $opts,
            'required' => $required,
        ];
    }
    $data['variants'] = !empty($variantGroups) ? json_encode($variantGroups, JSON_UNESCAPED_UNICODE) : null;

    // Images upload
    $existing = $id ? (json_decode(Database::scalar("SELECT images FROM cc_shop_products WHERE id=?",[$id]) ?? '[]', true) ?? []) : [];
    if (!empty($_FILES['images']['tmp_name'])) {
        foreach ($_FILES['images']['tmp_name'] as $i => $tmp) {
            if ($tmp) {
                $file = ['name'=>$_FILES['images']['name'][$i],'type'=>$_FILES['images']['type'][$i],'tmp_name'=>$tmp,'error'=>$_FILES['images']['error'][$i],'size'=>$_FILES['images']['size'][$i]];
                $up = Helpers::uploadImage($file, CC_ROOT.'/assets/uploads/shop', 10);
                if ($up['success']) $existing[] = 'assets/uploads/shop/'.$up['filename'];
            }
        }
    }
    $data['images'] = json_encode($existing);

    if ($id) {
        $sets = implode(',',array_map(fn($k)=>"`$k`=?",array_keys($data)));
        Database::run("UPDATE cc_shop_products SET $sets WHERE id=?",[...array_values($data),$id]);
    } else {
        $data['slug'] = Helpers::uniqueSlug($data['name'],'cc_shop_products');
        $cols = implode(',',array_map(fn($k)=>"`$k`",array_keys($data)));
        $vals = implode(',',array_fill(0,count($data),'?'));
        Database::insert("INSERT INTO cc_shop_products ($cols,created_at) VALUES ($vals,NOW())",array_values($data));
    }
    adminFlash('success','Produit sauvegardé.');
    Helpers::redirect(u('/admin/shop'));
}

// Sauvegarde catégorie
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_category'])) {
    $cid   = (int)($_POST['cat_id'] ?? 0);
    $name  = Helpers::sanitize($_POST['cat_name'] ?? '');
    $desc  = Helpers::sanitize($_POST['cat_desc'] ?? '');
    $color = preg_match('/^#[0-9a-f]{6}$/i', $_POST['cat_color']??'') ? $_POST['cat_color'] : '#6366f1';
    $icon  = Helpers::sanitize($_POST['cat_icon'] ?? '');
    $order = (int)($_POST['cat_order'] ?? 0);
    if ($name) {
        if ($cid) {
            Database::run("UPDATE cc_shop_categories SET name=?,description=?,color=?,icon=?,`order`=? WHERE id=?",
                [$name,$desc,$color,$icon,$order,$cid]);
        } else {
            Database::insert("INSERT INTO cc_shop_categories (name,description,color,icon,`order`) VALUES (?,?,?,?,?)",
                [$name,$desc,$color,$icon,$order]);
        }
        adminFlash('success','Catégorie sauvegardée.');
    }
    Helpers::redirect(u('/admin/shop?tab=categories'));
}

// Suppression catégorie
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_category'])) {
    $cid = (int)($_POST['cat_id'] ?? 0);
    if ($cid) {
        Database::run("UPDATE cc_shop_products SET category_id=NULL WHERE category_id=?",[$cid]);
        Database::run("DELETE FROM cc_shop_categories WHERE id=?",[$cid]);
        adminFlash('success','Catégorie supprimée.');
    }
    Helpers::redirect(u('/admin/shop?tab=categories'));
}

// Paramètres livraison globaux
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_delivery_settings'])) {
    Config::set('delivery_global_mode', $_POST['global_delivery_mode'] ?? 'both', 'shop');
    Config::set('delivery_global_shipping_price', (float)($_POST['global_shipping_price'] ?? 0), 'shop');
    Config::set('delivery_pickup_address', Helpers::sanitize($_POST['pickup_address'] ?? ''), 'shop');
    Config::set('delivery_free_above', (float)($_POST['free_above'] ?? 0), 'shop');
    adminFlash('success','Paramètres de livraison sauvegardés.');
    Helpers::redirect(u('/admin/shop'));
}

// Statut commande
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_order_status'])) {
    $oid = (int)($_POST['order_id'] ?? 0);
    $s   = in_array($_POST['new_status'],['pending','paid','shipped','cancelled','refunded']) ? $_POST['new_status'] : null;
    if ($oid && $s) {
        $prevS = (string)Database::scalar("SELECT status FROM cc_shop_orders WHERE id=?", [$oid]);
        Database::run("UPDATE cc_shop_orders SET status=? WHERE id=?",[$s,$oid]);
        if ($s === 'paid') Helpers::tombolaFromOrder($oid);
        if ($prevS !== $s && class_exists('Community')) Community::orderStatus($oid, $s);
    }
    adminFlash('success','Commande mise à jour.');
    Helpers::redirect(u('/admin/shop?tab=orders'));
}

// Vérifier un paiement en ligne auprès du prestataire
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_payment'])) {
    $oid = (int)($_POST['order_id'] ?? 0);
    $ok = $oid && Payments::verify($oid);
    adminFlash($ok ? 'success' : 'warning', $ok ? "Paiement confirmé : commande #$oid passée en « payée »." : "Le prestataire n'a pas (encore) confirmé le paiement de la commande #$oid.");
    Helpers::redirect(u('/admin/shop?tab=orders'));
}

// ── Annuler et rembourser ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['refund_order']) && Auth::verifyCsrf()) {
    $oid   = (int)($_POST['order_id'] ?? 0);
    $order = $oid ? Database::one("SELECT o.*, u.firstname, u.lastname, u.email AS user_email FROM cc_shop_orders o LEFT JOIN cc_users u ON o.user_id=u.id WHERE o.id=?", [$oid]) : null;

    if (!$order) { adminFlash('error','Commande introuvable.'); Helpers::redirect(u('/admin/shop?tab=orders')); }
    if (in_array($order['status'], ['cancelled','refunded'])) { adminFlash('error','Commande déjà annulée/remboursée.'); Helpers::redirect(u('/admin/shop?tab=orders')); }

    $addr       = json_decode($order['shipping_address']??'{}', true) ?? [];
    $clientEmail= $order['user_email'] ?? $addr['email'] ?? '';
    $clientName = trim(($order['firstname'] ?? $addr['firstname'] ?? '') . ' ' . ($order['lastname'] ?? $addr['lastname'] ?? ''));
    $items      = json_decode($order['items']??'[]', true) ?? [];
    $total      = number_format((float)$order['total'], 2, ',', ' ');
    $method     = $order['payment_method'] ?? '';
    $paymentId  = $order['payment_id'] ?? '';

    $refundResult = ['status'=>'manual', 'message'=>''];

    // ── Tentative de remboursement PayPal ─────────────────────
    if ($method === 'paypal' && $paymentId) {
        $ppClient = Config::get('paypal_client','');
        $ppSecret = Config::get('paypal_secret','');
        $ppMode   = Config::get('paypal_mode','sandbox');
        $ppBase   = $ppMode === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';

        if ($ppClient && $ppSecret) {
            try {
                // 1. Obtenir un token d'accès
                $ch = curl_init("$ppBase/v1/oauth2/token");
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_USERPWD        => "$ppClient:$ppSecret",
                    CURLOPT_POSTFIELDS     => 'grant_type=client_credentials',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_HTTPHEADER     => ['Accept: application/json','Accept-Language: fr_FR'],
                ]);
                $tokenResp = json_decode(curl_exec($ch), true);
                curl_close($ch);
                $token = $tokenResp['access_token'] ?? '';

                if ($token) {
                    // 2. Trouver l'identifiant de capture (capture ID)
                    $ch2 = curl_init("$ppBase/v2/checkout/orders/$paymentId");
                    curl_setopt_array($ch2, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_HTTPHEADER     => ["Authorization: Bearer $token",'Content-Type: application/json'],
                    ]);
                    $orderResp = json_decode(curl_exec($ch2), true);
                    curl_close($ch2);
                    $captureId = $orderResp['purchase_units'][0]['payments']['captures'][0]['id'] ?? '';

                    if ($captureId) {
                        // 3. Effectuer le remboursement
                        $ch3 = curl_init("$ppBase/v2/payments/captures/$captureId/refund");
                        $body = json_encode(['amount'=>['value'=>number_format((float)$order['total'],2,'.',''),'currency_code'=>'EUR'],'note_to_payer'=>'Remboursement de votre commande #'.$oid]);
                        curl_setopt_array($ch3, [
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_POST           => true,
                            CURLOPT_POSTFIELDS     => $body,
                            CURLOPT_SSL_VERIFYPEER => true,
                            CURLOPT_HTTPHEADER     => ["Authorization: Bearer $token",'Content-Type: application/json'],
                        ]);
                        $refundResp = json_decode(curl_exec($ch3), true);
                        curl_close($ch3);

                        if (($refundResp['status'] ?? '') === 'COMPLETED') {
                            $refundResult = ['status'=>'paypal_ok','message'=>'Remboursement PayPal effectué (ID: '.$refundResp['id'].')'];
                        } else {
                            $refundResult = ['status'=>'paypal_fail','message'=>'Erreur PayPal : '.($refundResp['message']??json_encode($refundResp))];
                        }
                    } else {
                        $refundResult = ['status'=>'paypal_fail','message'=>"Capture PayPal introuvable — remboursez manuellement via le tableau de bord PayPal."];
                    }
                } else {
                    $refundResult = ['status'=>'paypal_fail','message'=>"Impossible de s'authentifier à l'API PayPal. Vérifiez vos clés Client ID / Secret."];
                }
            } catch(Exception $e) {
                $refundResult = ['status'=>'paypal_fail','message'=>'Erreur cURL : '.$e->getMessage()];
            }
        } else {
            $refundResult = ['status'=>'paypal_no_creds','message'=>"Clés API PayPal non configurées — remboursez manuellement via le tableau de bord PayPal."];
        }
    } elseif ($method === 'stripe' && $paymentId && in_array($order['status'], ['paid','shipped'], true)) {
        $sr = Payments::refundStripe($oid);
        $refundResult = ['status' => $sr['ok'] ? 'paypal_ok' : 'stripe_fail', 'message' => $sr['message'], 'provider' => 'Stripe'];
    } elseif ($method === 'helloasso' && in_array($order['status'], ['paid','shipped'], true)) {
        $refundResult = ['status'=>'manual','message'=>"Paiement HelloAsso : remboursez depuis votre espace HelloAsso (Paiements > Rembourser)."];
    } elseif ($order['status'] === 'pending' && in_array($method, ['stripe','paypal','helloasso'], true)) {
        $refundResult = ['status'=>'manual','message'=>"Commande non payée : rien à rembourser."];
    } elseif ($method === 'virement' || $method === 'offline') {
        $refundResult = ['status'=>'virement','message'=>"Paiement par virement — procédez au remboursement manuel."];
    }

    // ── Remettre le stock ─────────────────────────────────────
    foreach ($items as $it) {
        if (!empty($it['product_id'])) {
            try {
                Database::run("UPDATE cc_shop_products SET stock = stock + ? WHERE id=? AND stock <> -1", [(int)$it['qty'], (int)$it['product_id']]);
            } catch(Exception $e) {}
        }
    }

    // ── Mettre à jour le statut ───────────────────────────────
    $newStatus = $refundResult['status'] === 'paypal_ok' ? 'refunded' : 'cancelled';
    Database::run("UPDATE cc_shop_orders SET status=? WHERE id=?", [$newStatus, $oid]);
    if (class_exists('Community')) Community::orderStatus($oid, $newStatus);

    // ── Envoyer l'email au client ─────────────────────────────
    if ($clientEmail) {
        $itemsHtml = '';
        foreach ($items as $it) {
            $itemsHtml .= '<tr><td style="padding:.4rem .75rem">' . htmlspecialchars($it['name']) . '</td>'
                . '<td style="padding:.4rem .75rem;text-align:center">×' . (int)$it['qty'] . '</td>'
                . '<td style="padding:.4rem .75rem;text-align:right">' . Helpers::price($it['price'] * $it['qty']) . '</td></tr>';
        }
        $refundNote = '';
        if ($refundResult['status'] === 'paypal_ok') {
            $refundNote = '<p style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:.875rem;color:#166534"><strong>Remboursement ' . ($refundResult['provider'] ?? 'PayPal') . ' effectué automatiquement.</strong> Le montant de <strong>' . $total . ' €</strong> sera recrédité sur votre moyen de paiement sous 3 à 10 jours ouvrés.</p>';
        } else {
            $refundNote = '<p style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:.875rem;color:#9a3412"><strong>Remboursement à traiter manuellement.</strong> Vous recevrez <strong>' . $total . ' €</strong> par ' . ($method === 'paypal' ? 'PayPal' : ($method === 'stripe' || $method === 'helloasso' ? 'remboursement sur votre carte' : 'virement bancaire')) . ' dans les prochains jours.</p>';
        }
        $emailBody = '
<div style="font-family:sans-serif;max-width:600px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden">
  <div style="background:var(--color-primary,#1d4ed8);color:#fff;padding:1.5rem;text-align:center">
    <h1 style="margin:0;font-size:1.25rem">Commande annulée et remboursée</h1>
  </div>
  <div style="padding:1.5rem">
    <p>Bonjour <strong>' . htmlspecialchars($clientName) . '</strong>,</p>
    <p>Votre commande <strong>#' . $oid . '</strong> a été annulée. Voici le récapitulatif :</p>
    <table style="width:100%;border-collapse:collapse;margin:1rem 0;font-size:.9rem">
      <thead><tr style="background:#f8fafc"><th style="padding:.4rem .75rem;text-align:left">Article</th><th style="padding:.4rem .75rem;text-align:center">Qté</th><th style="padding:.4rem .75rem;text-align:right">Prix</th></tr></thead>
      <tbody>' . $itemsHtml . '</tbody>
      <tfoot><tr style="font-weight:700;border-top:2px solid #e2e8f0"><td colspan="2" style="padding:.5rem .75rem">Total remboursé</td><td style="padding:.5rem .75rem;text-align:right">' . $total . ' €</td></tr></tfoot>
    </table>
    ' . $refundNote . '
    <p style="color:#64748b;font-size:.875rem;margin-top:1rem">Pour toute question, contactez-nous à <a href="mailto:' . htmlspecialchars(Config::get('club_email','')) . '">' . htmlspecialchars(Config::get('club_email','')) . '</a>.</p>
  </div>
</div>';
        try {
            Mailer::send($clientEmail, $clientName, 'Annulation et remboursement — Commande #'.$oid, $emailBody);
        } catch(Exception $e) {}
    }

    // Stocker le résultat pour affichage
    $_SESSION['refund_result_'.$oid] = $refundResult;
    adminFlash($refundResult['status'] === 'paypal_ok' ? 'success' : 'warning',
        'Commande annulée. ' . ($refundResult['message'] ?? ''));
    Helpers::redirect(u('/admin/shop?tab=orders'));
}

// Migration auto colonnes catégories
try { Database::run("ALTER TABLE cc_shop_categories ADD COLUMN description TEXT"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_shop_categories ADD COLUMN color VARCHAR(7) NOT NULL DEFAULT '#6366f1'"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_shop_categories ADD COLUMN icon VARCHAR(10) NOT NULL DEFAULT ''"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_shop_categories ADD COLUMN `order` INT NOT NULL DEFAULT 0"); } catch(Exception $e) {}

$tab      = $_GET['tab'] ?? 'products';
$editId   = (int)($_GET['edit'] ?? 0);
$editProd = $editId ? Database::one("SELECT * FROM cc_shop_products WHERE id=?",[$editId]) : null;
$cats     = Database::all("SELECT * FROM cc_shop_categories ORDER BY name");

$pageTitle = 'Boutique — Administration';
ob_start();
?>
<div class="page-head">
  <h1><?=Theme::icon('cart',16)?> Boutique</h1>
  <div style="display:flex;gap:.5rem">
    <a href="<?=u('/admin/shop?tab=products')?>"   class="btn <?=$tab==='products'  ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('tag',16)?> Produits</a>
    <a href="<?=u('/admin/shop?tab=categories')?>" class="btn <?=$tab==='categories'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('folder',16)?> Catégories</a>
    <a href="<?=u('/admin/shop?tab=orders')?>"     class="btn <?=$tab==='orders'    ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('box',16)?> Commandes</a>
    <a href="<?=u('/admin/shop?tab=delivery')?>"   class="btn <?=$tab==='delivery'  ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('dot',16)?> Livraison</a>
  </div>
</div>

<?php if($tab === 'products'): ?>
<div style="display:grid;grid-template-columns:1fr 380px;gap:1.5rem;align-items:start">
  <!-- Liste produits -->
  <div class="ac">
    <div class="ac-header"><h2>Produits (<?=Database::scalar("SELECT COUNT(*) FROM cc_shop_products")?>)</h2>
      <a href="<?=u('/admin/shop?tab=products&edit=0')?>" class="btn btn-primary btn-sm">+ Nouveau</a>
    </div>
    <div class="at-wrap"><table class="at">
      <thead><tr><th>Produit</th><th>Prix</th><th>Stock</th><th>Livraison</th><th>Publié</th><th></th></tr></thead>
      <tbody>
        <?php foreach(Database::all("SELECT * FROM cc_shop_products ORDER BY id DESC LIMIT 50") as $p):
          $imgs = json_decode($p['images']??'[]',true);
        ?>
        <tr>
          <td>
            <div style="display:flex;align-items:center;gap:.5rem">
              <?php if($imgs[0]??null): ?><img src="<?=asset(Helpers::e($imgs[0]))?>" style="width:36px;height:36px;border-radius:6px;object-fit:cover"><?php endif; ?>
              <strong><?=Helpers::e($p['name'])?></strong>
            </div>
          </td>
          <td><?=Helpers::price($p['price'])?></td>
          <td><?=$p['stock']===-1?'∞':$p['stock']?></td>
          <td><span class="badge badge-muted"><?=$p['delivery_mode']??'both'?></span></td>
          <td><?=$p['published']?Theme::icon('check',16):Theme::icon('dot',16)?></td>
          <td style="display:flex;gap:.35rem;align-items:center">
            <a href="<?=u('/admin/shop?tab=products&edit='.$p['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('edit',16)?></a>
            <form method="post" style="display:inline" onsubmit="return confirm('Supprimer cet article définitivement ?')">
              <?=Auth::csrfField()?>
              <input type="hidden" name="product_id" value="<?=$p['id']?>">
              <button type="submit" name="delete_product" class="btn btn-danger btn-sm"><?=Theme::icon('trash',16)?></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>

  <!-- Formulaire produit -->
  <div class="ac">
    <div class="ac-header"><h2><?=$editProd?'Modifier':'Nouveau produit'?></h2></div>
    <div class="ac-body">
      <form method="post" enctype="multipart/form-data">
        <?=Auth::csrfField()?>
        <?php if($editProd): ?><input type="hidden" name="product_id" value="<?=$editProd['id']?>"><?php endif; ?>
        <div class="fg"><label>Nom *</label><input type="text" name="name" value="<?=Helpers::e($editProd['name']??'')?>" required></div>
        <div class="fg"><label>Description</label><textarea name="description"><?=Helpers::e($editProd['description']??'')?></textarea></div>
        <div class="form-row">
          <div class="fg"><label>Prix (€)</label><input type="number" step="0.01" name="price" value="<?=Helpers::e($editProd['price']??'0')?>"></div>
          <div class="fg"><label>Stock</label><input type="number" name="stock" value="<?=($editProd['stock']??0)===-1?0:($editProd['stock']??0)?>"><label style="display:flex;align-items:center;gap:.35rem;margin-top:.25rem;text-transform:none;font-size:.8rem"><input type="checkbox" name="unlimited" <?=($editProd['stock']??0)===-1?'checked':''?>> Stock illimité</label></div>
        </div>
        <div class="fg"><label>Catégorie</label><select name="category_id"><option value="">Aucune</option><?php foreach($cats as $c): ?><option value="<?=$c['id']?>" <?=($editProd['category_id']??0)==$c['id']?'selected':''?>><?=Helpers::e($c['name'])?></option><?php endforeach; ?></select></div>
        <div class="fg"><label>Mode de livraison</label>
          <select name="delivery_mode">
            <option value="both"     <?=($editProd['delivery_mode']??'both')==='both'    ?'selected':''?>>Envoi + Retrait</option>
            <option value="shipping" <?=($editProd['delivery_mode']??'')==='shipping'    ?'selected':''?>>Envoi uniquement</option>
            <option value="pickup"   <?=($editProd['delivery_mode']??'')==='pickup'      ?'selected':''?>>Retrait uniquement</option>
          </select>
        </div>
        <div class="form-row">
          <div class="fg"><label>Frais envoi (€)</label><input type="number" step="0.01" name="shipping_price" value="<?=Helpers::e($editProd['shipping_price']??'0')?>"></div>
          <div class="fg"><label>Info retrait</label><input type="text" name="pickup_info" value="<?=Helpers::e($editProd['pickup_info']??'')?>" placeholder="ex: Hall du gymnase"></div>
        </div>

        <!-- Variants -->
        <div class="fg">
          <label>Caractéristiques du produit</label>
          <div style="font-size:.75rem;color:#64748b;margin-bottom:.625rem">
            Définissez les options que le client devra renseigner lors de l'achat (taille, couleur, texte personnalisé…)
          </div>
          <div id="variants-list" style="display:flex;flex-direction:column;gap:.625rem">
            <?php
            $variants = json_decode($editProd['variants']??'[]', true) ?? [];
            foreach ($variants as $i => $vg):
            $vtype = $vg['type'] ?? 'select';
            ?>
            <div class="variant-row" style="background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:10px;padding:.875rem">
              <div style="display:flex;gap:.5rem;align-items:flex-start;margin-bottom:.625rem">
                <div style="flex:1">
                  <input type="text" name="variant_label[]"
                    value="<?=Helpers::e($vg['label']??'')?>"
                    class="input-std" placeholder="Titre (ex: Taille, Couleur, Prénom à graver…)">
                </div>
                <select name="variant_type[]" class="input-std" style="width:auto;flex-shrink:0"
                  onchange="toggleVariantOptions(this)">
                  <option value="select"    <?=$vtype==='select'?'selected':''?>>Choix unique</option>
                  <option value="multi"     <?=$vtype==='multi'?'selected':''?>>Choix multiple</option>
                  <option value="text"      <?=$vtype==='text'?'selected':''?>>Texte libre</option>
                  <option value="textarea"  <?=$vtype==='textarea'?'selected':''?>>Texte long</option>
                </select>
                <button type="button" onclick="this.closest('.variant-row').remove()"
                  style="background:#fee2e2;border:1.5px solid #fecaca;border-radius:6px;color:#dc2626;cursor:pointer;padding:.4rem .6rem;flex-shrink:0">✕</button>
              </div>
              <div class="variant-options-block" style="<?=in_array($vtype,['text','textarea'])?'display:none':''?>">
                <input type="text" name="variant_options[]"
                  value="<?=Helpers::e(implode(', ', $vg['options']??[]))?>"
                  class="input-std" placeholder="Options séparées par virgule (ex: XS, S, M, L, XL)">
              </div>
              <div class="variant-options-block" style="<?=in_array($vtype,['text','textarea'])?'':'display:none'?>">
                <input type="text" name="variant_options[]" value=""
                  class="input-std" placeholder="(texte libre — pas d'options)" disabled>
              </div>
              <label style="display:flex;align-items:center;gap:.4rem;font-size:.8rem;margin-top:.4rem;cursor:pointer">
                <input type="checkbox" name="variant_required[<?=$i?>]" value="1"
                  <?=!empty($vg['required'])?'checked':''?>>
                Obligatoire
              </label>
            </div>
            <?php endforeach; ?>
          </div>
          <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.625rem">
            <button type="button" data-vtype="select"   class="btn btn-ghost btn-sm vr-add">+ Choix unique</button>
            <button type="button" data-vtype="multi"    class="btn btn-ghost btn-sm vr-add">+ Choix multiple</button>
            <button type="button" data-vtype="text"     class="btn btn-ghost btn-sm vr-add">+ Texte libre</button>
            <span style="border-left:1px solid #e2e8f0;margin:0 .25rem"></span>
            <button type="button" data-vtype="select" data-vlabel="Taille"   data-vopts="XS, S, M, L, XL, XXL"              class="btn btn-ghost btn-sm vr-add" style="font-size:.72rem"><?=Theme::icon('dot',16)?> Tailles</button>
            <button type="button" data-vtype="select" data-vlabel="Couleur"  data-vopts="Noir, Blanc, Rouge, Bleu, Vert"     class="btn btn-ghost btn-sm vr-add" style="font-size:.72rem"><?=Theme::icon('palette',16)?> Couleurs</button>
            <button type="button" data-vtype="select" data-vlabel="Pointure" data-vopts="38, 39, 40, 41, 42, 43, 44, 45"    class="btn btn-ghost btn-sm vr-add" style="font-size:.72rem"><?=Theme::icon('dot',16)?> Pointures</button>
          </div>


        </div><!-- /fg variants -->
        <div class="fg"><label>Photos (multiple)</label><input type="file" name="images[]" multiple accept="image/*"></div>
        <?php if($editProd && ($imgs=json_decode($editProd['images']??'[]',true))): ?>
          <div style="display:flex;flex-wrap:wrap;gap:.35rem;margin-bottom:.75rem">
            <?php foreach($imgs as $img): ?><img src="<?=asset(Helpers::e($img))?>" style="height:48px;width:48px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0"><?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div class="fg"><label style="display:flex;align-items:center;gap:.5rem;text-transform:none;font-size:.875rem"><input type="checkbox" name="published" value="1" <?=($editProd['published']??1)?'checked':''?>> Publié</label></div>
        <button type="submit" name="save_product" class="btn btn-primary" style="width:100%"><?=Theme::icon('save',16)?> Sauvegarder</button>
      </form>
    </div>
  </div>
</div>

<?php elseif($tab === 'categories'): ?>
<?php
$editCatId = (int)($_GET['edit_cat'] ?? 0);
$editCat   = $editCatId ? Database::one("SELECT * FROM cc_shop_categories WHERE id=?",[$editCatId]) : null;
?>

<!-- Formulaire ajout/édition catégorie -->
<div class="ac" style="margin-bottom:1.5rem">
  <div class="ac-header">
    <h2><?=$editCat ? 'Modifier la catégorie' : 'Nouvelle catégorie'?></h2>
    <?php if($editCat): ?>
    <a href="<?=u('/admin/shop?tab=categories')?>" class="btn btn-ghost btn-sm">← Annuler</a>
    <?php endif; ?>
  </div>
  <div class="ac-body">
    <form method="post">
      <?=Auth::csrfField()?>
      <input type="hidden" name="cat_id" value="<?=$editCat['id']??0?>">
      <div class="form-row" style="grid-template-columns:1fr 1fr">
        <div class="fg">
          <label>Nom de la catégorie *</label>
          <input type="text" name="cat_name" value="<?=Helpers::e($editCat['name']??'')?>" required placeholder="Ex: Vêtements, Accessoires…">
        </div>
        <div class="fg">
          <label>Description (optionnelle)</label>
          <input type="text" name="cat_desc" value="<?=Helpers::e($editCat['description']??'')?>" placeholder="Courte description de la catégorie">
        </div>
      </div>
      <div class="form-row" style="grid-template-columns:100px 1fr 80px">
        <div class="fg">
          <label>Couleur</label>
          <input type="color" name="cat_color" value="<?=Helpers::e($editCat['color']??'#6366f1')?>" style="height:42px;width:100%;border-radius:8px;border:1.5px solid #e2e8f0;cursor:pointer;padding:3px">
        </div>
        <div class="fg">
          <label>Emoji / Icône</label>
          <input type="text" name="cat_icon" value="<?=Helpers::e($editCat['icon']??'')?>" placeholder="" style="font-size:1.3rem">
        </div>
        <div class="fg">
          <label>Ordre</label>
          <input type="number" name="cat_order" value="<?=$editCat['order']??0?>" min="0">
        </div>
      </div>
      <button type="submit" name="save_category" class="btn btn-primary"><?=$editCat?'Modifier':'Créer la catégorie'?></button>
    </form>
  </div>
</div>

<!-- Liste des catégories -->
<div class="ac">
  <div class="ac-header"><h2>Catégories (<?=count($cats)?>)</h2></div>
  <?php if(empty($cats)): ?>
  <div class="ac-body" style="text-align:center;color:#94a3b8;padding:2rem">
    Aucune catégorie. Créez-en une ci-dessus pour organiser vos produits.
  </div>
  <?php else: ?>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Catégorie</th><th>Description</th><th>Produits</th><th>Ordre</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach($cats as $c): ?>
    <?php $nbProds = (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_products WHERE category_id=?",[$c['id']]); ?>
    <tr>
      <td>
        <div style="display:flex;align-items:center;gap:.6rem">
          <div style="width:32px;height:32px;border-radius:8px;background:<?=Helpers::e($c['color']??'#6366f1')?>;display:flex;align-items:center;justify-content:center;font-size:1rem;flex-shrink:0">
            <?=$c['icon']?:''?>
          </div>
          <strong><?=Helpers::e($c['name'])?></strong>
        </div>
      </td>
      <td style="color:#64748b;font-size:.85rem"><?=Helpers::e($c['description']??'—')?></td>
      <td>
        <span style="background:#eff6ff;color:#3b82f6;padding:.2rem .6rem;border-radius:99px;font-size:.78rem;font-weight:700">
          <?=$nbProds?> produit<?=$nbProds>1?'s':''?>
        </span>
      </td>
      <td><?=$c['order']??0?></td>
      <td style="display:flex;gap:.4rem;align-items:center">
        <a href="<?=u('/admin/shop?tab=categories&edit_cat='.$c['id'])?>" class="btn btn-ghost btn-sm"><?=Theme::icon('edit',16)?> Modifier</a>
        <form method="post" onsubmit="return confirm('Supprimer cette catégorie ? Les produits seront déplacés dans « Sans catégorie ».')">
          <?=Auth::csrfField()?>
          <input type="hidden" name="cat_id" value="<?=$c['id']?>">
          <button type="submit" name="delete_category" class="btn btn-danger btn-sm"><?=Theme::icon('trash',16)?></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php elseif($tab === 'orders'): ?>
<div class="ac">
  <div class="ac-header"><h2>Commandes</h2></div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>#</th><th>Client</th><th>Total</th><th>Paiement</th><th>Statut</th><th>Date</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach(Database::all("SELECT o.*, u.firstname, u.lastname FROM cc_shop_orders o LEFT JOIN cc_users u ON o.user_id=u.id ORDER BY o.created_at DESC LIMIT 100") as $o):
        $addr = json_decode($o['shipping_address']??'{}',true)??[];
      ?>
      <tr>
        <td>#<?=$o['id']?></td>
        <td><?=Helpers::e(($o['firstname']??$addr['firstname']??'').' '.($o['lastname']??$addr['lastname']??''))?><br><small style="color:#64748b"><?=Helpers::e($addr['email']??'')?></small></td>
        <td><?=Helpers::price($o['total'])?></td>
        <td><span class="badge badge-muted"><?=Helpers::e(['helloasso'=>'HelloAsso','stripe'=>'Stripe','paypal'=>'PayPal','offline'=>'Sur place'][$o['payment_method']] ?? $o['payment_method'])?></span>
          <?php if ($o['status']==='pending' && Payments::isOnline((string)$o['payment_method']) && $o['payment_id']): ?>
          <form method="post" style="display:inline"><?=Auth::csrfField()?><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><button type="submit" name="verify_payment" class="btn btn-ghost btn-sm" style="font-size:.72rem;padding:.15rem .45rem;margin-top:.25rem">Vérifier le paiement</button></form>
          <?php endif; ?></td>
        <td>
          <form method="post" style="display:inline-flex;gap:.35rem;align-items:center">
            <?=Auth::csrfField()?>
            <input type="hidden" name="order_id" value="<?=$o['id']?>">
            <select name="new_status" style="padding:.2rem .4rem;border:1px solid #e2e8f0;border-radius:6px;font-size:.78rem">
              <?php foreach(['pending'=>'En attente','paid'=>'Payée','shipped'=>'Expédiée','cancelled'=>'Annulée','refunded'=>'Remboursée'] as $s=>$l): ?>
                <option value="<?=$s?>" <?=$o['status']===$s?'selected':''?>><?=$l?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" name="update_order_status" class="btn btn-ghost btn-sm">✓</button>
          </form>
        </td>
        <td style="font-size:.78rem"><?=Helpers::dateFormat($o['created_at'])?></td>
        <td>
          <?php $items=json_decode($o['items']??'[]',true); ?>
          <details><summary class="btn btn-ghost btn-sm">Articles</summary>
            <?php foreach($items as $it): ?><div style="font-size:.75rem;padding:.2rem 0"><?=Helpers::e($it['name'])?> ×<?=$it['qty']?> — <?=Helpers::price($it['price']*$it['qty'])?></div><?php endforeach; ?>
          </details>
          <?php if(!in_array($o['status'],['cancelled','refunded'])): ?>
          <form method="post" style="margin-top:.35rem" onsubmit="return confirm('Annuler et rembourser la commande #<?=$o['id']?> (<?=Helpers::price($o['total'])?>) ?

Cette action est irréversible.')">
            <?=Auth::csrfField()?>
            <input type="hidden" name="order_id" value="<?=$o['id']?>">
            <button type="submit" name="refund_order" class="btn btn-sm"
              style="background:#fee2e2;color:#dc2626;border:1.5px solid #fecaca;display:flex;align-items:center;gap:.3rem;white-space:nowrap">
              <?=Theme::icon('refresh',16)?> Annuler &amp; rembourser
            </button>
          </form>
          <?php elseif($o['status']==='refunded'): ?>
          <span style="font-size:.72rem;color:#16a34a;font-weight:600"><?=Theme::icon('check',16)?> Remboursé</span>
          <?php elseif($o['status']==='cancelled'): ?>
          <span style="font-size:.72rem;color:#64748b"><?=Theme::icon('close',16)?> Annulée</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<?php elseif($tab === 'delivery'): ?>
<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('settings',16)?> Paramètres de livraison globaux</h2></div>
  <div class="ac-body">
    <form method="post">
      <?=Auth::csrfField()?>
      <p style="color:#64748b;font-size:.875rem;margin-bottom:1.25rem">Ces paramètres s'appliquent à tous les produits qui n'ont pas de réglage spécifique.</p>
      <div class="form-row">
        <div class="fg"><label>Mode de livraison global</label>
          <select name="global_delivery_mode">
            <option value="both"     <?=Config::get('delivery_global_mode')==='both'    ?'selected':''?>>Envoi + Retrait disponibles</option>
            <option value="shipping" <?=Config::get('delivery_global_mode')==='shipping'?'selected':''?>>Envoi postal uniquement</option>
            <option value="pickup"   <?=Config::get('delivery_global_mode')==='pickup'  ?'selected':''?>>Retrait sur place uniquement</option>
          </select>
        </div>
        <div class="fg"><label>Frais de port globaux (€)</label><input type="number" step="0.01" name="global_shipping_price" value="<?=Helpers::e(Config::get('delivery_global_shipping_price','5'))?>"></div>
        <div class="fg span2"><label>Adresse de retrait</label><input type="text" name="pickup_address" value="<?=Helpers::e(Config::get('delivery_pickup_address',''))?>" placeholder="Ex: Gymnase municipal, 12 rue des Sports, 69000 Lyon"></div>
        <div class="fg"><label>Livraison gratuite à partir de (€, 0 = désactivé)</label><input type="number" step="0.01" name="free_above" value="<?=Helpers::e(Config::get('delivery_free_above','0'))?>"></div>
      </div>
      <button type="submit" name="save_delivery_settings" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
    </form>
  </div>
</div>
<?php endif; ?>

<?php
?>

<script>
function toggleVariantOptions(sel) {
  var row    = sel.closest(".variant-row");
  var blocks = row.querySelectorAll(".variant-options-block");
  var isFree = sel.value === "text" || sel.value === "textarea";
  blocks[0].style.display = isFree ? "none" : "";
  blocks[1].style.display = isFree ? "" : "none";
}
function buildVariantRow(type, label, opts) {
  var isText = (type === "text" || type === "textarea");
  var list   = document.getElementById("variants-list");
  var idx    = list.querySelectorAll(".variant-row").length;
  var row    = document.createElement("div");
  row.className = "variant-row";
  row.style.cssText = "background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:10px;padding:.875rem;margin-bottom:.5rem";

  // Ligne 1 : input label + select type + bouton suppr
  var head = document.createElement("div");
  head.style.cssText = "display:flex;gap:.5rem;align-items:flex-start;margin-bottom:.625rem";

  var inp = document.createElement("input");
  inp.type = "text";
  inp.name = "variant_label[]";
  inp.className = "input-std";
  inp.placeholder = "Titre (ex: Taille, Couleur, Prénom à graver...)";
  inp.style.flex = "1";
  if (label) inp.value = label;

  var typeLabels = {
    "select":   "Choix unique",
    "multi":    "Choix multiple",
    "text":     "Texte libre",
    "textarea": "Texte long"
  };
  var sel = document.createElement("select");
  sel.name = "variant_type[]";
  sel.className = "input-std";
  sel.style.cssText = "width:auto;flex-shrink:0";
  sel.addEventListener("change", function(){ toggleVariantOptions(this); });
  Object.keys(typeLabels).forEach(function(v) {
    var o = document.createElement("option");
    o.value = v;
    o.textContent = typeLabels[v];
    if (v === type) o.selected = true;
    sel.appendChild(o);
  });

  var del = document.createElement("button");
  del.type = "button";
  del.textContent = "✕";
  del.style.cssText = "background:#fee2e2;border:1.5px solid #fecaca;border-radius:6px;color:#dc2626;cursor:pointer;padding:.4rem .6rem;flex-shrink:0";
  del.addEventListener("click", function(){ row.remove(); });

  head.appendChild(inp);
  head.appendChild(sel);
  head.appendChild(del);

  // Bloc options (choix unique / multiple)
  var blockOpts = document.createElement("div");
  blockOpts.className = "variant-options-block";
  blockOpts.style.display = isText ? "none" : "";
  var inpOpts = document.createElement("input");
  inpOpts.type = "text";
  inpOpts.name = "variant_options[]";
  inpOpts.className = "input-std";
  inpOpts.placeholder = "Options séparées par virgule (ex : XS, S, M, L, XL)";
  if (opts) inpOpts.value = opts;
  blockOpts.appendChild(inpOpts);

  // Bloc texte libre (désactivé, juste pour aligner les name[])
  var blockFree = document.createElement("div");
  blockFree.className = "variant-options-block";
  blockFree.style.display = isText ? "" : "none";
  var inpFree = document.createElement("input");
  inpFree.type = "text";
  inpFree.name = "variant_options[]";
  inpFree.className = "input-std";
  inpFree.placeholder = "(texte libre — aucune option à définir)";
  inpFree.disabled = true;
  blockFree.appendChild(inpFree);

  // Case Obligatoire
  var lblReq = document.createElement("label");
  lblReq.style.cssText = "display:flex;align-items:center;gap:.4rem;font-size:.8rem;margin-top:.4rem;cursor:pointer";
  var chkReq = document.createElement("input");
  chkReq.type = "checkbox";
  chkReq.name = "variant_required[" + idx + "]";
  chkReq.value = "1";
  var txt = document.createTextNode(" Obligatoire");
  lblReq.appendChild(chkReq);
  lblReq.appendChild(txt);

  row.appendChild(head);
  row.appendChild(blockOpts);
  row.appendChild(blockFree);
  row.appendChild(lblReq);
  list.appendChild(row);
  inp.focus();
}
function addVariantRow(type)           { buildVariantRow(type, "", ""); }
function addVariantPreset(label, opts) { buildVariantRow("select", label, opts); }
function addVariant()                  { buildVariantRow("select", "", ""); }
function addPreset(l, o)               { buildVariantRow("select", l, o); }

document.addEventListener("DOMContentLoaded", function() {
  document.addEventListener("click", function(e) {
    var btn = e.target.closest(".vr-add");
    if (!btn) return;
    buildVariantRow(
      btn.dataset.vtype  || "select",
      btn.dataset.vlabel || "",
      btn.dataset.vopts  || ""
    );
  });
});
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
