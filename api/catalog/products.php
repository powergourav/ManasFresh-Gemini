<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Catalog;

Api::run([
    'methods' => ['GET'],
    'query' => ['q', 'category_id', 'category', 'min_price', 'max_price', 'in_stock', 'featured', 'sort', 'page', 'page_size'],
], static function (ApiContext $ctx): array {
    $res = Catalog::products($_GET);
    return ['data' => Api::paginated($res['items'], $res['page'], $res['page_size'], $res['total'])];
});
