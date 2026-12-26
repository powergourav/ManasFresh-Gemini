<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Request;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Core\Validator;

/**
 * Payment row management & single source-of-truth payment_status computation (Section 11.5 & 11.6).
 */
final class Payment
{
    /**
     * Pure computation of orders.payment_status (Section 11.6).
     *
     * @param list<array<string, mixed>> $paymentRows
     */
    public static function computeOrderPaymentStatus(
        string $orderStatus,
        int $finalAmountPaise,
        int $amountPaidPaise,
        int $amountRefundedPaise,
        array $paymentRows
    ): string {
        if (in_array($orderStatus, ['cancelled', 'returned'], true)) {
            if ($amountPaidPaise <= 0) {
                return 'void';
            }
            if ($amountRefundedPaise >= $amountPaidPaise) {
                return 'refunded';
            }
            if ($amountRefundedPaise > 0) {
                return 'partially_refunded';
            }
            return 'retained';
        }

        if ($amountPaidPaise >= $finalAmountPaise && $finalAmountPaise > 0) {
            return 'paid';
        }
        if ($amountPaidPaise > 0) {
            return 'partially_paid';
        }

        foreach ($paymentRows as $row) {
            if (($row['status'] ?? '') === 'proof_uploaded') {
                return 'proof_uploaded';
            }
        }

        // First required row rejected?
        $firstRequired = null;
        foreach ($paymentRows as $row) {
            if (in_array($row['purpose'] ?? '', ['full', 'advance'], true)) {
                $firstRequired = $row;
                break;
            }
        }
        if ($firstRequired !== null && ($firstRequired['status'] ?? '') === 'rejected') {
            return 'failed';
        }

        return 'pending';
    }

    /**
     * Recalculates orders.amount_paid and orders.payment_status inside an active transaction.
     *
     * @return array{amount_paid_paise: int, payment_status: string}
     */
    public static function reconcileOrder(int $orderId): array
    {
        $order = Database::fetchOne('SELECT id, order_status, final_amount, amount_refunded FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if ($order === null) {
            throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
        }

        $rows = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC FOR UPDATE', [$orderId]);
        $finalPaise = Money::toPaise((string) $order['final_amount']);
        $refundedPaise = Money::toPaise((string) $order['amount_refunded']);

        $paidPaise = 0;
        $sumAllPaise = 0;
        foreach ($rows as $row) {
            $amt = Money::toPaise((string) $row['amount']);
            $sumAllPaise += $amt;
            if ($row['status'] === 'verified') {
                $paidPaise += $amt;
            }
        }

        if ($sumAllPaise !== $finalPaise) {
            throw new ApiException(500, 'RECONCILIATION_ERROR', 'Order payment rows do not sum to order final amount.');
        }

        $paymentStatus = self::computeOrderPaymentStatus(
            (string) $order['order_status'],
            $finalPaise,
            $paidPaise,
            $refundedPaise,
            $rows
        );

        Database::execute(
            'UPDATE orders SET amount_paid = ?, payment_status = ? WHERE id = ?',
            [Money::toDecimal($paidPaise), $paymentStatus, $orderId]
        );

        return [
            'amount_paid_paise' => $paidPaise,
            'payment_status' => $paymentStatus,
        ];
    }

