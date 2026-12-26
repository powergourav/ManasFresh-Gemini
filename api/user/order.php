<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Order;

Api::run([
    'methods' => ['GET'],
    'auth' => true,
    'query' => ['id'],
], static function (ApiContext $ctx): array {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        throw new ApiException(422, 'INVALID_ID', 'Order id is required.');
    }
    return ['data' => Order::getOrderDetailForCustomer($ctx->userId(), $id)];
});
