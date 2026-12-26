<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Page;
use ManasFresh\Services\Catalog;

Page::boot();

$categories = Catalog::categories(true);
$filterError = null;
$result = ['items' => [], 'page' => 1, 'page_size' => 20, 'total' => 0];

try {
    $result = Catalog::products($_GET);
} catch (ApiException $e) {
    http_response_code($e->statusCode());
    $filterError = $e->getMessage();
}

Page::render('store/products', [
    'pageTitle' => 'Shop Organic Products',
    'categories' => $categories,
    'result' => $result,
    'filterError' => $filterError,
]);
