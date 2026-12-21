<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Pay;

/**
 * Central geo-routing client delegating provider selection to api.prototypowanie.pl
 * with deterministic local fallback when router DNS/TLS is unreachable.
 */
final class PayRouterClient
{
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    public static function localGeoFallback(string $country, string $mode, string $currency, string $vatId = ''): array
    {
        $cc = strtoupper(trim($country)) ?: 'PL';
        $normMode = $mode === 'subscription' ? 'subscription' : 'payment';
        $cleanVat = strtoupper((string)preg_replace('/[\s-]+/', '', trim($vatId)));
        if ($cc === 'PL') {
            $region = 'PL';
            $vatBps = 2300;
            $vatRule = 'PL VAT 23%';
            $order = $normMode === 'subscription'
                ? ['stripe', 'przelewy24', 'tpay', 'payu', 'bank_transfer', 'sandbox']
                : ['przelewy24', 'tpay', 'payu', 'stripe', 'bank_transfer', 'sandbox'];
        } elseif (in_array($cc, self::EU_COUNTRIES, true)) {
            $region = 'EU';
            $hasVat = preg_match('/^[A-Z]{2}[A-Z0-9]{6,14}$/', $cleanVat) === 1;
            $vatBps = $hasVat ? 0 : 2300;
            $vatRule = $hasVat ? 'EU Reverse Charge 0% (VAT-UE)' : 'EU bez aktywnego VAT-UE (23%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        } else {
            $region = 'GLOBAL';
            $vatBps = 0;
            $vatRule = 'Eksport usług poza UE (0%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        }
        return [
            'routing_version' => 'prototypowanie.pay-router/local-fallback',
            'routing_source' => 'local-geo-fallback',
            'country' => $cc,
            'region' => $region,
            'mode' => $normMode,
            'billing_entity' => [
                'id' => $region === 'PL' ? 'prototypowanie-pl' : ($region === 'EU' ? 'prototypowanie-pl-eu' : 'prototypowanie-pl-global'),
                'legal_name' => 'prototypowanie.pl (' . ($region === 'PL' ? 'Polska' : ($region === 'EU' ? 'EU B2B' : 'Global Export')) . ')',
                'country' => 'PL',
            ],
            'currency' => strtoupper($currency ?: 'PLN'),
            'vat_bps' => $vatBps,
            'vat_rule' => $vatRule,
            'provider_order' => $order,
            'selected_provider' => 'bank_transfer',
        ];
    }

    public static function resolveAndRegisterIntent(array $cfg, array $sessionPayload): array
    {
        $router = $cfg['router'] ?? [];
        $apiUrl = rtrim((string)($router['api_url'] ?? ''), '/');
        $channelId = (string)($router['channel_id'] ?? 'pay-onitok-com');
        $secret = (string)($router['channel_secret'] ?? '');

        $cc = (string)($sessionPayload['buyer_country'] ?? 'PL');
        $mode = (string)($sessionPayload['mode'] ?? 'payment');
        $curr = (string)($sessionPayload['currency'] ?? 'PLN');
        $vatId = (string)($sessionPayload['buyer_nip'] ?? '');

        if ($apiUrl !== '' && $secret !== '' && extension_loaded('curl')) {
            $target = $apiUrl . '/api.php?op=intents/create';
            $parts = parse_url($target);
            $host = strtolower((string)($parts['host'] ?? ''));
            $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
            if ($isLoop || ($parts['scheme'] ?? '') === 'https') {
                $body = json_encode([
                    'external_order_id' => $sessionPayload['external_order_id'],
                    'mode' => $mode,
                    'billing_interval' => $sessionPayload['billing_interval'] ?? ($mode === 'subscription' ? 'month' : 'one_time'),
                    'plan_id' => $sessionPayload['plan_id'],
                    'plan_name' => $sessionPayload['plan_name'],
                    'currency' => $curr,
                    'amount_minor' => (int)$sessionPayload['amount_minor'],
                    'vat_minor' => (int)$sessionPayload['vat_minor'],
                    'gross_minor' => (int)$sessionPayload['gross_minor'],
                    'buyer_email' => $sessionPayload['buyer_email'],
                    'buyer_country' => $cc,
                    'buyer_vat_id' => $vatId,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
                $ts = (string)time();
                $sig = PayCrypto::signMerchantPayload($ts, $body, $secret);
                $ch = curl_init($target);
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $body,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_TIMEOUT => 5,
                        CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                        CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
                        CURLOPT_SSL_VERIFYPEER => !$isLoop,
                        CURLOPT_HTTPHEADER => [
                            'Content-Type: application/json; charset=utf-8',
                            'X-Channel-Id: ' . $channelId,
                            'X-Router-Timestamp: ' . $ts,
                            'X-Router-Signature: ' . $sig,
                        ],
                    ]);
                    $resp = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    $decoded = is_string($resp) ? json_decode($resp, true) : null;
                    if (is_array($decoded) && $code >= 200 && $code < 300 && !empty($decoded['ok'])) {
                        return [
                            'routing_source' => 'api.prototypowanie.pl',
                            'route' => (array)$decoded['route'],
                            'intent' => (array)$decoded['intent'],
                        ];
                    }
                }
            }
        }

        return [
            'routing_source' => 'local-geo-fallback',
            'route' => self::localGeoFallback($cc, $mode, $curr, $vatId),
            'intent' => null,
        ];
    }

