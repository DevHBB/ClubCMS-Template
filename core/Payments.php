<?php
/**
 * ClubCMS — Paiement en ligne (HelloAsso, Stripe)
 *
 * Principe : le navigateur ne fait jamais foi. La commande reste « en attente »
 * jusqu'à ce que le serveur ait lui-même interrogé HelloAsso / Stripe et constaté
 * que le paiement est bien encaissé (au retour du client ET via la notification).
 */
class Payments
{
    // ── Moyens disponibles ───────────────────────────────────────
    public static function helloassoReady(): bool
    {
        return (string)Config::get('helloasso_client_id', '') !== ''
            && (string)Config::get('helloasso_client_secret', '') !== ''
            && (string)Config::get('helloasso_org_slug', '') !== '';
    }

    public static function stripeReady(): bool
    {
        return str_starts_with((string)Config::get('stripe_secret', ''), 'sk_');
    }

    public static function paypalReady(): bool
    {
        return (string)Config::get('paypal_client', '') !== '' && (string)Config::get('paypal_secret', '') !== '';
    }

    /** Moyens proposés au client, dans l'ordre d'affichage */
    public static function methods(): array
    {
        $m = [];
        if (self::helloassoReady() && Config::get('pay_helloasso_on', '1') === '1') $m['helloasso'] = 'Carte bancaire (HelloAsso)';
        if (self::stripeReady() && Config::get('pay_stripe_on', '1') === '1')       $m['stripe']    = 'Carte bancaire (Stripe)';
        if (self::paypalReady() && Config::get('pay_paypal_on', '1') === '1')       $m['paypal']    = 'PayPal';
        if (Config::get('shop_offline_pay', '1') === '1' || !$m) $m['offline'] = 'Sur place / virement';
        return $m;
    }

    public static function isOnline(string $method): bool
    {
        return in_array($method, ['helloasso', 'stripe', 'paypal'], true);
    }

