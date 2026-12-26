<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\User;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['reauth_challenge_id']);
    $grantId = (string) ($ctx->body['reauth_challenge_id'] ?? '');
    User::logoutAll($ctx->userId(), $grantId);
    Auth::logoutCustomer();

    return [
        'message' => 'Signed out from all devices.',
        'data' => ['logged_out_all' => true],
    ];
});
