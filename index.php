<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\Catalog;
use ManasFresh\Services\Content;

Page::boot();

$slides = Content::activeSlides();
$categories = Catalog::categories(true);
$featured = Catalog::products(['featured' => true, 'page_size' => 8])['items'];
if ($featured === []) {
    $featured = Catalog::products(['page_size' => 8])['items'];
}
$latestBlogs = Content::publishedBlogs(1, 3)['items'];

Page::render('store/home', [
    'pageTitle' => '',
    'slides' => $slides,
    'categories' => $categories,
    'featured' => $featured,
    'latestBlogs' => $latestBlogs,
]);
