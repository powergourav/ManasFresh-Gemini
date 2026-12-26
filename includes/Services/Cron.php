<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;

/**
 * Scheduled maintenance jobs run by bin/cron.php (every 15 min) with file locking.
 */
final class Cron
{
    /**
     * @return array<string, mixed>
     */
    public static function run(): array
    {
        $lockDir = MANASFRESH_ROOT . '/storage/cache';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0750, true);
        }
        $lockFile = $lockDir . '/cron.lock';
        $fh = fopen($lockFile, 'c');
        if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
            return ['status' => 'skipped_locked'];
        }

        try {
            $expired = self::expireUnpaidOrders();
            $reminders = self::sendBalanceReminders();
            $emailStats = Email::processQueue(30);

            return [
                'status' => 'ok',
                'expired_orders' => $expired,
                'balance_reminders' => $reminders,
                'emails' => $emailStats,
            ];
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Auto-cancels pending orders where payment_expires_at has passed AND the first required row is awaiting_payment or rejected.
     * NEVER cancels orders with proof_uploaded!
     */
    public static function expireUnpaidOrders(): int
    {
        $now = Time::nowUtcSql();
        $candidates = Database::fetchAll(
            "SELECT o.id
             FROM orders o
             INNER JOIN order_payments op ON op.order_id = o.id AND op.purpose IN ('full','advance')
             WHERE o.order_status = 'pending'
               AND o.payment_expires_at IS NOT NULL
               AND o.payment_expires_at <= ?
               AND op.status IN ('awaiting_payment', 'rejected')
             ORDER BY o.id ASC
             LIMIT 100",
            [$now]
        );

        $count = 0;
        foreach ($candidates as $row) {
            try {
                Order::cancelOrder((int) $row['id'], 'system', 'Payment expired automatically');
                $count++;
            } catch (\Throwable) {
                // Continue expiring other orders
            }
        }
        return $count;
    }

    /**
     * Sends online balance reminder emails 2 days before due date and on the due date.
     */
    public static function sendBalanceReminders(): int
    {
        $now = Time::nowUtc();
        $twoDaysLater = $now->modify('+2 days')->format('Y-m-d H:i:s');
        $todayEnd = $now->modify('+1 day')->format('Y-m-d H:i:s');

        $orders = Database::fetchAll(
            "SELECT o.id, o.order_number, o.balance_due_by, op.amount AS balance_amount, u.name, u.email
             FROM orders o
             INNER JOIN order_payments op ON op.order_id = o.id AND op.purpose = 'balance' AND op.status IN ('awaiting_payment', 'rejected')
             INNER JOIN users u ON u.id = o.user_id
             WHERE o.payment_plan = 'partial_advance'
               AND o.balance_mode = 'online'
               AND o.order_status IN ('confirmed', 'processing')
               AND o.balance_due_by IS NOT NULL
               AND o.balance_due_by <= ?
               AND u.email IS NOT NULL AND u.email != ''",
            [$twoDaysLater]
        );

        $queued = 0;
        foreach ($orders as $ord) {
            $dueStr = (string) $ord['balance_due_by'];
            $isDueToday = $dueStr <= $todayEnd;
            $tag = $isDueToday ? 'due_today' : 'due_2d';
            $balPaise = Money::toPaise((string) $ord['balance_amount']);
            $payUrl = Url::absolute('user/pay.php?order_id=' . (int) $ord['id'] . '&purpose=balance');

            $ok = Email::queue(
                'balance_reminder:' . $tag . ':' . (int) $ord['id'],
                (string) $ord['email'],
                (string) ($ord['name'] ?? 'Customer'),
                'balance_reminder',
                ($isDueToday ? 'Balance Payment Due Today — ' : 'Balance Payment Reminder — ') . (string) $ord['order_number'],
                Email::wrapHtml(
                    'Balance Payment Reminder',
                    '<p>Please complete the remaining balance of <strong>' . Money::formatInr($balPaise) . '</strong> for order <strong>' . htmlspecialchars((string) $ord['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> so we can dispatch your order.</p>'
                    . '<p>Due by: <strong>' . htmlspecialchars(Time::formatStore($dueStr), ENT_QUOTES, 'UTF-8') . '</strong></p>'
                    . '<p><a href="' . htmlspecialchars($payUrl, ENT_QUOTES, 'UTF-8') . '">Pay Balance Now</a></p>'
                ),
                'Balance of ' . Money::formatInr($balPaise) . ' due for order ' . $ord['order_number'] . '. Pay: ' . $payUrl,
                'order',
                (string) $ord['id']
            );
            if ($ok) {
                $queued++;
            }
        }
        return $queued;
    }
}
