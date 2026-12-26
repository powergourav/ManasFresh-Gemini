<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Cart;

Api::run([
    'methods' => ['DELETE', 'POST'],
    'auth' => true,
    'csrf' => true,
    'query' => ['product_id'],
], static function (ApiContext $ctx): array {
    $productId = (int) ($_GET['product_id'] ?? ($ctx->body['product_id'] ?? 0));
    if ($productId <= 0) {
        throw new ApiException(422, 'INVALID_PRODUCT', 'Valid product_id is required.');
    }
    return ['message' => 'Removed from cart.', 'data' => Cart::remove($ctx->userId(), $productId)];
});
