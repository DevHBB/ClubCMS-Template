<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Boutique : prix, options payantes, livraison, stock.
 * Tout ce qui touche à l'argent est recalculé ici côté serveur
 * (le navigateur n'envoie que des choix, jamais des prix).
 */
class Shop
{
    /** Supplément écrit à la fin d'une option : « XXL +3 », « Flocage +5 € » */
    public static function supplement(string $opt): float
    {
        return preg_match('/\+\s*(\d+(?:[.,]\d{1,2})?)\s*(?:€|eur|euros?)?\s*$/iu', $opt, $m)
            ? round((float)str_replace(',', '.', $m[1]), 2) : 0.0;
    }

    /**
     * Vérifie les options choisies contre la fiche produit.
     * Retourne [texte propre, supplément] ou ['error' => message].
     */
    public static function checkVariant(array $product, string $raw): array
    {
        $groups = json_decode($product['variants'] ?? '[]', true) ?: [];
        $chosen = [];
        foreach (array_filter(array_map('trim', explode(' | ', $raw))) as $part) {
            $pos = mb_strpos($part, ': ');
            if ($pos === false) return ['error' => 'Option invalide'];
            $chosen[mb_substr($part, 0, $pos)] = trim(mb_substr($part, $pos + 2));
        }
        $out = []; $extra = 0.0; $known = []; $smap = self::stockMap($product);
        foreach ($groups as $g) {
            $label = (string)($g['label'] ?? '');
            if ($label === '') continue;
            $known[$label] = true;
            $type  = $g['type'] ?? 'select';
            $val   = $chosen[$label] ?? '';
            if ($val === '') {
                // Une pièce suivie en stock (ex. pantalon d'une tenue) est toujours obligatoire : on ne vend pas le haut sans le pantalon
                if (!empty($g['required']) || isset($smap[$label])) return ['error' => 'Veuillez choisir : ' . $label];
                continue;
            }
            if ($type === 'text' || $type === 'textarea') {
                $val = mb_substr(preg_replace('/\s+/u', ' ', strip_tags($val)), 0, 200);
                $out[] = $label . ': ' . $val;
                continue;
            }
            $opts = array_map('strval', $g['options'] ?? []);
            $vals = $type === 'multi' ? array_map('trim', explode(', ', $val)) : [$val];
            $ssz = $type === 'select' ? ($smap[$label] ?? []) : [];
            foreach ($vals as $v) {
                if (!in_array($v, $opts, true)) return ['error' => 'Option indisponible : ' . $label];
                $left = self::optLeft($smap, $label, $v);
                if ($left !== null && $left <= 0) return ['error' => $label . (array_key_exists(self::TOTAL, $ssz) ? '' : ' ' . $v) . ' : épuisé'];
                $extra += self::supplement($v);
            }
            $out[] = $label . ': ' . implode(', ', $vals);
        }
        foreach (array_keys($chosen) as $l) if (!isset($known[$l])) return ['error' => 'Option invalide'];
        return [implode(' | ', $out), round($extra, 2)];
    }

    /**
     * Relit le panier en base : prix à jour, produits encore en vente, stock suffisant.
     * Retourne ['lines' => [...], 'subtotal' => x, 'errors' => [...], 'products' => [id => row]]
     */
    public static function cart(): array
    {
        $lines = []; $errors = []; $products = []; $subtotal = 0.0; $needs = []; $sizeNeeds = [];
        foreach ($_SESSION['cart'] ?? [] as $key => $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $p = $products[$pid] ?? ($products[$pid] = Database::one("SELECT * FROM cc_shop_products WHERE id=? AND published=1", [$pid]));
            if (!$p) { $errors[] = '« ' . ($it['name'] ?? 'Article') . ' » n\'est plus en vente.'; unset($products[$pid]); continue; }
            $chk = self::checkVariant($p, (string)($it['variant'] ?? ''));
            if (isset($chk['error'])) { $errors[] = $p['name'] . ' : ' . $chk['error']; continue; }
            $qty  = max(1, min(99, (int)($it['qty'] ?? 1)));
            $unit = round((float)$p['price'] + $chk[1], 2);
            $needs[$pid] = ($needs[$pid] ?? 0) + $qty;
            foreach (self::picks($p, $chk[0]) as $pl => $pv) $sizeNeeds[$pid][$pl][$pv] = ($sizeNeeds[$pid][$pl][$pv] ?? 0) + $qty;
            $lines[$key] = array_merge($it, ['name' => $p['name'], 'price' => $unit, 'qty' => $qty, 'variant' => $chk[0]]);
            $subtotal += $unit * $qty;
        }
        foreach ($needs as $pid => $n) {
            $st = (int)$products[$pid]['stock'];
            if ($st !== -1 && $n > $st) $errors[] = $st > 0
                ? '« ' . $products[$pid]['name'] . ' » : il n\'en reste que ' . $st . '.'
                : '« ' . $products[$pid]['name'] . ' » est épuisé.';
        }
        foreach ($sizeNeeds as $pid => $groupsNeed) {
            $map = self::stockMap($products[$pid]);
            foreach ($groupsNeed as $pl => $sizes) foreach ($sizes as $sz => $n) {
                $left = $map[$pl][$sz] ?? 0; $what = self::pickName($map, $pl, $sz);
                if ($n > $left) $errors[] = $left > 0
                    ? '« ' . $products[$pid]['name'] . ' » ' . $what . ' : il n\'en reste que ' . $left . '.'
                    : '« ' . $products[$pid]['name'] . ' » ' . $what . ' est épuisé.';
            }
        }
        return ['lines' => $lines, 'subtotal' => round($subtotal, 2), 'errors' => $errors, 'products' => $products];
    }

    /* ── Stock par pièce ──
       Chaque choix « liste » (ex. Taille haut, Taille pantalon) peut avoir son propre stock par option.
       Les pièces d'un même article sont reliées : une vente retire 1 dans chaque pièce choisie.
       size_stock = {"Taille haut": {"S": 3, "M": 5}, "Taille pantalon": {"38": 2}}
       (ancien format {"S": 3} = stock du premier choix liste, relu automatiquement) */

    /** Clé du stock unique d'une pièce (toutes tailles confondues) */
    public const TOTAL = '__total';

    /** Reste en stock pour une option d'une pièce (null = pas suivi) */
    public static function optLeft(array $map, string $label, string $opt): ?int
    {
        if (!isset($map[$label])) return null;
        if (array_key_exists(self::TOTAL, $map[$label])) return (int)$map[$label][self::TOTAL];
        return array_key_exists($opt, $map[$label]) ? (int)$map[$label][$opt] : null;
    }

    /** Pièce entièrement épuisée (plus aucune taille disponible) ? */
    public static function pieceOut(array $map, array $g): bool
    {
        $l = (string)($g['label'] ?? ''); $opts = $g['options'] ?? [];
        if (!isset($map[$l]) || !$opts) return false;
        foreach ($opts as $o) { $left = self::optLeft($map, $l, (string)$o); if ($left === null || $left > 0) return false; }
        return true;
    }

    /** Article invendable : stock à 0, ou une de ses pièces n'a plus aucune taille */
    public static function soldOut(array $p): bool
    {
        if ((int)($p['stock'] ?? -1) === 0) return true;
        $map = self::stockMap($p);
        if (!$map) return false;
        foreach (json_decode($p['variants'] ?? '[]', true) ?: [] as $g) if (($g['type'] ?? 'select') === 'select' && self::pieceOut($map, $g)) return true;
        return false;
    }

    /** Premier choix « liste » du produit (affiché en pastilles sur la carte) */
    public static function sizeGroup(array $p): ?array
    {
        foreach (json_decode($p['variants'] ?? '[]', true) ?: [] as $g) {
            if (($g['type'] ?? 'select') === 'select' && !empty($g['options'])) return $g;
        }
        return null;
    }

    /** Stock suivi par pièce : [libellé du choix => [option => quantité]] */
    public static function stockMap(array $p): array
    {
        $s = json_decode($p['size_stock'] ?? '', true);
        if (!is_array($s) || !$s) return [];
        if (!is_array(reset($s))) { // ancien format
            $g = self::sizeGroup($p);
            return $g ? [(string)$g['label'] => array_map('intval', $s)] : [];
        }
        $out = [];
        foreach ($s as $l => $m) if (is_array($m) && $m) $out[(string)$l] = array_map('intval', $m);
        return $out;
    }

    /** Stock du premier choix liste (pastilles de taille du catalogue) */
    public static function sizeStock(array $p): array
    {
        $g = self::sizeGroup($p);
        return $g ? (self::stockMap($p)[(string)$g['label']] ?? []) : [];
    }

    /** Options suivies choisies dans le texte des options : [libellé => option] */
    public static function picks(array $p, string $variant): array
    {
        $map = self::stockMap($p);
        if (!$map) return [];
        $out = [];
        foreach (explode(' | ', $variant) as $part) {
            $pos = mb_strpos($part, ': ');
            if ($pos === false) continue;
            $l = mb_substr($part, 0, $pos); $v = mb_substr($part, $pos + 2);
            if (!isset($map[$l])) continue;
            if (array_key_exists(self::TOTAL, $map[$l])) $out[$l] = self::TOTAL; // un seul stock pour toute la pièce
            elseif (array_key_exists($v, $map[$l])) $out[$l] = $v;
        }
        return $out;
    }

    /** Nom lisible d'une option suivie : « en M », ou « Taille pantalon 38 » si plusieurs pièces */
    public static function pickName(array $map, string $label, string $opt): string
    {
        if ($opt === self::TOTAL) return '(' . $label . ')';
        return count($map) > 1 ? '(' . $label . ' ' . $opt . ')' : 'en ' . $opt;
    }

    /** Ajoute (ou retire, delta négatif) une unité de chaque pièce choisie */
    public static function moveStocks(int $pid, string $variant, int $delta): void
    {
        if (!$delta) return;
        $p = Database::one("SELECT variants, size_stock FROM cc_shop_products WHERE id=?", [$pid]);
        if (!$p) return;
        $map = self::stockMap($p); $picks = self::picks($p, $variant);
        if (!$picks) return;
        $alerts = [];
        foreach ($picks as $l => $v) {
            $before = $map[$l][$v];
            $map[$l][$v] = max(0, $before + $delta);
            $alerts[] = [$v === self::TOTAL ? $l : (count($map) > 1 ? $l . ' ' . $v : $v), $before, $map[$l][$v]];
        }
        Database::run("UPDATE cc_shop_products SET size_stock=? WHERE id=?", [json_encode($map, JSON_UNESCAPED_UNICODE), $pid]);
        if ($delta < 0) foreach ($alerts as [$what, $b, $a]) self::stockAlert($pid, $what, $b, $a);
    }

    /** Guide des tailles d'un choix (texte et/ou image), null si aucun */
    public static function groupGuide(array $g): ?array
    {
        $t = trim((string)($g['guide'] ?? '')); $i = (string)($g['guide_img'] ?? '');
        if ($i !== '' && !preg_match('~^assets/uploads/shop/[\w.-]+$~', $i)) $i = '';
        return ($t !== '' || $i !== '') ? ['text' => $t, 'img' => $i] : null;
    }

    /* ── Stock bas ── */

    public static function lowThreshold(): int { return max(0, (int)Config::get('shop_low_stock', '2')); }

    /** Prévient les responsables quand un stock passe sous le seuil (une seule fois, au passage du seuil) */
    public static function stockAlert(int $pid, string $size, int $before, int $after): void
    {
        $th = self::lowThreshold();
        if (!$th || $before <= $th || $after > $th || !class_exists('Notify')) return;
        $name = (string)Database::scalar("SELECT name FROM cc_shop_products WHERE id=?", [$pid]);
        Notify::mail('admin_stock', ['product' => $name . ($size !== '' ? ' (' . $size . ')' : ''), 'stock_title' => $after ? 'Bientôt épuisé' : 'Épuisé',
            'stock_state' => $after ? 'il n\'en reste que ' . $after . '.' : 'plus aucun en stock.'], '/admin/shop?tab=products&edit=' . $pid);
    }

    /** Articles et tailles au stock bas : [['id','name','size','left']] */
    public static function lowStock(): array
    {
        $th = self::lowThreshold();
        if (!$th) return [];
        $out = [];
        foreach (Database::all("SELECT id, name, stock, variants, size_stock FROM cc_shop_products WHERE published=1 ORDER BY name") as $p) {
            $map = self::stockMap($p);
            foreach ($map as $l => $ss) foreach ($ss as $sz => $n)
                if ($n <= $th) $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'size' => $sz === self::TOTAL ? $l : (count($map) > 1 ? $l . ' ' . $sz : (string)$sz), 'left' => $n];
            if (!$map && (int)$p['stock'] !== -1 && (int)$p['stock'] <= $th) $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'size' => '', 'left' => (int)$p['stock']];
        }
        return $out;
    }

    /* ── Commandes en ligne jamais payées ── */

    /** Annule les paiements en ligne abandonnés (après vérification auprès du prestataire) et remet en stock */
    public static function expirePending(): int
    {
        $h = (int)Config::get('shop_pending_hours', '48');
        if ($h <= 0) return 0;
        $rows = Database::all("SELECT o.*, u.email AS u_email, u.firstname AS u_first FROM cc_shop_orders o LEFT JOIN cc_users u ON u.id=o.user_id
            WHERE o.status='pending' AND o.payment_method IN ('stripe','paypal','helloasso') AND o.created_at < DATE_SUB(NOW(), INTERVAL ? HOUR)
            ORDER BY o.id LIMIT 20", [$h]);
        $n = 0;
        foreach ($rows as $o) {
            try { if (class_exists('Payments') && Payments::verify((int)$o['id'])) continue; } catch (Throwable $e) { continue; } // payé finalement
            if (!Database::run("UPDATE cc_shop_orders SET status='cancelled' WHERE id=? AND status='pending'", [(int)$o['id']])) continue;
            self::restock($o);
            self::logStatus((int)$o['id'], 'pending', 'cancelled', 'Paiement en ligne non finalisé dans le délai', 0);
            $n++;
            if (class_exists('Community')) Community::orderStatus((int)$o['id'], 'cancelled');
            $ad = json_decode($o['shipping_address'] ?? '{}', true) ?: [];
            $to = $o['u_email'] ?: ($ad['email'] ?? '');
            if ($to && (!class_exists('Notify') || Notify::on('member_order'))) {
                try {
                    Mails::send('order_expired', $to, (string)($o['u_first'] ?: ($ad['firstname'] ?? '')), ['order_id' => (int)$o['id'], 'total' => Helpers::price((float)$o['total'])]);
                } catch (Throwable $e) {}
            }
        }
        return $n;
    }

    /* ── Codes promo ── */

    /** Vérifie un code : ['code','discount','label'] ou ['error'] */
    public static function promo(string $code, float $subtotal): array
    {
        $code = mb_strtoupper(trim($code));
        if ($code === '') return ['error' => 'Code vide.'];
        if (!preg_match('/^[A-Z0-9_-]{1,40}$/', $code)) return ['error' => 'Ce code promo n\'existe pas.'];
        $r = Database::one("SELECT * FROM cc_shop_promos WHERE code=? AND active=1", [$code]);
        if (!$r) return ['error' => 'Ce code promo n\'existe pas.'];
        if ($r['expires_at'] && $r['expires_at'] < date('Y-m-d')) return ['error' => 'Ce code promo a expiré.'];
        if ((int)$r['max_uses'] > 0 && (int)$r['used'] >= (int)$r['max_uses']) return ['error' => 'Ce code promo a déjà été utilisé le nombre de fois prévu.'];
        if ((float)$r['min_total'] > 0 && $subtotal < (float)$r['min_total']) return ['error' => 'Ce code est valable dès ' . Helpers::price((float)$r['min_total']) . ' d\'achat.'];
        $d = $r['type'] === 'amount' ? (float)$r['value'] : $subtotal * (float)$r['value'] / 100;
        $d = round(min($d, $subtotal), 2);
        return ['code' => $code, 'discount' => $d, 'label' => $r['type'] === 'amount' ? '-' . Helpers::price((float)$r['value']) : '-' . rtrim(rtrim(number_format((float)$r['value'], 2, ',', ''), '0'), ',') . ' %'];
    }

    /** Lien de suivi selon le transporteur (numéro seul sinon) */
    public static function trackingUrl(string $carrier, string $num): string
    {
        $n = rawurlencode($num);
        return match ($carrier) {
            'laposte', 'colissimo' => 'https://www.laposte.fr/outils/suivre-vos-envois?code=' . $n,
            'mondialrelay' => 'https://www.mondialrelay.fr/suivi-de-colis/?NumeroExpedition=' . $n,
            'chronopost'   => 'https://www.chronopost.fr/tracking-no-cms/suivi-page?listeNumerosLT=' . $n,
            'dpd'          => 'https://trace.dpd.fr/fr/trace/' . $n,
            'ups'          => 'https://www.ups.com/track?tracknum=' . $n,
            default        => '',
        };
    }
    public const CARRIERS = ['colissimo' => 'Colissimo / La Poste', 'mondialrelay' => 'Mondial Relay', 'chronopost' => 'Chronopost', 'dpd' => 'DPD', 'ups' => 'UPS', 'autre' => 'Autre'];

    /* ── Textes produit : **gras** autorisé dans la description ── */

    /** Texte sans les marques de mise en forme (aperçus) */
    public static function plain(string $t): string
    {
        return trim(preg_replace(['/\*\*(.+?)\*\*/su', '/__(.+?)__/su', '/\s+/u'], ['$1', '$1', ' '], $t));
    }

    /** Description affichée : texte échappé, **gras** et retours à la ligne */
    public static function rich(string $t): string
    {
        return nl2br(preg_replace('/\*\*(.+?)\*\*/su', '<strong>$1</strong>', Helpers::e($t)));
    }

    /** Tailles à afficher sur la carte produit : [['t' => 'M', 'out' => false]] */
    public static function sizeChips(array $p): array
    {
        $g = self::sizeGroup($p);
        if (!$g) return [];
        $map = self::stockMap($p);
        return array_map(function ($o) use ($map, $g) { $left = self::optLeft($map, (string)$g['label'], (string)$o);
            return ['t' => trim(preg_replace('/\s*\+\s*\d.*$/u', '', (string)$o)), 'out' => $left !== null && $left <= 0]; }, $g['options']);
    }

    /** Modes de livraison possibles pour ce panier : ['pickup', 'shipping'] */
    public static function deliveryModes(array $products): array
    {
        $global = (string)Config::get('delivery_global_mode', 'both');
        $ok = ['pickup' => $global !== 'shipping', 'shipping' => $global !== 'pickup'];
        foreach ($products as $p) {
            $m = $p['delivery_mode'] ?? 'both';
            if ($m === 'pickup')   $ok['shipping'] = false;
            if ($m === 'shipping') $ok['pickup']   = false;
        }
        $modes = array_keys(array_filter($ok));
        return $modes ?: ['pickup']; // réglages contradictoires : on retombe sur le retrait au club
    }

    /** Frais d'envoi : le plus élevé des articles (ou le tarif général), offerts au-delà du seuil */
    public static function shippingFee(array $products, float $subtotal): float
    {
        $free = (float)Config::get('delivery_free_above', '0');
        if ($free > 0 && $subtotal >= $free) return 0.0;
        $global = (float)Config::get('delivery_global_shipping_price', '5');
        $fee = 0.0;
        foreach ($products as $p) {
            $f = (float)($p['shipping_price'] ?? 0);
            $fee = max($fee, $f > 0 ? $f : $global);
        }
        return round($fee, 2);
    }

    /** Lieu de retrait affiché au client */
    public static function pickupText(array $products): string
    {
        foreach ($products as $p) if (trim((string)($p['pickup_info'] ?? '')) !== '') return trim($p['pickup_info']);
        return trim((string)Config::get('delivery_pickup_address', '')) ?: 'Au club';
    }

    /** Case « j'ai vérifié ma taille » : réglage actif et au moins un article à choix (taille…) */
    public static function needsSizeConfirm(array $products): bool
    {
        if (Config::get('shop_size_confirm', '0') !== '1') return false;
        foreach ($products as $p) {
            foreach (json_decode($p['variants'] ?? '[]', true) ?: [] as $g) {
                if (in_array($g['type'] ?? 'select', ['select', 'multi'], true)) return true;
            }
        }
        return false;
    }

    /** Retire du stock global (et prévient si le seuil est franchi) */
    public static function takeStock(int $pid, int $qty): void
    {
        $before = (int)Database::scalar("SELECT stock FROM cc_shop_products WHERE id=?", [$pid]);
        if ($before === -1) return;
        Database::run("UPDATE cc_shop_products SET stock = GREATEST(stock - ?, 0) WHERE id=? AND stock <> -1", [$qty, $pid]);
        $p = Database::one("SELECT variants, size_stock FROM cc_shop_products WHERE id=?", [$pid]);
        if (!self::stockMap($p ?: [])) self::stockAlert($pid, '', $before, max(0, $before - $qty)); // tailles suivies : alerte par taille
    }

    /** Remet en stock les articles d'une commande (annulation) */
    public static function restock(array $order): void
    {
        foreach (json_decode($order['items'] ?? '[]', true) ?: [] as $it) {
            if (!empty($it['product_id']) && (int)($it['qty'] ?? 0) > 0) {
                Database::run("UPDATE cc_shop_products SET stock = stock + ? WHERE id=? AND stock <> -1", [(int)$it['qty'], (int)$it['product_id']]);
                self::moveStocks((int)$it['product_id'], (string)($it['variant'] ?? ''), (int)$it['qty']);
            }
        }
    }

    // ── Historique d'une commande : qui a changé quoi, et quand ──
    public static function ensureLog(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try { Database::run("CREATE TABLE IF NOT EXISTS cc_shop_order_log (
            id INT AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, user_id INT DEFAULT NULL,
            from_status VARCHAR(20) DEFAULT NULL, to_status VARCHAR(20) NOT NULL, detail VARCHAR(255) DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP, KEY order_id (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    }

    /**
     * Note un changement de statut (la personne connectée, ou « automatique » : paiement en ligne, délai dépassé)
     * et met la facture à jour (payée, annulée).
     */
    public static function logStatus(int $oid, ?string $from, string $to, string $detail = '', ?int $by = null): void
    {
        self::ensureLog();
        if ($by === null) $by = class_exists('Auth') && Auth::check() ? (int)Auth::id() : 0;
        try { Database::run("INSERT INTO cc_shop_order_log (order_id, user_id, from_status, to_status, detail, created_at) VALUES (?,?,?,?,?,NOW())", [$oid, $by ?: null, $from, $to, mb_substr($detail, 0, 255) ?: null]); } catch (Throwable $e) {}
        if (class_exists('Invoice')) Invoice::syncStatus($oid, $to, $by, $detail);
    }

    /** Historique : [order_id => [lignes du plus récent au plus ancien]] */
    public static function history(array $oids): array
    {
        $oids = array_values(array_filter(array_map('intval', $oids)));
        if (!$oids) return [];
        self::ensureLog();
        $out = [];
        try {
            foreach (Database::all("SELECT l.*, u.firstname, u.lastname FROM cc_shop_order_log l LEFT JOIN cc_users u ON u.id=l.user_id
                                    WHERE l.order_id IN (" . implode(',', $oids) . ") ORDER BY l.created_at DESC, l.id DESC") as $r) $out[(int)$r['order_id']][] = $r;
        } catch (Throwable $e) {}
        return $out;
    }

    /** « par Valentin Aguilera, le 15/12/2026 à 20h31 » */
    public static function logLine(array $r): string
    {
        $who = trim(($r['firstname'] ?? '') . ' ' . ($r['lastname'] ?? ''));
        $t = strtotime($r['created_at']);
        return ($who !== '' ? 'par ' . $who : ($r['user_id'] ? 'par un compte supprimé' : 'automatiquement')) . ', le ' . date('d/m/Y', $t) . ' à ' . date('H\hi', $t);
    }

    public static function statusLabel(string $s, string $delivery = ''): string
    {
        return [
            'pending'   => 'En attente',
            'paid'      => 'Payée',
            'shipped'   => $delivery === 'pickup' ? 'Remise au client' : ($delivery === 'shipping' ? 'Expédiée' : 'Expédiée / remise'),
            'cancelled' => 'Annulée',
            'refunded'  => 'Remboursée',
        ][$s] ?? $s;
    }

    /** Icône de catégorie : nom d'icône du thème (les anciennes valeurs libres restent affichées telles quelles) */
    public static function catIcon(?string $icon, int $size = 16): string
    {
        $icon = trim((string)$icon);
        if ($icon === '') return '';
        return preg_match('/^[a-z_-]+$/', $icon) ? Theme::icon($icon, $size) : Helpers::e($icon);
    }

    public const CAT_ICONS = ['tag' => 'Étiquette', 'star' => 'Étoile', 'box' => 'Colis', 'cart' => 'Panier', 'gift' => 'Cadeau',
        'ticket' => 'Ticket', 'trophy' => 'Trophée', 'flag' => 'Drapeau', 'calendar' => 'Calendrier', 'heart' => 'Cœur', 'receipt' => 'Reçu'];
}
