<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\Content;

// Policy pages (including privacy & account-deletion) are maintenance-exempt (Section 17)
Page::boot(true);
$slug = trim((string) ($_GET['slug'] ?? ''));
$page = Content::policyPage($slug);

if ($page === null) {
    http_response_code(404);
    Page::render('store/not-found', ['pageTitle' => 'Policy Page Not Found']);
    exit;
}

Page::render('store/prose', [
    'pageTitle' => $page['title'],
    'content' => $page['content'],
]);
