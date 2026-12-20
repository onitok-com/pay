<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('ONITOK_PAY_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/onitok-pay-app/lib')
    ? dirname(__DIR__) . '/onitok-pay-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/PayConfig.php';
require_once $libDir . '/PayAuth.php';
require_once $libDir . '/PayCrypto.php';
require_once $libDir . '/PayRouterClient.php';
require_once $libDir . '/PayStore.php';
require_once $libDir . '/PayRenderer.php';

use Onitok\Pay\PayAuth;
use Onitok\Pay\PayConfig;
use Onitok\Pay\PayRenderer;
use Onitok\Pay\PayStore;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

try {
    $cfg = PayConfig::load();
    $sid = trim((string)($_GET['session'] ?? ''));
    $actor = PayAuth::actor($cfg);
    if ($actor === null) {
        http_response_code(401);
        echo PayRenderer::renderLoginGate($sid);
        exit;
    }

    $statuses = PayConfig::providerStatuses($cfg);
    $store = new PayStore((string)$cfg['db_path']);
    $csrf = PayAuth::csrfToken();

    if ($sid !== '') {
        $session = $store->getSession($sid);
        if ($session === null) {
            http_response_code(404);
            echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>404</title><p>Nie znaleziono sesji płatności.</p><p><a href="/">Portal płatności</a></p></html>';
            exit;
        }
        PayAuth::assertSessionOwner($actor, $session);
        echo PayRenderer::renderCheckout($cfg, $session, $statuses, $csrf, $actor);
        exit;
    }

    $mySessions = $store->listSessionsByEmail((string)$actor['email']);
    echo PayRenderer::renderOverview($cfg, $statuses, $actor, $mySessions, $csrf);
} catch (\Throwable $e) {
    $code = $e->getCode();
    http_response_code((is_int($code) && $code >= 400 && $code < 600) ? $code : 500);
    echo 'Onitok Pay error: ' . PayRenderer::h($e->getMessage());
}
