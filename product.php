<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Url;
use ManasFresh\Http\Page;
use ManasFresh\Services\Catalog;

Page::boot();

$slug = trim((string) ($_GET['slug'] ?? ''));
$id = (int) ($_GET['id'] ?? 0);
$product = $slug !== '' ? Catalog::productBySlug($slug, true) : ($id > 0 ? Catalog::productById($id, true) : null);

if ($product === null) {
    http_response_code(404);
    Page::render('store/not-found', ['pageTitle' => 'Product Not Found']);
    exit;
}

Catalog::incrementViewOncePerSession((int) $product['id']);

$canonical = Url::absolute('product.php?slug=' . rawurlencode((string) $product['slug']));
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'Product',
    'name' => $product['name'],
    'sku' => $product['sku'],
    'image' => array_map(static fn(string $u): string => str_starts_with($u, 'http') ? $u : Url::absolute(ltrim($u, '/')), $product['image_urls']),
    'description' => strip_tags((string) ($product['short_description'] ?? '')),
    'offers' => [
        '@type' => 'Offer',
        'url' => $canonical,
        'priceCurrency' => 'INR',
        'price' => $product['effective_price'],
        'availability' => $product['in_stock'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
    ],
];

Page::render('store/product', [
    'pageTitle' => $product['name'],
    'metaDescription' => (string) ($product['short_description'] ?? $product['name']),
    'canonical' => $canonical,
    'jsonLd' => $jsonLd,
    'product' => $product,
]);
