<?php defined('CC_ROOT') || exit; // accès direct interdit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) { adminFlash('error','CSRF'); Helpers::redirect(u('/admin/shop')); }

// Ouvrir / fermer la boutique au public (l'admin la voit toujours en aperçu)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['shop_open']) || isset($_POST['shop_close']))) {
    $open = isset($_POST['shop_open']);
    Database::run("UPDATE cc_modules SET enabled=? WHERE slug='shop'", [$open ? 1 : 0]);
    adminFlash('success', $open ? 'La boutique est ouverte au public.' : 'La boutique est fermée au public. Vous pouvez toujours la voir en aperçu.');
    Helpers::redirect(u($open && str_contains((string)($_SERVER['HTTP_REFERER'] ?? ''), 'boutique') ? '/boutique' : '/admin/shop'));
}

// Image du guide des tailles (produit ou général) : envoi / retrait
if (!function_exists('shopGuideImg')) { function shopGuideImg(string $field, string $removeField, ?string $current): ?string {
    if (!empty($_POST[$removeField])) $current = null;
    if (!empty($_FILES[$field]['tmp_name'])) {
        $up = Helpers::uploadImage($_FILES[$field], CC_ROOT . '/assets/uploads/shop', 10);
        if ($up['success']) $current = 'assets/uploads/shop/' . $up['filename'];
        else adminFlash('error', 'Image du guide : ' . ($up['error'] ?? 'envoi impossible'));
    }
    return $current;
} }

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
        'size_guide'      => mb_substr(trim(strip_tags((string)($_POST['size_guide'] ?? ''))), 0, 3000) ?: null,
        'size_guide_img'  => shopGuideImg('size_guide_img', 'size_guide_img_rm', $id ? (Database::scalar("SELECT size_guide_img FROM cc_shop_products WHERE id=?", [$id]) ?: null) : null),
        'preorder_note'   => mb_substr(Helpers::sanitize($_POST['preorder_note'] ?? ''), 0, 255) ?: null,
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
    // Stock par taille : une case par taille du premier choix « liste » (vide = pas suivi)
    $sizeG = Shop::sizeGroup(['variants' => $data['variants']]);
    $ssIn  = (array)($_POST['size_stock'] ?? []);
    $ss = [];
    if ($sizeG) foreach ($sizeG['options'] as $opt) {
        $v = trim((string)($ssIn[$opt] ?? ''));
        if ($v !== '' && is_numeric($v)) $ss[$opt] = max(0, (int)$v);
    }
    $data['size_stock'] = $ss ? json_encode($ss, JSON_UNESCAPED_UNICODE) : null;

    // Images upload
    $existing = $id ? (json_decode(Database::scalar("SELECT images FROM cc_shop_products WHERE id=?",[$id]) ?? '[]', true) ?? []) : [];
    $drop = array_map('strval', (array)($_POST['remove_img'] ?? []));
    if ($drop) $existing = array_values(array_filter($existing, fn($im) => !in_array((string)$im, $drop, true)));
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
    $icon  = array_key_exists($_POST['cat_icon'] ?? '', Shop::CAT_ICONS) ? $_POST['cat_icon'] : '';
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
    Config::set('shop_offline_info', mb_substr(trim(strip_tags((string)($_POST['offline_info'] ?? ''))), 0, 600), 'shop');
    Config::set('shop_size_guide', mb_substr(trim(strip_tags((string)($_POST['size_guide_global'] ?? ''))), 0, 5000), 'shop');
    Config::set('shop_size_guide_img', (string)shopGuideImg('size_guide_img_global', 'size_guide_img_global_rm', Config::get('shop_size_guide_img', '') ?: null), 'shop');
    Config::set('shop_size_confirm', !empty($_POST['size_confirm']) ? '1' : '0', 'shop');
    Config::set('shop_low_stock', (string)max(0, min(99, (int)($_POST['low_stock'] ?? 2))), 'shop');
    Config::set('shop_pending_hours', (string)max(0, min(720, (int)($_POST['pending_hours'] ?? 48))), 'shop');
    Config::set('shop_policy_note', mb_substr(trim(strip_tags((string)($_POST['policy_note'] ?? ''))), 0, 300), 'shop');
    adminFlash('success','Réglages de la boutique sauvegardés.');
    Helpers::redirect(u('/admin/shop?tab=delivery'));
}

// Article offert (ex. maillot donné à un compétiteur) : suivi du stock et de qui l'a reçu
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['give_item'])) {
    $gu  = Database::one("SELECT id, firstname, lastname, email FROM cc_users WHERE id=?", [(int)($_POST['gift_user'] ?? 0)]);
    $gp  = Database::one("SELECT * FROM cc_shop_products WHERE id=?", [(int)($_POST['gift_product'] ?? 0)]);
    $gq  = max(1, min(50, (int)($_POST['gift_qty'] ?? 1)));
    $gv  = mb_substr(Helpers::sanitize($_POST['gift_variant'] ?? ''), 0, 120);
    $gg  = $gp ? Shop::sizeGroup($gp) : null; $gs = $gp ? Shop::sizeStock($gp) : [];
    if (!$gu || !$gp) {
        adminFlash('error', 'Choisissez le membre et l\'article.');
    } elseif ($gg && !in_array($gv, $gg['options'], true)) {
        adminFlash('error', 'Choisissez la ' . mb_strtolower($gg['label']) . '.');
    } elseif (array_key_exists($gv, $gs) && $gs[$gv] < $gq) {
        adminFlash('error', 'Plus assez de « ' . $gp['name'] . ' » en ' . $gv . ' (reste ' . $gs[$gv] . ').');
    } elseif ((int)$gp['stock'] !== -1 && (int)$gp['stock'] < $gq) {
        adminFlash('error', 'Stock insuffisant pour « ' . $gp['name'] . ' » (reste ' . (int)$gp['stock'] . ').');
    } else {
        $done = !empty($_POST['gift_done']);
        $item = ['product_id' => (int)$gp['id'], 'name' => $gp['name'], 'price' => 0, 'qty' => $gq, 'variant' => $gv !== '' ? ($gg['label'] ?? 'Taille') . ': ' . $gv : ''];
        $addr = ['firstname' => $gu['firstname'], 'lastname' => $gu['lastname'], 'email' => $gu['email'], 'delivery' => 'pickup',
                 'pickup' => Shop::pickupText([$gp]), 'shipping_fee' => 0];
        $gid = Database::insert("INSERT INTO cc_shop_orders (user_id, status, payment_method, total, items, shipping_address, notes, created_at) VALUES (?,?,?,?,?,?,?,NOW())",
            [(int)$gu['id'], $done ? 'shipped' : 'paid', 'gift', 0, json_encode([$item], JSON_UNESCAPED_UNICODE), json_encode($addr, JSON_UNESCAPED_UNICODE),
             mb_substr(Helpers::sanitize($_POST['gift_note'] ?? ''), 0, 300) ?: 'Offert par le club']);
        Shop::takeStock((int)$gp['id'], $gq);
        if ($gv !== '') Shop::moveSizeStock((int)$gp['id'], $gv, -$gq);
        if (class_exists('Community')) Community::notify((int)$gu['id'], 'order', 'Le club vous offre : ' . $gp['name'] . ($gv !== '' ? ' (' . $gv . ')' : '') . '.', '/membre/commandes');
        adminFlash('success', $gp['name'] . ' offert à ' . trim($gu['firstname'] . ' ' . $gu['lastname']) . ' (commande #' . $gid . ').');
    }
    Helpers::redirect(u('/admin/shop?tab=orders'));
}