    // ── Démarrer le paiement : renvoie l'adresse de la page de paiement ──
    public static function start(int $orderId): ?string
    {
        $o = Database::one("SELECT * FROM cc_shop_orders WHERE id=?", [$orderId]);
        if (!$o || $o['status'] !== 'pending') return null;
        $cents = (int)round((float)$o['total'] * 100);
        if ($cents < 50) return null;
        $u = $o['user_id'] ? Database::one("SELECT firstname, lastname, email FROM cc_users WHERE id=?", [$o['user_id']]) : null;
        $club  = (string)Config::get('club_name', 'Club');
        $label = 'Commande #' . $orderId . ' - ' . $club;

        $ret = self::abs(u('/boutique/paiement?order=' . $orderId));
        try {
            if ($o['payment_method'] === 'helloasso' && self::helloassoReady()) {
                $payer = [];
                if ($u) $payer = array_filter(['firstName' => self::clean($u['firstname']), 'lastName' => self::clean($u['lastname']), 'email' => $u['email']]);
                $res = self::ha('POST', '/organizations/' . rawurlencode(Config::get('helloasso_org_slug')) . '/checkout-intents', [
                    'totalAmount'      => $cents,
                    'initialAmount'    => $cents,
                    'itemName'         => mb_substr($label, 0, 250),
                    'backUrl'          => self::abs(u('/boutique/panier')),
                    'errorUrl'         => $ret . '&r=error',
                    'returnUrl'        => $ret . '&r=ok',
                    'containsDonation' => false,
                    'payer'            => $payer ?: null,
                    'metadata'         => ['order_id' => $orderId],
                ]);
                if (empty($res['id']) || empty($res['redirectUrl'])) throw new RuntimeException('Réponse HelloAsso inattendue');
                Database::run("UPDATE cc_shop_orders SET payment_id=? WHERE id=?", [(string)$res['id'], $orderId]);
                return self::safeProviderUrl((string)$res['redirectUrl'], ['helloasso.com', 'helloasso-sandbox.com']);
            }
            if ($o['payment_method'] === 'stripe' && self::stripeReady()) {
                $res = self::stripe('POST', '/checkout/sessions', [
                    'mode' => 'payment',
                    'client_reference_id' => (string)$orderId,
                    'metadata[order_id]'  => (string)$orderId,
                    'customer_email'      => $u['email'] ?? null,
                    'line_items[0][quantity]' => 1,
                    'line_items[0][price_data][currency]' => 'eur',
                    'line_items[0][price_data][unit_amount]' => $cents,
                    'line_items[0][price_data][product_data][name]' => $label,
                    'success_url' => $ret . '&r=ok',
                    'cancel_url'  => $ret . '&r=cancel',
                ]);
                if (empty($res['id']) || empty($res['url'])) throw new RuntimeException('Réponse Stripe inattendue');
                Database::run("UPDATE cc_shop_orders SET payment_id=? WHERE id=?", [(string)$res['id'], $orderId]);
                return self::safeProviderUrl((string)$res['url'], ['stripe.com']);
            }
            if ($o['payment_method'] === 'paypal' && self::paypalReady()) {
                $res = self::pp('POST', '/v2/checkout/orders', [
                    'intent' => 'CAPTURE',
                    'purchase_units' => [[
                        'reference_id' => 'cc-' . $orderId,
                        'custom_id'    => (string)$orderId,
                        'description'  => mb_substr($label, 0, 127),
                        'amount'       => ['currency_code' => 'EUR', 'value' => number_format($cents / 100, 2, '.', '')],
                    ]],
                    'application_context' => [
                        'brand_name' => mb_substr($club, 0, 127),
                        'user_action' => 'PAY_NOW',
                        'shipping_preference' => 'NO_SHIPPING',
                        'return_url' => $ret . '&r=ok',
                        'cancel_url' => $ret . '&r=cancel',
                    ],
                ], 'cc-create-' . $orderId . '-' . bin2hex(random_bytes(4)));
                $url = '';
                foreach ($res['links'] ?? [] as $l) if (in_array($l['rel'] ?? '', ['approve', 'payer-action'], true)) $url = (string)$l['href'];
                if (empty($res['id']) || !$url) throw new RuntimeException('Réponse PayPal inattendue');
                Database::run("UPDATE cc_shop_orders SET payment_id=? WHERE id=?", [(string)$res['id'], $orderId]);
                return self::safeProviderUrl($url, ['paypal.com']);
            }
        } catch (Throwable $e) {
            error_log('Paiement en ligne (commande ' . $orderId . ') : ' . $e->getMessage());
        }
        return null;
    }

