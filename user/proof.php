<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Session;
use ManasFresh\Services\Upload;

if (!Config::isInstalled()) {
    http_response_code(404);
    exit;
}

Session::start(Session::CUSTOMER);
$customer = Auth::requireCustomer();
$userId = (int) $customer['id'];

$paymentId = (int) ($_GET['payment_id'] ?? 0);
$walletReqId = (int) ($_GET['wallet_request_id'] ?? 0);

if ($paymentId > 0) {
    $file = Database::fetchValue(
        'SELECT proof_file FROM order_payments WHERE id = ? AND user_id = ? LIMIT 1',
        [$paymentId, $userId]
    );
    if (!is_string($file) || $file === '') {
        http_response_code(404);
        echo 'Proof file not found.';
        exit;
    }
    Upload::streamPrivateProof($file, 'payment-proof-' . $paymentId . '.' . pathinfo($file, PATHINFO_EXTENSION));
}

if ($walletReqId > 0) {
    $file = Database::fetchValue(
        'SELECT payment_proof FROM wallet_requests WHERE id = ? AND user_id = ? LIMIT 1',
        [$walletReqId, $userId]
    );
    if (!is_string($file) || $file === '') {
        http_response_code(404);
        echo 'Proof file not found.';
        exit;
    }
    Upload::streamPrivateProof($file, 'wallet-proof-' . $walletReqId . '.' . pathinfo($file, PATHINFO_EXTENSION));
}

http_response_code(400);
echo 'Specify payment_id or wallet_request_id.';
