<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('ONITOK_PAY_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/onitok-pay-app/lib')
    ? dirname(__DIR__) . '/onitok-pay-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/PayConfig.php';
require_once $libDir . '/PayAuth.php';
require_once $libDir . '/PayStore.php';
require_once $libDir . '/PayCrypto.php';
require_once $libDir . '/PayRouterClient.php';
require_once $libDir . '/PayProviders.php';

use Onitok\Pay\PayAuth;
use Onitok\Pay\PayConfig;
use Onitok\Pay\PayCrypto;
use Onitok\Pay\PayProviders;
use Onitok\Pay\PayRouterClient;
use Onitok\Pay\PayStore;

header_remove('X-Powered-By');
header('Strict-Transport-Security: max-age=31536000');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Cache-Control: no-store');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

try {
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $cfg = PayConfig::load();

    if ($op === 'healthz' && $method === 'GET') {
        $sendJson(200, [
            'ok' => true,
            'service' => 'onitok-pay',
            'schema' => 'onitok.pay/v1',
            'auth_required' => true,
            'router_url' => (string)($cfg['router']['api_url'] ?? 'https://api.prototypowanie.pl'),
            'sandbox_enabled' => !empty($cfg['providers']['sandbox']['enabled']),
        ]);
    }
    if ($op === 'catalog' && $method === 'GET') {
        $live = PayRouterClient::fetchLivePlans($cfg);
        $sendJson(200, [
            'ok' => true,
            'channel_id' => (string)($cfg['router']['channel_id'] ?? 'pay-onitok-com'),
            'domain' => 'pay.onitok.com',
            'source' => $live['source'],
            'plans_sha256' => $live['plans_sha256'],
            'plans' => $live['plans'],
        ]);
    }

    if ($op === 'auth/login' && $method === 'GET') {
        PayAuth::beginLogin($cfg, trim((string)($_GET['session'] ?? '')));
    }
    if ($op === 'auth/callback' && $method === 'GET') {
        $sid = PayAuth::handleCallback($cfg, $_GET);
        header('Location: ' . ($sid !== '' ? '/?session=' . rawurlencode($sid) : '/'), true, 302);
        exit;
    }
    if ($op === 'session' && $method === 'GET') {
        $actor = PayAuth::actor($cfg);
        $sendJson(200, [
            'ok' => true,
            'authenticated' => $actor !== null,
            'email' => $actor['email'] ?? null,
            'csrf' => PayAuth::csrfToken(),
        ]);
    }
    if ($op === 'auth/logout' && $method === 'POST') {
        PayAuth::requireCsrf();
        PayAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    if ($op === 'openapi' && $method === 'GET') {
        $sendJson(200, [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Onitok Pay API (Auth Required)', 'version' => '1.1.0'],
            'paths' => [
                '/api.php?op=healthz' => ['get' => ['summary' => 'Stan usługi']],
                '/api.php?op=catalog' => ['get' => ['summary' => 'Publiczny katalog ofert live z api.prototypowanie.pl']],
                '/api.php?op=auth/login' => ['get' => ['summary' => 'Logowanie PersonAuth OIDC+PKCE']],
                '/api.php?op=providers' => ['get' => ['summary' => 'Gotowość operatorów płatności (wymaga logowania)']],
                '/api.php?op=my-sessions' => ['get' => ['summary' => 'Sesje płatności zalogowanego użytkownika']],
                '/api.php?op=company/lookup' => ['post' => ['summary' => 'Wyszukiwanie firmy NIP/VAT-UE przez api.prototypowanie.pl (wymaga logowania)']],
                '/api.php?op=route' => ['post' => ['summary' => 'Geo-routing przez api.prototypowanie.pl (wymaga logowania)']],
                '/api.php?op=sessions/create' => ['post' => ['summary' => 'Utwórz sesję płatności (HMAC)']],
                '/api.php?op=sessions/status' => ['get' => ['summary' => 'Status sesji płatności (HMAC)']],
                '/api.php?op=checkout/start' => ['post' => ['summary' => 'Rozpocznij metodę płatności (Auth + Ownership + CSRF)']],
                '/api.php?op=checkout/sandbox-complete' => ['post' => ['summary' => 'Symulacja Sandbox (Auth + Ownership + CSRF)']],
                '/api.php?op=webhook/stripe' => ['post' => ['summary' => 'Webhook Stripe (raw body HMAC)']],
                '/api.php?op=webhook/przelewy24' => ['post' => ['summary' => 'Webhook Przelewy24 (SHA-384)']],
            ],
        ]);
    }

    $store = new PayStore((string)$cfg['db_path']);

    // Server-to-server merchant HMAC protocol (user.onitok.com -> pay.onitok.com)
    if ($op === 'sessions/create') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 131072);
        $merchant = PayCrypto::verifyMerchantRequest($_SERVER, $raw, $cfg['merchants']);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $body['merchant_id'] = $merchant['merchant_id'];
        $routed = PayRouterClient::resolveAndRegisterIntent($cfg, $body);
        $body['router_intent_id'] = (string)($routed['intent']['id'] ?? '');
        $body['geo_route'] = $routed['route'];
        $session = $store->createSession($body, $merchant, (bool)$cfg['allow_loopback_urls']);
        $sendJson(200, [
            'ok' => true,
            'session' => PayCrypto::sessionPublicView($session),
            'routing' => $routed,
            'checkout_url' => rtrim((string)$cfg['base_url'], '/') . '/?session=' . rawurlencode((string)$session['id']),
        ]);
    }

    if ($op === 'sessions/status') {
        if ($method !== 'GET') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET.']);
        }
        $sid = trim((string)($_GET['id'] ?? ''));
        $merchant = PayCrypto::verifyMerchantRequest($_SERVER, 'GET:' . $sid, $cfg['merchants']);
        $session = $store->getSession($sid);
        if ($session === null || (string)$session['merchant_id'] !== (string)$merchant['merchant_id']) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji.']);
        }
        $sendJson(200, ['ok' => true, 'session' => PayCrypto::sessionPublicView($session)]);
    }

    // External PSP raw-body webhook receivers
    if ($op === 'webhook/stripe' && $method === 'POST') {
        $raw = (string)file_get_contents('php://input', false, null, 0, 262144);
        $whSecret = (string)($cfg['providers']['stripe']['webhook_secret'] ?? '');
        $sigHeader = (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
        if (!PayCrypto::verifyStripeSignature($raw, $sigHeader, $whSecret)) {
            $sendJson(403, ['ok' => false, 'error' => 'Nieprawidłowy podpis webhooka Stripe.']);
        }
        $event = json_decode($raw, true);
        if (!is_array($event) || ($event['type'] ?? '') !== 'checkout.session.completed') {
            $sendJson(200, ['ok' => true, 'ignored' => true]);
        }
        $obj = $event['data']['object'] ?? [];
        $sid = (string)($obj['client_reference_id'] ?? ($obj['metadata']['onitok_pay_session'] ?? ''));
        $session = $store->getSession($sid);
        if ($session === null) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji Stripe.']);
        }
        $amountTotal = (int)($obj['amount_total'] ?? -1);
        $currency = strtoupper((string)($obj['currency'] ?? ''));
        if ($amountTotal !== (int)$session['gross_minor'] || $currency !== (string)$session['currency']) {
            $sendJson(409, ['ok' => false, 'error' => 'Niezgodność kwoty lub waluty Stripe.']);
        }
        if (($obj['payment_status'] ?? '') !== 'paid') {
            $sendJson(200, ['ok' => true, 'pending' => true]);
        }
        $isLive = !empty($event['livemode']);
        $ref = (string)($obj['payment_intent'] ?? $obj['id'] ?? 'stripe');
        $updated = $store->markPaid($sid, 'stripe', $isLive, $ref, 'stripe:' . (string)($event['id'] ?? $ref), $event);
        $merchant = $cfg['merchants'][(string)$updated['merchant_id']] ?? [];
        PayCrypto::dispatchMerchantWebhook($store, $updated, $merchant, 'payment.paid');
        $sendJson(200, ['ok' => true]);
    }

    if ($op === 'webhook/przelewy24' && $method === 'POST') {
        $raw = (string)file_get_contents('php://input', false, null, 0, 262144);
        $payload = json_decode($raw, true);
        $crc = (string)($cfg['providers']['przelewy24']['crc'] ?? '');
        if (!is_array($payload) || !PayCrypto::verifyP24Signature($payload, $crc)) {
            $sendJson(403, ['ok' => false, 'error' => 'Nieprawidłowy podpis Przelewy24.']);
        }
        $sid = (string)($payload['sessionId'] ?? '');
        $session = $store->getSession($sid);
        if ($session === null) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji P24.']);
        }
        if ((int)($payload['amount'] ?? -1) !== (int)$session['gross_minor'] || strtoupper((string)($payload['currency'] ?? '')) !== (string)$session['currency']) {
            $sendJson(409, ['ok' => false, 'error' => 'Niezgodność kwoty lub waluty P24.']);
        }
        $isLive = empty($cfg['providers']['przelewy24']['sandbox']);
        $ref = 'P24-' . (string)($payload['orderId'] ?? '');
        $updated = $store->markPaid($sid, 'przelewy24', $isLive, $ref, 'p24:' . (string)($payload['orderId'] ?? $sid), $payload);
        $merchant = $cfg['merchants'][(string)$updated['merchant_id']] ?? [];
        PayCrypto::dispatchMerchantWebhook($store, $updated, $merchant, 'payment.paid');
        $sendJson(200, ['ok' => true]);
    }

    // All human browser endpoints strictly require PersonAuth login (HTTP 401 when unauthenticated)
    $actor = PayAuth::requireUser($cfg);

    if ($op === 'providers' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'providers' => PayConfig::providerStatuses($cfg)]);
    }

    if ($op === 'company/lookup') {
        $body = [];
        if ($method === 'POST') {
            $raw = (string)file_get_contents('php://input', false, null, 0, 8192);
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? $decoded : [];
        } elseif ($method !== 'GET') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET lub POST.']);
        }
        $nip = trim((string)($body['nip'] ?? $body['vat'] ?? $_GET['nip'] ?? $_GET['vat'] ?? ''));
        $country = trim((string)($body['country'] ?? $_GET['country'] ?? 'PL'));
        $sendJson(200, PayRouterClient::lookupCompany($cfg, $nip, $country));
    }

    if ($op === 'my-sessions' && $method === 'GET') {
        $items = array_map(
            static fn(array $s): array => PayCrypto::sessionPublicView($s),
            $store->listSessionsByEmail((string)$actor['email'])
        );
        $sendJson(200, ['ok' => true, 'items' => $items]);
    }

    if ($op === 'route') {
        $raw = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, 16384) : '';
        $body = $method === 'POST' ? (json_decode($raw, true) ?: []) : $_GET;
        $route = PayRouterClient::localGeoFallback(
            (string)($body['country'] ?? 'PL'),
            (string)($body['mode'] ?? 'payment'),
            (string)($body['currency'] ?? 'PLN'),
            (string)($body['vat_id'] ?? '')
        );
        $sendJson(200, ['ok' => true, 'route' => $route]);
    }

    if ($op === 'checkout/start' || $op === 'checkout/sandbox-complete') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        PayAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $sid = trim((string)($body['session_id'] ?? ''));
        $session = $store->getSession($sid);
        if ($session === null) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji płatności.']);
        }
        PayAuth::assertSessionOwner($actor, $session);
        if ((int)$session['expires_at'] < time() && (string)$session['status'] === 'open') {
            $sendJson(410, ['ok' => false, 'error' => 'Sesja płatności wygasła.']);
        }
        if (empty($body['consent_terms']) || empty($body['consent_digital'])) {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagana akceptacja regulaminu i zgody na dostarczenie cyfrowe.']);
        }
        $consents = ['terms' => true, 'digital' => true, 'accepted_at' => gmdate('c')];

        if ($op === 'checkout/sandbox-complete') {
            $res = PayProviders::completeSandbox($store, $session, $cfg, $consents);
            $sendJson(200, [
                'ok' => true,
                'session' => PayCrypto::sessionPublicView($res['session']),
                'webhook' => $res['webhook'],
                'return_url' => $res['return_url'],
            ]);
        }

        $provider = trim((string)($body['provider'] ?? ''));
        if ($provider === 'bank_transfer') {
            $res = PayProviders::startBankTransfer($store, $session, $cfg, $consents);
            $sendJson(200, [
                'ok' => true,
                'session' => PayCrypto::sessionPublicView($res['session']),
                'reference' => $res['reference'],
                'webhook' => $res['webhook'],
                'return_url' => $res['return_url'],
            ]);
        }
        if ($provider === 'stripe') {
            $res = PayProviders::startStripeCheckout($store, $session, $cfg, $consents);
            $sendJson(200, ['ok' => true, 'redirect_url' => $res['redirect_url'], 'session' => PayCrypto::sessionPublicView($res['session'])]);
        }
        if ($provider === 'przelewy24') {
            $res = PayProviders::startP24Checkout($store, $session, $cfg, $consents);
            $sendJson(200, ['ok' => true, 'redirect_url' => $res['redirect_url'], 'session' => PayCrypto::sessionPublicView($res['session'])]);
        }
        if ($provider === 'payu') {
            PayProviders::startPayuCheckout($cfg);
        }
        if ($provider === 'tpay') {
            PayProviders::startTpayCheckout($cfg);
        }
        $sendJson(422, ['ok' => false, 'error' => 'Nieznany dostawca płatności.']);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API płatności.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
