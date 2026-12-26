<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Csrf;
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
    Validator::assertAllowedFields($ctx->body, [
        'reauth_challenge_id', 'challenge_id', 'new_phone', 'otp', 'firebase_id_token',
    ]);

    $updatedUser = User::changePhone(
        $ctx->userId(),
        (string) ($ctx->body['reauth_challenge_id'] ?? ''),
        isset($ctx->body['challenge_id']) ? (string) $ctx->body['challenge_id'] : null,
        isset($ctx->body['new_phone']) ? (string) $ctx->body['new_phone'] : null,
        isset($ctx->body['otp']) ? (string) $ctx->body['otp'] : null,
        isset($ctx->body['firebase_id_token']) ? (string) $ctx->body['firebase_id_token'] : null,
        $ctx->ip
    );

    Auth::loginCustomer($updatedUser);

    return [
        'message' => 'Mobile number updated successfully.',
        'data' => [
            'user' => Auth::formatCustomer($updatedUser),
            'csrf_token' => Csrf::token(),
        ],
    ];
});
