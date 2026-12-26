<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Catalog;
use ManasFresh\Services\Content;

Api::run([
    'methods' => ['GET'],
    'query' => [],
], static function (ApiContext $ctx): array {
    $featured = Catalog::products(['featured' => true, 'page_size' => 12]);
    $blogs = Content::publishedBlogs(1, 3);
    return [
        'data' => [
            'slides' => Content::activeSlides(),
            'categories' => Catalog::categories(true),
            'featured_products' => $featured['items'],
            'latest_blogs' => $blogs['items'],
        ],
    ];
});
