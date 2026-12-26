<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, []);
    Auth::logoutCustomer();
    return ['message' => 'Signed out successfully.', 'data' => ['logged_out' => true]];
});
