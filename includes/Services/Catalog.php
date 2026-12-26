<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Url;

final class Catalog
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function categories(bool $activeOnly = true): array
    {
        $sql = 'SELECT * FROM categories'
            . ($activeOnly ? " WHERE status = 'active'" : '')
            . ' ORDER BY display_order ASC, id ASC';
        $rows = Database::fetchAll($sql);
        return array_map([self::class, 'formatCategory'], $rows);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, page: int, page_size: int, total: int}
     */
    public static function products(array $filters = []): array
    {
        $where = ["p.status = 'active'"];
        $params = [];

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.short_description LIKE ?)';
            array_push($params, $like, $like, $like);
        }

        if (!empty($filters['category_id'])) {
            $where[] = 'p.category_id = ?';
            $params[] = (int) $filters['category_id'];
        } elseif (!empty($filters['category'])) {
            $where[] = 'c.slug = ?';
            $params[] = (string) $filters['category'];
        }

        if (isset($filters['min_price']) && $filters['min_price'] !== '') {
            $minPaise = self::parsePriceFilter((string) $filters['min_price'], 'min_price');
            $where[] = 'COALESCE(NULLIF(p.sale_price, 0), p.price) >= ?';
            $params[] = Money::toDecimal($minPaise);
        }
        if (isset($filters['max_price']) && $filters['max_price'] !== '') {
            $maxPaise = self::parsePriceFilter((string) $filters['max_price'], 'max_price');
            $where[] = 'COALESCE(NULLIF(p.sale_price, 0), p.price) <= ?';
            $params[] = Money::toDecimal($maxPaise);
        }

        if (!empty($filters['in_stock'])) {
            $where[] = 'p.stock > 0';
        }
        if (!empty($filters['featured'])) {
            $where[] = 'p.is_featured = 1';
        }

        $sort = (string) ($filters['sort'] ?? 'newest');
        $orderBy = match ($sort) {
            'price_asc' => 'COALESCE(NULLIF(p.sale_price, 0), p.price) ASC, p.id ASC',
            'price_desc' => 'COALESCE(NULLIF(p.sale_price, 0), p.price) DESC, p.id DESC',
            'name_asc' => 'p.name ASC, p.id ASC',
            'popular' => 'p.sold_count DESC, p.views DESC, p.id DESC',
            'newest' => 'p.created_at DESC, p.id DESC',
            default => throw new ApiException(422, 'INVALID_SORT', 'Invalid sort option.', ['sort' => 'Allowed: newest, price_asc, price_desc, name_asc, popular.']),
        };

        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = (int) ($filters['page_size'] ?? 20);
        if ($pageSize < 1 || $pageSize > 100) {
            throw new ApiException(422, 'INVALID_PAGE_SIZE', 'page_size must be between 1 and 100.', ['page_size' => 'Must be 1–100.']);
        }
        $offset = ($page - 1) * $pageSize;

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE {$whereSql}",
            $params
        );

        $rows = Database::fetchAll(
            "SELECT p.*, c.name AS category_name, c.slug AS category_slug
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE {$whereSql}
             ORDER BY {$orderBy}
             LIMIT {$pageSize} OFFSET {$offset}",
            $params
        );

        return [
            'items' => array_map([self::class, 'formatProduct'], $rows),
            'page' => $page,
            'page_size' => $pageSize,
            'total' => $total,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function productById(int $id, bool $activeOnly = true): ?array
    {
        $row = Database::fetchOne(
            'SELECT p.*, c.name AS category_name, c.slug AS category_slug
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.id = ?' . ($activeOnly ? " AND p.status = 'active'" : '') . ' LIMIT 1',
            [$id]
        );
        return $row !== null ? self::formatProduct($row, true) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function productBySlug(string $slug, bool $activeOnly = true): ?array
    {
        $row = Database::fetchOne(
            'SELECT p.*, c.name AS category_name, c.slug AS category_slug
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.slug = ?' . ($activeOnly ? " AND p.status = 'active'" : '') . ' LIMIT 1',
            [$slug]
        );
        return $row !== null ? self::formatProduct($row, true) : null;
    }

    public static function incrementViewOncePerSession(int $productId): void
    {
        if (\ManasFresh\Core\Request::isBot()) {
            return;
        }
        $viewed = \ManasFresh\Core\Session::get('_viewed_products', []);
        if (!is_array($viewed)) {
            $viewed = [];
        }
        if (isset($viewed[$productId])) {
            return;
        }
        $viewed[$productId] = true;
        \ManasFresh\Core\Session::set('_viewed_products', $viewed);
        Database::execute('UPDATE products SET views = views + 1 WHERE id = ?', [$productId]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatCategory(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'name' => (string) $row['name'],
            'slug' => (string) $row['slug'],
            'description' => $row['description'] ?? null,
            'image' => $row['image'] ?? null,
            'image_url' => !empty($row['image']) ? Url::image('categories', (string) $row['image']) : Url::asset('img/placeholder.jpg'),
            'display_order' => (int) ($row['display_order'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatProduct(array $row, bool $includeDescription = false): array
    {
        $imagesRaw = json_decode((string) ($row['images'] ?? '[]'), true);
        $images = is_array($imagesRaw) ? array_values(array_filter(array_map('strval', $imagesRaw))) : [];
        $imageUrls = $images !== []
            ? array_map(static fn(string $img): string => Url::image('products', $img), $images)
            : [Url::asset('img/placeholder.jpg')];

        $pricePaise = Money::toPaise((string) $row['price']);
        $saleRaw = $row['sale_price'] !== null && (string) $row['sale_price'] !== '' ? Money::toPaise((string) $row['sale_price']) : null;
        $hasSale = $saleRaw !== null && $saleRaw > 0 && $saleRaw < $pricePaise;
        $effectivePaise = $hasSale ? $saleRaw : $pricePaise;

        $out = [
            'id' => (int) $row['id'],
            'category_id' => $row['category_id'] !== null ? (int) $row['category_id'] : null,
            'category_name' => $row['category_name'] ?? null,
            'category_slug' => $row['category_slug'] ?? null,
            'sku' => (string) $row['sku'],
            'name' => (string) $row['name'],
            'slug' => (string) $row['slug'],
            'unit_label' => $row['unit_label'] ?? null,
            'short_description' => $row['short_description'] ?? null,
            'price' => Money::toDecimal($pricePaise),
            'sale_price' => $hasSale ? Money::toDecimal($saleRaw) : null,
            'effective_price' => Money::toDecimal($effectivePaise),
            'stock' => (int) $row['stock'],
            'in_stock' => (int) $row['stock'] > 0,
            'weight' => (string) $row['weight'],
            'length' => (string) $row['length'],
            'width' => (string) $row['width'],
            'height' => (string) $row['height'],
            'hsn_code' => $row['hsn_code'] ?? null,
            'gst_percent' => (string) $row['gst_percent'],
            'images' => $images,
            'image_urls' => $imageUrls,
            'main_image_url' => $imageUrls[0],
            'is_featured' => (bool) ($row['is_featured'] ?? false),
            'sold_count' => (int) ($row['sold_count'] ?? 0),
            'views' => (int) ($row['views'] ?? 0),
            'url' => Url::to('product.php?slug=' . rawurlencode((string) $row['slug'])),
        ];

        if ($includeDescription) {
            $out['description'] = HtmlSanitizer::sanitize(isset($row['description']) ? (string) $row['description'] : null);
        }

        return $out;
    }

    private static function parsePriceFilter(string $raw, string $field): int
    {
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', trim($raw))) {
            throw new ApiException(422, 'INVALID_FILTER', "Invalid {$field} value.", [$field => 'Must be a non-negative number.']);
        }
        return Money::toPaise($raw);
    }
}
