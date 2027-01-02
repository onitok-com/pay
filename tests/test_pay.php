<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/PayConfig.php';
require_once dirname(__DIR__) . '/app/lib/PayAuth.php';
require_once dirname(__DIR__) . '/app/lib/PayStore.php';
require_once dirname(__DIR__) . '/app/lib/PayCrypto.php';
require_once dirname(__DIR__) . '/app/lib/PayRouterClient.php';
require_once dirname(__DIR__) . '/app/lib/PayProviders.php';
require_once dirname(__DIR__) . '/app/lib/PayRenderer.php';

use Onitok\Pay\PayAuth;
use Onitok\Pay\PayConfig;
use Onitok\Pay\PayCrypto;
use Onitok\Pay\PayProviders;
use Onitok\Pay\PayRenderer;
use Onitok\Pay\PayRouterClient;
use Onitok\Pay\PayStore;

function assertPay(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function pickFreePortPay(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0');
    assertPay($sock !== false, 'allocated ephemeral loopback port');
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string)$name);
    return (int)end($parts);
}

$tmp = sys_get_temp_dir() . '/onitok-pay-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {
    $secret = 'test_merchant_secret_' . bin2hex(random_bytes(8));
    $routerSecret = 'test_router_secret_' . bin2hex(random_bytes(8));
    $stripeWhSecret = 'whsec_test_' . bin2hex(random_bytes(8));
    $cfgFile = $tmp . '/pay.config.php';
    $dbFile = $tmp . '/pay.sqlite';
    $webhookCaptureFile = $tmp . '/captured_webhook.json';

    $hookRouter = $tmp . '/hook_receiver.php';
    file_put_contents($hookRouter, '<?php
$uri = $_SERVER["REQUEST_URI"] ?? "";
$raw = (string)file_get_contents("php://input");
header("Content-Type: application/json");
if (str_contains($uri, "op=company/lookup")) {
    $ts = $_SERVER["HTTP_X_ROUTER_TIMESTAMP"] ?? "";
    $sig = $_SERVER["HTTP_X_ROUTER_SIGNATURE"] ?? "";
    $cid = $_SERVER["HTTP_X_CHANNEL_ID"] ?? "";
    $expected = hash_hmac("sha256", $ts . "." . $raw, ' . var_export($routerSecret, true) . ');
    if ($cid !== "pay-onitok-com" || !hash_equals($expected, $sig)) {
        http_response_code(403);
        echo json_encode(["ok" => false, "error" => "bad router sig"]);
        exit;
    }
    echo json_encode(["ok" => true, "company" => [
        "found" => true, "valid" => true, "source" => "mf-wykaz-vat",
        "country" => "PL", "nip" => "5252344078", "vat_id" => "PL5252344078",
        "name" => "GOOGLE POLAND SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ", "address" => "WARSZAWA",
    ]]);
    exit;
}
file_put_contents(' . var_export($webhookCaptureFile, true) . ', json_encode([
    "ts" => $_SERVER["HTTP_X_ONITOK_PAY_TIMESTAMP"] ?? "",
    "sig" => $_SERVER["HTTP_X_ONITOK_PAY_SIGNATURE"] ?? "",
    "ev" => $_SERVER["HTTP_X_ONITOK_PAY_EVENT"] ?? "",
    "raw" => $raw,
]));
echo json_encode(["ok" => true]);
');

    $hookPort = pickFreePortPay();
    $payPort = pickFreePortPay();

    file_put_contents($cfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$payPort}",
        'db_path' => $dbFile,
        'allow_loopback_urls' => true,
        'personauth' => [
            'issuer' => 'https://personauth.com',
            'client_id' => 'pay-onitok-com',
            'redirect_uri' => 'https://pay.onitok.com/auth-callback.php',
        ],
        'router' => [
            'api_url' => 'https://api.prototypowanie.pl',
            'channel_id' => 'pay-onitok-com',
            'channel_secret' => '',
        ],
        'seller' => ['name' => 'Test Seller', 'email' => 'test@example.com'],
        'merchants' => [
            'user-onitok-com' => [
                'secret' => $secret,
                'webhook_url' => "http://127.0.0.1:{$hookPort}/webhook",
                'allowed_return_hosts' => ['127.0.0.1'],
            ],
        ],
        'providers' => [
            'stripe' => ['secret_key' => '', 'publishable_key' => '', 'webhook_secret' => $stripeWhSecret],
            'bank_transfer' => ['enabled' => true, 'iban' => 'PL00111122223333444455556666'],
            'sandbox' => ['enabled' => true],
        ],
    ], true) . ";\n");

    putenv("ONITOK_PAY_CONFIG={$cfgFile}");
    putenv("ONITOK_PAY_DB={$dbFile}");
    putenv('ONITOK_PAY_ALLOW_LOOPBACK=1');

    $cfg = PayConfig::load();
    $store = new PayStore($dbFile);

    // 1. Geo-routing local fallback test (PL / DE / US)
    $pl = PayRouterClient::localGeoFallback('PL', 'payment', 'PLN', '5250001009');
    $de = PayRouterClient::localGeoFallback('DE', 'subscription', 'EUR', 'DE123456789');
    assertPay($pl['region'] === 'PL' && $pl['provider_order'][0] === 'przelewy24', 'PL prefers P24/Tpay/PayU');
    assertPay($de['region'] === 'EU' && $de['vat_bps'] === 0 && $de['provider_order'][0] === 'stripe', 'DE EU Reverse Charge prefers Stripe');

    // 2. Session creation & idempotency
    $s1 = $store->createSession([
        'merchant_id' => 'user-onitok-com',
        'external_order_id' => 'ord_test_001',
        'plan_id' => 'local-box',
        'plan_name' => 'Onitok Local Box',
        'tenant_slug' => 'acme.internal',
        'currency' => 'PLN',
        'amount_minor' => 890000,
        'vat_minor' => 204700,
        'gross_minor' => 1094700,
        'buyer_email' => 'buyer@acme.example',
        'buyer_name' => 'Acme <script>alert(1)</script> Sp. z o.o.',
        'buyer_nip' => '5250001009',
        'buyer_country' => 'PL',
        'return_url' => "http://127.0.0.1:{$hookPort}/return",
        'cancel_url' => "http://127.0.0.1:{$hookPort}/cancel",
        'geo_route' => $pl,
    ], $cfg['merchants']['user-onitok-com'], true);
    $s1Dup = $store->createSession([
        'merchant_id' => 'user-onitok-com',
        'external_order_id' => 'ord_test_001',
        'plan_id' => 'local-box',
        'plan_name' => 'Onitok Local Box',
        'currency' => 'PLN',
        'amount_minor' => 890000,
        'vat_minor' => 204700,
        'gross_minor' => 1094700,
        'buyer_email' => 'buyer@acme.example',
        'buyer_name' => 'Acme Sp. z o.o.',
        'return_url' => "http://127.0.0.1:{$hookPort}/return",
        'cancel_url' => "http://127.0.0.1:{$hookPort}/cancel",
    ], $cfg['merchants']['user-onitok-com'], true);
    assertPay($s1['id'] === $s1Dup['id'], 'idempotent session creation');

    // 3. Ownership enforcement unit test
    $wrongUserBlocked = false;
    try {
        PayAuth::assertSessionOwner(['email' => 'other@acme.example'], $s1);
    } catch (\RuntimeException $e) {
        $wrongUserBlocked = ($e->getCode() === 403);
    }
    assertPay($wrongUserBlocked, 'different buyer email rejected with 403');
    PayAuth::assertSessionOwner(['email' => 'BUYER@acme.example'], $s1);

    // 4. XSS escaping & login gate HTML
    $gateHtml = PayRenderer::renderLoginGate($s1['id']);
    assertPay(str_contains($gateHtml, '/api.php?op=auth/login&session=' . $s1['id']), 'login gate preserves session ID');
    $html = PayRenderer::renderCheckout($cfg, $s1, PayConfig::providerStatuses($cfg), 'csrf_tok');
    assertPay(!str_contains($html, '<script>alert(1)</script>') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'XSS escaped in checkout HTML');

    // 5. HMAC & Stripe verification + fail-closed adapter
    $ts = (string)time();
    $stripePayload = '{"id":"evt_1","type":"checkout.session.completed"}';
    $stripeSig = "t={$ts},v1=" . hash_hmac('sha256', "{$ts}.{$stripePayload}", $stripeWhSecret);
    assertPay(PayCrypto::verifyStripeSignature($stripePayload, $stripeSig, $stripeWhSecret), 'Stripe webhook signature verified');

    $stripeFailClosed = false;
    try {
        PayProviders::startStripeCheckout($store, $s1, $cfg, ['terms' => true]);
    } catch (\RuntimeException $e) {
        $stripeFailClosed = ($e->getCode() === 422);
    }
    assertPay($stripeFailClosed, 'Unconfigured Stripe adapter fails closed with 422');

    // 6. Bank transfer proforma + sandbox webhook over HTTP + unauthenticated 401 gate test
    $bt = PayProviders::startBankTransfer($store, $s1, $cfg, ['terms' => true, 'digital' => true]);
    assertPay($bt['session']['status'] === 'awaiting_transfer', 'Bank transfer marks awaiting_transfer');

    $pidHook = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d %s >/dev/null 2>&1 & echo $!', $hookPort, escapeshellarg($hookRouter))));
    $pubDir = dirname(__DIR__) . '/app/public';
    $pidPay = (int)trim((string)shell_exec(sprintf(
        'ONITOK_PAY_CONFIG=%s ONITOK_PAY_DB=%s ONITOK_PAY_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($cfgFile), escapeshellarg($dbFile), $payPort, escapeshellarg($pubDir)
    )));

    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $h = @file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=healthz");
            if (is_string($h) && str_contains($h, '"auth_required":true')) {
                $ready = true;
                break;
            }
        }
        assertPay($ready, 'pay HTTP server ready with auth_required=true');

        // Unauthenticated requests MUST return 401
        $ctx401 = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]);
        @file_get_contents("http://127.0.0.1:{$payPort}/", false, $ctx401);
        assertPay(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET / returns 401');

        $catRaw = (string)@file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=catalog", false, $ctx401);
        $catData = json_decode($catRaw, true);
        assertPay(str_contains($http_response_header[0] ?? '', '200') && ($catData['ok'] ?? false) === true && count($catData['plans'] ?? []) >= 1, 'public GET /api.php?op=catalog returns 200 with plans');

        @file_get_contents("http://127.0.0.1:{$payPort}/?session=" . $s1['id'], false, $ctx401);
        assertPay(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /?session=... returns 401');

        @file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=providers", false, $ctx401);
        assertPay(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=providers returns 401');

        @file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=company/lookup&nip=5252344078", false, $ctx401);
        assertPay(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=company/lookup returns 401');

        $oa = json_decode((string)@file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=openapi"), true);
        assertPay(is_array($oa) && isset($oa['paths']['/api.php?op=company/lookup']), 'openapi lists /api.php?op=company/lookup');

        $hdrs = (string)shell_exec(sprintf('curl -s -o /dev/null -D - %s', escapeshellarg("http://127.0.0.1:{$payPort}/api.php?op=auth/login&session=" . $s1['id'])));
        assertPay(str_contains($hdrs, 'client_id=pay-onitok-com'), 'auth/login uses pay-onitok-com client_id: ' . $hdrs);

        // Signed merchant sessions/create
        $reqBody = json_encode([
            'external_order_id' => 'ord_http_002',
            'plan_id' => 'start',
            'plan_name' => 'Start (VM / Docker)',
            'currency' => 'PLN',
            'amount_minor' => 490000,
            'vat_minor' => 112700,
            'gross_minor' => 602700,
            'buyer_email' => 'ops@firma.pl',
            'buyer_name' => 'Firma Sp. z o.o.',
            'return_url' => "http://127.0.0.1:{$hookPort}/return",
            'cancel_url' => "http://127.0.0.1:{$hookPort}/cancel",
        ], JSON_UNESCAPED_SLASHES);
        $ts2 = (string)time();
        $sig2 = PayCrypto::signMerchantPayload($ts2, $reqBody, $secret);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nX-Merchant-Id: user-onitok-com\r\nX-Pay-Timestamp: {$ts2}\r\nX-Pay-Signature: {$sig2}\r\n",
                'content' => $reqBody,
            ],
        ]);
        $resp = json_decode((string)@file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=sessions/create", false, $ctx), true);
        assertPay(is_array($resp) && ($resp['ok'] ?? false) === true && !empty($resp['routing']['route']['region']), 'HTTP sessions/create returns session + geo route');

        // Sandbox complete & signed webhook delivery
        $sb = PayProviders::completeSandbox($store, $s1, PayConfig::load(), ['terms' => true, 'digital' => true]);
        assertPay($sb['session']['status'] === 'paid' && $sb['webhook']['delivered'] === true && is_file($webhookCaptureFile), 'Sandbox marks paid and delivers signed webhook');

        // Signed PayRouterClient::lookupCompany against loopback mock router
        $cfgWithRouter = PayConfig::load();
        $cfgWithRouter['router'] = [
            'api_url' => "http://127.0.0.1:{$hookPort}",
            'channel_id' => 'pay-onitok-com',
            'channel_secret' => $routerSecret,
        ];
        $comp = PayRouterClient::lookupCompany($cfgWithRouter, '5252344078', 'PL');
        assertPay(($comp['ok'] ?? false) === true && ($comp['company']['nip'] ?? '') === '5252344078', 'PayRouterClient::lookupCompany works via signed HMAC router');

        // Dynamic live plans fetch via mock central offers server
        $mockDir = $tmp . '/mock-offers';
        mkdir($mockDir, 0700, true);
        file_put_contents($mockDir . '/api.php', <<<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode([
    'ok' => true,
    'channel' => [
        'channel_id' => $_GET['channel'] ?? 'pay-onitok-com',
        'plans_sha256' => 'override_onitok_sha',
        'plans' => [[
            'id' => 'start',
            'name' => 'Onitok Start Live',
            'mode' => 'payment',
            'interval' => 'one_time',
            'net_minor' => 555000,
            'currency' => 'PLN',
        ]],
    ],
]);
PHP
        );
        $mockPort = pickFreePortPay();
        $pidM = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $mockPort, escapeshellarg($mockDir))));
        try {
            $mReady = false;
            for ($i = 0; $i < 25; $i++) {
                usleep(80000);
                if (is_string(@file_get_contents("http://127.0.0.1:{$mockPort}/api.php?op=offers/channel&channel=pay-onitok-com"))) {
                    $mReady = true;
                    break;
                }
            }
            assertPay($mReady, 'mock offers server started for pay-onitok-com');
            $dyn = PayRouterClient::fetchLivePlans([
                'allow_loopback_urls' => true,
                'router' => ['api_url' => "http://127.0.0.1:{$mockPort}", 'channel_id' => 'pay-onitok-com'],
            ]);
            assertPay($dyn['source'] === 'api.prototypowanie.pl' && (int)$dyn['plans'][0]['net_minor'] === 555000, 'PayRouterClient::fetchLivePlans applies central price updates');
        } finally {
            if ($pidM > 0) shell_exec("kill {$pidM} 2>/dev/null || true");
            @unlink($mockDir . '/api.php');
            @rmdir($mockDir);
        }
    } finally {
        if ($pidPay > 0) shell_exec("kill {$pidPay} 2>/dev/null || true");
        if ($pidHook > 0) shell_exec("kill {$pidHook} 2>/dev/null || true");
    }

    $gateHtml = PayRenderer::renderLoginGate();
    assertPay(
        str_contains($gateHtml, 'onitok-portal-footer')
        && str_contains($gateHtml, 'portalmenu@9edbccfa3a311e5256540c6ff184ab5e3ac38edd/portalmenu.js')
        && str_contains($gateHtml, 'https://personauth.com/')
        && str_contains($gateHtml, 'https://onitok.com/')
        && str_contains($gateHtml, 'https://onitok.net/'),
        'PayRenderer includes standardized ecosystem footer and pinned PortalMenu widget'
    );

    echo "PASS onitok-com/pay auth-only 401 gate, ownership check, geo-routing, HMAC, and HTTP endpoints\n";
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
