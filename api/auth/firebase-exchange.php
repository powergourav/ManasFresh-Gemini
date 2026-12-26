<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Firebase;
use ManasFresh\Services\Otp;
use ManasFresh\Services\User;

Api::run([
    'methods' => ['POST'],
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['id_token']);

    if (Otp::mode() !== 'firebase') {
        throw new ApiException(422, 'OTP_MODE_MISMATCH', 'Firebase authentication is not enabled for this store.');
    }

    $idToken = (string) ($ctx->body['id_token'] ?? '');
    if ($idToken === '') {
        throw new ApiException(422, 'TOKEN_REQUIRED', 'Firebase ID token is required.');
    }

    $verified = Firebase::verifyIdToken($idToken, false);
    $user = User::findOrCreateByPhone($verified['phone'], $ctx->ip);
    Auth::loginCustomer($user);

    return [
        'message' => 'Signed in successfully.',
        'data' => [
            'user' => Auth::formatCustomer($user),
            'csrf_token' => Csrf::token(),
        ],
    ];
});
