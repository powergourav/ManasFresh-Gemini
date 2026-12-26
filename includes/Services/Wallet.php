<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Crypto;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Core\Validator;

/**
 * Append-only wallet ledger and top-up/withdrawal request workflows (Section 13).
 */
final class Wallet
{
    public static function operationKey(string $rawKey): string
    {
        return hash('sha256', $rawKey);
    }

    /**
     * Applies a credit or debit inside an active transaction, locking the user row.
     * Idempotent via unique `operation_key`. Returns the wallet_transactions.id.
     */
    public static function applyTransaction(
        int $userId,
        string $rawOperationKey,
        int $amountPaise,
        string $type,
        string $description,
        string $referenceType,
        ?int $orderId = null,
        ?int $walletRequestId = null,
        ?string $referenceId = null,
        ?int $adminId = null
    ): int {
        if ($amountPaise <= 0) {
            throw new ApiException(422, 'INVALID_AMOUNT', 'Wallet transaction amount must be positive.');
        }
        if (!in_array($type, ['credit', 'debit'], true)) {
            throw new ApiException(422, 'INVALID_TYPE', 'Wallet transaction type must be credit or debit.');
        }

        $opKey = self::operationKey($rawOperationKey);
        $pdo = Database::connection();

        // Check existing operation_key first to avoid double credit/debit
        $existing = Database::fetchOne('SELECT id FROM wallet_transactions WHERE operation_key = ? LIMIT 1', [$opKey]);
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $sel = $pdo->prepare('SELECT id, wallet_balance FROM users WHERE id = ? FOR UPDATE');
        $sel->execute([$userId]);
        $user = $sel->fetch();
        if (!is_array($user)) {
            throw new ApiException(404, 'USER_NOT_FOUND', 'User not found.');
        }

        $beforePaise = Money::toPaise((string) $user['wallet_balance']);
        if ($type === 'debit') {
            if ($beforePaise < $amountPaise) {
                throw new ApiException(422, 'INSUFFICIENT_WALLET', 'Insufficient wallet balance.');
            }
            $afterPaise = $beforePaise - $amountPaise;
        } else {
            $afterPaise = $beforePaise + $amountPaise;
        }

        $ins = $pdo->prepare(
            'INSERT INTO wallet_transactions
             (user_id, operation_key, amount, type, description, order_id, wallet_request_id,
              reference_type, reference_id, balance_before, balance_after, created_by_admin_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $userId,
            $opKey,
            Money::toDecimal($amountPaise),
            $type,
            mb_substr($description, 0, 500),
            $orderId,
            $walletRequestId,
            $referenceType,
            $referenceId,
            Money::toDecimal($beforePaise),
            Money::toDecimal($afterPaise),
            $adminId,
        ]);
        $txId = (int) $pdo->lastInsertId();

        $upd = $pdo->prepare('UPDATE users SET wallet_balance = ? WHERE id = ?');
        $upd->execute([Money::toDecimal($afterPaise), $userId]);

        return $txId;
    }

