<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Pay;

use RuntimeException;

/**
 * Provider-neutral checkout execution adapters (fail-closed when live PSP credentials are absent).
 */
final class PayProviders
{
    public static function appendReturnParams(string $returnUrl, array $params): string
    {
        $sep = str_contains($returnUrl, '?') ? '&' : '?';
        return $returnUrl . $sep . http_build_query($params);
    }

    public static function startStripeCheckout(PayStore $store, array $session, array $cfg, array $consents): array
    {
        $stripe = $cfg['providers']['stripe'] ?? [];
        $secretKey = (string)($stripe['secret_key'] ?? '');
        $webhookSecret = (string)($stripe['webhook_secret'] ?? '');
        if ($secretKey === '' || $webhookSecret === '') {
            throw new RuntimeException('Stripe nie jest jeszcze skonfigurowany w pay.config.php.', 422);
        }
        $successUrl = self::appendReturnParams((string)$session['return_url'], [
            'order' => $session['external_order_id'],
            'pay_session' => $session['id'],
            'pay_status' => 'returned',
        ]);
        $cancelUrl = self::appendReturnParams((string)$session['cancel_url'], [
            'order' => $session['external_order_id'],
            'pay_session' => $session['id'],
            'pay_status' => 'cancelled',
        ]);
        $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować klienta Stripe.', 503);
        }
        $fields = [
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => $session['id'],
            'customer_email' => $session['buyer_email'],
            'line_items[0][price_data][currency]' => strtolower((string)$session['currency']),
            'line_items[0][price_data][unit_amount]' => (string)$session['gross_minor'],
            'line_items[0][price_data][product_data][name]' => (string)$session['plan_name'],
            'line_items[0][quantity]' => '1',
            'metadata[onitok_pay_session]' => $session['id'],
            'metadata[external_order_id]' => $session['external_order_id'],
        ];
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERPWD => $secretKey . ':',
            CURLOPT_HTTPHEADER => [
                'Idempotency-Key: onitok-' . $session['id'],
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded) || $code < 200 || $code >= 300 || empty($decoded['id']) || empty($decoded['url'])) {
            throw new RuntimeException('Bramka Stripe odrzuciła żądanie utworzenia sesji.', 502);
        }
        $updated = $store->markProviderRedirect(
            (string)$session['id'],
            'stripe',
            (string)$decoded['id'],
            (string)$decoded['url'],
            $consents
        );
        return ['redirect_url' => (string)$decoded['url'], 'session' => $updated];
    }

    public static function startP24Checkout(PayStore $store, array $session, array $cfg, array $consents): array
    {
        $p24 = $cfg['providers']['przelewy24'] ?? [];
        if (empty($p24['merchant_id']) || empty($p24['pos_id']) || empty($p24['crc']) || empty($p24['api_key'])) {
            throw new RuntimeException('Przelewy24 nie są jeszcze skonfigurowane w pay.config.php.', 422);
        }
        $host = !empty($p24['sandbox']) ? 'https://sandbox.przelewy24.pl' : 'https://secure.przelewy24.pl';
        $signData = [
            'sessionId' => (string)$session['id'],
            'merchantId' => (int)$p24['merchant_id'],
            'amount' => (int)$session['gross_minor'],
            'currency' => (string)$session['currency'],
            'crc' => (string)$p24['crc'],
        ];
        $sign = hash('sha384', (string)json_encode($signData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $payload = [
            'merchantId' => (int)$p24['merchant_id'],
            'posId' => (int)$p24['pos_id'],
            'sessionId' => (string)$session['id'],
            'amount' => (int)$session['gross_minor'],
            'currency' => (string)$session['currency'],
            'description' => 'Onitok ' . (string)$session['plan_name'] . ' (' . (string)$session['external_order_id'] . ')',
            'email' => (string)$session['buyer_email'],
            'country' => (string)($session['buyer_country'] ?: 'PL'),
            'language' => 'pl',
            'urlReturn' => self::appendReturnParams((string)$session['return_url'], ['order' => $session['external_order_id'], 'pay_session' => $session['id'], 'pay_status' => 'returned']),
            'urlStatus' => rtrim((string)$cfg['base_url'], '/') . '/api.php?op=webhook/przelewy24',
            'sign' => $sign,
        ];
        $ch = curl_init($host . '/api/v1/transaction/register');
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować klienta P24.', 503);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERPWD => (string)$p24['pos_id'] . ':' . (string)$p24['api_key'],
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        $token = (string)($decoded['data']['token'] ?? '');
        if ($code < 200 || $code >= 300 || $token === '') {
            throw new RuntimeException('Bramka Przelewy24 odrzuciła rejestrację transakcji.', 502);
        }
        $redirect = $host . '/trnRequest/' . rawurlencode($token);
        $updated = $store->markProviderRedirect((string)$session['id'], 'przelewy24', $token, $redirect, $consents);
        return ['redirect_url' => $redirect, 'session' => $updated];
    }

    public static function startPayuCheckout(array $cfg): never
    {
        $payu = $cfg['providers']['payu'] ?? [];
        if (empty($payu['pos_id']) || empty($payu['second_key']) || empty($payu['client_id']) || empty($payu['client_secret'])) {
            throw new RuntimeException('PayU nie jest jeszcze skonfigurowane w pay.config.php.', 422);
        }
        throw new RuntimeException('Adapter PayU wymaga pełnego wdrożenia produkcyjnego kluczy POS.', 501);
    }

    public static function startTpayCheckout(array $cfg): never
    {
        $tpay = $cfg['providers']['tpay'] ?? [];
        if (empty($tpay['client_id']) || empty($tpay['client_secret'])) {
            throw new RuntimeException('Tpay nie jest jeszcze skonfigurowane w pay.config.php.', 422);
        }
        throw new RuntimeException('Adapter Tpay wymaga pełnego wdrożenia produkcyjnego kluczy API.', 501);
    }

    public static function startBankTransfer(PayStore $store, array $session, array $cfg, array $consents): array
    {
        $merchant = $cfg['merchants'][(string)$session['merchant_id']] ?? [];
        $reference = 'ONITOK-' . strtoupper(substr((string)$session['external_order_id'], -8));
        $updated = $store->markAwaitingTransfer((string)$session['id'], $reference, $consents);
        $webhook = PayCrypto::dispatchMerchantWebhook($store, $updated, $merchant, 'payment.awaiting_transfer');
        $returnUrl = self::appendReturnParams((string)$updated['return_url'], [
            'order' => $updated['external_order_id'],
            'pay_session' => $updated['id'],
            'pay_status' => 'awaiting_transfer',
        ]);
        return [
            'session' => $updated,
            'reference' => $reference,
            'bank' => $cfg['providers']['bank_transfer'] ?? [],
            'webhook' => $webhook,
            'return_url' => $returnUrl,
        ];
    }

    public static function completeSandbox(PayStore $store, array $session, array $cfg, array $consents): array
    {
        if (empty($cfg['providers']['sandbox']['enabled'])) {
            throw new RuntimeException('Tryb sandbox jest wyłączony na tym środowisku.', 403);
        }
        $merchant = $cfg['merchants'][(string)$session['merchant_id']] ?? [];
        $ref = 'SANDBOX-' . strtoupper(substr(hash('sha256', (string)$session['id']), 0, 10));
        $eventKey = 'sandbox:' . $session['id'];
        $updated = $store->markPaid(
            (string)$session['id'],
            'sandbox',
            false,
            $ref,
            $eventKey,
            ['simulation' => true, 'session_id' => $session['id'], 'reference' => $ref],
            $consents
        );
        $webhook = PayCrypto::dispatchMerchantWebhook($store, $updated, $merchant, 'payment.paid');
        $returnUrl = self::appendReturnParams((string)$updated['return_url'], [
            'order' => $updated['external_order_id'],
            'pay_session' => $updated['id'],
            'pay_status' => 'paid',
            'mode' => 'sandbox',
        ]);
        return [
            'session' => $updated,
            'webhook' => $webhook,
            'return_url' => $returnUrl,
        ];
    }
}
