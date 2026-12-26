<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Otp;
use ManasFresh\Services\User;

Api::run([
    'methods' => ['POST'],
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['challenge_id', 'phone', 'otp']);

    $challengeId = (string) ($ctx->body['challenge_id'] ?? '');
    $phone = (string) ($ctx->body['phone'] ?? '');
    $otp = (string) ($ctx->body['otp'] ?? '');

    $verified = Otp::verifyChallenge($challengeId, $phone, $otp, 'login');
    $user = User::findOrCreateByPhone((string) $verified['phone'], $ctx->ip);
    Auth::loginCustomer($user);

    return [
        'message' => 'Signed in successfully.',
        'data' => [
            'user' => Auth::formatCustomer($user),
            'csrf_token' => Csrf::token(),
        ],
    ];
});
