<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Pay;

use RuntimeException;

/**
 * Cryptographic HMAC signing/verification for merchant protocol and PSP webhook verification.
 */
final class PayCrypto
{
    public static function signMerchantPayload(string $timestamp, string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    public static function verifyMerchantRequest(array $server, string $rawBody, array $merchants): array
    {
        $merchantId = trim((string)($server['HTTP_X_MERCHANT_ID'] ?? ''));
        $ts = trim((string)($server['HTTP_X_PAY_TIMESTAMP'] ?? ''));
        $sig = strtolower(trim((string)($server['HTTP_X_PAY_SIGNATURE'] ?? '')));

        if ($merchantId === '' || !isset($merchants[$merchantId]) || empty($merchants[$merchantId]['secret'])) {
            throw new RuntimeException('Nieznany lub nieautoryzowany merchant.', 401);
        }
        if ($ts === '' || !ctype_digit($ts)) {
            throw new RuntimeException('Brak lub błędny nagłówek X-Pay-Timestamp.', 401);
        }
        if (abs(time() - (int)$ts) > 300) {
            throw new RuntimeException('Przekroczone okno czasowe podpisu żądania.', 401);
        }
        $expected = self::signMerchantPayload($ts, $rawBody, (string)$merchants[$merchantId]['secret']);
        if ($sig === '' || !hash_equals($expected, $sig)) {
            throw new RuntimeException('Nieprawidłowy podpis HMAC żądania.', 403);
        }
        return ['merchant_id' => $merchantId] + $merchants[$merchantId];
    }

    public static function verifyStripeSignature(string $rawBody, string $sigHeader, string $secret, int $tolerance = 300): bool
    {
        if ($secret === '' || $sigHeader === '') {
            return false;
        }
        $timestamp = '';
        $signatures = [];
        foreach (explode(',', $sigHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't') {
                $timestamp = $kv[1];
            } elseif ($kv[0] === 'v1') {
                $signatures[] = strtolower($kv[1]);
            }
        }
        if ($timestamp === '' || !ctype_digit($timestamp) || $signatures === []) {
            return false;
        }
        if ($tolerance > 0 && abs(time() - (int)$timestamp) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }
        return false;
    }

    public static function verifyP24Signature(array $payload, string $crc): bool
    {
        if ($crc === '' || empty($payload['sign'])) {
            return false;
        }
        $data = [
            'merchantId' => (int)($payload['merchantId'] ?? 0),
            'posId' => (int)($payload['posId'] ?? 0),
            'sessionId' => (string)($payload['sessionId'] ?? ''),
            'amount' => (int)($payload['amount'] ?? 0),
            'originAmount' => (int)($payload['originAmount'] ?? 0),
            'currency' => (string)($payload['currency'] ?? ''),
            'orderId' => (int)($payload['orderId'] ?? 0),
            'methodId' => (int)($payload['methodId'] ?? 0),
            'statement' => (string)($payload['statement'] ?? ''),
            'crc' => $crc,
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }
        $expected = hash('sha384', $json);
        return hash_equals($expected, strtolower((string)$payload['sign']));
    }

    public static function verifyPayuSignature(string $rawBody, string $sigHeader, string $secondKey): bool
    {
        if ($secondKey === '' || $sigHeader === '') {
            return false;
        }
        $pairs = [];
        foreach (explode(';', $sigHeader) as $item) {
            $kv = explode('=', trim($item), 2);
            if (count($kv) === 2) {
                $pairs[strtolower(trim($kv[0]))] = strtolower(trim($kv[1]));
            }
        }
        $sent = $pairs['signature'] ?? '';
        $algo = $pairs['algorithm'] ?? 'md5';
        if ($sent === '' || !in_array($algo, ['md5', 'sha256'], true)) {
            return false;
        }
        $expected = hash($algo, $rawBody . $secondKey);
        return hash_equals($expected, $sent);
    }

    public static function sessionPublicView(array $s): array
    {
        return [
            'id' => (string)$s['id'],
            'merchant_id' => (string)$s['merchant_id'],
            'external_order_id' => (string)$s['external_order_id'],
            'plan_id' => (string)$s['plan_id'],
            'plan_name' => (string)$s['plan_name'],
            'tenant_slug' => (string)$s['tenant_slug'],
            'currency' => (string)$s['currency'],
            'amount_minor' => (int)$s['amount_minor'],
            'vat_minor' => (int)$s['vat_minor'],
            'gross_minor' => (int)$s['gross_minor'],
            'status' => (string)$s['status'],
            'provider' => (string)$s['provider'],
            'is_live' => ((int)$s['is_live']) === 1,
            'payment_reference' => (string)$s['payment_reference'],
            'receipt_sha256' => (string)$s['receipt_sha256'],
            'paid_at' => (string)$s['paid_at'],
            'expires_at' => (int)$s['expires_at'],
        ];
    }

    public static function dispatchMerchantWebhook(PayStore $store, array $session, array $merchant, string $eventType = 'payment.status_changed'): array
    {
        $secret = (string)($merchant['secret'] ?? '');
        $target = (string)($session['webhook_url'] ?? '');
        if ($secret === '' || $target === '') {
            return ['delivered' => false, 'http_code' => 0, 'error' => 'missing_merchant_webhook'];
        }
        $payload = [
            'event' => $eventType,
            'sent_at' => gmdate('c'),
            'session' => self::sessionPublicView($session),
        ];
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $ts = (string)time();
        $sig = self::signMerchantPayload($ts, $raw, $secret);

        if (!extension_loaded('curl')) {
            $store->recordOutbox((string)$session['id'], $target, $eventType, $raw, $sig, 0, false, 'curl_missing');
            return ['delivered' => false, 'http_code' => 0, 'error' => 'curl_missing'];
        }

        $ch = curl_init($target);
        if ($ch === false) {
            $store->recordOutbox((string)$session['id'], $target, $eventType, $raw, $sig, 0, false, 'curl_init_failed');
            return ['delivered' => false, 'http_code' => 0, 'error' => 'curl_init_failed'];
        }
        $parts = parse_url($target);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $raw,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => $isLoopback ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoopback ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoopback,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'X-Onitok-Pay-Event: ' . $eventType,
                'X-Onitok-Pay-Timestamp: ' . $ts,
                'X-Onitok-Pay-Signature: ' . $sig,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : '';
        curl_close($ch);

        $delivered = ($resp !== false && $code >= 200 && $code < 300);
        $store->recordOutbox((string)$session['id'], $target, $eventType, $raw, $sig, $code, $delivered, $err);
        return ['delivered' => $delivered, 'http_code' => $code, 'error' => $err];
    }
}