    // ── Vérifier auprès du prestataire ; passe la commande en « payée » si c'est le cas ──
    public static function verify(int $orderId): bool
    {
        $o = Database::one("SELECT * FROM cc_shop_orders WHERE id=?", [$orderId]);
        if (!$o) return false;
        if ($o['status'] !== 'pending') return in_array($o['status'], ['paid', 'shipped'], true);
        $pid = (string)($o['payment_id'] ?? '');
        $cents = (int)round((float)$o['total'] * 100);
        $paid = false;
        try {
            if ($pid === '') return false;
            $pm = (string)$o['payment_method'];
            if ($pm === 'helloasso' && self::helloassoReady() && ctype_digit($pid)) {
                $res = self::ha('GET', '/organizations/' . rawurlencode(Config::get('helloasso_org_slug')) . '/checkout-intents/' . rawurlencode($pid));
                $meta = $res['metadata'] ?? [];
                if (is_string($meta)) $meta = json_decode($meta, true) ?: [];
                $order = $res['order'] ?? null;
                if ($order && (int)($meta['order_id'] ?? 0) === $orderId) {
                    $paid = true;
                    $pays = $order['payments'] ?? [];
                    if ($pays) {
                        $paid = false; $sum = 0;
                        foreach ($pays as $p) {
                            if (in_array($p['state'] ?? '', ['Authorized', 'Processed', 'Registered'], true)) { $paid = true; $sum += (int)($p['amount'] ?? 0); }
                        }
                        if ($paid && $sum > 0 && $sum < $cents) $paid = false;
                    }
                    // Montant total de la commande HelloAsso (quand il est fourni) : jamais moins que le prix
                    $tot = $order['amount']['total'] ?? ($res['totalAmount'] ?? null);
                    if ($paid && $tot !== null && (int)$tot < $cents) $paid = false;
                }
            } elseif ($pm === 'stripe' && self::stripeReady() && preg_match('/^cs_[A-Za-z0-9_]+$/', $pid)) {
                $res = self::stripe('GET', '/checkout/sessions/' . rawurlencode($pid));
                $paid = ($res['payment_status'] ?? '') === 'paid'
                    && strtolower((string)($res['currency'] ?? '')) === 'eur'
                    && (string)($res['client_reference_id'] ?? '') === (string)$orderId
                    && (int)($res['amount_total'] ?? 0) >= $cents;
                if ($paid && !empty($res['payment_intent'])) {
                    Database::run("UPDATE cc_shop_orders SET notes=CONCAT(COALESCE(notes,''), ?) WHERE id=? AND status='pending'", ["\nStripe : " . $res['payment_intent'], $orderId]);
                }
            } elseif ($pm === 'paypal' && self::paypalReady() && preg_match('/^[A-Z0-9]{8,40}$/', $pid)) {
                $res = self::pp('GET', '/v2/checkout/orders/' . $pid);
                if (($res['status'] ?? '') === 'APPROVED') {
                    // Le client a validé chez PayPal : le serveur encaisse lui-même (une seule fois grâce à l'identifiant d'idempotence)
                    $res = self::pp('POST', '/v2/checkout/orders/' . $pid . '/capture', new stdClass(), 'cc-capture-' . $orderId . '-' . $pid);
                }
                $pu  = $res['purchase_units'][0] ?? [];
                $cap = $pu['payments']['captures'][0] ?? [];
                $paid = ($res['status'] ?? '') === 'COMPLETED'
                    && ($cap['status'] ?? '') === 'COMPLETED'
                    && (string)($pu['custom_id'] ?? $cap['custom_id'] ?? '') === (string)$orderId
                    && strtoupper((string)($cap['amount']['currency_code'] ?? '')) === 'EUR'
                    && (int)round((float)($cap['amount']['value'] ?? 0) * 100) >= $cents;
            }
        } catch (Throwable $e) {
            error_log('Vérification paiement (commande ' . $orderId . ') : ' . $e->getMessage());
            return false;
        }
        if ($paid) self::markPaid($orderId);
        return $paid;
    }

    /** Commande réglée : statut, facture, tickets de tombola, email (une seule fois) */
    public static function markPaid(int $orderId): void
    {
        // Mise à jour conditionnelle : si deux vérifications arrivent en même temps, une seule passe
        if (!Database::run("UPDATE cc_shop_orders SET status='paid' WHERE id=? AND status='pending'", [$orderId])) return;
        try { Database::run("UPDATE cc_invoices SET status='paid' WHERE order_id=?", [$orderId]); } catch (Throwable $e) {}
        Helpers::tombolaFromOrder($orderId);
        if (class_exists('Community')) Community::orderStatus($orderId, 'paid');
        try {
            $o = Database::one("SELECT o.total, u.email, u.firstname FROM cc_shop_orders o JOIN cc_users u ON u.id=o.user_id WHERE o.id=?", [$orderId]);
            if ($o && class_exists('Mailer') && (!class_exists('Notify') || Notify::on('member_order'))) {
                $club = (string)Config::get('club_name', 'Club');
                Mailer::send($o['email'], $o['firstname'], "Paiement reçu - commande #{$orderId}",
                    Mailer::template('Paiement reçu', '<p>Bonjour ' . htmlspecialchars((string)$o['firstname']) . ',</p><p>Nous avons bien reçu votre paiement de <strong>'
                        . Helpers::price((float)$o['total']) . '</strong> pour la commande <strong>#' . $orderId . '</strong>. Merci !</p><p style="color:#94a3b8;font-size:.8rem">' . htmlspecialchars($club) . '</p>'));
            }
            if (class_exists('ActivityLog')) ActivityLog::log('order_paid_online', 'order', $orderId, []);
            if (class_exists('Notify') && $o) Notify::admins('admin_paid', 'Commande #' . $orderId . ' payée en ligne',
                '<p>Le paiement de la commande <strong>#' . $orderId . '</strong> (' . Helpers::price((float)$o['total']) . ') a été vérifié et encaissé. La commande est passée en « payée ».</p>',
                '/admin/shop?tab=orders');
        } catch (Throwable $e) {}
    }