    /**
     * Customer creates a wallet top-up request with proof screenshot/PDF.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function createTopupRequest(int $userId, int $amountPaise, array $file, string $referenceNote, string $idempotencyKey): array
    {
        if (!Settings::getBool('wallet_enabled', true)) {
            throw new ApiException(422, 'WALLET_DISABLED', 'Wallet is currently disabled.');
        }
        $minPaise = Settings::getMoneyPaise('wallet_min_addition', 10000);
        $maxPaise = Settings::getMoneyPaise('wallet_max_addition', 10000000);
        if ($amountPaise < $minPaise || $amountPaise > $maxPaise) {
            throw new ApiException(
                422,
                'INVALID_AMOUNT',
                'Top-up amount must be between ' . Money::formatInr($minPaise) . ' and ' . Money::formatInr($maxPaise) . '.'
            );
        }

        $proofFilename = Upload::savePrivateProof($file);
        $note = Validator::cleanSingleLine($referenceNote, 255);
        $keyHash = Idempotency::hashKey($idempotencyKey);

        try {
            $requestId = Database::transaction(static function () use ($userId, $keyHash, $amountPaise, $proofFilename, $note): int {
                Database::execute(
                    "INSERT INTO wallet_requests
                     (user_id, idempotency_key, request_type, amount, payment_proof, reference_note, status)
                     VALUES (?, ?, 'topup', ?, ?, ?, 'pending')",
                    [$userId, $keyHash, Money::toDecimal($amountPaise), $proofFilename, $note !== '' ? $note : null]
                );
                $id = Database::lastInsertId();

                Email::queueAdminAlert(
                    'wallet_topup:' . $id,
                    'New Wallet Top-Up Request WR-' . $id,
                    '<p>A customer submitted a wallet top-up request for <strong>' . Money::formatInr($amountPaise) . '</strong> (WR-' . $id . ').</p>',
                    'New wallet top-up request WR-' . $id . ' for ' . Money::formatInr($amountPaise) . '.',
                    'wallet_request',
                    (string) $id
                );

                return $id;
            });
        } catch (\Throwable $e) {
            @unlink(\ManasFresh\Core\Config::proofsDir() . '/' . $proofFilename);
            throw $e;
        }

        $row = Database::fetchOne('SELECT * FROM wallet_requests WHERE id = ?', [$requestId]);
        return self::formatRequestForCustomer($row ?? []);
    }

    /**
     * Customer creates a withdrawal request; holds balance immediately.
     *
     * @param array<string, mixed> $payoutDetails
     * @return array<string, mixed>
     */
    public static function createWithdrawalRequest(int $userId, int $amountPaise, string $payoutMethod, array $payoutDetails, string $idempotencyKey): array
    {
        if (!Settings::getBool('wallet_withdrawal_enabled', true)) {
            throw new ApiException(422, 'WITHDRAWAL_DISABLED', 'Wallet withdrawals are currently disabled.');
        }
        if (!in_array($payoutMethod, ['upi', 'bank_transfer'], true)) {
            throw new ApiException(422, 'INVALID_PAYOUT_METHOD', 'Payout method must be upi or bank_transfer.');
        }
        $minPaise = Settings::getMoneyPaise('wallet_min_withdrawal', 10000);
        if ($amountPaise < $minPaise) {
            throw new ApiException(422, 'INVALID_AMOUNT', 'Minimum withdrawal amount is ' . Money::formatInr($minPaise) . '.');
        }

        $encrypted = Crypto::encryptPayoutDetails($payoutDetails);
        $keyHash = Idempotency::hashKey($idempotencyKey);

        $requestId = Database::transaction(static function () use ($userId, $keyHash, $amountPaise, $payoutMethod, $encrypted): int {
            $pdo = Database::connection();
            // Lock user first to verify balance
            $sel = $pdo->prepare('SELECT id, wallet_balance FROM users WHERE id = ? FOR UPDATE');
            $sel->execute([$userId]);
            $user = $sel->fetch();
            if (!is_array($user)) {
                throw new ApiException(404, 'USER_NOT_FOUND', 'User not found.');
            }
            $balancePaise = Money::toPaise((string) $user['wallet_balance']);
            if ($balancePaise < $amountPaise) {
                throw new ApiException(422, 'INSUFFICIENT_WALLET', 'Insufficient wallet balance for this withdrawal.');
            }

            Database::execute(
                "INSERT INTO wallet_requests
                 (user_id, idempotency_key, request_type, amount, payout_method, payout_details, status)
                 VALUES (?, ?, 'withdrawal', ?, ?, ?, 'pending')",
                [$userId, $keyHash, Money::toDecimal($amountPaise), $payoutMethod, $encrypted]
            );
            $id = Database::lastInsertId();

            self::applyTransaction(
                $userId,
                'withdrawal_hold:' . $id,
                $amountPaise,
                'debit',
                'Hold for withdrawal request WR-' . $id,
                'withdrawal_hold',
                null,
                $id,
                'WR-' . $id
            );

            Email::queueAdminAlert(
                'wallet_withdrawal:' . $id,
                'New Wallet Withdrawal Request WR-' . $id,
                '<p>A customer requested a wallet withdrawal of <strong>' . Money::formatInr($amountPaise) . '</strong> (WR-' . $id . ').</p>',
                'New wallet withdrawal request WR-' . $id . ' for ' . Money::formatInr($amountPaise) . '.',
                'wallet_request',
                (string) $id
            );

            return $id;
        });

        $row = Database::fetchOne('SELECT * FROM wallet_requests WHERE id = ?', [$requestId]);
        return self::formatRequestForCustomer($row ?? []);
    }

