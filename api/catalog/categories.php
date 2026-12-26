<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Catalog;

Api::run([
    'methods' => ['GET'],
    'query' => [],
], static function (ApiContext $ctx): array {
    return ['data' => ['items' => Catalog::categories(true)]];
});
