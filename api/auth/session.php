<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Csrf;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;

Api::run([
    'methods' => ['GET'],
    'maintenance_exempt' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    return [
        'data' => [
            'user' => $ctx->user !== null ? Auth::formatCustomer($ctx->user) : null,
            'csrf_token' => Csrf::token(),
        ],
    ];
});
