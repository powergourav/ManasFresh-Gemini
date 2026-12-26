<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;

Api::run([
    'methods' => ['GET'],
    'auth' => true,
    'query' => ['page', 'page_size', 'status'],
], static function (ApiContext $ctx): array {
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize = max(1, min(100, (int) ($_GET['page_size'] ?? 20)));
    $offset = ($page - 1) * $pageSize;

    $where = ['user_id = ?'];
    $params = [$ctx->userId()];
    if (!empty($_GET['status'])) {
        $where[] = 'order_status = ?';
        $params[] = (string) $_GET['status'];
    }
    $wSql = implode(' AND ', $where);

    $total = (int) Database::fetchValue("SELECT COUNT(*) FROM orders WHERE {$wSql}", $params);
    $rows = Database::fetchAll(
        "SELECT id, order_number, order_status, payment_status, payment_plan, payment_method, balance_mode,
                final_amount, advance_amount, amount_paid, invoice_number, created_at
         FROM orders WHERE {$wSql} ORDER BY id DESC LIMIT {$pageSize} OFFSET {$offset}",
        $params
    );

    $items = array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'order_number' => (string) $r['order_number'],
        'order_status' => (string) $r['order_status'],
        'payment_status' => (string) $r['payment_status'],
        'payment_plan' => (string) $r['payment_plan'],
        'payment_method' => (string) $r['payment_method'],
        'balance_mode' => $r['balance_mode'],
        'final_amount' => Money::toDecimal(Money::toPaise((string) $r['final_amount'])),
        'advance_amount' => Money::toDecimal(Money::toPaise((string) $r['advance_amount'])),
        'amount_paid' => Money::toDecimal(Money::toPaise((string) $r['amount_paid'])),
        'invoice_number' => $r['invoice_number'],
        'created_at' => Time::toApiTimestamp((string) $r['created_at']),
    ], $rows);

    return ['data' => Api::paginated($items, $page, $pageSize, $total)];
});