    /**
     * Customer cancels their own pending top-up or withdrawal request.
     * Uses identical reversal key `withdrawal_reversal:{id}` as admin reject to guarantee single refund.
     *
     * @return array<string, mixed>
     */
    public static function customerCancelRequest(int $userId, int $requestId): array
    {
        return Database::transaction(static function () use ($userId, $requestId): array {
            $pdo = Database::connection();
            // Lock order: wallet request row -> user row (Section 12.5)
            $sel = $pdo->prepare('SELECT * FROM wallet_requests WHERE id = ? AND user_id = ? FOR UPDATE');
            $sel->execute([$requestId, $userId]);
            $req = $sel->fetch();
            if (!is_array($req)) {
                throw new ApiException(404, 'REQUEST_NOT_FOUND', 'Wallet request not found.');
            }
            if ($req['status'] !== 'pending') {
                throw new ApiException(409, 'REQUEST_NOT_PENDING', 'Only pending wallet requests can be cancelled.');
            }

            // Lock user row
            $uSel = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
            $uSel->execute([$userId]);

            $now = Time::nowUtcSql();
            if ($req['request_type'] === 'withdrawal') {
                $amountPaise = Money::toPaise((string) $req['amount']);
                self::applyTransaction(
                    $userId,
                    'withdrawal_reversal:' . $requestId,
                    $amountPaise,
                    'credit',
                    'Reversal for cancelled withdrawal request WR-' . $requestId,
                    'withdrawal_reversal',
                    null,
                    $requestId,
                    'WR-' . $requestId
                );
                Database::execute(
                    "UPDATE wallet_requests SET status = 'cancelled', payout_details = NULL, cancelled_at = ? WHERE id = ?",
                    [$now, $requestId]
                );
            } else {
                Database::execute(
                    "UPDATE wallet_requests SET status = 'cancelled', cancelled_at = ? WHERE id = ?",
                    [$now, $requestId]
                );
            }

            $updated = Database::fetchOne('SELECT * FROM wallet_requests WHERE id = ?', [$requestId]);
            return self::formatRequestForCustomer($updated ?? []);
        });
    }

