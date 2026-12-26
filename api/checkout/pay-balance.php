<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Idempotency;
use ManasFresh\Services\Order;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'idempotency' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['order_id', 'method']);
    $orderId = (int) ($ctx->body['order_id'] ?? 0);
    $method = (string) ($ctx->body['method'] ?? '');

    $res = Database::transaction(static function () use ($ctx, $orderId, $method): array {
        $reqHash = Idempotency::hashJson(['order_id' => $orderId, 'method' => $method]);
        $idem = Idempotency::begin($ctx->userId(), 'pay_balance', (string) $ctx->idempotencyKey, $reqHash);
        if ($idem['replayed']) {
            return ['replayed' => true, 'data' => $idem['body'] ?? []];
        }
        $detail = Order::payBalance($ctx->userId(), $orderId, $method);
        Idempotency::complete((int) $idem['id'], 200, $detail, 'order', (string) $orderId);
        return ['replayed' => false, 'data' => $detail];
    });

    return ['replayed' => $res['replayed'], 'message' => 'Balance payment updated.', 'data' => $res['data']];
});
