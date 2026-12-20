<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Pay;

/**
 * Runtime configuration loader and provider readiness inspector for pay.onitok.com.
 */
final class PayConfig
{
    public const DEFAULT_CONFIG_FILE = '/var/www/vhosts/onitok.com/onitok-pay-private/pay.config.php';
    public const DEFAULT_DB_FILE = '/var/www/vhosts/onitok.com/onitok-pay-private/pay.sqlite';

    public static function load(): array
    {
        $cfgFile = getenv('ONITOK_PAY_CONFIG');
        $file = (is_string($cfgFile) && $cfgFile !== '') ? $cfgFile : self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($file) ? (require $file) : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }

        $envDb = getenv('ONITOK_PAY_DB');
        $dbPath = (is_string($envDb) && $envDb !== '')
            ? $envDb
            : (string)($loaded['db_path'] ?? self::DEFAULT_DB_FILE);

        $providers = is_array($loaded['providers'] ?? null) ? $loaded['providers'] : [];
        $seller = is_array($loaded['seller'] ?? null) ? $loaded['seller'] : [];
        $pa = is_array($loaded['personauth'] ?? null) ? $loaded['personauth'] : [];
        $router = is_array($loaded['router'] ?? null) ? $loaded['router'] : [];
        $envRouterUrl = getenv('ONITOK_PAY_ROUTER_URL');
        $envRouterSecret = getenv('ONITOK_PAY_ROUTER_SECRET');

