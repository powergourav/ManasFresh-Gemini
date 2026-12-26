<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Url;
use ManasFresh\Services\Content;

header('Content-Type: application/xml; charset=utf-8');
if (!Config::isInstalled()) {
    echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>';
    exit;
}

$urls = [Url::absolute('/'), Url::absolute('products.php'), Url::absolute('blogs.php'), Url::absolute('about.php')];
foreach (array_keys(Content::POLICY_PAGES) as $slug) {
    $urls[] = Url::absolute('page.php?slug=' . rawurlencode($slug));
}
foreach (Database::fetchAll("SELECT slug FROM categories WHERE status = 'active'") as $c) {
    $urls[] = Url::absolute('products.php?category=' . rawurlencode((string) $c['slug']));
}
foreach (Database::fetchAll("SELECT slug FROM products WHERE status = 'active'") as $p) {
    $urls[] = Url::absolute('product.php?slug=' . rawurlencode((string) $p['slug']));
}
foreach (Database::fetchAll("SELECT id FROM blog_posts WHERE status = 'published'") as $b) {
    $urls[] = Url::absolute('blog.php?id=' . (int) $b['id']);
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as $u) {
    echo '  <url><loc>' . htmlspecialchars($u, ENT_XML1, 'UTF-8') . '</loc></url>' . "\n";
}
echo '</urlset>';
