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
    Validator::assertAllowedFields($ctx->body, ['order_id', 'reason']);
    $orderId = (int) ($ctx->body['order_id'] ?? 0);
    $reason = (string) ($ctx->body['reason'] ?? '');

    $res = Database::transaction(static function () use ($ctx, $orderId, $reason): array {
        $reqHash = Idempotency::hashJson(['order_id' => $orderId, 'reason' => $reason]);
        $idem = Idempotency::begin($ctx->userId(), 'cancel_order', (string) $ctx->idempotencyKey, $reqHash);
        if ($idem['replayed']) {
            return ['replayed' => true, 'data' => $idem['body'] ?? []];
        }
        Order::cancelOrder($orderId, 'customer', $reason, $ctx->userId());
        $detail = Order::getOrderDetailForCustomer($ctx->userId(), $orderId);
        Idempotency::complete((int) $idem['id'], 200, $detail, 'order', (string) $orderId);
        return ['replayed' => false, 'data' => $detail];
    });

    return ['replayed' => $res['replayed'], 'message' => 'Order cancelled.', 'data' => $res['data']];
});