// Codes promo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_promo'])) {
    $code = mb_strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['code'] ?? '')));
    $type = ($_POST['type'] ?? '') === 'amount' ? 'amount' : 'percent';
    $val  = max(0, (float)str_replace(',', '.', (string)($_POST['value'] ?? 0)));
    if ($type === 'percent') $val = min($val, 100);
    $exp  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['expires_at'] ?? '') ? $_POST['expires_at'] : null;
    if ($code === '' || $val <= 0) adminFlash('error', 'Indiquez un code (lettres et chiffres) et une réduction.');
    elseif (Database::scalar("SELECT id FROM cc_shop_promos WHERE code=?", [$code])) adminFlash('error', 'Ce code existe déjà.');
    else {
        Database::insert("INSERT INTO cc_shop_promos (code, type, value, min_total, max_uses, expires_at, active, created_at) VALUES (?,?,?,?,?,?,1,NOW())",
            [$code, $type, $val, max(0, (float)str_replace(',', '.', (string)($_POST['min_total'] ?? 0))), max(0, (int)($_POST['max_uses'] ?? 0)), $exp]);
        adminFlash('success', 'Code ' . $code . ' créé.');
    }
    Helpers::redirect(u('/admin/shop?tab=promos'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['toggle_promo']) || isset($_POST['delete_promo']))) {
    $pid = (int)($_POST['promo_id'] ?? 0);
    if (isset($_POST['delete_promo'])) Database::run("DELETE FROM cc_shop_promos WHERE id=?", [$pid]);
    else Database::run("UPDATE cc_shop_promos SET active = 1 - active WHERE id=?", [$pid]);
    Helpers::redirect(u('/admin/shop?tab=promos'));
}

// Numéro de suivi du colis
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_tracking'])) {
    $oid = (int)($_POST['order_id'] ?? 0);
    $oo  = Database::one("SELECT o.*, u.email, u.firstname FROM cc_shop_orders o LEFT JOIN cc_users u ON u.id=o.user_id WHERE o.id=?", [$oid]);
    if ($oo) {
        $ad = json_decode($oo['shipping_address'] ?? '{}', true) ?: [];
        $ad['carrier']  = array_key_exists($_POST['carrier'] ?? '', Shop::CARRIERS) ? $_POST['carrier'] : 'autre';
        $ad['tracking'] = mb_substr(preg_replace('/[^A-Za-z0-9 -]/', '', (string)($_POST['tracking'] ?? '')), 0, 60);
        Database::run("UPDATE cc_shop_orders SET shipping_address=? WHERE id=?", [json_encode($ad, JSON_UNESCAPED_UNICODE), $oid]);
        if (!empty($_POST['mark_shipped']) && $ad['tracking'] !== '' && in_array($oo['status'], ['pending','paid'], true)) {
            Database::run("UPDATE cc_shop_orders SET status='shipped' WHERE id=?", [$oid]);
            if (class_exists('Community')) Community::orderStatus($oid, 'shipped');
            if ($oo['email'] && (!class_exists('Notify') || Notify::on('member_order'))) {
                $url = Shop::trackingUrl($ad['carrier'], $ad['tracking']);
                try {
                    Mailer::send($oo['email'], (string)$oo['firstname'], 'Commande #' . $oid . ' expédiée - ' . Config::get('club_name', 'Club'),
                        Mailer::template('Votre commande est en route', '<p>Bonjour ' . htmlspecialchars((string)$oo['firstname']) . ',</p><p>Votre commande <strong>#' . $oid . '</strong> vient d\'être expédiée (' . htmlspecialchars(Shop::CARRIERS[$ad['carrier']]) . ').</p><p>Numéro de suivi : <strong>' . htmlspecialchars($ad['tracking']) . '</strong>' . ($url ? '<br><a href="' . htmlspecialchars($url) . '">Suivre mon colis</a>' : '') . '</p>'));
                } catch (Throwable $e) { error_log('tracking mail: ' . $e->getMessage()); }
            }
        }
        adminFlash('success', 'Suivi enregistré pour la commande #' . $oid . '.');
    }
    Helpers::redirect(u('/admin/shop?tab=orders'));
}

// Export des commandes (tableur)
if (($_GET['export'] ?? '') === 'orders') {
    $st = in_array($_GET['status'] ?? '', ['pending','paid','shipped','cancelled','refunded'], true) ? $_GET['status'] : '';
    $rows = Database::all("SELECT o.*, u.firstname, u.lastname FROM cc_shop_orders o LEFT JOIN cc_users u ON o.user_id=u.id"
        . ($st ? " WHERE o.status=?" : '') . " ORDER BY o.created_at DESC", $st ? [$st] : []);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="commandes-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v; // pas de formule dans le tableur
    fputcsv($out, ['Commande','Date','Client','Email','Téléphone','Statut','Paiement','Réception','Adresse','Article','Options','Quantité','Prix unitaire','Total ligne','Total commande','Message'], ';');
    foreach ($rows as $o) {
        $a = json_decode($o['shipping_address'] ?? '{}', true) ?: [];
        $base = ['#' . $o['id'], date('d/m/Y H:i', strtotime($o['created_at'])), trim(($a['firstname'] ?? $o['firstname'] ?? '') . ' ' . ($a['lastname'] ?? $o['lastname'] ?? '')),
            $a['email'] ?? '', $a['phone'] ?? '', Shop::statusLabel($o['status'], $a['delivery'] ?? ''), ['helloasso'=>'HelloAsso','stripe'=>'Stripe','paypal'=>'PayPal','offline'=>'Sur place','gift'=>'Offert'][$o['payment_method']] ?? $o['payment_method'],
            ($a['delivery'] ?? '') === 'pickup' ? 'Retrait' : (($a['delivery'] ?? '') === 'shipping' ? 'Envoi' : ''),
            trim(($a['address'] ?? '') . ' ' . ($a['zip'] ?? '') . ' ' . ($a['city'] ?? ''))];
        foreach (json_decode($o['items'] ?? '[]', true) ?: [] as $it) {
            fputcsv($out, array_map($cell, array_merge($base, [$it['name'] ?? '', $it['variant'] ?? '', (int)($it['qty'] ?? 1),
                number_format((float)($it['price'] ?? 0), 2, ',', ''), number_format((float)($it['price'] ?? 0) * (int)($it['qty'] ?? 1), 2, ',', ''),
                number_format((float)$o['total'], 2, ',', ''), $o['notes'] ?? ''])), ';');
        }
    }
    fclose($out);
    exit;
}