    /**
     * Admin approves a pending top-up (credits wallet + allocates Payment Receipt) or withdrawal (records UTR).
     */
    public static function adminApprove(int $requestId, int $adminId, string $adminName, string $payoutRef = '', string $adminNotes = ''): void
    {
        Database::transaction(static function () use ($requestId, $adminId, $adminName, $payoutRef, $adminNotes): void {
            $pdo = Database::connection();
            // Lock order: wallet request -> user
            $sel = $pdo->prepare('SELECT * FROM wallet_requests WHERE id = ? FOR UPDATE');
            $sel->execute([$requestId]);
            $req = $sel->fetch();
            if (!is_array($req)) {
                throw new ApiException(404, 'REQUEST_NOT_FOUND', 'Wallet request not found.');
            }
            if ((int) $req['user_id'] === $adminId) {
                throw new ApiException(403, 'SELF_APPROVAL_FORBIDDEN', 'You cannot approve your own wallet request.');
            }
            if ($req['status'] !== 'pending') {
                throw new ApiException(409, 'REQUEST_ALREADY_PROCESSED', 'This wallet request has already been processed.');
            }

            $userId = (int) $req['user_id'];
            $uSel = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? FOR UPDATE');
            $uSel->execute([$userId]);
            $user = $uSel->fetch();
            if (!is_array($user)) {
                throw new ApiException(404, 'USER_NOT_FOUND', 'User not found.');
            }

            $now = Time::nowUtcSql();
            $amountPaise = Money::toPaise((string) $req['amount']);
            $cleanNotes = Validator::cleanText($adminNotes, 1000);
            $cleanRef = Validator::cleanSingleLine($payoutRef, 150);

            if ($req['request_type'] === 'topup') {
                self::applyTransaction(
                    $userId,
                    'wallet_topup:' . $requestId,
                    $amountPaise,
                    'credit',
                    'Wallet top-up approved (WR-' . $requestId . ')',
                    'wallet_topup',
                    null,
                    $requestId,
                    'WR-' . $requestId,
                    $adminId
                );
                $receiptNumber = DocumentNumber::allocate('payment_receipt');
                Database::execute(
                    "UPDATE wallet_requests
                     SET status = 'approved', receipt_number = ?, receipt_date = ?, admin_notes = ?,
                         processed_by_admin_id = ?, approved_at = ?
                     WHERE id = ?",
                    [$receiptNumber, $now, $cleanNotes !== '' ? $cleanNotes : null, $adminId, $now, $requestId]
                );
                Audit::log($adminId, $adminName, 'wallet.topup_approved', 'wallet_request', (string) $requestId, ['status' => 'pending'], ['status' => 'approved', 'receipt_number' => $receiptNumber, 'amount' => Money::toDecimal($amountPaise)]);

                if (!empty($user['email'])) {
                    $receiptUrl = Url::absolute('user/receipt.php?wallet_request_id=' . $requestId);
                    Email::queue(
                        'wallet_approved:' . $requestId,
                        (string) $user['email'],
                        (string) ($user['name'] ?? 'Customer'),
                        'wallet_processed',
                        'Wallet Top-Up Approved — ' . $receiptNumber,
                        Email::wrapHtml(
                            'Wallet Top-Up Approved',
                            '<p>Your wallet top-up of <strong>' . Money::formatInr($amountPaise) . '</strong> has been approved and credited.</p>'
                            . '<p>Receipt Number: <strong>' . htmlspecialchars($receiptNumber, ENT_QUOTES, 'UTF-8') . '</strong><br>'
                            . '<a href="' . htmlspecialchars($receiptUrl, ENT_QUOTES, 'UTF-8') . '">View Receipt</a></p>'
                        ),
                        'Wallet top-up of ' . Money::formatInr($amountPaise) . ' approved. Receipt: ' . $receiptNumber . ' ' . $receiptUrl,
                        'wallet_request',
                        (string) $requestId
                    );
                }
            } else {
                if ($cleanRef === '') {
                    throw new ApiException(422, 'PAYOUT_REF_REQUIRED', 'Please enter the UTR / payout reference number.');
                }
                Database::execute(
                    "UPDATE wallet_requests
                     SET status = 'approved', payout_reference = ?, admin_notes = ?,
                         processed_by_admin_id = ?, approved_at = ?
                     WHERE id = ?",
                    [$cleanRef, $cleanNotes !== '' ? $cleanNotes : null, $adminId, $now, $requestId]
                );
                Audit::log($adminId, $adminName, 'wallet.withdrawal_approved', 'wallet_request', (string) $requestId, ['status' => 'pending'], ['status' => 'approved', 'payout_reference' => $cleanRef, 'amount' => Money::toDecimal($amountPaise)]);

                if (!empty($user['email'])) {
                    Email::queue(
                        'wallet_approved:' . $requestId,
                        (string) $user['email'],
                        (string) ($user['name'] ?? 'Customer'),
                        'wallet_processed',
                        'Wallet Withdrawal Paid — WR-' . $requestId,
                        Email::wrapHtml(
                            'Wallet Withdrawal Completed',
                            '<p>Your withdrawal request <strong>WR-' . $requestId . '</strong> for <strong>' . Money::formatInr($amountPaise) . '</strong> has been paid.</p>'
                            . '<p>Reference (UTR): <strong>' . htmlspecialchars($cleanRef, ENT_QUOTES, 'UTF-8') . '</strong></p>'
                        ),
                        'Withdrawal WR-' . $requestId . ' paid. UTR: ' . $cleanRef,
                        'wallet_request',
                        (string) $requestId
                    );
                }
            }
        });
    }

