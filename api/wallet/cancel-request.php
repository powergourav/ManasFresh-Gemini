<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Idempotency;
use ManasFresh\Services\Wallet;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'idempotency' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['request_id']);
    $requestId = (int) ($ctx->body['request_id'] ?? 0);

    $res = Database::transaction(static function () use ($ctx, $requestId): array {
        $reqHash = Idempotency::hashJson(['request_id' => $requestId]);
        $idem = Idempotency::begin($ctx->userId(), 'wallet_cancel_request', (string) $ctx->idempotencyKey, $reqHash);
        if ($idem['replayed']) {
            return ['replayed' => true, 'data' => $idem['body'] ?? []];
        }
        $updated = Wallet::customerCancelRequest($ctx->userId(), $requestId);
        Idempotency::complete((int) $idem['id'], 200, $updated, 'wallet_request', (string) $requestId);
        return ['replayed' => false, 'data' => $updated];
    });

    return ['replayed' => $res['replayed'], 'message' => 'Wallet request cancelled.', 'data' => $res['data']];
});
