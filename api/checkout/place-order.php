<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Order;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'idempotency' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, [
        'address_id', 'payment_plan', 'payment_method', 'balance_mode', 'accept_advance_policy', 'notes',
    ]);

    $res = Order::placeOrder($ctx->userId(), $ctx->body, (string) $ctx->idempotencyKey);
    return [
        'status' => $res['replayed'] ? 200 : 201,
        'replayed' => $res['replayed'],
        'message' => 'Order placed successfully.',
        'data' => $res['data'],
    ];
});
