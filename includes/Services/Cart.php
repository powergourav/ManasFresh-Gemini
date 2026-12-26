<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Url;

final class Cart
{
    public const MAX_DISTINCT_ITEMS = 50;
    public const MAX_QTY_PER_ITEM = 50;

    /**
     * @return list<array<string, mixed>>
     */
    public static function getRawItems(int $userId): array
    {
        return Database::fetchAll(
            'SELECT c.id AS cart_id, c.product_id, c.quantity, p.name, p.sku, p.slug, p.unit_label,
                    p.price, p.sale_price, p.stock, p.weight, p.length, p.width, p.height,
                    p.hsn_code, p.gst_percent, p.images, p.status
             FROM cart c
             INNER JOIN products p ON p.id = c.product_id
             WHERE c.user_id = ?
             ORDER BY c.id ASC',
            [$userId]
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function getSummary(int $userId): array
    {
        $rows = self::getRawItems($userId);
        $items = [];
        $subtotalPaise = 0;
        $totalQty = 0;
        $issues = [];

        foreach ($rows as $row) {
            $pricePaise = Money::toPaise((string) $row['price']);
            $saleRaw = $row['sale_price'] !== null && (string) $row['sale_price'] !== '' ? Money::toPaise((string) $row['sale_price']) : null;
            $unitPaise = ($saleRaw !== null && $saleRaw > 0 && $saleRaw < $pricePaise) ? $saleRaw : $pricePaise;
            $qty = (int) $row['quantity'];
            $stock = (int) $row['stock'];
            $linePaise = $unitPaise * $qty;
            $active = ($row['status'] === 'active');

            $issue = null;
            if (!$active) {
                $issue = 'This product is no longer available. Please remove it.';
                $issues[] = ['product_id' => (int) $row['product_id'], 'reason' => $issue];
            } elseif ($stock <= 0) {
                $issue = 'Out of stock. Please remove it.';
                $issues[] = ['product_id' => (int) $row['product_id'], 'reason' => $issue];
            } elseif ($qty > $stock) {
                $issue = "Only {$stock} left in stock. Please reduce quantity.";
                $issues[] = ['product_id' => (int) $row['product_id'], 'reason' => $issue];
            }

            $imgs = json_decode((string) ($row['images'] ?? '[]'), true);
            $mainImg = (is_array($imgs) && !empty($imgs[0]))
                ? Url::image('products', (string) $imgs[0])
                : Url::asset('img/placeholder.jpg');

            $subtotalPaise += $linePaise;
            $totalQty += $qty;

            $items[] = [
                'product_id' => (int) $row['product_id'],
                'name' => (string) $row['name'],
                'sku' => (string) $row['sku'],
                'slug' => (string) $row['slug'],
                'unit_label' => $row['unit_label'],
                'quantity' => $qty,
                'stock' => $stock,
                'max_qty' => min($stock, self::MAX_QTY_PER_ITEM),
                'unit_price' => Money::toDecimal($unitPaise),
                'line_total' => Money::toDecimal($linePaise),
                'gst_percent' => (string) $row['gst_percent'],
                'image_url' => $mainImg,
                'status' => (string) $row['status'],
                'issue' => $issue,
                'url' => Url::to('product.php?slug=' . rawurlencode((string) $row['slug'])),
            ];
        }

        return [
            'items' => $items,
            'item_count' => count($items),
            'total_quantity' => $totalQty,
            'subtotal' => Money::toDecimal($subtotalPaise),
            'has_issues' => $issues !== [],
            'issues' => $issues,
        ];
    }

    public static function add(int $userId, int $productId, int $quantity): array
    {
        if ($quantity < 1 || $quantity > self::MAX_QTY_PER_ITEM) {
            throw new ApiException(422, 'INVALID_QUANTITY', 'Quantity must be between 1 and 50.');
        }

        Database::transaction(static function () use ($userId, $productId, $quantity): void {
            $product = Database::fetchOne("SELECT id, name, stock, status FROM products WHERE id = ? FOR UPDATE", [$productId]);
            if ($product === null || $product['status'] !== 'active') {
                throw new ApiException(404, 'PRODUCT_NOT_FOUND', 'Product is not available.');
            }
            $stock = (int) $product['stock'];
            if ($stock <= 0) {
                throw new ApiException(422, 'OUT_OF_STOCK', 'This product is currently out of stock.');
            }

            $existing = Database::fetchOne('SELECT id, quantity FROM cart WHERE user_id = ? AND product_id = ? FOR UPDATE', [$userId, $productId]);
            if ($existing !== null) {
                $newQty = (int) $existing['quantity'] + $quantity;
                $maxAllowed = min($stock, self::MAX_QTY_PER_ITEM);
                if ($newQty > $maxAllowed) {
                    throw new ApiException(422, 'QUANTITY_LIMIT', "Maximum allowed quantity for this item is {$maxAllowed}.");
                }
                Database::execute('UPDATE cart SET quantity = ? WHERE id = ?', [$newQty, (int) $existing['id']]);
            } else {
                $count = (int) Database::fetchValue('SELECT COUNT(*) FROM cart WHERE user_id = ?', [$userId]);
                if ($count >= self::MAX_DISTINCT_ITEMS) {
                    throw new ApiException(422, 'CART_FULL', 'You can add up to 50 different products to your cart.');
                }
                $maxAllowed = min($stock, self::MAX_QTY_PER_ITEM);
                if ($quantity > $maxAllowed) {
                    throw new ApiException(422, 'QUANTITY_LIMIT', "Only {$maxAllowed} units available.");
                }
                Database::execute('INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)', [$userId, $productId, $quantity]);
            }
        });

        return self::getSummary($userId);
    }

    public static function update(int $userId, int $productId, int $quantity): array
    {
        if ($quantity < 1 || $quantity > self::MAX_QTY_PER_ITEM) {
            throw new ApiException(422, 'INVALID_QUANTITY', 'Quantity must be between 1 and 50.');
        }

        $product = Database::fetchOne('SELECT id, stock, status FROM products WHERE id = ?', [$productId]);
        if ($product === null || $product['status'] !== 'active') {
            throw new ApiException(404, 'PRODUCT_NOT_FOUND', 'Product is not available.');
        }
        $maxAllowed = min((int) $product['stock'], self::MAX_QTY_PER_ITEM);
        if ($quantity > $maxAllowed) {
            throw new ApiException(422, 'QUANTITY_LIMIT', "Only {$maxAllowed} units available.");
        }

        $affected = Database::execute(
            'UPDATE cart SET quantity = ? WHERE user_id = ? AND product_id = ?',
            [$quantity, $userId, $productId]
        );
        if ($affected === 0) {
            throw new ApiException(404, 'CART_ITEM_NOT_FOUND', 'Item not found in cart.');
        }

        return self::getSummary($userId);
    }

    public static function remove(int $userId, int $productId): array
    {
        Database::execute('DELETE FROM cart WHERE user_id = ? AND product_id = ?', [$userId, $productId]);
        return self::getSummary($userId);
    }
}
