<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Audit;
use ManasFresh\Services\Upload;

$admin = AdminPage::boot(true);
$paymentId = (int) ($_GET['payment_id'] ?? 0);
$walletReqId = (int) ($_GET['wallet_request_id'] ?? 0);

if ($paymentId > 0) {
    $file = Database::fetchValue('SELECT proof_file FROM order_payments WHERE id = ? LIMIT 1', [$paymentId]);
    if (!is_string($file) || $file === '') {
        http_response_code(404);
        echo 'Proof file not found.';
        exit;
    }
    Audit::log((int) $admin['id'], (string) $admin['name'], 'admin.proof_downloaded', 'order_payment', (string) $paymentId);
    Upload::streamPrivateProof($file, 'order-payment-' . $paymentId . '.' . pathinfo($file, PATHINFO_EXTENSION));
}

if ($walletReqId > 0) {
    $file = Database::fetchValue('SELECT payment_proof FROM wallet_requests WHERE id = ? LIMIT 1', [$walletReqId]);
    if (!is_string($file) || $file === '') {
        http_response_code(404);
        echo 'Proof file not found.';
        exit;
    }
    Audit::log((int) $admin['id'], (string) $admin['name'], 'admin.proof_downloaded', 'wallet_request', (string) $walletReqId);
    Upload::streamPrivateProof($file, 'wallet-request-' . $walletReqId . '.' . pathinfo($file, PATHINFO_EXTENSION));
}

http_response_code(400);
echo 'Missing payment_id or wallet_request_id.';
