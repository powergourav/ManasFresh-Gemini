<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Cart;

Api::run([
    'methods' => ['PATCH', 'POST'],
    'auth' => true,
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['product_id', 'quantity']);
    $productId = (int) ($ctx->body['product_id'] ?? 0);
    $qty = (int) ($ctx->body['quantity'] ?? 1);
    return ['message' => 'Cart updated.', 'data' => Cart::update($ctx->userId(), $productId, $qty)];
});