    public static function lookupCompany(array $cfg, string $nip, string $country = 'PL'): array
    {
        $router = $cfg['router'] ?? [];
        $apiUrl = rtrim((string)($router['api_url'] ?? ''), '/');
        $channelId = (string)($router['channel_id'] ?? 'pay-onitok-com');
        $secret = (string)($router['channel_secret'] ?? '');
        if ($apiUrl === '' || $secret === '' || !extension_loaded('curl')) {
            throw new \RuntimeException('Brak skonfigurowanego połączenia z centralnym routerem api.prototypowanie.pl.', 503);
        }
        $target = $apiUrl . '/api.php?op=company/lookup';
        $parts = parse_url($target);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoop && ($parts['scheme'] ?? '') !== 'https') {
            throw new \RuntimeException('Wymagany adres HTTPS routera firm.', 503);
        }
        $body = json_encode([
            'nip' => trim($nip),
            'country' => strtoupper(trim($country)) ?: 'PL',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $ts = (string)time();
        $sig = PayCrypto::signMerchantPayload($ts, $body, $secret);
        $ch = curl_init($target);
        if ($ch === false) {
            throw new \RuntimeException('Nie można zainicjalizować zapytania cURL.', 503);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
                'X-Channel-Id: ' . $channelId,
                'X-Router-Timestamp: ' . $ts,
                'X-Router-Signature: ' . $sig,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        if ($code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['ok'])) {
            return $decoded;
        }
        $err = (is_array($decoded) && !empty($decoded['error']))
            ? (string)$decoded['error']
            : ('Błąd wyszukiwania danych firmy (HTTP ' . $code . ').');
        throw new \RuntimeException($err, ($code >= 400 && $code < 600) ? $code : 502);
    }

    public static function defaultPlans(): array
    {
        return [
            ['id' => 'start', 'name' => 'Onitok Start (VM / Docker)', 'mode' => 'payment', 'interval' => 'one_time', 'net_minor' => 490000, 'currency' => 'PLN'],
            ['id' => 'local-box', 'name' => 'Onitok Local Box (Appliance)', 'mode' => 'payment', 'interval' => 'one_time', 'net_minor' => 890000, 'currency' => 'PLN'],
            ['id' => 'autonomous-pro', 'name' => 'Onitok Autonomous Pro', 'mode' => 'payment', 'interval' => 'one_time', 'net_minor' => 1690000, 'currency' => 'PLN'],
            ['id' => 'start-support', 'name' => 'Onitok Start — Wsparcie i aktualizacje', 'mode' => 'subscription', 'interval' => 'year', 'net_minor' => 240000, 'currency' => 'PLN'],
        ];
    }

    public static function fetchLivePlans(array $cfg): array
    {
        $router = is_array($cfg['router'] ?? null) ? $cfg['router'] : [];
        $apiUrl = rtrim((string)($router['api_url'] ?? 'https://api.prototypowanie.pl'), '/');
        $channelId = trim((string)($router['channel_id'] ?? 'pay-onitok-com')) ?: 'pay-onitok-com';
        if ($apiUrl !== '' && extension_loaded('curl')) {
            $target = $apiUrl . '/api.php?op=offers/channel&channel=' . rawurlencode($channelId);
            $parts = parse_url($target);
            $host = strtolower((string)($parts['host'] ?? ''));
            $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
            $allowLoop = !empty($cfg['allow_loopback_urls']) || getenv('ONITOK_PAY_ALLOW_LOOPBACK') === '1';
            if (($isLoop && $allowLoop) || ($parts['scheme'] ?? '') === 'https') {
                $ch = curl_init($target);
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 2,
                        CURLOPT_TIMEOUT => 3,
                        CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                        CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
                        CURLOPT_SSL_VERIFYPEER => !$isLoop,
                        CURLOPT_HTTPHEADER => ['Accept: application/json'],
                    ]);
                    $resp = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    $decoded = is_string($resp) ? json_decode($resp, true) : null;
                    $livePlans = is_array($decoded['channel']['plans'] ?? null) ? $decoded['channel']['plans'] : [];
                    if ($code === 200 && is_array($decoded) && !empty($decoded['ok']) && $livePlans !== []) {
                        $sha = (string)($decoded['channel']['plans_sha256'] ?? hash('sha256', json_encode($livePlans, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]'));
                        return ['source' => 'api.prototypowanie.pl', 'plans' => $livePlans, 'plans_sha256' => $sha];
                    }
                }
            }
        }
        $fallback = self::defaultPlans();
        $sha = hash('sha256', json_encode($fallback, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
        return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $sha];
    }
}