    /**
     * Customer uploads or replaces payment proof for an order payment row.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function uploadProof(int $userId, int $orderId, string $purpose, array $file, string $bankReference = ''): array
    {
        if (!in_array($purpose, ['full', 'advance', 'balance'], true)) {
            throw new ApiException(422, 'INVALID_PURPOSE', 'Payment purpose must be full, advance, or balance.');
        }

        // Pre-validate & store file before taking DB locks
        $newFilename = Upload::savePrivateProof($file);
        $cleanRef = Validator::cleanSingleLine($bankReference, 150);

        try {
            return Database::transaction(static function () use ($userId, $orderId, $purpose, $newFilename, $cleanRef): array {
                $order = Database::fetchOne(
                    'SELECT * FROM orders WHERE id = ? AND user_id = ? FOR UPDATE',
                    [$orderId, $userId]
                );
                if ($order === null) {
                    throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
                }
                if (in_array($order['order_status'], ['delivered', 'returned', 'cancelled'], true)) {
                    throw new ApiException(409, 'ORDER_TERMINAL', 'Cannot upload payment proof for a closed order.');
                }

                $row = Database::fetchOne(
                    'SELECT * FROM order_payments WHERE order_id = ? AND purpose = ? FOR UPDATE',
                    [$orderId, $purpose]
                );
                if ($row === null) {
                    throw new ApiException(404, 'PAYMENT_ROW_NOT_FOUND', 'Payment entry not found for this order.');
                }
                if (in_array($row['status'], ['verified', 'cancelled'], true)) {
                    throw new ApiException(409, 'PAYMENT_CLOSED', 'This payment has already been verified or cancelled.');
                }
                if ($row['method'] === null) {
                    throw new ApiException(409, 'METHOD_REQUIRED', 'Please choose a payment method before uploading proof.');
                }
                if (in_array($row['method'], ['wallet', 'cod_cash'], true)) {
                    throw new ApiException(422, 'PROOF_NOT_APPLICABLE', 'Proof upload is only for UPI or bank transfer payments.');
                }

                $oldProof = $row['proof_file'] !== null ? (string) $row['proof_file'] : null;
                $now = Time::nowUtcSql();

                Database::execute(
                    "UPDATE order_payments
                     SET status = 'proof_uploaded', proof_file = ?, bank_reference = ?,
                         proof_uploaded_at = ?, reject_reason = NULL
                     WHERE id = ?",
                    [$newFilename, $cleanRef !== '' ? $cleanRef : null, $now, (int) $row['id']]
                );

                $logReason = $oldProof !== null
                    ? 'Payment proof replaced (previous file: ' . $oldProof . ')'
                    : 'Payment proof uploaded for ' . $purpose;
                Database::execute(
                    "INSERT INTO order_status_logs
                     (order_id, actor, status_type, old_status, new_status, reason, ip_address)
                     VALUES (?, 'customer', 'payment', ?, 'proof_uploaded', ?, ?)",
                    [$orderId, (string) $row['status'], $logReason, Request::clientIp()]
                );

                $reconciled = self::reconcileOrder($orderId);

                Email::queueAdminAlert(
                    'proof_uploaded:' . (int) $row['id'] . ':' . $newFilename,
                    'Payment Proof Uploaded — ' . (string) $order['order_number'],
                    '<p>Customer uploaded payment proof for order <strong>' . htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> (' . htmlspecialchars($purpose, ENT_QUOTES, 'UTF-8') . ' — ' . Money::formatInr(Money::toPaise((string) $row['amount'])) . ').</p>',
                    'Payment proof uploaded for order ' . $order['order_number'] . ' (' . $purpose . ').',
                    'order',
                    (string) $orderId
                );

                $updated = Database::fetchOne('SELECT * FROM order_payments WHERE id = ?', [(int) $row['id']]);
                return [
                    'payment' => self::formatPaymentRow($updated ?? []),
                    'payment_status' => $reconciled['payment_status'],
                    'amount_paid' => Money::toDecimal($reconciled['amount_paid_paise']),
                ];
            });
        } catch (\Throwable $e) {
            @unlink(\ManasFresh\Core\Config::proofsDir() . '/' . $newFilename);
            throw $e;
        }
    }

    /**
     * Admin verifies a payment row (manual override optional with reason >= 5 chars).
     * Allocates Payment Receipt number for UPI/bank_transfer ONLY.
     */
    public static function adminVerifyRow(
        int $orderId,
        int $paymentId,
        int $expectedRowVersion,
        int $adminId,
        string $adminName,
        bool $isManualOverride = false,
        string $reason = ''
    ): void {
        $cleanReason = Validator::cleanText($reason, 1000);
        if ($isManualOverride && mb_strlen($cleanReason) < 5) {
            throw new ApiException(422, 'REASON_REQUIRED', 'Manual override requires a reason of at least 5 characters.');
        }

        Database::transaction(static function () use ($orderId, $paymentId, $expectedRowVersion, $adminId, $adminName, $isManualOverride, $cleanReason): void {
            // Lock order -> user -> payment rows (Section 12.5)
            $order = Database::fetchOne('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($order === null) {
                throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
            }
            if ((int) $order['row_version'] !== $expectedRowVersion) {
                throw new ApiException(409, 'STALE_ORDER', 'This order was updated by someone else. Please reload and try again.');
            }
            if (in_array($order['order_status'], ['cancelled', 'returned'], true)) {
                throw new ApiException(409, 'ORDER_TERMINAL', 'Cannot verify payment for a cancelled or returned order.');
            }

            $user = Database::fetchOne('SELECT id, name, email FROM users WHERE id = ? FOR UPDATE', [(int) $order['user_id']]);

            $row = Database::fetchOne('SELECT * FROM order_payments WHERE id = ? AND order_id = ? FOR UPDATE', [$paymentId, $orderId]);
            if ($row === null) {
                throw new ApiException(404, 'PAYMENT_ROW_NOT_FOUND', 'Payment row not found.');
            }
            if ($row['status'] === 'verified') {
                throw new ApiException(409, 'ALREADY_VERIFIED', 'This payment row is already verified.');
            }
            if ($row['status'] === 'cancelled') {
                throw new ApiException(409, 'PAYMENT_CLOSED', 'This payment row is cancelled.');
            }
            if (!$isManualOverride && !in_array($row['status'], ['proof_uploaded'], true)) {
                throw new ApiException(409, 'PROOF_REQUIRED', 'No proof uploaded yet. Use Manual Override with a reason if verifying without proof.');
            }
            if ($row['method'] === null) {
                throw new ApiException(409, 'METHOD_REQUIRED', 'Payment method has not been selected for this row.');
            }

            $now = Time::nowUtcSql();
            $receiptNumber = null;
            $receiptDate = null;
            if (in_array($row['method'], ['upi', 'bank_transfer'], true)) {
                $receiptNumber = DocumentNumber::allocate('payment_receipt');
                $receiptDate = $now;
            }

            Database::execute(
                "UPDATE order_payments
                 SET status = 'verified', verified_at = ?, verified_by_admin_id = ?,
                     is_manual_override = ?, reject_reason = NULL,
                     receipt_number = ?, receipt_date = ?
                 WHERE id = ?",
                [$now, $adminId, $isManualOverride ? 1 : 0, $receiptNumber, $receiptDate, $paymentId]
            );

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, is_manual_override, ip_address)
                 VALUES (?, ?, ?, 'admin', 'payment', ?, 'verified', ?, ?, ?)",
                [
                    $orderId,
                    $adminId,
                    $adminName,
                    (string) $row['status'],
                    $cleanReason !== '' ? $cleanReason : ('Verified ' . $row['purpose'] . ' payment'),
                    $isManualOverride ? 1 : 0,
                    Request::clientIp(),
                ]
            );

            $reconciled = self::reconcileOrder($orderId);
            $finalPaise = Money::toPaise((string) $order['final_amount']);

            // Advance order state & timestamps
            $newOrderStatus = (string) $order['order_status'];
            $confirmedAt = $order['confirmed_at'];
            $advancePaidAt = $order['advance_paid_at'];
            $paidAt = $order['paid_at'];
            $expiresAt = $order['payment_expires_at'];
            $balanceDueBy = $order['balance_due_by'];
            $overrideFlag = (int) $order['manual_override_used'] || $isManualOverride ? 1 : 0;

            if ($row['purpose'] === 'advance') {
                $advancePaidAt = $advancePaidAt ?? $now;
                $expiresAt = null;
                if ($newOrderStatus === 'pending') {
                    $newOrderStatus = 'confirmed';
                    $confirmedAt = $now;
                }
                if ($order['balance_mode'] === 'online' && $balanceDueBy === null) {
                    $dueDays = max(1, Settings::getInt('partial_balance_due_days', 7));
                    $balanceDueBy = Time::addDaysSql($dueDays);
                }
            } elseif ($row['purpose'] === 'full') {
                $paidAt = $now;
                $expiresAt = null;
                if ($newOrderStatus === 'pending') {
                    $newOrderStatus = 'confirmed';
                    $confirmedAt = $now;
                }
            } elseif ($row['purpose'] === 'balance' && $reconciled['amount_paid_paise'] >= $finalPaise) {
                $paidAt = $now;
            }

            Database::execute(
                'UPDATE orders
                 SET order_status = ?, confirmed_at = ?, advance_paid_at = ?, paid_at = ?,
                     payment_expires_at = ?, balance_due_by = ?, manual_override_used = ?,
                     row_version = row_version + 1
                 WHERE id = ?',
                [$newOrderStatus, $confirmedAt, $advancePaidAt, $paidAt, $expiresAt, $balanceDueBy, $overrideFlag, $orderId]
            );

            if ($newOrderStatus !== $order['order_status']) {
                Database::execute(
                    "INSERT INTO order_status_logs
                     (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, ip_address)
                     VALUES (?, ?, ?, 'system', 'order_status', ?, ?, 'Payment verified', ?)",
                    [$orderId, $adminId, $adminName, (string) $order['order_status'], $newOrderStatus, Request::clientIp()]
                );
            }

            Audit::log(
                $adminId,
                $adminName,
                $isManualOverride ? 'order.payment_manual_verify' : 'order.payment_verified',
                'order_payment',
                (string) $paymentId,
                ['status' => $row['status']],
                ['status' => 'verified', 'order_id' => $orderId, 'receipt_number' => $receiptNumber, 'reason' => $cleanReason]
            );

            if (is_array($user) && !empty($user['email'])) {
                $orderUrl = Url::absolute('user/order.php?id=' . $orderId);
                $receiptLine = $receiptNumber !== null
                    ? '<p>Payment Receipt: <strong>' . htmlspecialchars($receiptNumber, ENT_QUOTES, 'UTF-8') . '</strong> (<a href="' . htmlspecialchars(Url::absolute('user/receipt.php?payment_id=' . $paymentId), ENT_QUOTES, 'UTF-8') . '">Download Receipt</a>)</p>'
                    : '';
                Email::queue(
                    'payment_verified:' . $paymentId,
                    (string) $user['email'],
                    (string) ($user['name'] ?? 'Customer'),
                    'payment_verified',
                    'Payment Verified — ' . (string) $order['order_number'],
                    Email::wrapHtml(
                        'Payment Verified',
                        '<p>Your ' . htmlspecialchars((string) $row['purpose'], ENT_QUOTES, 'UTF-8') . ' payment of <strong>' . Money::formatInr(Money::toPaise((string) $row['amount'])) . '</strong> for order <strong>' . htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> has been verified.</p>'
                        . $receiptLine
                        . '<p><a href="' . htmlspecialchars($orderUrl, ENT_QUOTES, 'UTF-8') . '">View Order</a></p>'
                    ),
                    'Payment verified for order ' . $order['order_number'] . '. View: ' . $orderUrl,
                    'order',
                    (string) $orderId
                );
            }
        });
    }

    /**
     * Admin rejects a payment proof (reason required, extends payment_expires_at if order pending).
     */
    public static function adminRejectRow(
        int $orderId,
        int $paymentId,
        int $expectedRowVersion,
        int $adminId,
        string $adminName,
        string $reason
    ): void {
        $cleanReason = Validator::cleanText($reason, 1000);
        if (mb_strlen($cleanReason) < 3) {
            throw new ApiException(422, 'REASON_REQUIRED', 'Please enter a clear rejection reason.');
        }

        Database::transaction(static function () use ($orderId, $paymentId, $expectedRowVersion, $adminId, $adminName, $cleanReason): void {
            $order = Database::fetchOne('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($order === null) {
                throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
            }
            if ((int) $order['row_version'] !== $expectedRowVersion) {
                throw new ApiException(409, 'STALE_ORDER', 'This order was updated by someone else. Please reload and try again.');
            }

            $user = Database::fetchOne('SELECT id, name, email FROM users WHERE id = ? FOR UPDATE', [(int) $order['user_id']]);

            $row = Database::fetchOne('SELECT * FROM order_payments WHERE id = ? AND order_id = ? FOR UPDATE', [$paymentId, $orderId]);
            if ($row === null) {
                throw new ApiException(404, 'PAYMENT_ROW_NOT_FOUND', 'Payment row not found.');
            }
            if ($row['status'] !== 'proof_uploaded') {
                throw new ApiException(409, 'INVALID_STATUS', 'Only payments with an uploaded proof can be rejected.');
            }

            $now = Time::nowUtcSql();
            Database::execute(
                "UPDATE order_payments SET status = 'rejected', reject_reason = ?, rejected_at = ? WHERE id = ?",
                [mb_substr($cleanReason, 0, 500), $now, $paymentId]
            );

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, ip_address)
                 VALUES (?, ?, ?, 'admin', 'payment', 'proof_uploaded', 'rejected', ?, ?)",
                [$orderId, $adminId, $adminName, $cleanReason, Request::clientIp()]
            );

            self::reconcileOrder($orderId);

            // Extend expiry so customer has time to re-upload
            $expiresAt = $order['payment_expires_at'];
            if ($order['order_status'] === 'pending' && in_array($row['purpose'], ['full', 'advance'], true)) {
                $hours = max(1, Settings::getInt('unpaid_order_expiry_hours', 24));
                $expiresAt = Time::addHoursSql($hours);
            }

            Database::execute(
                'UPDATE orders SET payment_expires_at = ?, row_version = row_version + 1 WHERE id = ?',
                [$expiresAt, $orderId]
            );

            Audit::log($adminId, $adminName, 'order.payment_rejected', 'order_payment', (string) $paymentId, ['status' => 'proof_uploaded'], ['status' => 'rejected', 'order_id' => $orderId, 'reason' => $cleanReason]);

            if (is_array($user) && !empty($user['email'])) {
                $payUrl = Url::absolute('user/pay.php?order_id=' . $orderId . '&purpose=' . $row['purpose']);
                Email::queue(
                    'payment_rejected:' . $paymentId . ':' . $now,
                    (string) $user['email'],
                    (string) ($user['name'] ?? 'Customer'),
                    'payment_rejected',
                    'Payment Proof Rejected — ' . (string) $order['order_number'],
                    Email::wrapHtml(
                        'Payment Proof Rejected',
                        '<p>Your payment proof for order <strong>' . htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> was rejected.</p>'
                        . '<p><strong>Reason:</strong> ' . htmlspecialchars($cleanReason, ENT_QUOTES, 'UTF-8') . '</p>'
                        . '<p><a href="' . htmlspecialchars($payUrl, ENT_QUOTES, 'UTF-8') . '">Upload New Proof</a></p>'
                    ),
                    'Payment proof rejected for order ' . $order['order_number'] . '. Reason: ' . $cleanReason . ' Re-upload: ' . $payUrl,
                    'order',
                    (string) $orderId
                );
            }
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatPaymentRow(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        return [
            'id' => $id,
            'purpose' => (string) ($row['purpose'] ?? ''),
            'method' => $row['method'] ?? null,
            'amount' => Money::toDecimal(Money::toPaise((string) ($row['amount'] ?? '0.00'))),
            'status' => (string) ($row['status'] ?? ''),
            'bank_reference' => $row['bank_reference'] ?? null,
            'reject_reason' => $row['reject_reason'] ?? null,
            'has_proof' => !empty($row['proof_file']),
            'proof_url' => !empty($row['proof_file']) ? Url::to('user/proof.php?payment_id=' . $id) : null,
            'receipt_number' => $row['receipt_number'] ?? null,
            'receipt_url' => !empty($row['receipt_number']) ? Url::to('user/receipt.php?payment_id=' . $id) : null,
            'is_manual_override' => (bool) ($row['is_manual_override'] ?? false),
            'proof_uploaded_at' => Time::toApiTimestamp(isset($row['proof_uploaded_at']) ? (string) $row['proof_uploaded_at'] : null),
            'verified_at' => Time::toApiTimestamp(isset($row['verified_at']) ? (string) $row['verified_at'] : null),
            'rejected_at' => Time::toApiTimestamp(isset($row['rejected_at']) ? (string) $row['rejected_at'] : null),
        ];
    }
}
