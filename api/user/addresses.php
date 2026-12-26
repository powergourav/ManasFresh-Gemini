<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Address;

Api::run([
    'methods' => ['GET', 'POST', 'PATCH', 'DELETE'],
    'auth' => true,
    'query' => ['id'],
], static function (ApiContext $ctx): array {
    $id = (int) ($_GET['id'] ?? ($ctx->body['id'] ?? 0));
    $allowed = ['id', 'name', 'phone', 'address_line1', 'address_line2', 'landmark', 'city', 'state_code', 'pincode', 'address_type', 'company_name', 'gstin', 'is_default'];

    if ($ctx->method === 'GET') {
        $list = Address::listForUser($ctx->userId());
        if ($id > 0) {
            foreach ($list as $a) {
                if ($a['id'] === $id) {
                    return ['data' => $a];
                }
            }
            throw new ApiException(404, 'ADDRESS_NOT_FOUND', 'Address not found.');
        }
        return ['data' => ['items' => $list]];
    }

    if ($ctx->method === 'POST') {
        Validator::assertAllowedFields($ctx->body, $allowed);
        $created = Address::create($ctx->userId(), $ctx->body);
        return ['status' => 201, 'message' => 'Address saved.', 'data' => $created];
    }

    if ($ctx->method === 'PATCH') {
        Validator::assertAllowedFields($ctx->body, $allowed);
        if ($id <= 0) {
            throw new ApiException(422, 'INVALID_ID', 'Address id is required.');
        }
        return ['message' => 'Address updated.', 'data' => Address::update($ctx->userId(), $id, $ctx->body)];
    }

    if ($id <= 0) {
        throw new ApiException(422, 'INVALID_ID', 'Address id is required.');
    }
    Address::delete($ctx->userId(), $id);
    return ['message' => 'Address deleted.', 'data' => ['deleted' => true]];
});