// Statut commande
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_order_status'])) {
    $oid = (int)($_POST['order_id'] ?? 0);
    $s   = in_array($_POST['new_status'],['pending','paid','shipped','cancelled','refunded']) ? $_POST['new_status'] : null;
    if ($oid && $s) {
        $prevS = (string)Database::scalar("SELECT status FROM cc_shop_orders WHERE id=?", [$oid]);
        Database::run("UPDATE cc_shop_orders SET status=? WHERE id=?",[$s,$oid]);
        $live = ['pending','paid','shipped'];
        if (in_array($prevS, $live, true) && !in_array($s, $live, true)) {
            Shop::restock(Database::one("SELECT * FROM cc_shop_orders WHERE id=?", [$oid]) ?: []);
        }
        if ($s === 'paid') Helpers::tombolaFromOrder($oid);
        if ($prevS !== $s && class_exists('Community')) Community::orderStatus($oid, $s);
        // Email au client quand la commande avance (payée, expédiée / remise, annulée)
        if ($prevS !== $s && in_array($s, ['paid','shipped','cancelled'], true) && (!class_exists('Notify') || Notify::on('member_order'))) {
            try {
                $oo = Database::one("SELECT o.*, u.email, u.firstname FROM cc_shop_orders o JOIN cc_users u ON u.id=o.user_id WHERE o.id=?", [$oid]);
                if ($oo && $oo['email']) {
                    $ad = json_decode($oo['shipping_address'] ?? '{}', true) ?: [];
                    $lbl = mb_strtolower(Shop::statusLabel($s, $ad['delivery'] ?? ''));
                    $extra = $s === 'paid' && ($ad['delivery'] ?? '') === 'pickup' ? '<p>Vous pourrez la retirer : ' . htmlspecialchars($ad['pickup'] ?? '') . '.</p>'
                        : ($s === 'paid' ? '<p>Elle est en cours de préparation.</p>' : '');
                    if ($s === 'shipped' && !empty($ad['tracking'])) {
                        $tu = Shop::trackingUrl($ad['carrier'] ?? '', $ad['tracking']);
                        $extra .= '<p>Numéro de suivi : <strong>' . htmlspecialchars($ad['tracking']) . '</strong>' . ($tu ? ' - <a href="' . htmlspecialchars($tu) . '">suivre le colis</a>' : '') . '</p>';
                    }
                    Mailer::send($oo['email'], (string)$oo['firstname'], 'Commande #' . $oid . ' ' . $lbl . ' - ' . Config::get('club_name', 'Club'),
                        Mailer::template('Votre commande', '<p>Bonjour ' . htmlspecialchars((string)$oo['firstname']) . ',</p><p>Votre commande <strong>#' . $oid . '</strong> (' . Helpers::price((float)$oo['total']) . ') est maintenant <strong>' . htmlspecialchars($lbl) . '</strong>.</p>' . $extra));
                }
            } catch (Throwable $e) { error_log('order status mail: ' . $e->getMessage()); }
        }
    }
    adminFlash('success','Commande mise à jour.');
    Helpers::redirect(u('/admin/shop?tab=orders' . (preg_match('/^[a-z]+$/', $_POST['back_status'] ?? '') && ($_POST['back_status'] ?? '') !== '' ? '&status=' . $_POST['back_status'] : '')));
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
    try { Shop::restock($order); } catch (Throwable $e) {}
    $wasPaid = in_array($order['status'], ['paid','shipped'], true) && $method !== 'gift' && (float)$order['total'] > 0;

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
        if (!$wasPaid) {
            $refundNote = '<p style="color:#64748b">Aucun paiement n\'avait été reçu pour cette commande : il n\'y a rien à rembourser.</p>';
        } elseif ($refundResult['status'] === 'paypal_ok') {
            $refundNote = '<p style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:.875rem;color:#166534"><strong>Remboursement ' . ($refundResult['provider'] ?? 'PayPal') . ' effectué automatiquement.</strong> Le montant de <strong>' . $total . ' €</strong> sera recrédité sur votre moyen de paiement sous 3 à 10 jours ouvrés.</p>';
        } else {
            $refundNote = '<p style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:.875rem;color:#9a3412"><strong>Remboursement à traiter manuellement.</strong> Vous recevrez <strong>' . $total . ' €</strong> par ' . ($method === 'paypal' ? 'PayPal' : ($method === 'stripe' || $method === 'helloasso' ? 'remboursement sur votre carte' : 'virement bancaire')) . ' dans les prochains jours.</p>';
        }
        $emailBody = '
<div>
  <div>
    <p>Bonjour <strong>' . htmlspecialchars($clientName) . '</strong>,</p>
    <p>Votre commande <strong>#' . $oid . '</strong> a été annulée. Voici le récapitulatif :</p>
    <table style="width:100%;border-collapse:collapse;margin:1rem 0;font-size:.9rem">
      <thead><tr style="background:#f8fafc"><th style="padding:.4rem .75rem;text-align:left">Article</th><th style="padding:.4rem .75rem;text-align:center">Qté</th><th style="padding:.4rem .75rem;text-align:right">Prix</th></tr></thead>
      <tbody>' . $itemsHtml . '</tbody>
      <tfoot><tr style="font-weight:700;border-top:2px solid #e2e8f0"><td colspan="2" style="padding:.5rem .75rem">' . ($wasPaid ? 'Total remboursé' : 'Total') . '</td><td style="padding:.5rem .75rem;text-align:right">' . $total . ' €</td></tr></tfoot>
    </table>
    ' . $refundNote . '
    <p style="color:#64748b;font-size:.875rem;margin-top:1rem">Pour toute question, contactez-nous à <a href="mailto:' . htmlspecialchars(Config::get('club_email','')) . '">' . htmlspecialchars(Config::get('club_email','')) . '</a>.</p>
  </div>
