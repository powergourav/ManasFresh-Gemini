<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Firebase;
use ManasFresh\Services\Otp;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    $user = $ctx->requireUser();
    $mode = Otp::mode();

    if ($mode === 'firebase') {
        Validator::assertAllowedFields($ctx->body, ['firebase_id_token']);
        $token = (string) ($ctx->body['firebase_id_token'] ?? '');
        if ($token === '') {
            throw new ApiException(422, 'TOKEN_REQUIRED', 'Firebase ID token is required.');
        }
        $verified = Firebase::verifyIdToken($token, true);
        if ($verified['phone'] !== (string) $user['phone']) {
            throw new ApiException(422, 'PHONE_MISMATCH', 'Token phone number does not match your account.');
        }
        $grant = Otp::createFirebaseReauthGrant((int) $user['id'], $verified['phone'], $ctx->ip);
        return ['message' => 'Re-verification successful.', 'data' => $grant];
    }

    Validator::assertAllowedFields($ctx->body, ['challenge_id', 'otp']);
    $challengeId = (string) ($ctx->body['challenge_id'] ?? '');
    $otp = (string) ($ctx->body['otp'] ?? '');

    $row = Otp::verifyChallenge($challengeId, (string) $user['phone'], $otp, 'reauth', (int) $user['id'], true);

    return [
        'message' => 'Re-verification successful.',
        'data' => [
            'reauth_challenge_id' => (string) $row['challenge_id'],
            'expires_at' => Time::toApiTimestamp((string) $row['expires_at']),
        ],
    ];
});
