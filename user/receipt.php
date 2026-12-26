<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Services\Invoice;

if (!Config::isInstalled()) {
    http_response_code(404);
    exit;
}
SecurityHeaders::send();
header('Cache-Control: private, no-store');

$userIdScope = null;
$authorized = false;
if (!empty($_COOKIE[Session::CUSTOMER])) {
    Session::start(Session::CUSTOMER);
    $customer = Auth::customer();
    if ($customer !== null) {
        $userIdScope = (int) $customer['id'];
        $authorized = true;
    }
}
if (!$authorized && !empty($_COOKIE[Session::ADMIN])) {
    Session::start(Session::ADMIN);
    if (Auth::admin() !== null) {
        $userIdScope = null;
        $authorized = true;
    }
}
if (!$authorized) {
    http_response_code(401);
    echo 'Please sign in to view this receipt.';
    exit;
}

$paymentId = (int) ($_GET['payment_id'] ?? 0);
$walletReqId = (int) ($_GET['wallet_request_id'] ?? 0);
$thermal = ($_GET['format'] ?? '') === '80mm';

try {
    if ($paymentId > 0) {
        $rcpt = Invoice::loadReceiptForOrderPayment($paymentId, $userIdScope);
    } elseif ($walletReqId > 0) {
        $rcpt = Invoice::loadReceiptForWalletRequest($walletReqId, $userIdScope);
    } else {
        http_response_code(404);
        echo 'Receipt identifier required.';
        exit;
    }
} catch (\Throwable $e) {
    http_response_code(404);
    echo htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
    exit;
}

require MANASFRESH_ROOT . '/includes/views/documents/receipt.php';
