<?php defined('CC_ROOT') || exit; // accès direct interdit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) { adminFlash('error','CSRF'); Helpers::redirect(u('/admin/shop')); }
Invoice::ensureVersions(); // colonne « référence » des produits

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

// Onglet Stock : mise à jour rapide des quantités d'un article (le type de stock de chaque pièce se règle dans la fiche produit)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_stock'])) {
    $sp = Database::one("SELECT * FROM cc_shop_products WHERE id=?", [(int)($_POST['product_id'] ?? 0)]);
    if ($sp) {
        $map = Shop::stockMap($sp); $in = (array)($_POST['q'] ?? []);
        foreach ($map as $l => $opts) foreach ($opts as $o => $n) {
            $v = ((array)($in[$l] ?? []))[$o] ?? null;
            if ($v !== null && trim((string)$v) !== '' && is_numeric($v)) $map[$l][$o] = max(0, (int)$v);
        }
        $glob = !empty($_POST['unlimited']) ? -1 : max(0, (int)($_POST['stock'] ?? 0));
        Database::run("UPDATE cc_shop_products SET stock=?, size_stock=? WHERE id=?", [$glob, $map ? json_encode($map, JSON_UNESCAPED_UNICODE) : null, (int)$sp['id']]);
        adminFlash('success', 'Stock de « ' . $sp['name'] . ' » enregistré.');
    }
    Helpers::redirect(u('/admin/shop?tab=stock') . '#p' . (int)($sp['id'] ?? 0));
}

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
        'ref'         => mb_substr(trim(strip_tags((string)($_POST['ref'] ?? ''))), 0, 60) ?: null,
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
    // Choix du produit (pièces) : libellé, type, options, obligatoire, guide des tailles et stock propres à chaque pièce
    $rows = (array)($_POST['v'] ?? []);
    if (!$rows && isset($_POST['variant_label'])) { // ancien formulaire
        foreach ((array)$_POST['variant_label'] as $i => $l) $rows[$i] = ['label' => $l, 'type' => $_POST['variant_type'][$i] ?? 'select',
            'options' => $_POST['variant_options'][$i] ?? '', 'required' => $_POST['variant_required'][$i] ?? '', 'stock' => $i === 0 ? (array)($_POST['size_stock'] ?? []) : []];
    }
    $oldImgs = [];
    foreach ($id ? (json_decode((string)Database::scalar("SELECT variants FROM cc_shop_products WHERE id=?", [$id]), true) ?: []) : [] as $og) if (!empty($og['guide_img'])) $oldImgs[] = (string)$og['guide_img'];
    $variantGroups = []; $stockMap = []; $seen = [];
    foreach ($rows as $k => $row) {
        if (!is_array($row)) continue;
        $label = trim(Helpers::sanitize($row['label'] ?? ''));
        if ($label === '') continue;
        $base = $label; $n = 2; while (isset($seen[mb_strtolower($label)])) $label = $base . ' ' . $n++; // libellés uniques (le stock y est rattaché)
        $seen[mb_strtolower($label)] = true;
        $type = in_array($row['type'] ?? '', ['select','multi','text','textarea'], true) ? $row['type'] : 'select';
        $opts = in_array($type, ['text','textarea'], true) ? [] : array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($row['options'] ?? ''))), 'strlen')));
        $g = ['label' => $label, 'type' => $type, 'options' => $opts, 'required' => !empty($row['required'])];
        if (in_array($type, ['select','multi'], true)) {
            $gt = mb_substr(trim(strip_tags((string)($row['guide'] ?? ''))), 0, 3000);
            $gi = in_array((string)($row['guide_cur'] ?? ''), $oldImgs, true) ? (string)$row['guide_cur'] : '';
            if (!empty($row['guide_rm'])) $gi = '';
            if (!empty($_FILES['v_guide_img']['tmp_name'][$k])) {
                $f = ['name' => $_FILES['v_guide_img']['name'][$k], 'type' => $_FILES['v_guide_img']['type'][$k], 'tmp_name' => $_FILES['v_guide_img']['tmp_name'][$k],
                      'error' => $_FILES['v_guide_img']['error'][$k], 'size' => $_FILES['v_guide_img']['size'][$k]];
                $up = Helpers::uploadImage($f, CC_ROOT . '/assets/uploads/shop', 10);
                if (!empty($up['success'])) $gi = 'assets/uploads/shop/' . $up['filename'];
            }
            if ($gt !== '') $g['guide'] = $gt;
            if ($gi !== '') $g['guide_img'] = $gi;
        }
        if ($type === 'select') {
            // Stock de la pièce : aucun / un seul pour toutes les tailles / un par taille (vide = sans limite)
            $mode = in_array($row['stock_mode'] ?? '', ['none','total','size'], true) ? $row['stock_mode'] : 'size';
            $st = [];
            if ($mode === 'total') {
                $tv = trim((string)($row['stock_total'] ?? ''));
                if ($tv !== '' && is_numeric($tv)) $st[Shop::TOTAL] = max(0, (int)$tv);
            } elseif ($mode === 'size') {
                foreach ($opts as $o) { $v = trim((string)(((array)($row['stock'] ?? []))[$o] ?? '')); if ($v !== '' && is_numeric($v)) $st[$o] = max(0, (int)$v); }
            }
            if ($st) { $stockMap[$label] = $st; $g['required'] = true; } // pièce suivie en stock = toujours à choisir
        }
        $variantGroups[] = $g;
    }
    $data['variants']   = $variantGroups ? json_encode($variantGroups, JSON_UNESCAPED_UNICODE) : null;
    $data['size_stock'] = $stockMap ? json_encode($stockMap, JSON_UNESCAPED_UNICODE) : null;
    // Images de guide retirées : fichier supprimé
    $keep = array_filter(array_column($variantGroups, 'guide_img'));
    foreach (array_diff($oldImgs, $keep) as $gone) if (preg_match('~^assets/uploads/shop/[\w.-]+$~', $gone) && is_file(CC_ROOT . '/' . $gone)) @unlink(CC_ROOT . '/' . $gone);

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
    // Une option par choix « liste » (ex. taille du haut + taille du pantalon)
    $gIn = (array)($_POST['gift_opt'] ?? []);
    if (!$gIn && isset($_POST['gift_variant'])) $gIn = [0 => $_POST['gift_variant']]; // ancien formulaire
    $gParts = []; $gErr = ''; $gMap = $gp ? Shop::stockMap($gp) : [];
    if ($gp) foreach (array_values(array_filter(json_decode($gp['variants'] ?? '[]', true) ?: [], fn($g) => ($g['type'] ?? 'select') === 'select' && !empty($g['options']))) as $gi => $gg) {
        $val = (string)($gIn[$gi] ?? '');
        if (!in_array($val, $gg['options'], true)) { $gErr = $gErr ?: 'Choisissez : ' . mb_strtolower($gg['label']) . '.'; continue; }
        $left = $gMap[$gg['label']][$val] ?? null;
        if ($left !== null && $left < $gq) $gErr = $gErr ?: 'Plus assez de « ' . $gp['name'] . ' » ' . Shop::pickName($gMap, $gg['label'], $val) . ' (reste ' . $left . ').';
        $gParts[] = $gg['label'] . ': ' . $val;
    }
    $gv = implode(' | ', $gParts);
    if (!$gu || !$gp) {
        adminFlash('error', 'Choisissez le membre et l\'article.');
    } elseif ($gErr !== '') {
        adminFlash('error', $gErr);
    } elseif ((int)$gp['stock'] !== -1 && (int)$gp['stock'] < $gq) {
        adminFlash('error', 'Stock insuffisant pour « ' . $gp['name'] . ' » (reste ' . (int)$gp['stock'] . ').');
    } else {
        $done = !empty($_POST['gift_done']);
        $item = ['product_id' => (int)$gp['id'], 'name' => $gp['name'], 'price' => 0, 'qty' => $gq, 'variant' => $gv];
        $addr = ['firstname' => $gu['firstname'], 'lastname' => $gu['lastname'], 'email' => $gu['email'], 'delivery' => 'pickup',
                 'pickup' => Shop::pickupText([$gp]), 'shipping_fee' => 0];
        $gid = Database::insert("INSERT INTO cc_shop_orders (user_id, status, payment_method, total, items, shipping_address, notes, created_at) VALUES (?,?,?,?,?,?,?,NOW())",
            [(int)$gu['id'], $done ? 'shipped' : 'paid', 'gift', 0, json_encode([$item], JSON_UNESCAPED_UNICODE), json_encode($addr, JSON_UNESCAPED_UNICODE),
             mb_substr(Helpers::sanitize($_POST['gift_note'] ?? ''), 0, 300) ?: 'Offert par le club']);
        Shop::takeStock((int)$gp['id'], $gq);
        Shop::moveStocks((int)$gp['id'], $gv, -$gq);
        Shop::logStatus((int)$gid, null, $done ? 'shipped' : 'paid', 'Article offert');
        if (class_exists('Community')) Community::notify((int)$gu['id'], 'order', 'Le club vous offre : ' . $gp['name'] . ($gv !== '' ? ' (' . str_replace(' | ', ', ', $gv) . ')' : '') . '.', '/membre/commandes');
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
            Shop::logStatus($oid, (string)$oo['status'], 'shipped', 'Colis : ' . Shop::CARRIERS[$ad['carrier']] . ' ' . $ad['tracking']);
            if (class_exists('Community')) Community::orderStatus($oid, 'shipped');
            if ($oo['email'] && (!class_exists('Notify') || Notify::on('member_order'))) {
                $url = Shop::trackingUrl($ad['carrier'], $ad['tracking']);
                try {
                    Mails::send('order_shipped', (string)$oo['email'], (string)$oo['firstname'], ['order_id' => $oid, 'carrier' => Shop::CARRIERS[$ad['carrier']], 'tracking' => $ad['tracking'],
                        'tracking_link' => $url ? '<p><a href="' . htmlspecialchars($url) . '">Suivre mon colis</a></p>' : '']);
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
        if ($prevS !== $s) Shop::logStatus($oid, $prevS, $s);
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
                    Mails::send('order_status', (string)$oo['email'], (string)$oo['firstname'], ['order_id' => $oid, 'total' => Helpers::price((float)$oo['total']), 'status' => $lbl, 'details' => $extra]);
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
    Shop::logStatus($oid, (string)$order['status'], $newStatus, $refundResult['status'] === 'paypal_ok' ? 'Remboursement ' . ($refundResult['provider'] ?? 'PayPal') . ' automatique' : ($wasPaid ? 'Remboursement à faire à la main' : ''));
    if (class_exists('Community')) Community::orderStatus($oid, $newStatus);

    // ── Envoyer l'email au client ─────────────────────────────
    if ($clientEmail) {
        $rows = [];
        foreach ($items as $it) $rows[] = [htmlspecialchars($it['name']), '×' . (int)$it['qty'], Helpers::price($it['price'] * $it['qty'])];
        $refundNote = '';
        if (!$wasPaid) {
            $refundNote = '<p style="color:#64748b">Aucun paiement n\'avait été reçu pour cette commande : il n\'y a rien à rembourser.</p>';
        } elseif ($refundResult['status'] === 'paypal_ok') {
            $refundNote = '<p style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:.875rem;color:#166534"><strong>Remboursement ' . ($refundResult['provider'] ?? 'PayPal') . ' effectué automatiquement.</strong> Le montant de <strong>' . $total . ' €</strong> sera recrédité sur votre moyen de paiement sous 3 à 10 jours ouvrés.</p>';
        } else {
            $refundNote = '<p style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:.875rem;color:#9a3412"><strong>Remboursement à traiter manuellement.</strong> Vous recevrez <strong>' . $total . ' €</strong> par ' . ($method === 'paypal' ? 'PayPal' : ($method === 'stripe' || $method === 'helloasso' ? 'remboursement sur votre carte' : 'virement bancaire')) . ' dans les prochains jours.</p>';
        }
        try {
            $ttl = $wasPaid ? 'Commande annulée et remboursée' : 'Commande annulée';
            Mails::send('order_cancelled', (string)$clientEmail, (string)$clientName, ['order_id' => $oid, 'cancel_title' => $ttl, 'total' => $total . ' €',
                'items' => Mails::itemsTable($rows, [[$wasPaid ? 'Total remboursé' : 'Total', $total . ' €']]), 'refund' => $refundNote]);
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
    <a href="<?=u('/admin/shop?tab=stock')?>"      class="btn <?=$tab==='stock'     ?'btn-primary':'btn-ghost'?>"><?=Theme::icon('box',16)?> Stock<?php if ($nLowTab = count(Shop::lowStock())): ?> <span class="sh-nb"><?=$nLowTab?></span><?php endif; ?></a>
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
  <?php foreach (array_slice($lowS, 0, 12) as $l): ?><a href="<?=u('/admin/shop?tab=stock')?>#p<?=(int)$l['id']?>"><?=Helpers::e($l['name'])?><?=$l['size']!=='' ? ' ' . Helpers::e($l['size']) : ''?> <b><?=$l['left']?></b></a><?php endforeach; ?>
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
          <td><?=$p['stock']===-1?'∞':$p['stock']?><?php $lmap = Shop::stockMap($p); foreach ($lmap as $ll => $lss): ?><br><small style="color:#64748b"><?=count($lmap) > 1 ? '<b>' . Helpers::e($ll) . '</b> : ' : ''?><?=Helpers::e(implode(' · ', array_map(fn($k, $v) => $k . ' ' . $v, array_keys($lss), $lss)))?></small><?php endforeach; ?></td>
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
        <div class="form-row">
          <div class="fg"><label>Nom *</label><input type="text" name="name" value="<?=Helpers::e($editProd['name']??'')?>" required></div>
          <div class="fg"><label>Référence <span style="text-transform:none;font-weight:400;color:#94a3b8">(facultatif, sur la facture)</span></label><input type="text" name="ref" maxlength="60" value="<?=Helpers::e($editProd['ref']??'')?>" placeholder="Ex. MAI-2027"></div>
        </div>
        <div class="fg"><label>Description</label><textarea name="description"><?=Helpers::e($editProd['description']??'')?></textarea></div>
        <div class="form-row">
          <div class="fg"><label>Prix (€)</label><input type="number" step="0.01" name="price" value="<?=Helpers::e($editProd['price']??'0')?>"></div>
          <div class="fg"><label>Stock</label><input type="number" name="stock" value="<?=($editProd['stock']??0)===-1?0:($editProd['stock']??0)?>"><label style="display:flex;align-items:center;gap:.35rem;margin-top:.25rem;text-transform:none;font-size:.8rem"><input type="checkbox" name="unlimited" <?=($editProd['stock']??0)===-1?'checked':''?>> Stock illimité</label></div>
          <small class="span2" style="color:#64748b;display:block;margin-top:-.4rem">Stock = nombre d'articles complets (cochez « illimité » si vous gérez plutôt le stock pièce par pièce, plus bas). Le stock de chaque pièce ou de chaque taille se règle dans « Caractéristiques du produit », ou dans l'onglet Stock.</small>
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
          <div style="font-size:.75rem;color:#64748b;margin:-.3rem 0 .625rem;line-height:1.5">
            <strong>Tenue en plusieurs pièces</strong> (ex. haut + pantalon) : ajoutez un choix par pièce (« Taille haut », « Taille pantalon »).
            Chaque pièce a son propre stock et son propre guide des tailles. Les pièces sont reliées : une tenue vendue retire 1 du haut ET 1 du pantalon dans les tailles choisies.
          </div>
          <?php
          // Un bloc par choix (pièce). $k = clé du bloc (index, ou __K__ pour le modèle ajouté en JS)
          $vRow = function ($k, array $vg, array $stock) {
              $t = $vg['type'] ?? 'select'; $isFree = in_array($t, ['text','textarea'], true);
              $opts = $vg['options'] ?? []; $gImg = (string)($vg['guide_img'] ?? '');
              ob_start(); ?>
            <div class="variant-row vr" data-k="<?=$k?>">
              <div class="vr-head">
                <input type="text" name="v[<?=$k?>][label]" value="<?=Helpers::e($vg['label']??'')?>" class="input-std" placeholder="Titre (ex : Taille, Taille pantalon, Prénom à floquer…)">
                <select name="v[<?=$k?>][type]" class="input-std vr-type">
                  <?php foreach (['select'=>'Choix unique','multi'=>'Choix multiple','text'=>'Texte libre','textarea'=>'Texte long'] as $tv => $tl): ?>
                  <option value="<?=$tv?>" <?=$t===$tv?'selected':''?>><?=$tl?></option><?php endforeach; ?>
                </select>
                <button type="button" class="vr-del" aria-label="Retirer ce choix"><?=Theme::icon('trash',15)?></button>
              </div>
              <div class="vr-opts" <?=$isFree?'hidden':''?>>
                <input type="text" name="v[<?=$k?>][options]" value="<?=Helpers::e(implode(', ', $opts))?>" class="input-std vr-optin" placeholder="Options séparées par une virgule (ex : XS, S, M, L, XL)">
              </div>
              <label class="vr-req"><input type="checkbox" name="v[<?=$k?>][required]" value="1" <?=!empty($vg['required'])?'checked':''?>> Obligatoire <small class="vr-req-auto">(d'office : pièce avec stock)</small></label>
              <?php $mode = !$stock ? 'none' : (array_key_exists(Shop::TOTAL, $stock) ? 'total' : 'size'); ?>
              <details class="vr-box vr-stock-box" <?=$t!=='select'?'hidden':''?> <?=$stock?'open':''?>>
                <summary><?=Theme::icon('box',14)?> Stock de cette pièce <small class="vr-mode-txt"></small></summary>
                <div class="vr-modes">
                  <label><input type="radio" name="v[<?=$k?>][stock_mode]" value="none" <?=$mode==='none'?'checked':''?>><span><b>Pas de stock</b><small>Toujours disponible</small></span></label>
                  <label><input type="radio" name="v[<?=$k?>][stock_mode]" value="total" <?=$mode==='total'?'checked':''?>><span><b>Un stock pour la pièce</b><small>Toutes tailles confondues</small></span></label>
                  <label><input type="radio" name="v[<?=$k?>][stock_mode]" value="size" <?=$mode==='size'?'checked':''?>><span><b>Un stock par taille</b><small>Ex : 5 en 32, 8 en 33</small></span></label>
                </div>
                <div class="vr-total" <?=$mode!=='total'?'hidden':''?>><label><span>Quantité en stock</span><input type="number" min="0" name="v[<?=$k?>][stock_total]" value="<?=$mode==='total' ? (int)$stock[Shop::TOTAL] : ''?>" placeholder="0"></label></div>
                <div class="vr-stock" <?=$mode!=='size'?'hidden':''?> data-stock="<?=Helpers::e(json_encode($mode==='size' ? $stock : new stdClass, JSON_UNESCAPED_UNICODE))?>"></div>
              </details>
              <details class="vr-box vr-guide-box" <?=$isFree?'hidden':''?> <?=(!empty($vg['guide']) || $gImg !== '')?'open':''?>>
                <summary><?=Theme::icon('info',14)?> Guide des tailles de ce choix <small>(facultatif)</small></summary>
                <div class="vr-guide">
                  <textarea name="v[<?=$k?>][guide]" rows="3" maxlength="3000" class="input-std" placeholder="Ex : 38 = tour de taille 76 cm, 40 = 80 cm…"><?=Helpers::e($vg['guide'] ?? '')?></textarea>
                  <div class="sh-gimg"><span style="font-size:.8rem;color:#64748b">ou / et une image :</span><input type="file" name="v_guide_img[<?=$k?>]" accept="image/*">
                    <?php if ($gImg !== ''): ?><input type="hidden" name="v[<?=$k?>][guide_cur]" value="<?=Helpers::e($gImg)?>"><img src="<?=asset(Helpers::e($gImg))?>" alt=""><label><input type="checkbox" name="v[<?=$k?>][guide_rm]" value="1"> Retirer l'image</label><?php endif; ?></div>
                </div>
              </details>
            </div>
          <?php return ob_get_clean(); };
          $pMap = $editProd ? Shop::stockMap($editProd) : [];
          ?>
          <div id="variants-list" style="display:flex;flex-direction:column;gap:.625rem">
            <?php foreach (json_decode($editProd['variants']??'[]', true) ?: [] as $i => $vg) echo $vRow($i, $vg, $pMap[$vg['label'] ?? ''] ?? []); ?>
          </div>
          <template id="vr-tpl"><?=$vRow('__K__', ['required' => true], [])?></template>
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

<?php elseif($tab === 'stock'): ?>
<?php $th = Shop::lowThreshold(); $stProds = Database::all("SELECT * FROM cc_shop_products ORDER BY published DESC, name"); ?>
<div class="st-help"><?=Theme::icon('info',16)?> <span>Modifiez les quantités puis cliquez <b>Enregistrer</b>. <b>Articles complets</b> = nombre total d'articles vendables (cochez « Illimité » si vous gérez plutôt pièce par pièce).
  Pour une tenue (haut + pantalon), chaque pièce a son stock : s'il ne reste plus aucun haut, la tenue n'est plus vendable. Le type de stock d'une pièce (aucun, un pour la pièce, un par taille) se choisit dans « Modifier la fiche ».</span></div>
<?php if (!$stProds): ?><div class="ac"><div class="ac-body" style="color:#64748b">Aucun article pour l'instant.</div></div><?php endif; ?>
<div class="st-list">
<?php foreach ($stProds as $sp):
  $map = Shop::stockMap($sp);
  $groups = array_values(array_filter(json_decode($sp['variants'] ?? '[]', true) ?: [], fn($g) => ($g['type'] ?? 'select') === 'select' && !empty($g['options'])));
  $missing = ''; foreach ($groups as $g) if (Shop::pieceOut($map, $g)) $missing = (string)$g['label'];
  $out = (int)$sp['stock'] === 0 || $missing !== '';
?>
  <form method="post" class="ac st-card" id="p<?=(int)$sp['id']?>">
    <?=Auth::csrfField()?><input type="hidden" name="product_id" value="<?=(int)$sp['id']?>">
    <div class="st-head">
      <div><b><?=Helpers::e($sp['name'])?></b><?php if (empty($sp['published'])): ?> <span class="st-tag">Brouillon</span><?php endif; ?>
        <div class="st-state <?=$out ? 'out' : 'ok'?>"><?=$out ? ($missing !== '' ? 'Épuisé : plus de « ' . Helpers::e($missing) . ' », l\'article ne peut pas être vendu' : 'Épuisé') : 'En vente'?></div></div>
      <a href="<?=u('/admin/shop?tab=products&edit='.(int)$sp['id'])?>" class="btn btn-ghost btn-sm">Modifier la fiche</a>
    </div>
    <div class="st-row">
      <span class="st-lbl">Articles complets</span>
      <div class="st-cells"><label class="st-cell"><input type="number" min="0" name="stock" value="<?=(int)$sp['stock'] === -1 ? '' : (int)$sp['stock']?>" placeholder="-"></label>
        <label class="st-unl"><input type="checkbox" name="unlimited" value="1" <?=(int)$sp['stock'] === -1 ? 'checked' : ''?>> Illimité</label></div>
    </div>
    <?php foreach ($groups as $g): $l = (string)$g['label']; $m = $map[$l] ?? []; ?>
    <div class="st-row">
      <span class="st-lbl"><?=Helpers::e($l)?><small><?=!$m ? 'pas de stock suivi' : (array_key_exists(Shop::TOTAL, $m) ? 'un stock pour la pièce' : 'un stock par taille')?></small></span>
      <div class="st-cells">
        <?php if (!$m): ?><span class="st-none">Toujours disponible</span>
        <?php elseif (array_key_exists(Shop::TOTAL, $m)): $n = (int)$m[Shop::TOTAL]; ?>
          <label class="st-cell <?=$n <= 0 ? 'zero' : ($th && $n <= $th ? 'low' : '')?>"><span>Toutes tailles</span><input type="number" min="0" name="q[<?=Helpers::e($l)?>][<?=Shop::TOTAL?>]" value="<?=$n?>"></label>
        <?php else: foreach ($g['options'] as $o): $tracked = array_key_exists($o, $m); $n = $tracked ? (int)$m[$o] : null; ?>
          <label class="st-cell <?=$tracked ? ($n <= 0 ? 'zero' : ($th && $n <= $th ? 'low' : '')) : 'free'?>"><span><?=Helpers::e($o)?></span>
            <?php if ($tracked): ?><input type="number" min="0" name="q[<?=Helpers::e($l)?>][<?=Helpers::e($o)?>]" value="<?=$n?>"><?php else: ?><em>sans limite</em><?php endif; ?></label>
        <?php endforeach; endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <div class="st-foot"><button type="submit" name="save_stock" value="1" class="btn btn-primary btn-sm"><?=Theme::icon('save',15)?> Enregistrer</button></div>
  </form>
<?php endforeach; ?>
</div>
<style>
.st-help{display:flex;gap:.55rem;align-items:flex-start;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;border-radius:10px;padding:.7rem .85rem;font-size:.83rem;line-height:1.5;margin-bottom:1rem}
.st-help svg{flex:none;margin-top:.15rem}
.st-list{display:flex;flex-direction:column;gap:.85rem}
.st-card{padding:1rem 1.1rem;margin:0;scroll-margin-top:90px}
.st-card:target{outline:2px solid var(--color-primary,#dc2626)}
.st-head{display:flex;justify-content:space-between;gap:.75rem;align-items:flex-start;margin-bottom:.6rem}
.st-head b{font-size:1rem}
.st-tag{font-size:.7rem;background:#f1f5f9;color:#64748b;border-radius:999px;padding:.1rem .5rem;margin-left:.3rem}
.st-state{font-size:.78rem;font-weight:600;margin-top:.2rem}
.st-state.ok{color:#15803d}.st-state.out{color:#dc2626}
.st-row{display:flex;gap:.75rem;align-items:center;padding:.55rem 0;border-top:1px solid #f1f5f9}
.st-lbl{width:170px;flex:none;font-size:.84rem;font-weight:600;color:#334155;display:flex;flex-direction:column}
.st-lbl small{font-weight:400;color:#94a3b8;font-size:.72rem}
.st-cells{display:flex;flex-wrap:wrap;gap:.4rem;align-items:flex-end}
.st-card .st-cell{display:flex;flex-direction:column;align-items:center;gap:.15rem;font-size:.72rem;font-weight:700;color:#475569;margin:0;text-transform:none;letter-spacing:0}
.st-card .st-cell input{width:64px;text-align:center;padding:.4rem .3rem;border:1.5px solid #e2e8f0;border-radius:7px;font-size:.9rem;font-weight:600}
.st-card .st-cell.low input{border-color:#f59e0b;background:#fffbeb}
.st-card .st-cell.zero input{border-color:#fca5a5;background:#fef2f2;color:#dc2626}
.st-cell.free em{font-style:normal;font-weight:500;color:#94a3b8;font-size:.72rem;height:34px;display:flex;align-items:center}
.st-card .st-unl{display:flex;align-items:center;gap:.35rem;font-size:.8rem;color:#475569;margin:0 0 .45rem .3rem;text-transform:none;letter-spacing:0;font-weight:500}
.st-card .st-unl input{width:auto!important;margin:0}
.st-none{font-size:.8rem;color:#94a3b8}
.st-foot{display:flex;justify-content:flex-end;padding-top:.6rem;border-top:1px solid #f1f5f9}
@media(max-width:640px){.st-row{flex-direction:column;align-items:flex-start;gap:.4rem}.st-lbl{width:auto}.st-head{flex-direction:column}.st-foot .btn{width:100%;justify-content:center}}
</style>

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
$hist = Shop::history(array_column($orders, 'id')); // qui a changé quoi, et quand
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
          $gm = Shop::stockMap($gp); $ggs = [];
          foreach (json_decode($gp['variants'] ?? '[]', true) ?: [] as $gg) if (($gg['type'] ?? 'select') === 'select' && !empty($gg['options'])) {
              $gs = $gm[$gg['label']] ?? [];
              $ggs[] = ['label' => $gg['label'], 'opts' => array_map(fn($o) => ['v' => $o, 'l' => $o . (array_key_exists($o, $gs) ? ' (' . $gs[$o] . ' en stock)' : ''), 'out' => array_key_exists($o, $gs) && $gs[$o] <= 0], $gg['options'])];
          } ?>
          <option value="<?=(int)$gp['id']?>" data-groups="<?=Helpers::e(json_encode($ggs, JSON_UNESCAPED_UNICODE))?>"><?=Helpers::e($gp['name'])?><?=(int)$gp['stock']!==-1?' (stock '.(int)$gp['stock'].')':''?></option>
        <?php endforeach; ?></select></div>
      <div id="gift-size-box" style="display:contents"></div>
      <div class="fg" style="margin:0"><label>Quantité</label><input type="number" name="gift_qty" value="1" min="1" max="50"></div>
      <label class="sh-check" style="margin:0"><input type="checkbox" name="gift_done" value="1" checked><span>Déjà remis</span></label>
      <button type="submit" name="give_item" class="btn btn-primary btn-sm"><?=Theme::icon('check',15)?> Enregistrer</button>
    </form>
    <script>
    (function(){
      var p = document.querySelector('select[name=gift_product]'), box = document.getElementById('gift-size-box');
      if (!p || !box) return;
      // Un menu par choix de l'article (ex. taille du haut, taille du pantalon)
      p.addEventListener('change', function(){
        var o = p.options[p.selectedIndex], groups = [];
        try { groups = JSON.parse(o.dataset.groups || '[]'); } catch(e) {}
        box.innerHTML = '';
        groups.forEach(function(g, i){
          var w = document.createElement('div'), l = document.createElement('label'), s = document.createElement('select');
          w.className = 'fg'; w.style.margin = '0'; l.textContent = g.label;
          s.name = 'gift_opt[' + i + ']'; s.required = true; s.add(new Option('Choisir...', ''));
          g.opts.forEach(function(x){ var op = new Option(x.l, x.v); op.disabled = !!x.out; s.add(op); });
          w.appendChild(l); w.appendChild(s); box.appendChild(w);
        });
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
          <?php if (!empty($hist[(int)$o['id']])): $lh = $hist[(int)$o['id']][0]; ?><div class="sh-who"><?=Helpers::e(Shop::logLine($lh))?></div><?php endif; ?>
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
            <?php if (!empty($hist[(int)$o['id']])): ?>
            <div class="sh-hist"><strong>Historique</strong>
              <?php foreach ($hist[(int)$o['id']] as $h): ?>
              <div><b><?=Helpers::e(Shop::statusLabel((string)$h['to_status'], $dlv))?></b> <?=Helpers::e(Shop::logLine($h))?><?php if ($h['detail']): ?><small><?=Helpers::e($h['detail'])?></small><?php endif; ?></div>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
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
.sh-who{font-size:.7rem;color:#64748b;margin-top:.2rem;line-height:1.35;max-width:190px}
.sh-hist{border-top:1px solid #e2e8f0;margin-top:.45rem;padding-top:.45rem;display:grid;gap:.3rem;font-size:.78rem;color:#334155}
.sh-hist>div{padding-left:.6rem;border-left:2px solid #e2e8f0}.sh-hist small{display:block;color:#94a3b8}
.sh-img{position:relative;display:inline-flex;flex-direction:column;align-items:center;gap:.15rem;font-size:.68rem;color:#64748b;cursor:pointer;text-transform:none}
.sh-img img{height:52px;width:52px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0}
.sh-img input{position:absolute;top:2px;right:2px;width:15px;height:15px}
.sh-img:has(input:checked) img{opacity:.35;outline:2px solid #ef4444}
.vr{background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:10px;padding:.875rem;display:flex;flex-direction:column;gap:.5rem}
.vr-head{display:flex;gap:.5rem;align-items:center}
.vr-head input{flex:1;min-width:0}
.vr-type{width:auto!important;flex-shrink:0}
.vr-del{display:grid;place-items:center;background:#fee2e2;border:1.5px solid #fecaca;border-radius:8px;color:#dc2626;cursor:pointer;width:38px;height:38px;flex-shrink:0}
.vr .vr-req{display:flex!important;align-items:center;justify-content:flex-start;gap:.45rem;font-size:.82rem;font-weight:500;color:#334155;cursor:pointer;text-transform:none!important;letter-spacing:0!important;margin:0}
.vr .vr-req input{width:auto!important;margin:0;flex:none}
.vr .vr-req-auto{color:#94a3b8;font-weight:400;font-size:.74rem;display:none}
.vr.has-stock .vr-req-auto{display:inline}
.vr-box{background:#fff;border:1px solid #e2e8f0;border-radius:8px}
.vr-box summary{cursor:pointer;list-style:none;padding:.5rem .7rem;font-size:.8rem;font-weight:600;color:#334155;display:flex;align-items:center;gap:.4rem}
.vr-box summary::-webkit-details-marker{display:none}
.vr-box summary small{font-weight:400;color:#94a3b8}
.vr-stock{display:flex;flex-wrap:wrap;gap:.4rem;padding:0 .7rem .7rem}
.vr-stock[hidden],.vr-total[hidden]{display:none}
.vr-modes{display:grid;grid-template-columns:repeat(3,1fr);gap:.4rem;padding:0 .7rem .6rem}
.vr .vr-modes label{display:flex;gap:.45rem;align-items:flex-start;border:1.5px solid #e2e8f0;border-radius:8px;padding:.5rem .55rem;cursor:pointer;text-transform:none;letter-spacing:0;margin:0;font-weight:400}
.vr .vr-modes input{width:auto!important;margin:.15rem 0 0;flex:none;accent-color:var(--color-primary,#dc2626)}
.vr-modes span{display:flex;flex-direction:column;line-height:1.25}
.vr-modes b{font-size:.78rem;color:#1e293b}
.vr-modes small{font-size:.7rem;color:#94a3b8}
.vr .vr-modes label:has(input:checked){border-color:var(--color-primary,#dc2626);background:color-mix(in srgb,var(--color-primary,#dc2626) 6%,#fff)}
.vr-total{padding:0 .7rem .7rem}
.vr .vr-total label{display:flex;align-items:center;gap:.6rem;font-size:.8rem;font-weight:600;color:#475569;text-transform:none;letter-spacing:0;margin:0}
.vr .vr-total input{width:90px!important;text-align:center;padding:.4rem;border:1.5px solid #e2e8f0;border-radius:6px}
@media(max-width:600px){.vr-modes{grid-template-columns:1fr}}
.vr-stock label{display:flex;flex-direction:column;align-items:center;gap:.2rem;font-size:.75rem;font-weight:600;color:#475569;text-transform:none}
.vr-stock input{width:64px;text-align:center;padding:.35rem;border:1.5px solid #e2e8f0;border-radius:6px}
.vr-guide{padding:0 .7rem .7rem;display:flex;flex-direction:column;gap:.5rem}
@media(max-width:600px){.vr-head{flex-wrap:wrap}.vr-head input{flex-basis:100%}.vr-type{flex:1}}
</style>
<script>
// Choix du produit : un bloc par pièce (options, stock par option, guide des tailles)
function vrSync(row) {
  var t = row.querySelector('.vr-type').value, free = (t === 'text' || t === 'textarea');
  row.querySelector('.vr-opts').hidden = free;
  row.querySelector('.vr-guide-box').hidden = free;
  row.querySelector('.vr-stock-box').hidden = (t !== 'select');
  // une case de stock par option, valeurs conservées
  var box = row.querySelector('.vr-stock'), k = row.dataset.k, cur = {};
  try { cur = JSON.parse(box.dataset.stock || '{}'); } catch (e) {}
  box.querySelectorAll('input').forEach(function (i) { cur[i.dataset.o] = i.value; });
  box.dataset.stock = JSON.stringify(cur);
  box.innerHTML = '';
  row.querySelector('.vr-optin').value.split(',').map(function (o) { return o.trim(); }).filter(Boolean).forEach(function (o) {
    var l = document.createElement('label'), sp = document.createElement('span'), i = document.createElement('input');
    sp.textContent = o; i.type = 'number'; i.min = '0'; i.placeholder = '-'; i.dataset.o = o;
    i.name = 'v[' + k + '][stock][' + o + ']';
    if (cur[o] !== undefined && cur[o] !== null) i.value = cur[o];
    l.appendChild(sp); l.appendChild(i); box.appendChild(l);
  });
  if (!box.children.length) box.innerHTML = '<small style="color:#94a3b8">Écrivez d\'abord les options ci-dessus.</small>';
  vrReq(row);
}
// Une pièce avec un stock est forcément obligatoire (pas de tenue vendue sans le pantalon)
function vrReq(row) {
  var m = row.querySelector('.vr-modes input:checked'), mode = m ? m.value : 'none';
  row.querySelector('.vr-total').hidden = mode !== 'total';
  row.querySelector('.vr-stock').hidden = mode !== 'size';
  row.querySelector('.vr-mode-txt').textContent = {none: '(pas suivi)', total: '(un stock pour la pièce)', size: '(un stock par taille)'}[mode];
  var has = row.querySelector('.vr-type').value === 'select' && mode !== 'none';
  var c = row.querySelector('.vr-req input');
  row.classList.toggle('has-stock', has);
  if (has) c.checked = true;
  c.disabled = false; c.onclick = has ? function () { return false; } : null;
}
function buildVariantRow(type, label, opts) {
  var list = document.getElementById('variants-list'), tpl = document.getElementById('vr-tpl');
  var k = 'n' + Date.now().toString(36) + Math.floor(Math.random() * 1000);
  var w = document.createElement('div'); w.innerHTML = tpl.innerHTML.split('__K__').join(k);
  var row = w.firstElementChild;
  row.querySelector('.vr-type').value = type || 'select';
  if (label) row.querySelector('input[name$="[label]"]').value = label;
  if (opts) row.querySelector('.vr-optin').value = opts;
  list.appendChild(row); vrSync(row);
  row.querySelector('input[name$="[label]"]').focus();
}
function addVariantRow(type)           { buildVariantRow(type, "", ""); }
function addVariantPreset(label, opts) { buildVariantRow("select", label, opts); }
function addVariant()                  { buildVariantRow("select", "", ""); }
function addPreset(l, o)               { buildVariantRow("select", l, o); }

document.addEventListener("DOMContentLoaded", function() {
  document.querySelectorAll('#variants-list .vr').forEach(vrSync);
  document.addEventListener("click", function(e) {
    var del = e.target.closest(".vr-del");
    if (del) { del.closest(".vr").remove(); return; }
    var btn = e.target.closest(".vr-add");
    if (!btn) return;
    buildVariantRow(
      btn.dataset.vtype  || "select",
      btn.dataset.vlabel || "",
      btn.dataset.vopts  || ""
    );
  });
  document.addEventListener("change", function(e) { var r = e.target.closest(".vr"); if (r && (e.target.matches(".vr-type") || e.target.matches(".vr-optin"))) vrSync(r); if (r && e.target.closest(".vr-modes")) vrReq(r); });
  document.addEventListener("input", function(e) { var r = e.target.closest(".vr"); if (r && e.target.matches(".vr-optin")) vrSync(r); if (r && e.target.closest(".vr-stock")) vrReq(r); });
});
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
