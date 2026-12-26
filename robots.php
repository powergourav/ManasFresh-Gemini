<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Url;

header('Content-Type: text/plain; charset=utf-8');
$base = Url::basePath();
echo "User-agent: *\n";
echo "Disallow: {$base}/admin/\n";
echo "Disallow: {$base}/user/\n";
echo "Disallow: {$base}/install/\n";
echo "Disallow: {$base}/api/\n";
echo "Sitemap: " . Url::absolute('sitemap.xml') . "\n";
