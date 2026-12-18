<?php
/**
 * ClubCMS — Gestion des factures
 * Conservation légale : 10 ans
 * Numérotation : YYYY-NNNN (ex: 2025-0001)
 */
class Invoice {

    // Taux TVA disponibles
    public static function tvaRates(): array {
        return [
            '0'    => 'Exonéré (0%)',
            '2.1'  => 'Taux super-réduit (2,1%)',
            '5.5'  => 'Taux réduit (5,5%)',
            '10'   => 'Taux intermédiaire (10%)',
            '20'   => 'Taux normal (20%)',
        ];
    }

    /**
     * Générer le prochain numéro de facture YYYY-NNNN
     */
    public static function nextNumber(): string {
        $year = date('Y');
        try {
            $last = Database::one(
                "SELECT invoice_number FROM cc_invoices WHERE invoice_number LIKE ? ORDER BY id DESC LIMIT 1",
                [$year . '-%']
            );
            if ($last) {
                $n = (int)explode('-', $last['invoice_number'])[1] + 1;
            } else {
                $n = 1;
            }
            return $year . '-' . str_pad($n, 4, '0', STR_PAD_LEFT);
        } catch(Exception $e) {
            return $year . '-' . str_pad(rand(1,9999), 4, '0', STR_PAD_LEFT);
        }
    }