    /** Notification envoyée par HelloAsso / Stripe : on ne croit rien, on revérifie la commande concernée */
    public static function webhook(): void
    {
        $raw = (string)file_get_contents('php://input', false, null, 0, 200000);
        $j = json_decode($raw, true) ?: [];
        $orderId = 0;
        // HelloAsso : { eventType, data, metadata:{order_id} }
        $meta = $j['metadata'] ?? ($j['data']['metadata'] ?? null);
        if (is_string($meta)) $meta = json_decode($meta, true);
        if (is_array($meta) && isset($meta['order_id'])) $orderId = (int)$meta['order_id'];
        // Stripe : { type, data:{ object:{ client_reference_id } } }
        if (!$orderId && isset($j['data']['object']['client_reference_id'])) $orderId = (int)$j['data']['object']['client_reference_id'];
        if (!$orderId && isset($j['data']['checkoutIntentId'])) {
            $orderId = (int)Database::scalar("SELECT id FROM cc_shop_orders WHERE payment_method='helloasso' AND payment_id=?", [(string)(int)$j['data']['checkoutIntentId']]);
        }
        // PayPal : { event_type, resource:{ custom_id | purchase_units[0].custom_id } }
        if (!$orderId && isset($j['resource'])) {
            $orderId = (int)($j['resource']['custom_id'] ?? $j['resource']['purchase_units'][0]['custom_id'] ?? 0);
        }
        // Anti-abus : limite le nombre de vérifications déclenchées par des appels extérieurs
        if ($orderId > 0 && !Security::tooManyAttempts('pay_webhook', '', 60, 10)) {
            Security::recordAttempt('pay_webhook');
            self::verify($orderId);
        }
        http_response_code(200);
        header('Content-Type: application/json');
        echo '{"ok":true}';
        exit;
    }

    // ── Appels API ───────────────────────────────────────────────
    private static function haBase(): string
    {
        return Config::get('helloasso_sandbox', '0') === '1' ? 'https://api.helloasso-sandbox.com' : 'https://api.helloasso.com';
    }

