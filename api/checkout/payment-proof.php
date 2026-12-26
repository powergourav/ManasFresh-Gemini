<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Idempotency;
use ManasFresh\Services\Payment;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'multipart' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['order_id', 'purpose', 'bank_reference']);

    $orderId = (int) ($ctx->body['order_id'] ?? 0);
    $purpose = trim((string) ($ctx->body['purpose'] ?? ''));
    $bankRef = (string) ($ctx->body['bank_reference'] ?? '');
    if ($orderId <= 0 || !isset($_FILES['file'])) {
        throw new ApiException(422, 'VALIDATION_ERROR', 'order_id, purpose, and file are required.');
    }

    // Optional Idempotency-Key for multipart retry (hashes sorted text fields + file SHA-256, never raw boundary)
    if ($ctx->idempotencyKey !== null) {
        $reqHash = Idempotency::hashMultipart([
            'order_id' => $orderId,
            'purpose' => $purpose,
            'bank_reference' => $bankRef,
        ], ['file' => $_FILES['file']]);

        $check = Database::transaction(static fn(): array => Idempotency::begin($ctx->userId(), 'payment_proof', (string) $ctx->idempotencyKey, $reqHash));
        if ($check['replayed']) {
            return ['replayed' => true, 'message' => 'Payment proof uploaded.', 'data' => $check['body'] ?? []];
        }
        $data = Payment::uploadProof($ctx->userId(), $orderId, $purpose, $_FILES['file'], $bankRef);
        Idempotency::complete((int) $check['id'], 200, $data, 'order', (string) $orderId);
        return ['message' => 'Payment proof uploaded.', 'data' => $data];
    }

    $data = Payment::uploadProof($ctx->userId(), $orderId, $purpose, $_FILES['file'], $bankRef);
    return ['message' => 'Payment proof uploaded.', 'data' => $data];
});
