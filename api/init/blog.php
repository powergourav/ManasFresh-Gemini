<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Content;

Api::run([
    'methods' => ['GET'],
    'query' => ['id'],
], static function (ApiContext $ctx): array {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        throw new ApiException(422, 'INVALID_ID', 'Valid blog id is required.');
    }
    $blog = Content::blogById($id, true);
    if ($blog === null) {
        throw new ApiException(404, 'BLOG_NOT_FOUND', 'Blog post not found.');
    }
    return ['data' => $blog];
});