        return [
            'base_url' => rtrim((string)($loaded['base_url'] ?? 'https://pay.onitok.com'), '/'),
            'db_path' => $dbPath,
            'allow_loopback_urls' => (bool)($loaded['allow_loopback_urls'] ?? (getenv('ONITOK_PAY_ALLOW_LOOPBACK') === '1')),
            'personauth' => [
                'issuer' => rtrim((string)($pa['issuer'] ?? 'https://personauth.com'), '/'),
                'client_id' => (string)($pa['client_id'] ?? 'pay-onitok-com'),
                'redirect_uri' => (string)($pa['redirect_uri'] ?? 'https://pay.onitok.com/auth-callback.php'),
            ],
            'router' => [
                'api_url' => rtrim((is_string($envRouterUrl) && $envRouterUrl !== '') ? $envRouterUrl : (string)($router['api_url'] ?? 'https://api.prototypowanie.pl'), '/'),
                'channel_id' => (string)($router['channel_id'] ?? 'pay-onitok-com'),
                'channel_secret' => (is_string($envRouterSecret) && $envRouterSecret !== '') ? $envRouterSecret : (string)($router['channel_secret'] ?? ''),
            ],
            'seller' => [
                'name' => (string)($seller['name'] ?? 'Softreck / Prototypowanie'),
                'email' => (string)($seller['email'] ?? 'info@prototypowanie.pl'),
                'nip' => (string)($seller['nip'] ?? ''),
                'address' => (string)($seller['address'] ?? ''),
            ],
            'merchants' => is_array($loaded['merchants'] ?? null) ? $loaded['merchants'] : [],
            'providers' => [
                'stripe' => array_merge(['secret_key' => '', 'publishable_key' => '', 'webhook_secret' => '', 'mode' => 'live'], (array)($providers['stripe'] ?? [])),
                'przelewy24' => array_merge(['merchant_id' => '', 'pos_id' => '', 'crc' => '', 'api_key' => '', 'sandbox' => false], (array)($providers['przelewy24'] ?? [])),
                'payu' => array_merge(['pos_id' => '', 'second_key' => '', 'client_id' => '', 'client_secret' => '', 'sandbox' => false], (array)($providers['payu'] ?? [])),
                'tpay' => array_merge(['client_id' => '', 'client_secret' => '', 'security_code' => '', 'sandbox' => false], (array)($providers['tpay'] ?? [])),
                'bank_transfer' => array_merge(['enabled' => true, 'recipient' => (string)($seller['name'] ?? 'Softreck / Prototypowanie'), 'bank_name' => '', 'iban' => '', 'days_due' => 7], (array)($providers['bank_transfer'] ?? [])),
                'sandbox' => array_merge(['enabled' => true], (array)($providers['sandbox'] ?? [])),
            ],
        ];
    }

    public static function providerStatuses(array $cfg): array
    {
        $p = $cfg['providers'];
        $stripeReady = $p['stripe']['secret_key'] !== '' && $p['stripe']['webhook_secret'] !== '';
        $p24Ready = $p['przelewy24']['merchant_id'] !== '' && $p['przelewy24']['pos_id'] !== '' && $p['przelewy24']['crc'] !== '' && $p['przelewy24']['api_key'] !== '';
        $payuReady = $p['payu']['pos_id'] !== '' && $p['payu']['second_key'] !== '' && $p['payu']['client_id'] !== '' && $p['payu']['client_secret'] !== '';
        $tpayReady = $p['tpay']['client_id'] !== '' && $p['tpay']['client_secret'] !== '';
        $bankEnabled = !empty($p['bank_transfer']['enabled']);
        $bankConfigured = $bankEnabled && trim((string)$p['bank_transfer']['iban']) !== '';
        $sandboxEnabled = !empty($p['sandbox']['enabled']);

        return [
            [
                'id' => 'stripe',
                'label' => 'Stripe (Karta / Apple Pay / Google Pay / Subskrypcje)',
                'configured' => $stripeReady,
                'enabled' => $stripeReady,
                'mode' => $stripeReady && str_starts_with((string)$p['stripe']['secret_key'], 'sk_live_') ? 'live' : 'unconfigured',
                'description' => $stripeReady ? 'Płatność natychmiastowa online przez Stripe Checkout.' : 'Oczekuje na klucze STRIPE w pay.config.php lub api.prototypowanie.pl.',
            ],
            [
                'id' => 'przelewy24',
                'label' => 'Przelewy24 (BLIK / Szybki przelew PL)',
                'configured' => $p24Ready,
                'enabled' => $p24Ready,
                'mode' => $p24Ready ? (!empty($p['przelewy24']['sandbox']) ? 'sandbox' : 'live') : 'unconfigured',
                'description' => $p24Ready ? 'BLIK oraz szybkie przelewy bankowe PL.' : 'Oczekuje na dane POS/CRC Przelewy24.',
            ],
            [
                'id' => 'payu',
                'label' => 'PayU (BLIK / Przelew / Karta)',
                'configured' => $payuReady,
                'enabled' => $payuReady,
                'mode' => $payuReady ? (!empty($p['payu']['sandbox']) ? 'sandbox' : 'live') : 'unconfigured',
                'description' => $payuReady ? 'Bramka PayU REST API v2.1.' : 'Oczekuje na klucze PayU OAuth.',
            ],
            [
                'id' => 'tpay',
                'label' => 'Tpay (BLIK / Przelew B2B)',
                'configured' => $tpayReady,
                'enabled' => $tpayReady,
                'mode' => $tpayReady ? (!empty($p['tpay']['sandbox']) ? 'sandbox' : 'live') : 'unconfigured',
                'description' => $tpayReady ? 'Bramka Tpay Open API.' : 'Oczekuje na dane Tpay.',
            ],
            [
                'id' => 'bank_transfer',
                'label' => 'Przelew B2B / Proforma',
                'configured' => $bankConfigured,
                'enabled' => $bankEnabled,
                'mode' => 'offline',
                'description' => $bankConfigured
                    ? 'Tradycyjny przelew bankowy B2B z numerem referencyjnym zamówienia.'
                    : 'Zamówienie z rejestracją proformy B2B (dane konta IBAN do uzupełnienia w pay.config.php).',
            ],
            [
                'id' => 'sandbox',
                'label' => 'Tryb testowy (Sandbox — bez obciążenia)',
                'configured' => $sandboxEnabled,
                'enabled' => $sandboxEnabled,
                'mode' => 'sandbox',
                'description' => 'Symulacja potwierdzonej płatności + podpisany webhook zwrotny do user.onitok.com (is_live=0).',
            ],
        ];
    }
}
