<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Catalog;

Api::run([
    'methods' => ['GET'],
    'query' => ['id', 'slug'],
], static function (ApiContext $ctx): array {
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $slug = isset($_GET['slug']) ? trim((string) $_GET['slug']) : '';

    $product = $id > 0 ? Catalog::productById($id, true) : ($slug !== '' ? Catalog::productBySlug($slug, true) : null);
    if ($product === null) {
        throw new ApiException(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
    }
    return ['data' => $product];
});