    private static function haToken(): string
    {
        $mode = Config::get('helloasso_sandbox', '0');
        $cache = json_decode((string)Config::get('helloasso_token_cache', ''), true) ?: [];
        if (($cache['mode'] ?? '') === $mode && ($cache['exp'] ?? 0) > time() + 60 && !empty($cache['t'])) return $cache['t'];
        $r = self::http('POST', self::haBase() . '/oauth2/token', [
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => Config::get('helloasso_client_id'),
            'client_secret' => Config::get('helloasso_client_secret'),
        ]));
        if (empty($r['access_token'])) throw new RuntimeException('Connexion HelloAsso refusée (identifiants ?)');
        Config::set('helloasso_token_cache', json_encode(['mode' => $mode, 't' => $r['access_token'], 'exp' => time() + (int)($r['expires_in'] ?? 1800)]), 'system');
        return $r['access_token'];
    }

    private static function ha(string $method, string $path, ?array $body = null): array
    {
        $h = ['Authorization: Bearer ' . self::haToken(), 'Accept: application/json'];
        if ($body !== null) $h[] = 'Content-Type: application/json';
        if (isset($body['payer']) && $body['payer'] === null) unset($body['payer']);
        return self::http($method, self::haBase() . '/v5' . $path, $h, $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
    }

    private static function stripe(string $method, string $path, array $body = []): array
    {
        $body = array_filter($body, fn($v) => $v !== null && $v !== '');
        $h = ['Authorization: Bearer ' . Config::get('stripe_secret')];
        if ($method === 'POST') $h[] = 'Content-Type: application/x-www-form-urlencoded';
        return self::http($method, 'https://api.stripe.com/v1' . $path, $h, $method === 'POST' ? http_build_query($body) : null);
    }

    private static function ppBase(): string
    {
        return Config::get('paypal_mode', 'sandbox') === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    }

    private static function pp(string $method, string $path, $body = null, ?string $requestId = null): array
    {
        $tok = self::http('POST', self::ppBase() . '/v1/oauth2/token', [
            'Authorization: Basic ' . base64_encode(Config::get('paypal_client') . ':' . Config::get('paypal_secret')),
            'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json',
        ], 'grant_type=client_credentials');
        if (empty($tok['access_token'])) throw new RuntimeException('Connexion PayPal refusée (identifiants ?)');
        $h = ['Authorization: Bearer ' . $tok['access_token'], 'Accept: application/json', 'Content-Type: application/json'];
        if ($requestId) $h[] = 'PayPal-Request-Id: ' . $requestId;
        return self::http($method, self::ppBase() . $path, $h, $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
    }

    /** Remboursement Stripe automatique (utilisé par Admin > Boutique > Annuler et rembourser) */
    public static function refundStripe(int $orderId): array
    {
        $o = Database::one("SELECT * FROM cc_shop_orders WHERE id=?", [$orderId]);
        if (!$o || $o['payment_method'] !== 'stripe' || !self::stripeReady()) return ['ok' => false, 'message' => 'Clé Stripe absente : remboursez depuis le tableau de bord Stripe.'];
        try {
            $s = self::stripe('GET', '/checkout/sessions/' . rawurlencode((string)$o['payment_id']));
            if (empty($s['payment_intent'])) return ['ok' => false, 'message' => 'Paiement Stripe introuvable : remboursez depuis le tableau de bord Stripe.'];
            $r = self::stripe('POST', '/refunds', ['payment_intent' => $s['payment_intent']]);
            if (in_array($r['status'] ?? '', ['succeeded', 'pending'], true)) return ['ok' => true, 'message' => 'Remboursement Stripe effectué (ID : ' . ($r['id'] ?? '') . ')'];
            return ['ok' => false, 'message' => 'Stripe a refusé le remboursement : remboursez depuis le tableau de bord Stripe.'];
        } catch (Throwable $e) {
            error_log('Remboursement Stripe : ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Erreur Stripe : remboursez depuis le tableau de bord Stripe.'];
        }
    }

    private static function http(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('Extension cURL absente');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($out === false) throw new RuntimeException('Réseau : ' . $err);
        $j = json_decode((string)$out, true);
        if ($code >= 400) throw new RuntimeException('HTTP ' . $code . ' : ' . mb_substr((string)$out, 0, 300));
        return is_array($j) ? $j : [];
    }

    private static function abs(string $path): string
    {
        return Seo::origin() . $path;
    }

    /** Le client n'est envoyé que vers la page officielle du prestataire (https + domaine attendu) */
    private static function safeProviderUrl(string $url, array $domains): ?string
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return null;
        $h = strtolower($p['host']);
        foreach ($domains as $d) if ($h === $d || str_ends_with($h, '.' . $d)) return $url;
        error_log('Paiement : adresse de redirection refusée (' . $h . ')');
        return null;
    }

    private static function clean(?string $s): string
    {
        // HelloAsso refuse chiffres et caractères spéciaux dans les noms
        return trim(preg_replace("/[^\p{L} '\-]/u", '', (string)$s));
    }
}
