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
        $out = []; $extra = 0.0; $known = [];
        foreach ($groups as $g) {
            $label = (string)($g['label'] ?? '');
            if ($label === '') continue;
            $known[$label] = true;
            $type  = $g['type'] ?? 'select';
            $val   = $chosen[$label] ?? '';
            if ($val === '') {
                if (!empty($g['required'])) return ['error' => 'Veuillez choisir : ' . $label];
                continue;
            }
            if ($type === 'text' || $type === 'textarea') {
                $val = mb_substr(preg_replace('/\s+/u', ' ', strip_tags($val)), 0, 200);
                $out[] = $label . ': ' . $val;
                continue;
            }
            $opts = array_map('strval', $g['options'] ?? []);
            $vals = $type === 'multi' ? array_map('trim', explode(', ', $val)) : [$val];
            $ssz = ($type === 'select' && ($g === self::sizeGroup($product))) ? self::sizeStock($product) : [];
            foreach ($vals as $v) {
                if (!in_array($v, $opts, true)) return ['error' => 'Option indisponible : ' . $label];
                if (array_key_exists($v, $ssz) && $ssz[$v] <= 0) return ['error' => $label . ' ' . $v . ' : épuisé'];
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
            $sz = self::sizeOf($p, $chk[0]);
            if ($sz !== '' && array_key_exists($sz, self::sizeStock($p))) $sizeNeeds[$pid][$sz] = ($sizeNeeds[$pid][$sz] ?? 0) + $qty;
            $lines[$key] = array_merge($it, ['name' => $p['name'], 'price' => $unit, 'qty' => $qty, 'variant' => $chk[0]]);
            $subtotal += $unit * $qty;
        }
        foreach ($needs as $pid => $n) {
            $st = (int)$products[$pid]['stock'];
            if ($st !== -1 && $n > $st) $errors[] = $st > 0
                ? '« ' . $products[$pid]['name'] . ' » : il n\'en reste que ' . $st . '.'
                : '« ' . $products[$pid]['name'] . ' » est épuisé.';
        }
        foreach ($sizeNeeds as $pid => $sizes) {
            $ss = self::sizeStock($products[$pid]);
            foreach ($sizes as $sz => $n) if ($n > $ss[$sz]) $errors[] = $ss[$sz] > 0
                ? '« ' . $products[$pid]['name'] . ' » en ' . $sz . ' : il n\'en reste que ' . $ss[$sz] . '.'
                : '« ' . $products[$pid]['name'] . ' » en ' . $sz . ' est épuisé.';
        }
        return ['lines' => $lines, 'subtotal' => round($subtotal, 2), 'errors' => $errors, 'products' => $products];
    }

    /* ── Stock par taille (premier choix « liste » du produit, ex. Taille) ── */

    /** Nom du choix qui sert de taille (premier choix de type liste) */
    public static function sizeGroup(array $p): ?array
    {
        foreach (json_decode($p['variants'] ?? '[]', true) ?: [] as $g) {
            if (($g['type'] ?? 'select') === 'select' && !empty($g['options'])) return $g;
        }
        return null;
    }

    /** Stock par taille : [taille => quantité], seulement les tailles suivies */
    public static function sizeStock(array $p): array
    {
        $s = json_decode($p['size_stock'] ?? '', true);
        return is_array($s) ? array_map('intval', $s) : [];
    }

    /** Taille choisie dans le texte des options (« Taille: M | Flocage: VAL ») */
    public static function sizeOf(array $p, string $variant): string
    {
        $g = self::sizeGroup($p);
        if (!$g) return '';
        foreach (explode(' | ', $variant) as $part) {
            if (str_starts_with($part, $g['label'] . ': ')) return mb_substr($part, mb_strlen($g['label']) + 2);
        }
        return '';
    }

    /** Ajoute (ou retire, delta négatif) du stock à une taille suivie */
    public static function moveSizeStock(int $pid, string $size, int $delta): void
    {
        if ($size === '' || !$delta) return;
        $p = Database::one("SELECT size_stock FROM cc_shop_products WHERE id=?", [$pid]);
        $s = self::sizeStock($p ?: []);
        if (!array_key_exists($size, $s)) return;
        $before = $s[$size];
        $s[$size] = max(0, $s[$size] + $delta);
        Database::run("UPDATE cc_shop_products SET size_stock=? WHERE id=?", [json_encode($s, JSON_UNESCAPED_UNICODE), $pid]);
        if ($delta < 0) self::stockAlert($pid, $size, $before, $s[$size]);
    }

    /* ── Stock bas ── */

    public static function lowThreshold(): int { return max(0, (int)Config::get('shop_low_stock', '2')); }

    /** Prévient les responsables quand un stock passe sous le seuil (une seule fois, au passage du seuil) */
    public static function stockAlert(int $pid, string $size, int $before, int $after): void
    {
        $th = self::lowThreshold();
        if (!$th || $before <= $th || $after > $th || !class_exists('Notify')) return;
        $name = (string)Database::scalar("SELECT name FROM cc_shop_products WHERE id=?", [$pid]);
        $what = Notify::e($name) . ($size !== '' ? ' en <strong>' . Notify::e($size) . '</strong>' : '');
        Notify::admins('admin_stock', ($after ? 'Bientôt épuisé : ' : 'Épuisé : ') . $name . ($size !== '' ? ' (' . $size . ')' : ''),
            '<p>' . $what . ' : ' . ($after ? 'il n\'en reste que <strong>' . $after . '</strong>.' : '<strong>plus aucun en stock</strong>.') . '</p><p>Pensez à recommander auprès du fournisseur.</p>',
            '/admin/shop?tab=products&edit=' . $pid);
    }

    /** Articles et tailles au stock bas : [['id','name','size','left']] */
    public static function lowStock(): array
    {
        $th = self::lowThreshold();
        if (!$th) return [];
        $out = [];
        foreach (Database::all("SELECT id, name, stock, variants, size_stock FROM cc_shop_products WHERE published=1 ORDER BY name") as $p) {
            $ss = self::sizeStock($p);
            foreach ($ss as $sz => $n) if ($n <= $th) $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'size' => (string)$sz, 'left' => $n];
            if (!$ss && (int)$p['stock'] !== -1 && (int)$p['stock'] <= $th) $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'size' => '', 'left' => (int)$p['stock']];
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
            $n++;
            if (class_exists('Community')) Community::orderStatus((int)$o['id'], 'cancelled');
            $ad = json_decode($o['shipping_address'] ?? '{}', true) ?: [];
            $to = $o['u_email'] ?: ($ad['email'] ?? '');
            if ($to && (!class_exists('Notify') || Notify::on('member_order'))) {
                try {
                    Mailer::send($to, (string)($o['u_first'] ?: ($ad['firstname'] ?? '')), 'Commande #' . $o['id'] . ' annulée - ' . Config::get('club_name', 'Club'),
                        Mailer::template('Commande annulée', '<p>Bonjour ' . htmlspecialchars((string)($o['u_first'] ?: ($ad['firstname'] ?? ''))) . ',</p><p>Le paiement de votre commande <strong>#' . (int)$o['id'] . '</strong> (' . Helpers::price((float)$o['total']) . ') n\'a pas été finalisé. La commande a donc été annulée et les articles remis en vente.</p><p>Aucune somme n\'a été prélevée. Vous pouvez repasser commande quand vous le souhaitez.</p>'));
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
        $ss = self::sizeStock($p);
        return array_map(fn($o) => ['t' => trim(preg_replace('/\s*\+\s*\d.*$/u', '', (string)$o)), 'out' => array_key_exists($o, $ss) && $ss[$o] <= 0], $g['options']);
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
        $p = Database::one("SELECT size_stock FROM cc_shop_products WHERE id=?", [$pid]);
        if (!self::sizeStock($p ?: [])) self::stockAlert($pid, '', $before, max(0, $before - $qty)); // tailles suivies : alerte par taille
    }

    /** Remet en stock les articles d'une commande (annulation) */
    public static function restock(array $order): void
    {
        foreach (json_decode($order['items'] ?? '[]', true) ?: [] as $it) {
            if (!empty($it['product_id']) && (int)($it['qty'] ?? 0) > 0) {
                Database::run("UPDATE cc_shop_products SET stock = stock + ? WHERE id=? AND stock <> -1", [(int)$it['qty'], (int)$it['product_id']]);
                $p = Database::one("SELECT variants, size_stock FROM cc_shop_products WHERE id=?", [(int)$it['product_id']]);
                if ($p) self::moveSizeStock((int)$it['product_id'], self::sizeOf($p, (string)($it['variant'] ?? '')), (int)$it['qty']);
            }
        }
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
