<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\Content;

Page::boot();
$page = max(1, (int) ($_GET['page'] ?? 1));
$blogs = Content::publishedBlogs($page, 12);

Page::render('store/blogs', ['pageTitle' => 'Organic Journal', 'blogs' => $blogs]);