    /**
     * Admin rejects a pending top-up or withdrawal (reverses hold once via `withdrawal_reversal:{id}` & clears payout_details).
     */
    public static function adminReject(int $requestId, int $adminId, string $adminName, string $reason): void
    {
        $cleanReason = Validator::cleanText($reason, 1000);
        if (mb_strlen($cleanReason) < 3) {
            throw new ApiException(422, 'REASON_REQUIRED', 'Please provide a rejection reason.');
        }

        Database::transaction(static function () use ($requestId, $adminId, $adminName, $cleanReason): void {
            $pdo = Database::connection();
            $sel = $pdo->prepare('SELECT * FROM wallet_requests WHERE id = ? FOR UPDATE');
            $sel->execute([$requestId]);
            $req = $sel->fetch();
            if (!is_array($req)) {
                throw new ApiException(404, 'REQUEST_NOT_FOUND', 'Wallet request not found.');
            }
            if ($req['status'] !== 'pending') {
                throw new ApiException(409, 'REQUEST_ALREADY_PROCESSED', 'This wallet request has already been processed.');
            }

            $userId = (int) $req['user_id'];
            $uSel = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? FOR UPDATE');
            $uSel->execute([$userId]);
            $user = $uSel->fetch();

            $now = Time::nowUtcSql();
            $amountPaise = Money::toPaise((string) $req['amount']);

            if ($req['request_type'] === 'withdrawal') {
                self::applyTransaction(
                    $userId,
                    'withdrawal_reversal:' . $requestId,
                    $amountPaise,
                    'credit',
                    'Reversal for rejected withdrawal request WR-' . $requestId,
                    'withdrawal_reversal',
                    null,
                    $requestId,
                    'WR-' . $requestId,
                    $adminId
                );
                Database::execute(
                    "UPDATE wallet_requests
                     SET status = 'rejected', payout_details = NULL, admin_notes = ?,
                         processed_by_admin_id = ?, rejected_at = ?
                     WHERE id = ?",
                    [$cleanReason, $adminId, $now, $requestId]
                );
            } else {
                Database::execute(
                    "UPDATE wallet_requests
                     SET status = 'rejected', admin_notes = ?,
                         processed_by_admin_id = ?, rejected_at = ?
                     WHERE id = ?",
                    [$cleanReason, $adminId, $now, $requestId]
                );
            }

            Audit::log($adminId, $adminName, 'wallet.request_rejected', 'wallet_request', (string) $requestId, ['status' => 'pending'], ['status' => 'rejected', 'reason' => $cleanReason]);

            if (is_array($user) && !empty($user['email'])) {
                $msg = $req['request_type'] === 'withdrawal'
                    ? 'Your withdrawal request WR-' . $requestId . ' was rejected and the held amount has been returned to your wallet.'
                    : 'Your wallet top-up request WR-' . $requestId . ' was rejected.';
                Email::queue(
                    'wallet_rejected:' . $requestId,
                    (string) $user['email'],
                    (string) ($user['name'] ?? 'Customer'),
                    'wallet_processed',
                    'Wallet Request Rejected — WR-' . $requestId,
                    Email::wrapHtml(
                        'Wallet Request Rejected',
                        '<p>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p><p><strong>Reason:</strong> ' . htmlspecialchars($cleanReason, ENT_QUOTES, 'UTF-8') . '</p>'
                    ),
                    $msg . ' Reason: ' . $cleanReason,
                    'wallet_request',
                    (string) $requestId
                );
            }
        });
    }

