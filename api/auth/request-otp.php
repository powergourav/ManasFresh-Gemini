<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Otp;

Api::run([
    'methods' => ['POST'],
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, ['phone', 'purpose']);

    $phone = (string) ($ctx->body['phone'] ?? '');
    $purpose = (string) ($ctx->body['purpose'] ?? 'login');

    if (!in_array($purpose, ['login', 'change_phone', 'reauth'], true)) {
        throw new ApiException(422, 'INVALID_PURPOSE', 'Purpose must be login, change_phone, or reauth.');
    }
    if (in_array($purpose, ['change_phone', 'reauth'], true) && $ctx->user === null) {
        throw new ApiException(401, 'UNAUTHENTICATED', 'Please sign in first.');
    }

    $result = Otp::requestOtp($phone, $purpose, $ctx->ip, $ctx->user);

    return [
        'message' => 'If eligible, an OTP has been sent to your mobile number.',
        'data' => $result,
    ];
});
