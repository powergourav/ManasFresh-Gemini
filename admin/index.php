<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;

AdminPage::boot(true);

// Always compute Today / Week / Month in store timezone, then convert to UTC range (NEVER CURDATE())
[$todayStart, $todayEnd] = Time::storePeriodRangeUtc('today');
[$weekStart, $weekEnd] = Time::storePeriodRangeUtc('week');
[$monthStart, $monthEnd] = Time::storePeriodRangeUtc('month');

$sales = static function (string $s, string $e): array {
    $row = Database::fetchOne(
        "SELECT COUNT(*) AS cnt, COALESCE(SUM(final_amount), 0.00) AS total
         FROM orders WHERE order_status NOT IN ('cancelled', 'returned') AND created_at >= ? AND created_at < ?",
        [$s, $e]
    );
    return ['count' => (int) ($row['cnt'] ?? 0), 'total' => (string) ($row['total'] ?? '0.00')];
};

$advCollected = static function (string $s, string $e): string {
    return (string) (Database::fetchValue(
        "SELECT COALESCE(SUM(amount), 0.00) FROM order_payments WHERE purpose = 'advance' AND status = 'verified' AND verified_at >= ? AND verified_at < ?",
        [$s, $e]
    ) ?? '0.00');
};

$metrics = [
    'today' => $sales($todayStart, $todayEnd),
    'week' => $sales($weekStart, $weekEnd),
    'month' => $sales($monthStart, $monthEnd),
    'adv_today' => $advCollected($todayStart, $todayEnd),
    'adv_month' => $advCollected($monthStart, $monthEnd),
    'proofs_pending' => (int) Database::fetchValue("SELECT COUNT(*) FROM order_payments WHERE status = 'proof_uploaded'"),
    'proofs_rejected' => (int) Database::fetchValue("SELECT COUNT(*) FROM order_payments WHERE status = 'rejected'"),
    'wallet_pending' => (int) Database::fetchValue("SELECT COUNT(*) FROM wallet_requests WHERE status = 'pending'"),
    'cod_receivable' => (string) (Database::fetchValue(
        "SELECT COALESCE(SUM(op.amount), 0.00) FROM order_payments op
         INNER JOIN orders o ON o.id = op.order_id
         WHERE op.method = 'cod_cash' AND op.status != 'verified' AND o.order_status NOT IN ('cancelled','returned')"
    ) ?? '0.00'),
    'balance_overdue' => (int) Database::fetchValue(
        "SELECT COUNT(*) FROM orders o
         INNER JOIN order_payments op ON op.order_id = o.id AND op.purpose = 'balance' AND op.status IN ('awaiting_payment','rejected')
         WHERE o.payment_plan = 'partial_advance' AND o.balance_mode = 'online'
           AND o.order_status IN ('confirmed','processing') AND o.balance_due_by IS NOT NULL AND o.balance_due_by < ?",
        [Time::nowUtcSql()]
    ),
    'low_stock' => (int) Database::fetchValue(
        "SELECT COUNT(*) FROM products WHERE status = 'active' AND stock <= ?",
        [Settings::getInt('low_stock_threshold', 5)]
    ),
];

$recentOrders = Database::fetchAll(
    'SELECT o.id, o.order_number, o.order_status, o.payment_status, o.payment_plan, o.final_amount, o.created_at, u.phone
     FROM orders o LEFT JOIN users u ON u.id = o.user_id ORDER BY o.id DESC LIMIT 10'
);

AdminPage::render('Dashboard', 'dashboard', 'dashboard', [
    'metrics' => $metrics,
    'recentOrders' => $recentOrders,
]);
