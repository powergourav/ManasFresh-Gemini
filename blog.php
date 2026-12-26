<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Http\Page;
use ManasFresh\Services\Content;

Page::boot();
$id = (int) ($_GET['id'] ?? 0);
$slug = trim((string) ($_GET['slug'] ?? ''));
$blog = $id > 0 ? Content::blogById($id, true) : ($slug !== '' ? Content::blogBySlug($slug) : null);

if ($blog === null) {
    http_response_code(404);
    Page::render('store/not-found', ['pageTitle' => 'Article Not Found']);
    exit;
}

if (!\ManasFresh\Core\Request::isBot()) {
    Database::execute('UPDATE blog_posts SET views = views + 1 WHERE id = ?', [(int) $blog['id']]);
}

Page::render('store/blog', ['pageTitle' => $blog['title'], 'blog' => $blog]);
