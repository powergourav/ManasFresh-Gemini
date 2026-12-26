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
    'query' => ['page', 'page_size'],
], static function (ApiContext $ctx): array {
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize = max(1, min(100, (int) ($_GET['page_size'] ?? 20)));
    $offset = ($page - 1) * $pageSize;

    $total = (int) Database::fetchValue('SELECT COUNT(*) FROM wallet_transactions WHERE user_id = ?', [$ctx->userId()]);
    $rows = Database::fetchAll(
        "SELECT id, amount, type, description, reference_type, reference_id, balance_before, balance_after, created_at
         FROM wallet_transactions WHERE user_id = ? ORDER BY id DESC LIMIT {$pageSize} OFFSET {$offset}",
        [$ctx->userId()]
    );

    $items = array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'amount' => Money::toDecimal(Money::toPaise((string) $r['amount'])),
        'type' => (string) $r['type'],
        'description' => (string) $r['description'],
        'reference_type' => (string) $r['reference_type'],
        'reference_id' => $r['reference_id'],
        'balance_before' => Money::toDecimal(Money::toPaise((string) $r['balance_before'])),
        'balance_after' => Money::toDecimal(Money::toPaise((string) $r['balance_after'])),
        'created_at' => Time::toApiTimestamp((string) $r['created_at']),
    ], $rows);

    $balance = Money::toDecimal(Money::toPaise((string) ($ctx->user['wallet_balance'] ?? '0.00')));
    $data = Api::paginated($items, $page, $pageSize, $total);
    $data['wallet_balance'] = $balance;
    return ['data' => $data];
});
