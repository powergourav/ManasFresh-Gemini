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
    User::anonymizeAccount($ctx->userId(), (string) ($ctx->body['reauth_challenge_id'] ?? ''), false);
    Auth::logoutCustomer();

    return [
        'message' => 'Your account has been deleted and anonymized. Statutory order and invoice records remain archived as required by law.',
        'data' => ['deleted' => true],
    ];
});
