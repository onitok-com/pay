<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/PayConfig.php';
require_once dirname(__DIR__) . '/app/lib/PayStore.php';
require_once dirname(__DIR__) . '/app/lib/PayCrypto.php';
require_once dirname(__DIR__) . '/app/lib/PayProviders.php';
require_once dirname(__DIR__) . '/app/lib/PayRenderer.php';

use Onitok\Pay\PayConfig;
use Onitok\Pay\PayCrypto;
use Onitok\Pay\PayProviders;
use Onitok\Pay\PayRenderer;
use Onitok\Pay\PayStore;

function assertPay(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmp = sys_get_temp_dir() . '/onitok-pay-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {
    $secret = 'test_merchant_secret_' . bin2hex(random_bytes(8));
    $stripeWhSecret = 'whsec_test_' . bin2hex(random_bytes(8));
    $cfgFile = $tmp . '/pay.config.php';
    $dbFile = $tmp . '/pay.sqlite';
    $webhookCaptureFile = $tmp . '/captured_webhook.json';

    // 1. Start a local webhook receiver + pay server using a router wrapper
    $hookRouter = $tmp . '/hook_receiver.php';
    file_put_contents($hookRouter, '<?php
$raw = (string)file_get_contents("php://input");
file_put_contents(' . var_export($webhookCaptureFile, true) . ', json_encode([
    "ts" => $_SERVER["HTTP_X_ONITOK_PAY_TIMESTAMP"] ?? "",
    "sig" => $_SERVER["HTTP_X_ONITOK_PAY_SIGNATURE"] ?? "",
    "ev" => $_SERVER["HTTP_X_ONITOK_PAY_EVENT"] ?? "",
    "raw" => $raw,
]));
header("Content-Type: application/json");
echo json_encode(["ok" => true]);
');

    $hookPort = 18993;
    $payPort = 18994;

    file_put_contents($cfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$payPort}",
        'db_path' => $dbFile,
        'allow_loopback_urls' => true,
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

    // 3. XSS escaping in renderer
    $html = PayRenderer::renderCheckout($cfg, $s1, PayConfig::providerStatuses($cfg), 'csrf_tok');
    assertPay(!str_contains($html, '<script>alert(1)</script>') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'XSS escaped in checkout HTML');

    // 4. HMAC verification + tamper rejection
    $rawTest = '{"hello":"world"}';
    $ts = (string)time();
    $sig = PayCrypto::signMerchantPayload($ts, $rawTest, $secret);
    $verifiedMerchant = PayCrypto::verifyMerchantRequest([
        'HTTP_X_MERCHANT_ID' => 'user-onitok-com',
        'HTTP_X_PAY_TIMESTAMP' => $ts,
        'HTTP_X_PAY_SIGNATURE' => $sig,
    ], $rawTest, $cfg['merchants']);
    assertPay($verifiedMerchant['merchant_id'] === 'user-onitok-com', 'HMAC valid accepted');

    $tamperBlocked = false;
    try {
        PayCrypto::verifyMerchantRequest([
            'HTTP_X_MERCHANT_ID' => 'user-onitok-com',
            'HTTP_X_PAY_TIMESTAMP' => $ts,
            'HTTP_X_PAY_SIGNATURE' => $sig,
        ], '{"hello":"tampered"}', $cfg['merchants']);
    } catch (\RuntimeException $e) {
        $tamperBlocked = ($e->getCode() === 403);
    }
    assertPay($tamperBlocked, 'tampered payload rejected with 403');

    // 5. Stripe signature verification & fail-closed adapter
    $stripePayload = '{"id":"evt_1","type":"checkout.session.completed"}';
    $stripeSig = "t={$ts},v1=" . hash_hmac('sha256', "{$ts}.{$stripePayload}", $stripeWhSecret);
    assertPay(PayCrypto::verifyStripeSignature($stripePayload, $stripeSig, $stripeWhSecret), 'Stripe webhook signature verified');
    assertPay(!PayCrypto::verifyStripeSignature($stripePayload, "t={$ts},v1=0000", $stripeWhSecret), 'Invalid Stripe signature rejected');

    $stripeFailClosed = false;
    try {
        PayProviders::startStripeCheckout($store, $s1, $cfg, ['terms' => true]);
    } catch (\RuntimeException $e) {
        $stripeFailClosed = ($e->getCode() === 422);
    }
    assertPay($stripeFailClosed, 'Unconfigured Stripe adapter fails closed with 422');

    // 6. Bank transfer proforma flow
    $bt = PayProviders::startBankTransfer($store, $s1, $cfg, ['terms' => true, 'digital' => true]);
    assertPay($bt['session']['status'] === 'awaiting_transfer' && str_starts_with($bt['reference'], 'ONITOK-'), 'Bank transfer marks awaiting_transfer');

    // 7. Start live HTTP servers & test sessions/create + sandbox webhook delivery
    $pidHook = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d %s >/dev/null 2>&1 & echo $!', $hookPort, escapeshellarg($hookRouter))));
    $pubDir = dirname(__DIR__) . '/app/public';
    $pidPay = (int)trim((string)shell_exec(sprintf('ONITOK_PAY_CONFIG=%s ONITOK_PAY_DB=%s ONITOK_PAY_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', escapeshellarg($cfgFile), escapeshellarg($dbFile), $payPort, escapeshellarg($pubDir))));

    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $h = @file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=healthz");
            if (is_string($h) && str_contains($h, '"service":"onitok-pay"')) {
                $ready = true;
                break;
            }
        }
        assertPay($ready, 'pay HTTP server ready');

        // HMAC POST sessions/create over HTTP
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
        $respRaw = @file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=sessions/create", false, $ctx);
        $resp = is_string($respRaw) ? json_decode($respRaw, true) : null;
        assertPay(is_array($resp) && ($resp['ok'] ?? false) === true && !empty($resp['session']['id']), 'HTTP sessions/create succeeded');

        // Complete Sandbox on s1 and verify signed webhook arrived at hookPort
        $sb = PayProviders::completeSandbox($store, $s1, PayConfig::load(), ['terms' => true, 'digital' => true]);
        assertPay($sb['session']['status'] === 'paid' && $sb['session']['is_live'] === 0 && $sb['webhook']['delivered'] === true, 'Sandbox marks paid + dispatches signed webhook');
        assertPay(is_file($webhookCaptureFile), 'Merchant webhook received over HTTP');
        $captured = json_decode((string)file_get_contents($webhookCaptureFile), true);
        $expectedSig = PayCrypto::signMerchantPayload((string)$captured['ts'], (string)$captured['raw'], $secret);
        assertPay(hash_equals($expectedSig, (string)$captured['sig']), 'Captured webhook HMAC signature valid');
    } finally {
        if ($pidPay > 0) {
            shell_exec("kill {$pidPay} 2>/dev/null || true");
        }
        if ($pidHook > 0) {
            shell_exec("kill {$pidHook} 2>/dev/null || true");
        }
    }

    echo "PASS onitok-com/pay store, HMAC, Stripe verify, B2B transfer, Sandbox webhook, and HTTP endpoints\n";
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
