<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Content;

Api::run([
    'methods' => ['GET'],
    'query' => ['page', 'page_size'],
], static function (ApiContext $ctx): array {
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize = max(1, min(50, (int) ($_GET['page_size'] ?? 12)));
    $res = Content::publishedBlogs($page, $pageSize);
    return ['data' => Api::paginated($res['items'], $res['page'], $res['page_size'], $res['total'])];
});
