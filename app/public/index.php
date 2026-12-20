<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('ONITOK_PAY_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/onitok-pay-app/lib')
    ? dirname(__DIR__) . '/onitok-pay-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/PayConfig.php';
require_once $libDir . '/PayStore.php';
require_once $libDir . '/PayRenderer.php';

use Onitok\Pay\PayConfig;
use Onitok\Pay\PayRenderer;
use Onitok\Pay\PayStore;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('onitok_pay_sid');
    session_set_cookie_params([
        'lifetime' => 3600,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
if (empty($_SESSION['pay_csrf']) || !is_string($_SESSION['pay_csrf'])) {
    $_SESSION['pay_csrf'] = bin2hex(random_bytes(24));
}

try {
    $cfg = PayConfig::load();
    $statuses = PayConfig::providerStatuses($cfg);
    $sid = trim((string)($_GET['session'] ?? ''));
    if ($sid !== '') {
        $store = new PayStore((string)$cfg['db_path']);
        $session = $store->getSession($sid);
        if ($session === null) {
            http_response_code(404);
            echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>404</title><p>Nie znaleziono sesji płatności.</p><p><a href="/">Portal płatności</a></p></html>';
            exit;
        }
        echo PayRenderer::renderCheckout($cfg, $session, $statuses, (string)$_SESSION['pay_csrf']);
        exit;
    }
    echo PayRenderer::renderOverview($cfg, $statuses);
} catch (\Throwable $e) {
    $code = $e->getCode();
    http_response_code((is_int($code) && $code >= 400 && $code < 600) ? $code : 500);
    echo 'Onitok Pay error: ' . PayRenderer::h($e->getMessage());
}