    /**
     * Decrypts payout details for an authorized admin and logs `wallet.payout_details_viewed`.
     *
     * @return array<string, mixed>|null
     */
    public static function revealPayoutDetailsForAdmin(int $requestId, int $adminId, string $adminName): ?array
    {
        $row = Database::fetchOne('SELECT id, request_type, payout_details FROM wallet_requests WHERE id = ? LIMIT 1', [$requestId]);
        if ($row === null || $row['request_type'] !== 'withdrawal' || empty($row['payout_details'])) {
            return null;
        }
        $details = Crypto::decryptPayoutDetails((string) $row['payout_details']);
        Audit::log($adminId, $adminName, 'wallet.payout_details_viewed', 'wallet_request', (string) $requestId, null, ['viewed' => true]);
        return $details;
    }

    /**
     * Reconciles every user's stored wallet_balance against SUM(credits) - SUM(debits).
     *
     * @return list<array<string, mixed>>
     */
    public static function reconciliationMismatches(): array
    {
        $rows = Database::fetchAll(
            "SELECT u.id, u.name, u.phone, u.wallet_balance,
                    COALESCE(SUM(CASE WHEN wt.type = 'credit' THEN wt.amount ELSE 0 END), 0.00) AS total_credits,
                    COALESCE(SUM(CASE WHEN wt.type = 'debit' THEN wt.amount ELSE 0 END), 0.00) AS total_debits
             FROM users u
             LEFT JOIN wallet_transactions wt ON wt.user_id = u.id
             GROUP BY u.id, u.name, u.phone, u.wallet_balance"
        );

        $mismatches = [];
        foreach ($rows as $row) {
            $stored = Money::toPaise((string) $row['wallet_balance']);
            $credits = Money::toPaise((string) $row['total_credits']);
            $debits = Money::toPaise((string) $row['total_debits']);
            $expected = $credits - $debits;
            if ($stored !== $expected) {
                $mismatches[] = [
                    'user_id' => (int) $row['id'],
                    'name' => $row['name'],
                    'phone' => $row['phone'],
                    'stored_balance' => Money::toDecimal($stored),
                    'ledger_balance' => Money::toDecimal($expected),
                    'difference' => Money::toDecimal($stored - $expected),
                ];
            }
        }
        return $mismatches;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatRequestForCustomer(array $row): array
    {
        $amountPaise = Money::toPaise((string) ($row['amount'] ?? '0.00'));
        $isTopup = ($row['request_type'] ?? '') === 'topup';
        $id = (int) ($row['id'] ?? 0);

        $out = [
            'id' => $id,
            'reference' => 'WR-' . $id,
            'request_type' => (string) ($row['request_type'] ?? 'topup'),
            'amount' => Money::toDecimal($amountPaise),
            'status' => (string) ($row['status'] ?? 'pending'),
            'reference_note' => $row['reference_note'] ?? null,
            'payout_method' => $row['payout_method'] ?? null,
            'payout_reference' => $row['payout_reference'] ?? null,
            'admin_notes' => $row['admin_notes'] ?? null,
            'has_proof' => !empty($row['payment_proof']),
            'proof_url' => !empty($row['payment_proof']) ? Url::to('user/proof.php?wallet_request_id=' . $id) : null,
            'receipt_number' => $row['receipt_number'] ?? null,
            'receipt_url' => !empty($row['receipt_number']) ? Url::to('user/receipt.php?wallet_request_id=' . $id) : null,
            'created_at' => Time::toApiTimestamp(isset($row['created_at']) ? (string) $row['created_at'] : null),
            'approved_at' => Time::toApiTimestamp(isset($row['approved_at']) ? (string) $row['approved_at'] : null),
            'rejected_at' => Time::toApiTimestamp(isset($row['rejected_at']) ? (string) $row['rejected_at'] : null),
            'cancelled_at' => Time::toApiTimestamp(isset($row['cancelled_at']) ? (string) $row['cancelled_at'] : null),
        ];

        if ($isTopup && ($row['status'] ?? '') === 'pending') {
            $out['payment_instructions'] = Upi::instructionsFor('upi', $amountPaise, 'WR-' . $id);
        }

        return $out;
    }
}
