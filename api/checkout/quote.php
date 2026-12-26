<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Order;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['address_id', 'pincode', 'state_code', 'payment_plan', 'payment_method', 'balance_mode']);

    $addressId = (int) ($ctx->body['address_id'] ?? 0);
    if ($addressId > 0) {
        $addr = Database::fetchOne('SELECT pincode, state_code FROM addresses WHERE id = ? AND user_id = ? LIMIT 1', [$addressId, $ctx->userId()]);
        if ($addr === null) {
            throw new ApiException(404, 'ADDRESS_NOT_FOUND', 'Address not found.');
        }
        $pincode = (string) $addr['pincode'];
        $stateCode = (string) $addr['state_code'];
    } else {
        $pincode = trim((string) ($ctx->body['pincode'] ?? ''));
        $stateCode = trim((string) ($ctx->body['state_code'] ?? ''));
    }

    $quote = Order::buildQuote(
        $ctx->userId(),
        $pincode,
        $stateCode,
        isset($ctx->body['payment_plan']) ? (string) $ctx->body['payment_plan'] : null,
        isset($ctx->body['payment_method']) ? (string) $ctx->body['payment_method'] : null,
        isset($ctx->body['balance_mode']) && $ctx->body['balance_mode'] !== '' ? (string) $ctx->body['balance_mode'] : null
    );

    unset($quote['_raw_gst'], $quote['_raw_ship'], $quote['_raw_options']);
    return ['data' => $quote];
});