    /**
     * Créer une facture pour une commande
     */
    public static function createForOrder(int $orderId): ?int {
        try {
            Database::run("CREATE TABLE IF NOT EXISTS cc_invoices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                invoice_number VARCHAR(30) NOT NULL UNIQUE,
                order_id INT NOT NULL, user_id INT DEFAULT NULL,
                status ENUM('draft','issued','paid','cancelled','refunded') DEFAULT 'issued',
                subtotal_ht DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                tva_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                tva_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                total_ttc DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                billing_info JSON DEFAULT NULL, items JSON NOT NULL,
                notes TEXT DEFAULT NULL, issued_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                paid_at DATETIME DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");

            // Vérifier si facture existe déjà
            $existing = Database::one("SELECT id FROM cc_invoices WHERE order_id=?", [$orderId]);
            if ($existing) return (int)$existing['id'];

            $order   = Database::one(
                "SELECT o.*, u.firstname, u.lastname, u.email FROM cc_shop_orders o
                 LEFT JOIN cc_users u ON o.user_id=u.id WHERE o.id=?", [$orderId]
            );
            if (!$order) return null;

            $items      = json_decode($order['items'] ?? '[]', true) ?? [];
            $address    = json_decode($order['shipping_address'] ?? '{}', true) ?? [];
            $globalTva  = (float)Config::get('shop_tva_rate', '0');

            // Calculer TVA par article
            $subtotalHt  = 0;
            $tvaAmount   = 0;
            $invoiceItems= [];
            foreach ($items as $item) {
                // Chercher le taux TVA spécifique au produit
                $productTva = null;
                if (!empty($item['product_id'])) {
                    try {
                        $prod = Database::one("SELECT * FROM cc_shop_products WHERE id=?", [$item['product_id']]);
                        if ($prod && $prod['tva_rate'] !== null) $productTva = (float)$prod['tva_rate'];
                        if ($prod && trim((string)($prod['ref'] ?? '')) !== '') $item['ref'] = trim((string)$prod['ref']);
                    } catch(Exception $e) {}
                }
                $tvaRate = $productTva ?? $globalTva;
                $priceMode = Config::get('shop_price_mode', 'ttc');

                $priceTtc = (float)$item['price'];
                if ($priceMode === 'ht') {
                    $priceHt  = $priceTtc;
                    $priceTtc = $priceHt * (1 + $tvaRate / 100);
                } else {
                    $priceHt  = $tvaRate > 0 ? $priceTtc / (1 + $tvaRate / 100) : $priceTtc;
                }
                $lineHt  = round($priceHt * $item['qty'], 2);
                $lineTva = round(($priceTtc - $priceHt) * $item['qty'], 2);
                $subtotalHt += $lineHt;
                $tvaAmount  += $lineTva;
                $invoiceItems[] = array_merge($item, [
                    'price_ht'  => round($priceHt, 2),
                    'price_ttc' => round($priceTtc, 2),
                    'tva_rate'  => $tvaRate,
                    'tva_amount'=> $lineTva,
                    'total_ht'  => $lineHt,
                ]);
            }

            // Code promo (ligne négative)
            $disc = round((float)($address['discount'] ?? 0), 2);
            if ($disc > 0) {
                $dHt  = $globalTva > 0 ? $disc / (1 + $globalTva / 100) : $disc;
                $dTva = round($disc - $dHt, 2);
                $subtotalHt -= round($dHt, 2);
                $tvaAmount  -= $dTva;
                $invoiceItems[] = ['product_id' => 0, 'name' => 'Réduction (code ' . ($address['promo'] ?? '') . ')', 'qty' => 1, 'price' => -$disc, 'variant' => '',
                    'price_ht' => -round($dHt, 2), 'price_ttc' => -$disc, 'tva_rate' => $globalTva, 'tva_amount' => -$dTva, 'total_ht' => -round($dHt, 2)];
            }

            // Frais d'envoi (ligne à part sur la facture)
            $fee = round((float)($address['shipping_fee'] ?? 0), 2);
            if ($fee > 0) {
                $feeHt  = $globalTva > 0 ? $fee / (1 + $globalTva / 100) : $fee;
                $feeTva = round($fee - $feeHt, 2);
                $subtotalHt += round($feeHt, 2);
                $tvaAmount  += $feeTva;
                $invoiceItems[] = ['product_id' => 0, 'name' => "Frais d'envoi", 'qty' => 1, 'price' => $fee, 'variant' => '',
                    'price_ht' => round($feeHt, 2), 'price_ttc' => $fee, 'tva_rate' => $globalTva, 'tva_amount' => $feeTva, 'total_ht' => round($feeHt, 2)];
            }

            $billingInfo = [
                'name'    => trim(($address['firstname'] ?? $order['firstname'] ?? '') . ' ' . ($address['lastname'] ?? $order['lastname'] ?? '')),
                'email'   => $address['email'] ?? $order['email'] ?? '',
                'address' => $address['address'] ?? '',
                'city'    => $address['city'] ?? '',
                'zip'     => $address['zip'] ?? '',
                'country' => $address['country'] ?? 'France',
                'club'    => Config::get('club_name', ''),
                'siret'   => Config::get('shop_siret', ''),
            ];

            $invNumber = self::nextNumber();
            $invId = Database::insert(
                "INSERT INTO cc_invoices
                 (invoice_number,order_id,user_id,status,subtotal_ht,tva_rate,tva_amount,total_ttc,billing_info,items,issued_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,NOW())",
                [
                    $invNumber, $orderId, $order['user_id'] ?: null,
                    $order['status'] === 'paid' ? 'paid' : 'issued',
                    round($subtotalHt, 2), $globalTva,
                    round($tvaAmount, 2), round($order['total'], 2),
                    json_encode($billingInfo, JSON_UNESCAPED_UNICODE),
                    json_encode($invoiceItems, JSON_UNESCAPED_UNICODE),
                ]
            );

            ActivityLog::log('invoice_created', 'invoice', $invId, ['order_id' => $orderId, 'number' => $invNumber]);
            self::snapshot((int)$invId, $order['status'] === 'paid' ? 'Facture émise (déjà payée)' : 'Facture émise');
            return $invId;
        } catch(Exception $e) {
            error_log('Invoice::createForOrder error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Générer le PDF en mémoire (retourne la string binaire)
     */
    public static function generatePdfString(int $invId): ?string {
        return self::generatePdf($invId, 'S');
    }

    /**
     * Générer le PDF d'une facture
     * $dest : 'D' = téléchargement, 'S' = renvoie le contenu, 'I' = affichage
     */
    public static function generatePdf(int $invId, string $dest = 'D'): ?string {
        self::ensureVersions();
        $inv = Database::one("SELECT * FROM cc_invoices WHERE id=?", [$invId]);
        if (!$inv) return null;
        require_once CC_ROOT . '/core/PdfKit.php';
        $S = fn($k) => self::setting($k);

        $bill  = json_decode($inv['billing_info'] ?? '{}', true) ?: [];
        $items = json_decode($inv['items'] ?? '[]', true) ?: [];
        $order = Database::one("SELECT status, payment_method, shipping_address, created_at FROM cc_shop_orders WHERE id=?", [(int)$inv['order_id']]) ?: [];
        $ship  = json_decode($order['shipping_address'] ?? '{}', true) ?: [];
        $club  = (string)Config::get('club_name', 'Club');
        $siret = trim((string)($bill['siret'] ?? '') ?: Config::get('shop_siret', ''));
        $eur   = fn($v) => number_format((float)$v, 2, ',', ' ') . ' €';
        $off   = in_array($inv['status'], ['cancelled', 'refunded'], true);
        $paid  = !$off && ($inv['status'] === 'paid' || in_array($order['status'] ?? '', ['paid', 'delivered', 'shipped', 'completed'], true));
        $state = $inv['status'] === 'refunded' ? ['Remboursée', [109, 40, 217]] : ($inv['status'] === 'cancelled' ? ['Annulée', [185, 28, 28]] : ($paid ? ['Payée', [21, 128, 61]] : ['À régler', [180, 83, 9]]));
        $fd = fn($k) => !empty($inv[$k]) ? ' le ' . date('d/m/Y', strtotime((string)$inv[$k])) : '';
        $methods = ['helloasso' => 'HelloAsso', 'stripe' => 'Carte bancaire (Stripe)', 'paypal' => 'PayPal', 'sumup' => 'SumUp', 'offline' => 'Sur place / virement', 'cash' => 'Espèces', 'transfer' => 'Virement', 'free' => 'Gratuit'];

        $pdf = new ClubPdf('P');
        $pdf->title = 'Facture n° ' . $inv['invoice_number'];
        $pdf->subtitle = $club . '  ·  émise le ' . date('d/m/Y', strtotime($inv['issued_at']));
        $pdf->right = $eur($inv['total_ttc']) . "\n" . $state[0];
        $pdf->SetAuthor($club, true);
        // Signature cachée dans le document (comme la carte de membre) : retrouvée par « Vérifier une facture »
        $pdf->SetKeywords('clubcms-invoice:' . self::sign($inv) . ':inv:' . (int)$inv['id']);
        $pdf->SetSubject('Facture ' . $inv['invoice_number'], true);
        $pdf->AddPage();

        // Émetteur / client
        $y = $pdf->GetY() + 2;
        $block = function (float $x, string $head, array $lines) use ($pdf, $y) {
            $pdf->SetXY($x, $y);
            $pdf->SetFont('Arial', 'B', 7.5); $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(88, 5, PdfKit::t(mb_strtoupper($head)), 0, 2);
            foreach ($lines as $k => $l) {
                $pdf->SetFont('Arial', $k === 0 ? 'B' : '', $k === 0 ? 10 : 9);
                $pdf->SetTextColor(15, 23, 42);
                $pdf->SetX($x);
                $pdf->MultiCell(88, 4.8, PdfKit::t($l));
            }
            return $pdf->GetY();
        };
        // Émetteur : toutes les mentions légales (Facturation › Réglages)
        $legalName = trim($S('invoice_legal_name')) ?: $club;
        $addrLines = array_values(array_filter(array_map('trim', preg_split('/\R/', $S('invoice_address')))));
        $emit = array_values(array_filter(array_merge([$legalName, trim($S('invoice_legal_form'))], $addrLines ?: PdfKit::clubLines(), [
            $siret !== '' ? (strlen(preg_replace('/\D/', '', $siret)) === 9 ? 'SIREN : ' : 'SIRET : ') . $siret : 'SIRET en cours d\'attribution',
            trim($S('invoice_rna')) !== '' ? 'RNA : ' . trim($S('invoice_rna')) : '',
            trim($S('invoice_vat_number')) !== '' ? 'N° TVA : ' . trim($S('invoice_vat_number')) : '',
            $addrLines ? (string)(Config::get('club_email', '') ?: Config::get('contact_email', '')) : '',
        ]), fn($v) => trim((string)$v) !== ''));
        $cli = array_values(array_filter([
            (string)($bill['name'] ?? ''), (string)($bill['address'] ?? ''),
            trim(($bill['zip'] ?? '') . ' ' . ($bill['city'] ?? '')),
            ($bill['country'] ?? '') !== 'France' ? (string)($bill['country'] ?? '') : '',
            (string)($bill['email'] ?? ''), (string)($ship['phone'] ?? ''),
        ], fn($v) => trim($v) !== ''));
        $y1 = $block(10, 'Émetteur', $emit);
        $y2 = $block(112, 'Facturé à', $cli ?: ['-']);
        // Adresse de livraison si différente de l'adresse de facturation
        $shipAddr = trim(implode(' ', [(string)($ship['address'] ?? ''), (string)($ship['zip'] ?? ''), (string)($ship['city'] ?? '')]));
        $billAddr = trim(implode(' ', [(string)($bill['address'] ?? ''), (string)($bill['zip'] ?? ''), (string)($bill['city'] ?? '')]));
        if (($ship['delivery'] ?? '') !== 'pickup' && $shipAddr !== '' && mb_strtolower($shipAddr) !== mb_strtolower($billAddr)) {
            $pdf->SetXY(112, $y2 + 1);
            $pdf->SetFont('Arial', 'B', 7.5); $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(88, 5, PdfKit::t('LIVRÉ À'), 0, 2);
            $pdf->SetFont('Arial', '', 9); $pdf->SetTextColor(15, 23, 42);
            $pdf->SetX(112); $pdf->MultiCell(88, 4.8, PdfKit::t(trim((string)($ship['name'] ?? '') . "\n" . ($ship['address'] ?? '') . "\n" . trim(($ship['zip'] ?? '') . ' ' . ($ship['city'] ?? '')))));
            $y2 = $pdf->GetY();
        }
        $pdf->SetY(max($y1, $y2) + 5);

        // Infos de la commande
        $due = strtotime($inv['issued_at']) + max(0, (int)$S('invoice_due_days')) * 86400;
        $info = [
            ['Date de la facture', date('d/m/Y', strtotime($inv['issued_at']))],
            ['Date de la vente', !empty($order['created_at']) ? date('d/m/Y', strtotime($order['created_at'])) : date('d/m/Y', strtotime($inv['issued_at']))],
            ['Commande', '#' . $inv['order_id']],
            ['Paiement', $methods[$order['payment_method'] ?? ''] ?? ((string)($order['payment_method'] ?? '') ?: '-')],
        ];
        $pdf->SetFillColor(248, 250, 252);
        $pdf->RoundedBox(10, $pdf->GetY(), 190, 14, 2);
        $yy = $pdf->GetY() + 2; $x = 13;
        foreach ($info as [$k, $v]) {
            $pdf->SetXY($x, $yy); $pdf->SetFont('Arial', '', 7); $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(45, 4, PdfKit::t($k), 0, 2);
            $pdf->SetFont('Arial', 'B', 8.5); $pdf->SetTextColor(15, 23, 42);
            $pdf->Cell(45, 5, PdfKit::t(mb_strimwidth((string)$v, 0, 30, '…')), 0, 0);
            $pdf->SetTextColor(15, 23, 42);
            $x += 47;
        }
        $pdf->SetY($yy + 16);

        // Articles
        $pdf->table([84, 14, 28, 18, 18, 28], ['Article', 'Qté', 'Prix unit. HT', 'TVA', 'Total HT', 'Total TTC'], ['L', 'C', 'R', 'C', 'R', 'R']);
        $even = false;
        foreach ($items as $it) {
            $qty = (int)($it['qty'] ?? 1);
            $ttc = (float)($it['price_ttc'] ?? $it['price'] ?? 0) * $qty;
            $name = [[(string)($it['name'] ?? ''), true]];
            if (!empty($it['variant'])) $name[] = [(string)$it['variant'], false, [100, 116, 139]];
            if ($S('invoice_show_ref') === '1' && trim((string)($it['ref'] ?? '')) !== '') $name[] = ['Réf. ' . trim((string)$it['ref']), false, [100, 116, 139]];
            $tva = (float)($it['tva_rate'] ?? 0);
            $pdf->row([$name, (string)$qty, $eur($it['price_ht'] ?? 0), $tva > 0 ? rtrim(rtrim(number_format($tva, 2, ',', ''), '0'), ',') . ' %' : '-', $eur($it['total_ht'] ?? (($it['price_ht'] ?? 0) * $qty)), $eur($ttc)],
                ['fill' => $even ? [248, 250, 252] : [255, 255, 255], 'cells' => [5 => ['bold' => true]]]);
            $even = !$even;
        }
        $pdf->endTable();

        // Totaux
        if ($pdf->GetY() > 235) $pdf->AddPage();
        $yTot = $pdf->GetY();
        $tx = 120; $tw = 80;
        $line = function (string $k, string $v, bool $big = false) use ($pdf, $tx) {
            $pdf->SetX($tx);
            $pdf->SetFont('Arial', $big ? 'B' : '', $big ? 11 : 9);
            $pdf->SetTextColor(...($big ? [255, 255, 255] : [51, 65, 85]));
            $pdf->Cell(45, $big ? 9 : 6, PdfKit::t($k), 0, 0, 'L', $big);
            $pdf->Cell(35, $big ? 9 : 6, PdfKit::t($v), 0, 1, 'R', $big);
        };
        $line('Total HT', $eur($inv['subtotal_ht']));
        $line('TVA', (float)$inv['tva_amount'] > 0 ? $eur($inv['tva_amount']) : '0,00 €');
        $pdf->SetFillColor(...$pdf->brand);
        $pdf->Ln(1);
        $pdf->SetTextColor(...PdfKit::ink($pdf->brand));
        $pdf->SetX($tx);
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->Cell(45, 9, PdfKit::t('Total TTC'), 0, 0, 'L', true);
        $pdf->Cell(35, 9, PdfKit::t($eur($inv['total_ttc'])), 0, 1, 'R', true);
        $pdf->Ln(1);
        $pdf->SetX($tx); $pdf->SetFont('Arial', 'B', 9); $pdf->SetTextColor(...$state[1]);
        $pdf->Cell($tw, 6, PdfKit::t($inv['status'] === 'refunded' ? 'Remboursée' . $fd('refunded_at') : ($inv['status'] === 'cancelled' ? 'Facture annulée' . $fd('cancelled_at') : ($paid ? 'Payée' . $fd('paid_at') : 'Reste à régler : ' . $eur($inv['total_ttc'])))), 0, 1, 'R');

        // Tampon « PAYÉE » / « ANNULÉE » à gauche des totaux
        $stamp = $inv['status'] === 'refunded' ? ['REMBOURSÉE', [109, 40, 217], trim($fd('refunded_at')) . (!empty($inv['paid_at']) ? ' · payée' . $fd('paid_at') : '')]
            : ($inv['status'] === 'cancelled' ? ['ANNULÉE', [185, 28, 28], trim($fd('cancelled_at'))] : ($paid ? ['PAYÉE', [21, 128, 61],
            (!empty($inv['paid_at']) ? 'le ' . date('d/m/Y', strtotime($inv['paid_at'])) : '') . (isset($methods[$order['payment_method'] ?? '']) ? ' · ' . $methods[$order['payment_method']] : '')] : null));
        if ($stamp) {
            $yAfter = $pdf->GetY();
            $pdf->SetDrawColor(...$stamp[1]); $pdf->SetLineWidth(0.8); $pdf->SetTextColor(...$stamp[1]);
            $pdf->Rect(12, $yTot + 1, 72, $stamp[2] !== '' ? 22 : 16);
            $pdf->SetXY(12, $yTot + 3); $pdf->SetFont('Arial', 'B', 20);
            $pdf->Cell(72, 10, PdfKit::t($stamp[0]), 0, 2, 'C');
            if ($stamp[2] !== '') { $pdf->SetFont('Arial', 'B', 8.5); $pdf->Cell(72, 6, PdfKit::t(trim($stamp[2], ' ·')), 0, 2, 'C'); }
            $pdf->SetLineWidth(0.2);
            $pdf->SetY(max($yAfter, $yTot + 25));
        }

        // Mentions
        $pdf->Ln(6);
        $pdf->SetFont('Arial', '', 7.5); $pdf->SetTextColor(100, 116, 139);
        $notes = [];
        // Validation de la commande (facultatif, Facturation › Réglages)
        if ($S('invoice_show_validator') === '1' && class_exists('Shop')) {
            $vl = Database::one("SELECT l.created_at, l.user_id, u.firstname, u.lastname FROM cc_shop_order_log l LEFT JOIN cc_users u ON u.id=l.user_id WHERE l.order_id=? AND l.to_status IN ('paid','shipped') ORDER BY l.id ASC LIMIT 1", [(int)$inv['order_id']]);
            if ($vl) $notes[] = 'Paiement validé ' . ($vl['user_id'] ? 'par ' . trim($vl['firstname'] . ' ' . $vl['lastname']) : 'automatiquement (paiement en ligne)') . ' le ' . date('d/m/Y à H\hi', strtotime($vl['created_at'])) . '.';
        }
        $nat = ['goods' => 'livraison de biens', 'services' => 'prestation de services', 'both' => 'livraison de biens et prestation de services'][$S('invoice_nature')] ?? 'livraison de biens';
        $notes[] = 'Nature de l\'opération : ' . $nat . '.';
        if ((float)$inv['tva_amount'] == 0.0) {
            $vm = $S('invoice_vat_mention');
            $notes[] = self::VAT_MENTIONS[$vm] ?? ($vm !== 'none' ? $vm : '');
        }
        if ($S('invoice_vat_debits') === '1') $notes[] = 'Option pour le paiement de la taxe d\'après les débits.';
        if (!empty($inv['notes'])) $notes[] = (string)$inv['notes'];
        $notes[] = trim($S('invoice_payment_terms')) . ' Date d\'échéance : ' . date('d/m/Y', $due) . '.' . (isset($methods[$order['payment_method'] ?? '']) ? ' Moyen de paiement : ' . $methods[$order['payment_method']] . '.' : '');
        if (trim($S('invoice_discount_text')) !== '') $notes[] = trim($S('invoice_discount_text'));
        if (trim($S('invoice_penalty_text')) !== '') $notes[] = trim($S('invoice_penalty_text'));
        if ($S('invoice_pro_fee') === '1') $notes[] = 'Client professionnel : indemnité forfaitaire pour frais de recouvrement en cas de retard de paiement : 40 € (art. L441-10 du Code de commerce).';
        if (trim($S('invoice_warranty')) !== '') $notes[] = trim($S('invoice_warranty'));
        if (trim($S('invoice_footer')) !== '') $notes[] = trim($S('invoice_footer'));
        $notes[] = 'Document à conserver. Merci pour votre soutien à ' . $club . ' !';
        $notes = array_values(array_filter($notes, fn($n) => trim($n) !== ''));
        $pdf->SetFont('Arial', 'B', 7.5); $pdf->SetTextColor(71, 85, 105);
        $pdf->Cell(0, 4.5, PdfKit::t('MENTIONS LÉGALES'), 0, 1);
        $pdf->SetFont('Arial', '', 7.5); $pdf->SetTextColor(100, 116, 139);
        foreach ($notes as $n) $pdf->MultiCell(0, 4, PdfKit::t($n));
        $pdf->Ln(2);
        $pdf->SetFont('Arial', '', 7); $pdf->SetTextColor(148, 163, 184);
        $pdf->MultiCell(0, 4, PdfKit::t('Authenticité : référence ' . self::ref($inv) . '. Le club peut vérifier que ce document est original et non modifié.'));

        $name = 'facture-' . $inv['invoice_number'] . '.pdf';
        $data = $pdf->Output('S');
        self::remember((int)$inv['id'], $data);
        if ($dest === 'S') return $data;
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . ($dest === 'D' ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^\w.\-]+/', '-', $name) . '"');
        header('Cache-Control: private, no-cache');
        header('Content-Length: ' . strlen($data));
        echo $data;
        return null;
    }

    // ── Authenticité ────────────────────────────────────────────
    /** Signature d'une facture : seuls le site (clé secrète) peut la calculer ; elle change si le numéro, le montant ou la date changent */
    public static function sign(array $inv): string
    {
        return hash_hmac('sha256', 'invoice|' . (int)$inv['id'] . '|' . $inv['invoice_number'] . '|' . number_format((float)$inv['total_ttc'], 2, '.', '') . '|' . $inv['issued_at'], CC_SECRET);
    }

    /** Référence courte imprimée (8 caractères de la signature) */
    public static function ref(array $inv): string
    {
        return rtrim(chunk_split(strtoupper(substr(self::sign($inv), 0, 8)), 4, '-'), '-');
    }

    private static function ensurePrints(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try { Database::run("CREATE TABLE IF NOT EXISTS cc_invoice_prints (id INT AUTO_INCREMENT PRIMARY KEY, invoice_id INT NOT NULL, sha256 CHAR(64) NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY sha256 (sha256), KEY invoice_id (invoice_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    }

    /** Empreinte de chaque PDF remis : un fichier modifié (même d'un seul caractère) n'a plus la même empreinte */
    private static function remember(int $invId, string $data): void
    {
        self::ensurePrints();
        try { Database::run("INSERT IGNORE INTO cc_invoice_prints (invoice_id, sha256, created_at) VALUES (?,?,NOW())", [$invId, hash('sha256', $data)]); } catch (Throwable $e) {}
    }

    /**
     * Vérifie un PDF de facture.
     * Retourne ['state' => 'original'|'modified'|'fake'|'unknown', 'invoice' => ligne ou null, 'message' => texte]
     */
    public static function verify(string $data): array
    {
        self::ensurePrints();
        $sha = hash('sha256', $data);
        $hit = Database::one("SELECT i.*, p.created_at AS printed_at, u.firstname, u.lastname FROM cc_invoice_prints p JOIN cc_invoices i ON i.id=p.invoice_id LEFT JOIN cc_users u ON u.id=i.user_id WHERE p.sha256=?", [$sha]);
        if ($hit) return ['state' => 'original', 'invoice' => $hit, 'message' => 'Facture authentique : ce fichier est exactement celui remis par le site.'];
        // Signature cachée (les métadonnées peuvent être compressées : on cherche aussi dans le texte brut)
        if (!preg_match('/clubcms-invoice:([a-f0-9]{64}):inv:(\d+)/i', $data, $m)) {
            return ['state' => 'unknown', 'invoice' => null, 'message' => "Ce PDF ne vient pas du site (aucune signature) : ce n'est pas une facture du club, ou elle a été refaite."];
        }
        $inv = Database::one("SELECT i.*, u.firstname, u.lastname FROM cc_invoices i LEFT JOIN cc_users u ON u.id=i.user_id WHERE i.id=?", [(int)$m[2]]);
        if (!$inv || !hash_equals(self::sign($inv), strtolower($m[1]))) {
            return ['state' => 'fake', 'invoice' => $inv ?: null, 'message' => 'Signature fausse : ce document a été fabriqué ou modifié (numéro, montant ou date différents de la vraie facture).'];
        }
        return ['state' => 'modified', 'invoice' => $inv, 'message' => "Signature correcte, mais le fichier n'est pas identique à ceux remis par le site : il a pu être modifié (ou ré-enregistré par un logiciel). Comparez avec la vraie facture ci-dessous."];
    }

    /** Une fois : les factures créées avant 3.9.29 prennent le statut de leur commande (payée, annulée) */
    public static function syncAll(): void
    {
        if (Config::get('invoice_sync_v1', '') === '1') return;
        try {
            Database::run("UPDATE cc_invoices i JOIN cc_shop_orders o ON o.id=i.order_id SET i.status='paid', i.paid_at=COALESCE(i.paid_at, o.updated_at, i.issued_at) WHERE o.status IN ('paid','shipped') AND i.status<>'paid'");
            Database::run("UPDATE cc_invoices i JOIN cc_shop_orders o ON o.id=i.order_id SET i.status='cancelled' WHERE o.status='cancelled'");
            Config::set('invoice_sync_v1', '1', 'shop');
        } catch (Throwable $e) {}
    }

    /** Colonnes ajoutées (remboursement, dates) et table des versions archivées */
    public static function ensureVersions(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            Database::run("ALTER TABLE cc_invoices MODIFY status ENUM('draft','issued','paid','cancelled','refunded') DEFAULT 'issued'");
            Database::run("ALTER TABLE cc_invoices ADD COLUMN IF NOT EXISTS cancelled_at DATETIME DEFAULT NULL, ADD COLUMN IF NOT EXISTS refunded_at DATETIME DEFAULT NULL");
            Database::run("ALTER TABLE cc_shop_products ADD COLUMN IF NOT EXISTS ref VARCHAR(60) DEFAULT NULL");
            Database::run("CREATE TABLE IF NOT EXISTS cc_invoice_versions (
                id INT AUTO_INCREMENT PRIMARY KEY, invoice_id INT NOT NULL, version INT NOT NULL DEFAULT 1,
                status VARCHAR(20) NOT NULL, label VARCHAR(255) DEFAULT NULL, file VARCHAR(120) NOT NULL, sha256 CHAR(64) DEFAULT NULL, size INT DEFAULT 0,
                user_id INT DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, KEY invoice_id (invoice_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {}
    }

    /** Dossier des versions archivées (jamais accessible directement depuis internet) */
    public static function versionsDir(): string
    {
        $dir = CC_ROOT . '/uploads/invoices';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (is_dir($dir) && !is_file($dir . '/.htaccess') && class_exists('Security')) @file_put_contents($dir . '/.htaccess', Security::DENY_HTACCESS);
        if (is_dir($dir) && !is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
        return $dir;
    }

    /**
     * Archive la facture telle qu'elle est maintenant (PDF figé, avec son tampon) : une nouvelle version à chaque étape.
     * Rien si la dernière version a déjà ce statut (sauf $force).
     */
    public static function snapshot(int $invId, string $label = '', ?int $by = null, bool $force = false): ?int
    {
        self::ensureVersions();
        try {
            $inv = Database::one("SELECT id, invoice_number, status FROM cc_invoices WHERE id=?", [$invId]);
            if (!$inv) return null;
            $last = Database::one("SELECT version, status FROM cc_invoice_versions WHERE invoice_id=? ORDER BY version DESC LIMIT 1", [$invId]);
            if ($last && $last['status'] === $inv['status'] && !$force) return null;
            $data = (string)self::generatePdf($invId, 'S');
            if ($data === '') return null;
            $v = (int)($last['version'] ?? 0) + 1;
            $file = date('Y') . '_' . preg_replace('/[^\w-]+/', '-', $inv['invoice_number']) . '_v' . $v . '_' . bin2hex(random_bytes(10)) . '.pdf';
            if (@file_put_contents(self::versionsDir() . '/' . $file, $data) === false) { error_log('Facture : archivage impossible (uploads/invoices)'); return null; }
            if ($by === null) $by = class_exists('Auth') && Auth::check() ? (int)Auth::id() : 0;
            return (int)Database::insert("INSERT INTO cc_invoice_versions (invoice_id, version, status, label, file, sha256, size, user_id, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())",
                [$invId, $v, $inv['status'], mb_substr($label, 0, 255) ?: null, $file, hash('sha256', $data), strlen($data), $by ?: null]);
        } catch (Throwable $e) { error_log('Facture : archivage ' . $e->getMessage()); return null; }
    }

    /** Toutes les versions d'une facture, de la plus ancienne à la plus récente */
    public static function versions(int $invId): array
    {
        self::ensureVersions();
        return Database::all("SELECT v.*, u.firstname, u.lastname FROM cc_invoice_versions v LEFT JOIN cc_users u ON u.id=v.user_id WHERE v.invoice_id=? ORDER BY v.version", [$invId]);
    }

    /** Réglages de facturation (Facturation › Réglages) */
    public const VAT_MENTIONS = [
        '293B' => 'TVA non applicable, art. 293 B du CGI',
        '261'  => 'TVA non applicable, art. 261-7-1° du CGI',
        'exo'  => 'Association exonérée des impôts commerciaux',
        'none' => '(aucune : le club facture la TVA)',
    ];
    public static function setting(string $k): string
    {
        $def = [
            'invoice_legal_name' => (string)Config::get('club_name', ''),
            'invoice_legal_form' => 'Association loi 1901',
            'invoice_address' => implode("\n", array_slice(class_exists('PdfKit') ? PdfKit::clubLines() : [], 0, 2)),
            'invoice_rna' => '', 'invoice_vat_number' => '',
            'invoice_vat_mention' => '293B',
            'invoice_payment_terms' => 'Paiement comptant à la commande.',
            'invoice_due_days' => '0',
            'invoice_discount_text' => 'Escompte pour paiement anticipé : néant.',
            'invoice_penalty_text' => 'En cas de retard de paiement : pénalités au taux de 3 fois le taux d\'intérêt légal.',
            'invoice_pro_fee' => '1',
            'invoice_vat_debits' => '0',
            'invoice_nature' => 'goods',
            'invoice_warranty' => '',
            'invoice_show_validator' => '1',
            'invoice_show_ref' => '1',
            'invoice_footer' => '',
        ];
        $v = Config::get($k, null);
        return $v === null || $v === false ? (string)($def[$k] ?? '') : (string)$v;
    }

    public const STATUS = ['issued' => 'À régler', 'paid' => 'Payée', 'cancelled' => 'Annulée', 'refunded' => 'Remboursée', 'draft' => 'Brouillon'];

    /** Statut de la facture suivant celui de la commande ; chaque changement archive une nouvelle version */
    public static function syncStatus(int $orderId, string $orderStatus, ?int $by = null, string $detail = ''): void
    {
        self::ensureVersions();
        try {
            $before = Database::all("SELECT id, status FROM cc_invoices WHERE order_id=?", [$orderId]);
            if (in_array($orderStatus, ['paid', 'shipped'], true)) Database::run("UPDATE cc_invoices SET status='paid', paid_at=COALESCE(paid_at, NOW()), cancelled_at=NULL, refunded_at=NULL WHERE order_id=? AND status<>'paid'", [$orderId]);
            elseif ($orderStatus === 'refunded') Database::run("UPDATE cc_invoices SET status='refunded', refunded_at=NOW() WHERE order_id=? AND status<>'refunded'", [$orderId]);
            elseif ($orderStatus === 'cancelled') Database::run("UPDATE cc_invoices SET status='cancelled', cancelled_at=NOW() WHERE order_id=? AND status<>'cancelled'", [$orderId]);
            elseif ($orderStatus === 'pending') Database::run("UPDATE cc_invoices SET status='issued', paid_at=NULL, cancelled_at=NULL, refunded_at=NULL WHERE order_id=? AND status<>'issued'", [$orderId]);
            foreach ($before as $b) {
                $now = (string)Database::scalar("SELECT status FROM cc_invoices WHERE id=?", [(int)$b['id']]);
                if ($now !== $b['status']) self::snapshot((int)$b['id'], (self::STATUS[$now] ?? $now) . ($detail !== '' ? ' — ' . $detail : ''), $by);
            }
        } catch (Throwable $e) {}
    }
}
