<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Settings;
use ManasFresh\Http\Page;
use ManasFresh\Services\HtmlSanitizer;

Page::boot();
Page::render('store/prose', [
    'pageTitle' => 'About ' . Settings::get('site_name', 'ManasFresh'),
    'content' => HtmlSanitizer::sanitize(Settings::get('about_us_content', '')),
]);
