<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Content;

Api::run([
    'methods' => ['GET'],
    'maintenance_exempt' => true,
    'query' => ['slug'],
], static function (ApiContext $ctx): array {
    $slug = trim((string) ($_GET['slug'] ?? ''));
    $page = Content::policyPage($slug);
    if ($page === null) {
        throw new ApiException(404, 'PAGE_NOT_FOUND', 'Policy page not found.');
    }
    return ['data' => $page];
});
