<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Settings;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\HtmlSanitizer;

Api::run([
    'methods' => ['GET'],
    'query' => [],
], static function (ApiContext $ctx): array {
    return [
        'data' => [
            'title' => 'About ' . Settings::get('site_name', 'ManasFresh'),
            'content' => HtmlSanitizer::sanitize(Settings::get('about_us_content', '')),
        ],
    ];
});
