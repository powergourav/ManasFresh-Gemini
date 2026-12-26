<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Idempotency;
use ManasFresh\Services\Upi;
use ManasFresh\Services\Wallet;

Api::run([
    'methods' => ['GET', 'POST'],
    'auth' => true,
    'multipart' => true,
    'query' => ['page', 'page_size'],
], static function (ApiContext $ctx): array {
    if ($ctx->method === 'GET') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = max(1, min(100, (int) ($_GET['page_size'] ?? 20)));
        $offset = ($page - 1) * $pageSize;

        $total = (int) Database::fetchValue('SELECT COUNT(*) FROM wallet_requests WHERE user_id = ?', [$ctx->userId()]);
        $rows = Database::fetchAll(
            "SELECT * FROM wallet_requests WHERE user_id = ? ORDER BY id DESC LIMIT {$pageSize} OFFSET {$offset}",
            [$ctx->userId()]
        );

        $items = array_map([Wallet::class, 'formatRequestForCustomer'], $rows);
        $data = Api::paginated($items, $page, $pageSize, $total);
        $data['topup_instructions'] = Upi::instructionsFor('upi', 0, 'WR-TOPUP');
        return ['data' => $data];
    }

    // POST multipart top-up request with mandatory Idempotency-Key
    $idemKey = $ctx->idempotencyKey;
    if ($idemKey === null) {
        throw new ApiException(422, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key header is required.');
    }
    Validator::assertAllowedFields($ctx->body, ['amount', 'reference_note']);
    if (!isset($_FILES['file'])) {
        throw new ApiException(422, 'FILE_REQUIRED', 'Payment screenshot or PDF proof is required.');
    }

    $amountRaw = (string) ($ctx->body['amount'] ?? '');
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', trim($amountRaw))) {
        throw new ApiException(422, 'INVALID_AMOUNT', 'Enter a valid top-up amount.');
    }
    $amountPaise = Money::toPaise($amountRaw);
    $note = (string) ($ctx->body['reference_note'] ?? '');

    $reqHash = Idempotency::hashMultipart(['amount' => $amountRaw, 'reference_note' => $note], ['file' => $_FILES['file']]);
    $check = Database::transaction(static fn(): array => Idempotency::begin($ctx->userId(), 'wallet_topup_request', $idemKey, $reqHash));
    if ($check['replayed']) {
        return ['replayed' => true, 'message' => 'Top-up request submitted.', 'data' => $check['body'] ?? []];
    }

    $created = Wallet::createTopupRequest($ctx->userId(), $amountPaise, $_FILES['file'], $note, $idemKey);
    Idempotency::complete((int) $check['id'], 201, $created, 'wallet_request', (string) $created['id']);
    return ['status' => 201, 'message' => 'Top-up request submitted for verification.', 'data' => $created];
});