</div>';
        try {
            $ttl = $wasPaid ? 'Commande annulée et remboursée' : 'Commande annulée';
            Mailer::send($clientEmail, $clientName, $ttl . ' - commande #' . $oid, Mailer::template($ttl, $emailBody));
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

// Onglet par défaut : les commandes s'il y en a à traiter, sinon les produits
$todoOrders = (int)Database::scalar("SELECT COUNT(*) FROM cc_shop_orders WHERE status IN ('pending','paid')");
$tab      = $_GET['tab'] ?? ($todoOrders ? 'orders' : 'products');
$editId   = (int)($_GET['edit'] ?? 0);
$editProd = $editId ? Database::one("SELECT * FROM cc_shop_products WHERE id=?",[$editId]) : null;
$cats     = Database::all("SELECT * FROM cc_shop_categories ORDER BY name");

$pageTitle = 'Boutique — Administration';
ob_start();
?>
<?php $shopOpen = (int)Database::scalar("SELECT enabled FROM cc_modules WHERE slug='shop'") === 1; ?>
<div class="page-head">
  <h1><?=Theme::icon('cart',16)?> Boutique</h1>
  <div class="sh-open <?=$shopOpen ? 'on' : 'off'?>">
    <span class="sh-dot"></span><b><?=$shopOpen ? 'Ouverte au public' : 'Fermée au public'?></b>
    <a href="<?=u('/boutique')?>" target="_blank" class="btn btn-ghost btn-sm"><?=Theme::icon('eye',15)?> <?=$shopOpen ? 'Voir' : 'Aperçu'?></a>
    <form method="post"><?=Auth::csrfField()?>
      <?php if ($shopOpen): ?><button name="shop_close" value="1" class="btn btn-ghost btn-sm" onclick="return confirm('Fermer la boutique au public ? Vous pourrez toujours la voir en aperçu.')">Fermer</button>
      <?php else: ?><button name="shop_open" value="1" class="btn btn-primary btn-sm">Ouvrir au public</button><?php endif; ?>
    </form>
  </div>
  <div style="display:flex;gap:.5rem;flex-wrap:wrap">
    <a href="<?=u('/admin/shop?tab=products')?>"   class="btn <?=$tab==='products'  ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('tag',16)?> Produits</a>
    <a href="<?=u('/admin/shop?tab=categories')?>" class="btn <?=$tab==='categories'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('folder',16)?> Catégories</a>
    <a href="<?=u('/admin/shop?tab=orders')?>"     class="btn <?=$tab==='orders'    ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('box',16)?> Commandes<?php if ($todoOrders): ?> <span class="sh-nb"><?=$todoOrders?></span><?php endif; ?></a>
    <a href="<?=u('/admin/shop?tab=promos')?>"     class="btn <?=$tab==='promos'    ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('tag',16)?> Codes promo</a>
    <a href="<?=u('/admin/shop?tab=delivery')?>"   class="btn <?=$tab==='delivery'  ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('settings',16)?> Réglages</a>
  </div>
</div>

<?php if (trim(strip_tags((string)Config::get('legal_cgv', ''))) === ''): ?>
<div class="sh-warn"><?=Theme::icon('alert',16)?> Les conditions générales de vente ne sont pas encore rédigées : les clients doivent les accepter pour commander. <a href="<?=u('/admin/legal')?>">Les écrire</a></div>
<?php endif; ?>
<?php $lowS = Shop::lowStock(); if ($lowS && in_array($tab, ['products','orders'], true)): ?>
<div class="sh-warn sh-low"><?=Theme::icon('box',16)?> <strong>Stock bas :</strong>
  <?php foreach (array_slice($lowS, 0, 12) as $l): ?><a href="<?=u('/admin/shop?tab=products&edit='.$l['id'])?>"><?=Helpers::e($l['name'])?><?=$l['size']!=='' ? ' ' . Helpers::e($l['size']) : ''?> <b><?=$l['left']?></b></a><?php endforeach; ?>
</div>
<?php endif; ?>
<?php if($tab === 'products'): ?>
<div class="sh-grid">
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
          <td><?=$p['stock']===-1?'∞':$p['stock']?><?php $lss = Shop::sizeStock($p); if ($lss): ?><br><small style="color:#64748b"><?=Helpers::e(implode(' · ', array_map(fn($k, $v) => $k . ' ' . $v, array_keys($lss), $lss)))?></small><?php endif; ?></td>
          <td><span class="badge badge-muted"><?=['both'=>'Envoi + retrait','shipping'=>'Envoi','pickup'=>'Retrait'][$p['delivery_mode']??'both'] ?? 'Envoi + retrait'?></span></td>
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
          <?php $eg = $editProd ? Shop::sizeGroup($editProd) : null; $es = $editProd ? Shop::sizeStock($editProd) : []; ?>
          <?php if ($eg): ?>
          <div class="fg span2 sh-ss"><label>Stock par <?=Helpers::e(mb_strtolower($eg['label']))?> <small style="font-weight:400;color:#94a3b8;text-transform:none">(vide = pas de limite pour cette <?=Helpers::e(mb_strtolower($eg['label']))?>)</small></label>
            <div class="sh-ss-grid"><?php foreach ($eg['options'] as $opt): ?>
              <label><span><?=Helpers::e($opt)?></span><input type="number" min="0" name="size_stock[<?=Helpers::e($opt)?>]" value="<?=array_key_exists($opt, $es) ? (int)$es[$opt] : ''?>" placeholder="-"></label>
            <?php endforeach; ?></div>
          </div>
          <?php elseif (!$editProd): ?>
          <small style="color:#94a3b8;display:block;margin-top:-.5rem">Le stock par taille se règle après avoir ajouté les tailles et enregistré le produit.</small>
          <?php endif; ?>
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
        <div class="fg"><label>Précommande <small style="font-weight:400;color:#94a3b8">(facultatif)</small></label>
          <input type="text" name="preorder_note" maxlength="255" value="<?=Helpers::e($editProd['preorder_note']??'')?>" placeholder="Ex : commande groupée jusqu'au 15 mars, livraison fin avril">
          <small style="color:#94a3b8">Rempli = affiché au client sur la fiche et dans le panier.</small></div>
        <div class="fg"><label>Guide des tailles de ce produit <small style="font-weight:400;color:#94a3b8">(vide = guide général)</small></label>
          <textarea name="size_guide" rows="3" maxlength="3000" placeholder="Écrit : S = 88-96 cm de tour de poitrine, M = 96-104 cm..."><?=Helpers::e($editProd['size_guide']??'')?></textarea>
          <div class="sh-gimg"><span style="font-size:.8rem;color:#64748b">ou / et une image (tableau du fabricant…) :</span><input type="file" name="size_guide_img" accept="image/*">
            <?php if (!empty($editProd['size_guide_img'])): ?><img src="<?=asset(Helpers::e($editProd['size_guide_img']))?>" alt=""><label><input type="checkbox" name="size_guide_img_rm" value="1"> Retirer l'image</label><?php endif; ?></div></div>

        <!-- Variants -->
        <div class="fg">
          <label>Caractéristiques du produit</label>
          <div style="font-size:.75rem;color:#64748b;margin-bottom:.625rem">
            Définissez les options que le client devra renseigner lors de l'achat (taille, couleur, texte personnalisé…).
            Une option peut coûter plus cher : écrivez le supplément à la fin, par ex. <strong>XXL +3</strong> ou <strong>Flocage nom +5</strong>.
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
            <?php foreach($imgs as $img): ?><label class="sh-img"><img src="<?=asset(Helpers::e($img))?>" alt=""><input type="checkbox" name="remove_img[]" value="<?=Helpers::e($img)?>"><span>Retirer</span></label><?php endforeach; ?>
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
          <label>Icône</label>
          <select name="cat_icon"><option value="">Aucune</option>
            <?php foreach (Shop::CAT_ICONS as $ik => $il): ?><option value="<?=$ik?>" <?=($editCat['icon']??'')===$ik?'selected':''?>><?=$il?></option><?php endforeach; ?>
          </select>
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
            <span style="color:#fff;display:flex"><?=Shop::catIcon($c['icon'] ?? '', 16)?></span>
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
<?php
// Filtre : « à traiter » par défaut quand il y a des commandes en cours
$stF = in_array($_GET['status'] ?? '', ['todo','all','pending','paid','shipped','cancelled','refunded'], true) ? $_GET['status'] : ($todoOrders ? 'todo' : 'all');
$cnt = []; foreach (Database::all("SELECT status, COUNT(*) n FROM cc_shop_orders GROUP BY status") as $r) $cnt[$r['status']] = (int)$r['n'];
$ordWhere = match ($stF) { 'all' => '', 'todo' => " WHERE o.status IN ('pending','paid')", default => " WHERE o.status=?" };
$orders = Database::all("SELECT o.*, u.firstname, u.lastname FROM cc_shop_orders o LEFT JOIN cc_users u ON o.user_id=u.id"
    . $ordWhere . " ORDER BY o.created_at DESC LIMIT 200", in_array($stF, ['all','todo'], true) ? [] : [$stF]);
?>
<div class="ac">
  <div class="ac-header" style="flex-wrap:wrap;gap:.6rem">
    <h2>Commandes</h2>
    <a href="<?=u('/admin/shop?tab=orders&export=orders' . (!in_array($stF, ['all','todo'], true) ? '&status=' . $stF : ''))?>" class="btn btn-ghost btn-sm"><?=Theme::icon('upload',15)?> Exporter (tableur)</a>
  </div>
  <?php
  // Récap : ce qu'il faut préparer / commander au fournisseur (commandes payées pas encore remises)
  $rec = [];
  foreach (Database::all("SELECT items FROM cc_shop_orders WHERE status='paid'") as $ro) {
      foreach (json_decode($ro['items'] ?? '[]', true) ?: [] as $it) {
          $k = ($it['name'] ?? '') . (!empty($it['variant']) ? ' - ' . $it['variant'] : '');
          $rec[$k] = ($rec[$k] ?? 0) + (int)($it['qty'] ?? 1);
      }
  }
  ksort($rec);
  ?>
  <?php if ($rec): ?>
  <div class="sh-rec"><strong style="align-self:center">À préparer :</strong>
    <?php foreach ($rec as $rk => $rq): ?><span><?=Helpers::e($rk)?> <b>×<?=$rq?></b></span><?php endforeach; ?>
  </div>
  <?php endif; ?>
  <details class="sh-gift"><summary><?=Theme::icon('gift',16)?> Offrir un article à un membre (ex. maillot compétiteur)</summary>
    <form method="post">
      <?=Auth::csrfField()?>
      <div class="fg" style="margin:0"><label>Membre</label><select name="gift_user" required><option value="">Choisir...</option>
        <?php foreach (Database::all("SELECT id, firstname, lastname FROM cc_users WHERE status<>'banned' ORDER BY lastname, firstname") as $gm): ?>
          <option value="<?=(int)$gm['id']?>"><?=Helpers::e(trim($gm['lastname'].' '.$gm['firstname']))?></option>
        <?php endforeach; ?></select></div>
      <div class="fg" style="margin:0"><label>Article</label><select name="gift_product" required><option value="">Choisir...</option>
        <?php foreach (Database::all("SELECT id, name, stock, variants, size_stock FROM cc_shop_products ORDER BY name") as $gp):
          $gg = Shop::sizeGroup($gp); $gs = Shop::sizeStock($gp);
          $gopts = $gg ? array_map(fn($o) => ['v' => $o, 'l' => $o . (array_key_exists($o, $gs) ? ' (' . $gs[$o] . ' en stock)' : ''), 'out' => array_key_exists($o, $gs) && $gs[$o] <= 0], $gg['options']) : []; ?>
          <option value="<?=(int)$gp['id']?>" data-sizes="<?=Helpers::e(json_encode($gopts, JSON_UNESCAPED_UNICODE))?>" data-label="<?=Helpers::e($gg['label'] ?? '')?>"><?=Helpers::e($gp['name'])?><?=(int)$gp['stock']!==-1?' (stock '.(int)$gp['stock'].')':''?></option>
        <?php endforeach; ?></select></div>
      <div class="fg" style="margin:0" id="gift-size-box"><label id="gift-size-lbl">Taille</label>
        <select name="gift_variant" id="gift-size"><option value="">Choisir d'abord l'article</option></select></div>
      <div class="fg" style="margin:0"><label>Quantité</label><input type="number" name="gift_qty" value="1" min="1" max="50"></div>
      <label class="sh-check" style="margin:0"><input type="checkbox" name="gift_done" value="1" checked><span>Déjà remis</span></label>
      <button type="submit" name="give_item" class="btn btn-primary btn-sm"><?=Theme::icon('check',15)?> Enregistrer</button>
    </form>
    <script>
    (function(){
      var p = document.querySelector('select[name=gift_product]'), s = document.getElementById('gift-size'), box = document.getElementById('gift-size-box');
      if (!p || !s) return;
      p.addEventListener('change', function(){
        var o = p.options[p.selectedIndex], list = [];
        try { list = JSON.parse(o.dataset.sizes || '[]'); } catch(e) {}
        s.innerHTML = '';
        box.style.display = list.length ? '' : 'none';
        document.getElementById('gift-size-lbl').textContent = o.dataset.label || 'Taille';
        s.required = list.length > 0;
        if (!list.length) { s.add(new Option('', '')); return; }
        s.add(new Option('Choisir...', ''));
        list.forEach(function(x){ var op = new Option(x.l, x.v); op.disabled = !!x.out; s.add(op); });
      });
    })();
    </script>
  </details>
  <div class="sh-todo">
    <a href="<?=u('/admin/shop?tab=orders&status=pending')?>" class="sh-step <?=($cnt['pending'] ?? 0) ? 'hot' : ''?>">
      <span class="sh-step-n"><?=$cnt['pending'] ?? 0?></span>
      <span><b>1. En attente de paiement</b><small>Paiement en ligne en cours, ou à régler au club. Argent reçu ? Cliquez « Paiement reçu ».</small></span></a>
    <a href="<?=u('/admin/shop?tab=orders&status=paid')?>" class="sh-step <?=($cnt['paid'] ?? 0) ? 'hot' : ''?>">
      <span class="sh-step-n"><?=$cnt['paid'] ?? 0?></span>
      <span><b>2. Payées, à préparer</b><small>Préparez le colis ou le retrait, puis cliquez « Remise au client » ou « Expédiée ».</small></span></a>
    <a href="<?=u('/admin/shop?tab=orders&status=shipped')?>" class="sh-step">
      <span class="sh-step-n"><?=$cnt['shipped'] ?? 0?></span>
      <span><b>3. Terminées</b><small>Remises ou expédiées. Le client est prévenu par email à chaque étape.</small></span></a>
  </div>
  <div class="sh-chips">
    <a href="<?=u('/admin/shop?tab=orders&status=todo')?>" class="<?=$stF==='todo'?'on':''?>">À traiter <b><?=($cnt['pending'] ?? 0) + ($cnt['paid'] ?? 0)?></b></a>
    <a href="<?=u('/admin/shop?tab=orders&status=all')?>" class="<?=$stF==='all'?'on':''?>">Toutes <b><?=array_sum($cnt)?></b></a>
    <?php foreach (['pending'=>'En attente','paid'=>'À préparer (payées)','shipped'=>'Expédiées / remises','cancelled'=>'Annulées','refunded'=>'Remboursées'] as $sk=>$sl): ?>
      <a href="<?=u('/admin/shop?tab=orders&status='.$sk)?>" class="<?=$stF===$sk?'on':''?>"><?=$sl?> <b><?=$cnt[$sk] ?? 0?></b></a>
    <?php endforeach; ?>
  </div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>#</th><th>Client</th><th>Total</th><th>Paiement</th><th>Statut</th><th>Date</th><th>Actions</th></tr></thead>
    <tbody>
      <?php if (!$orders): ?><tr><td colspan="7" style="text-align:center;color:#94a3b8;padding:2rem"><?=$stF === 'todo' ? 'Rien à traiter pour le moment.' : 'Aucune commande.'?></td></tr><?php endif; ?>
      <?php foreach($orders as $o):
        $addr = json_decode($o['shipping_address']??'{}',true)??[];
        $dlv  = $addr['delivery'] ?? '';
      ?>
      <tr>
        <td>#<?=$o['id']?></td>
        <td><?=Helpers::e(($o['firstname']??$addr['firstname']??'').' '.($o['lastname']??$addr['lastname']??''))?><br><small style="color:#64748b"><?=Helpers::e($addr['email']??'')?></small>
          <?php if ($dlv): ?><br><span class="badge <?=$dlv==='pickup'?'badge-muted':'badge-primary'?>" style="margin-top:.2rem"><?=$dlv==='pickup'?'Retrait':'Envoi'?></span><?php endif; ?></td>
        <td><?=Helpers::price($o['total'])?></td>
        <td><span class="badge badge-muted"><?=Helpers::e(['helloasso'=>'HelloAsso','stripe'=>'Stripe','paypal'=>'PayPal','offline'=>'Sur place','gift'=>'Offert'][$o['payment_method']] ?? $o['payment_method'])?></span>
          <?php if ($o['status']==='pending' && Payments::isOnline((string)$o['payment_method']) && $o['payment_id']): ?>
          <form method="post" style="display:inline"><?=Auth::csrfField()?><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><button type="submit" name="verify_payment" class="btn btn-ghost btn-sm" style="font-size:.72rem;padding:.15rem .45rem;margin-top:.25rem">Vérifier le paiement</button></form>
          <?php endif; ?></td>
        <td>
          <span class="sh-st sh-st-<?=$o['status']?>"><?=Shop::statusLabel($o['status'], $dlv)?></span>
          <?php $next = $o['status'] === 'pending' ? ['paid', 'Paiement reçu'] : ($o['status'] === 'paid' ? ['shipped', $dlv === 'shipping' ? 'Expédiée' : 'Remise au client'] : null); ?>
          <?php if ($next): ?>
          <form method="post" class="sh-next"><?=Auth::csrfField()?><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><input type="hidden" name="back_status" value="<?=$stF?>"><input type="hidden" name="new_status" value="<?=$next[0]?>">
            <button type="submit" name="update_order_status" value="1" class="btn btn-primary btn-sm"><?=Theme::icon('check',14)?> <?=$next[1]?></button></form>
          <?php endif; ?>
          <details class="sh-more"><summary>Changer le statut</summary>
          <form method="post" style="display:inline-flex;gap:.35rem;align-items:center">
            <?=Auth::csrfField()?>
            <input type="hidden" name="order_id" value="<?=$o['id']?>">
            <input type="hidden" name="back_status" value="<?=$stF?>">
            <select name="new_status" style="padding:.2rem .4rem;border:1px solid #e2e8f0;border-radius:6px;font-size:.78rem">
              <?php foreach(['pending','paid','shipped','cancelled','refunded'] as $s): ?>
                <option value="<?=$s?>" <?=$o['status']===$s?'selected':''?>><?=Shop::statusLabel($s, $dlv)?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" name="update_order_status" class="btn btn-ghost btn-sm" aria-label="Enregistrer le statut"><?=Theme::icon('check',14)?></button>
          </form></details>
        </td>
        <td style="font-size:.78rem"><?=Helpers::dateFormat($o['created_at'])?></td>
        <td>
          <?php $items=json_decode($o['items']??'[]',true) ?: []; ?>
          <details class="sh-det"><summary class="btn btn-ghost btn-sm">Détail</summary>
            <div class="sh-det-box">
            <?php foreach($items as $it): ?><div class="sh-li"><span><?=Helpers::e($it['name'] ?? '')?> ×<?=(int)($it['qty'] ?? 1)?><?php if (!empty($it['variant'])): ?><small><?=Helpers::e($it['variant'])?></small><?php endif; ?></span><b><?=Helpers::price((float)($it['price'] ?? 0)*(int)($it['qty'] ?? 1))?></b></div><?php endforeach; ?>
            <?php if (!empty($addr['shipping_fee'])): ?><div class="sh-li"><span>Frais d'envoi</span><b><?=Helpers::price((float)$addr['shipping_fee'])?></b></div><?php endif; ?>
            <div class="sh-meta">
              <?php if ($dlv === 'pickup'): ?><div><strong>Retrait :</strong> <?=Helpers::e($addr['pickup'] ?? '')?></div>
              <?php elseif (!empty($addr['address'])): ?><div><strong>Envoi :</strong> <?=Helpers::e(($addr['address'] ?? '') . ', ' . ($addr['zip'] ?? '') . ' ' . ($addr['city'] ?? ''))?></div><?php endif; ?>
              <?php if (!empty($addr['phone'])): ?><div><strong>Tél :</strong> <a href="tel:<?=Helpers::e(preg_replace('/[^0-9+]/','',$addr['phone']))?>"><?=Helpers::e($addr['phone'])?></a></div><?php endif; ?>
              <?php if (!empty($o['notes'])): ?><div><strong>Message :</strong> <?=nl2br(Helpers::e($o['notes']))?></div><?php endif; ?>
              <?php if (!empty($addr['promo'])): ?><div><strong>Code promo :</strong> <?=Helpers::e($addr['promo'])?> (-<?=Helpers::price((float)($addr['discount'] ?? 0))?>)</div><?php endif; ?>
            </div>
            <?php if ($dlv === 'shipping' && !in_array($o['status'], ['cancelled','refunded'], true)): ?>
            <form method="post" class="sh-track">
              <?=Auth::csrfField()?><input type="hidden" name="order_id" value="<?=(int)$o['id']?>">
              <strong>Suivi du colis</strong>
              <select name="carrier"><?php foreach (Shop::CARRIERS as $ck => $cl): ?><option value="<?=$ck?>" <?=($addr['carrier'] ?? 'colissimo')===$ck?'selected':''?>><?=$cl?></option><?php endforeach; ?></select>
              <input type="text" name="tracking" maxlength="60" value="<?=Helpers::e($addr['tracking'] ?? '')?>" placeholder="Numéro de suivi">
              <?php if (in_array($o['status'], ['pending','paid'], true)): ?><label><input type="checkbox" name="mark_shipped" value="1" checked> Passer en « expédiée » et prévenir le client</label><?php endif; ?>
              <button type="submit" name="save_tracking" class="btn btn-primary btn-sm">Enregistrer</button>
            </form>
            <?php endif; ?>
            </div>
          </details>
          <?php if(!in_array($o['status'],['cancelled','refunded'])): ?>
          <form method="post" style="margin-top:.35rem" onsubmit="return confirm('<?=in_array($o['status'],['paid','shipped'],true) && $o['payment_method']!=='gift' && (float)$o['total']>0 ? 'Annuler et rembourser' : 'Annuler'?> la commande #<?=$o['id']?> (<?=Helpers::price($o['total'])?>) ?\n\nLe client est prévenu par email. Cette action est irréversible.')">
            <?=Auth::csrfField()?>
            <input type="hidden" name="order_id" value="<?=$o['id']?>">
            <button type="submit" name="refund_order" class="btn btn-sm"
              style="background:#fee2e2;color:#dc2626;border:1.5px solid #fecaca;display:flex;align-items:center;gap:.3rem;white-space:nowrap">
              <?=Theme::icon('refresh',16)?> <?=in_array($o['status'],['paid','shipped'],true) && $o['payment_method']!=='gift' && (float)$o['total']>0 ? 'Annuler &amp; rembourser' : 'Annuler la commande'?>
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

<?php elseif($tab === 'promos'): ?>
<?php $promos = Database::all("SELECT * FROM cc_shop_promos ORDER BY active DESC, created_at DESC"); ?>
<div class="sh-grid">
<div class="ac">
  <div class="ac-header"><h2>Codes promo</h2></div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Code</th><th>Réduction</th><th>Conditions</th><th>Utilisé</th><th></th></tr></thead>
    <tbody>
    <?php if (!$promos): ?><tr><td colspan="5" style="text-align:center;color:#94a3b8;padding:2rem">Aucun code. Le champ « Code promo » n'apparaît à la commande que s'il existe un code actif.</td></tr><?php endif; ?>
    <?php foreach ($promos as $pr): $expired = $pr['expires_at'] && $pr['expires_at'] < date('Y-m-d'); ?>
      <tr style="<?=!$pr['active'] || $expired ? 'opacity:.5' : ''?>">
        <td><strong style="font-family:monospace"><?=Helpers::e($pr['code'])?></strong><?php if (!$pr['active']): ?> <span class="badge badge-muted">désactivé</span><?php elseif ($expired): ?> <span class="badge badge-muted">expiré</span><?php endif; ?></td>
        <td><?=$pr['type']==='amount' ? '-' . Helpers::price((float)$pr['value']) : '-' . rtrim(rtrim(number_format((float)$pr['value'], 2, ',', ''), '0'), ',') . ' %'?></td>
        <td style="font-size:.78rem;color:#64748b"><?=(float)$pr['min_total'] > 0 ? 'Dès ' . Helpers::price((float)$pr['min_total']) . '<br>' : ''?><?=$pr['expires_at'] ? 'Jusqu\'au ' . date('d/m/Y', strtotime($pr['expires_at'])) : 'Sans date limite'?></td>
        <td><?=(int)$pr['used']?><?=(int)$pr['max_uses'] > 0 ? ' / ' . (int)$pr['max_uses'] : ''?></td>
        <td style="white-space:nowrap">
          <form method="post" style="display:inline"><?=Auth::csrfField()?><input type="hidden" name="promo_id" value="<?=(int)$pr['id']?>"><button name="toggle_promo" class="btn btn-ghost btn-sm"><?=$pr['active'] ? 'Désactiver' : 'Activer'?></button></form>
          <form method="post" style="display:inline" onsubmit="return confirm('Supprimer ce code ?')"><?=Auth::csrfField()?><input type="hidden" name="promo_id" value="<?=(int)$pr['id']?>"><button name="delete_promo" class="btn btn-ghost btn-sm" aria-label="Supprimer"><?=Theme::icon('trash',15)?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<div class="ac">
  <div class="ac-header"><h2>Nouveau code</h2></div>
  <div class="ac-body">
    <form method="post">
      <?=Auth::csrfField()?>
      <div class="fg"><label>Code</label><input type="text" name="code" maxlength="40" required placeholder="Ex : PILOTE2027" style="text-transform:uppercase"></div>
      <div class="form-row">
        <div class="fg"><label>Réduction</label><input type="number" name="value" step="0.01" min="0" required placeholder="10"></div>
        <div class="fg"><label>En</label><select name="type"><option value="percent">%</option><option value="amount">€</option></select></div>
      </div>
      <div class="form-row">
        <div class="fg"><label>Achat minimum (€)</label><input type="number" name="min_total" step="0.01" min="0" placeholder="0"></div>
        <div class="fg"><label>Nombre d'utilisations</label><input type="number" name="max_uses" min="0" placeholder="Illimité"></div>
      </div>
      <div class="fg"><label>Valable jusqu'au <small style="font-weight:400;color:#94a3b8">(facultatif)</small></label><input type="date" name="expires_at"></div>
      <button type="submit" name="save_promo" class="btn btn-primary"><?=Theme::icon('plus',15)?> Créer le code</button>
    </form>
  </div>
</div>
</div>

<?php elseif($tab === 'delivery'): ?>
<div class="ac">
  <div class="ac-header"><h2><?=Theme::icon('settings',16)?> Réglages de la boutique</h2></div>
  <div class="ac-body">
    <form method="post" enctype="multipart/form-data">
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
        <div class="fg span2"><label>Paiement sur place / virement : instructions affichées au client</label>
          <textarea name="offline_info" rows="3" maxlength="600" placeholder="Ex : chèque à l'ordre du Motoclub Cabannais, espèces au club, ou virement IBAN FR76 ... en indiquant le numéro de commande"><?=Helpers::e(Config::get('shop_offline_info',''))?></textarea></div>
      </div>
      <h3 class="sh-h3">Stock et commandes</h3>
      <div class="form-row">
        <div class="fg"><label>Prévenir quand il reste</label><input type="number" name="low_stock" min="0" max="99" value="<?=Shop::lowThreshold()?>"><small style="color:#94a3b8">article(s) ou moins par taille (0 = jamais)</small></div>
        <div class="fg"><label>Annuler un paiement en ligne non fini après</label><input type="number" name="pending_hours" min="0" max="720" value="<?=(int)Config::get('shop_pending_hours','48')?>"><small style="color:#94a3b8">heures (0 = jamais). Les articles sont remis en vente et le client prévenu.</small></div>
      </div>
      <h3 class="sh-h3">Tailles et échanges</h3>
      <div class="fg"><label>Guide des tailles (affiché sur chaque produit qui a des tailles)</label>
        <?php $gImg = Config::get('shop_size_guide_img', ''); ?>
        <div class="sh-gimg" style="margin:0 0 .5rem"><span style="font-size:.8rem;color:#64748b">Une image (tableau des tailles) :</span><input type="file" name="size_guide_img_global" accept="image/*">
          <?php if ($gImg): ?><img src="<?=asset(Helpers::e($gImg))?>" alt=""><label><input type="checkbox" name="size_guide_img_global_rm" value="1"> Retirer l'image</label><?php endif; ?></div>
        <span style="font-size:.8rem;color:#64748b">et / ou un texte :</span>
        <textarea name="size_guide_global" rows="5" maxlength="5000" placeholder="Ex :&#10;S : tour de poitrine 88-96 cm&#10;M : 96-104 cm&#10;L : 104-112 cm&#10;Conseil : le maillot taille près du corps, prenez une taille au-dessus en cas de doute."><?=Helpers::e(Config::get('shop_size_guide',''))?></textarea></div>
      <label class="sh-check"><input type="checkbox" name="size_confirm" value="1" <?=Config::get('shop_size_confirm','0')==='1'?'checked':''?>>
        <span><strong>Pas d'échange de taille</strong><small>À la commande, le client coche « J'ai vérifié ma taille » avant de payer.</small></span></label>
      <div class="fg"><label>Phrase affichée sous le bouton « Ajouter au panier » <small style="font-weight:400;color:#94a3b8">(facultatif)</small></label>
        <input type="text" name="policy_note" maxlength="300" value="<?=Helpers::e(Config::get('shop_policy_note',''))?>" placeholder="Ex : Maillots vendus à prix coûtant pour soutenir le club. Ni échange ni reprise de taille."></div>
      <button type="submit" name="save_delivery_settings" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
    </form>
  </div>
</div>
<?php endif; ?>

<?php
?>

<style>
.sh-grid{display:grid;grid-template-columns:1fr 380px;gap:1.5rem;align-items:start}
@media(max-width:980px){.sh-grid{grid-template-columns:1fr}}
.page-head>div{flex-wrap:wrap}
.sh-nb{background:#ef4444;color:#fff;border-radius:99px;font-size:.7rem;font-weight:800;padding:.05rem .45rem;margin-left:.2rem}
.sh-todo{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:.6rem;padding:1rem}
.sh-step{display:flex;gap:.75rem;align-items:flex-start;border:1.5px solid #e2e8f0;border-radius:12px;padding:.8rem .9rem;text-decoration:none;color:#0f172a;background:#fff}
.sh-step:hover{border-color:#94a3b8}.sh-step b{display:block;font-size:.88rem}.sh-step small{display:block;color:#64748b;font-size:.78rem;line-height:1.45;margin-top:.15rem}
.sh-step-n{min-width:34px;height:34px;border-radius:10px;background:#f1f5f9;display:grid;place-items:center;font-weight:800;font-size:1rem}
.sh-step.hot{border-color:#fdba74;background:#fff7ed}.sh-step.hot .sh-step-n{background:#f97316;color:#fff}
.sh-st{display:inline-block;font-size:.74rem;font-weight:700;border-radius:99px;padding:.15rem .6rem;background:#f1f5f9;color:#475569}
.sh-st-pending{background:#fff7ed;color:#c2410c}.sh-st-paid{background:#eff6ff;color:#1d4ed8}.sh-st-shipped{background:#f0fdf4;color:#15803d}.sh-st-cancelled,.sh-st-refunded{background:#f1f5f9;color:#64748b}
.sh-next{margin:.35rem 0 0}.sh-more{margin-top:.3rem}.sh-more summary{cursor:pointer;font-size:.72rem;color:#64748b;list-style:none}.sh-more summary::-webkit-details-marker{display:none}.sh-more form{margin-top:.3rem}
.sh-open{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;border:1.5px solid #e2e8f0;border-radius:12px;padding:.4rem .5rem .4rem .75rem;background:#fff}
.sh-open form{margin:0}.sh-open b{font-size:.85rem}
.sh-dot{width:9px;height:9px;border-radius:50%;background:#94a3b8}.sh-open.on .sh-dot{background:#16a34a;box-shadow:0 0 0 3px #dcfce7}.sh-open.off{border-color:#fed7aa;background:#fff7ed}.sh-open.off .sh-dot{background:#f97316}
.sh-gimg{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;margin-top:.4rem}.sh-gimg img{height:64px;border-radius:8px;border:1px solid #e2e8f0}
.sh-gimg label{display:flex;gap:.35rem;align-items:center;font-size:.78rem;text-transform:none;font-weight:400}
.sh-warn{display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:10px;padding:.7rem 1rem;margin-bottom:1rem;font-size:.86rem}
.sh-ss-grid{display:flex;flex-wrap:wrap;gap:.5rem}
.sh-ss-grid label{display:flex;flex-direction:column;gap:.2rem;width:78px;text-transform:none;font-size:.75rem;font-weight:600}
.sh-ss-grid input{padding:.35rem .5rem}
.sh-track{display:grid;gap:.4rem;margin-top:.5rem;border-top:1px solid #e2e8f0;padding-top:.5rem}
.sh-track select,.sh-track input[type=text]{padding:.3rem .45rem;border:1px solid #e2e8f0;border-radius:6px;font-size:.78rem}
.sh-track label{display:flex;gap:.35rem;align-items:center;font-size:.74rem;text-transform:none;font-weight:400}
.sh-h3{font-size:.95rem;font-weight:700;margin:1.5rem 0 .75rem;padding-top:1rem;border-top:1px solid #f1f5f9}
.sh-check{display:flex;gap:.6rem;align-items:flex-start;margin:.25rem 0 1rem;cursor:pointer;text-transform:none;letter-spacing:normal}
.sh-check input{width:18px;height:18px;margin-top:.15rem;flex:none}
.sh-check small{display:block;color:#64748b;font-weight:400;font-size:.8rem}
.sh-rec{display:flex;flex-wrap:wrap;gap:.5rem;padding:.75rem 1rem;border-bottom:1px solid #f1f5f9;font-size:.82rem}
.sh-rec span{background:#f1f5f9;border-radius:8px;padding:.3rem .6rem}
.sh-gift{padding:.9rem 1rem;border-bottom:1px solid #f1f5f9}
.sh-gift summary{cursor:pointer;font-weight:700;font-size:.88rem;display:inline-flex;gap:.4rem;align-items:center}
.sh-gift form{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.6rem;margin-top:.75rem;align-items:end}
.sh-low{background:#eff6ff;border-color:#bfdbfe;color:#1e3a8a}
.sh-low a{text-decoration:none!important;background:#fff;border:1px solid #bfdbfe;border-radius:99px;padding:.1rem .55rem;font-weight:600}
.sh-warn a{font-weight:700;color:inherit;text-decoration:underline}
.sh-chips{display:flex;gap:.4rem;flex-wrap:wrap;padding:.75rem 1rem;border-bottom:1px solid #f1f5f9}
.sh-chips a{padding:.3rem .75rem;border-radius:99px;border:1.5px solid #e2e8f0;font-size:.8rem;color:#475569;text-decoration:none;font-weight:600}
.sh-chips a b{opacity:.6;font-weight:700;margin-left:.15rem}
.sh-chips a.on{background:var(--color-primary,#e3122d);border-color:var(--color-primary,#e3122d);color:#fff}
.sh-det-box{margin-top:.4rem;min-width:220px;font-size:.78rem;background:#f8fafc;border-radius:8px;padding:.5rem .65rem}
.sh-li{display:flex;justify-content:space-between;gap:.75rem;padding:.2rem 0}
.sh-li small{display:block;color:#64748b}
.sh-meta{border-top:1px solid #e2e8f0;margin-top:.35rem;padding-top:.35rem;display:grid;gap:.2rem;color:#334155}
.sh-img{position:relative;display:inline-flex;flex-direction:column;align-items:center;gap:.15rem;font-size:.68rem;color:#64748b;cursor:pointer;text-transform:none}
.sh-img img{height:52px;width:52px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0}
.sh-img input{position:absolute;top:2px;right:2px;width:15px;height:15px}
.sh-img:has(input:checked) img{opacity:.35;outline:2px solid #ef4444}
</style>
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
