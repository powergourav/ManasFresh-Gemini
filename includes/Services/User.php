<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;

final class User
{
    /**
     * Finds or auto-creates a customer by verified +91 phone number.
     * Blocks admin, inactive, blocked, or anonymized accounts.
     *
     * @return array<string, mixed>
     */
    public static function findOrCreateByPhone(string $phone, string $ip): array
    {
        $normalized = Phone::normalize($phone);
        if ($normalized === null) {
            throw new ApiException(422, 'INVALID_PHONE', 'Only Indian mobile numbers (+91) are supported.');
        }

        return Database::transaction(static function () use ($normalized, $ip): array {
            $user = Database::fetchOne('SELECT * FROM users WHERE phone = ? FOR UPDATE', [$normalized]);
            $now = Time::nowUtcSql();

            if ($user !== null) {
                if ((int) $user['is_admin'] === 1 || $user['status'] !== 'active' || $user['anonymized_at'] !== null) {
                    throw new ApiException(422, 'INVALID_OTP', 'Invalid or expired OTP.');
                }
                Database::execute(
                    'UPDATE users SET last_login_at = ?, last_login_ip = ? WHERE id = ?',
                    [$now, $ip, (int) $user['id']]
                );
                $user['last_login_at'] = $now;
                return $user;
            }

            Database::execute(
                "INSERT INTO users (phone, is_admin, status, session_version, last_login_at, last_login_ip)
                 VALUES (?, 0, 'active', 1, ?, ?)",
                [$normalized, $now, $ip]
            );
            $id = Database::lastInsertId();
            return Database::fetchOne('SELECT * FROM users WHERE id = ?', [$id]) ?? [];
        });
    }

    /**
     * Changes a customer's phone number atomically after validating both reauth grant and new phone challenge.
     * Preserves the reauth grant on 409 PHONE_IN_USE via rollback.
     *
     * @return array<string, mixed>
     */
    public static function changePhone(
        int $userId,
        string $reauthChallengeId,
        ?string $newChallengeId,
        ?string $newPhoneInput,
        ?string $newOtpCode,
        ?string $firebaseIdToken,
        string $ip
    ): array {
        $mode = Otp::mode();
        if ($mode === 'firebase') {
            if ($newChallengeId !== null || $newOtpCode !== null) {
                throw new ApiException(422, 'OTP_MODE_MISMATCH', 'Use Firebase token for changing phone in Firebase mode.');
            }
            if ($firebaseIdToken === null || trim($firebaseIdToken) === '') {
                throw new ApiException(422, 'TOKEN_REQUIRED', 'Firebase ID token for the new phone number is required.');
            }
            $verified = Firebase::verifyIdToken($firebaseIdToken, true);
            $newPhone = $verified['phone'];
        } else {
            if ($firebaseIdToken !== null) {
                throw new ApiException(422, 'OTP_MODE_MISMATCH', 'Firebase tokens are not accepted in current OTP mode.');
            }
            $newPhone = Phone::normalize((string) $newPhoneInput);
            if ($newPhone === null) {
                throw new ApiException(422, 'INVALID_PHONE', 'Enter a valid 10-digit Indian mobile number.');
            }
        }

        // Verify new phone OTP challenge inside the transaction so rollback preserves reauth grant on PHONE_IN_USE
        return Database::transaction(static function () use ($userId, $reauthChallengeId, $newPhone, $newChallengeId, $newOtpCode, $mode): array {
            $user = Database::fetchOne('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null || (int) $user['is_admin'] === 1 || $user['status'] !== 'active') {
                throw new ApiException(403, 'USER_INACTIVE', 'Account is not active.');
            }
            if ((string) $user['phone'] === $newPhone) {
                throw new ApiException(422, 'SAME_PHONE', 'New mobile number must be different from your current number.');
            }

            // Lock both otp_attempts rows in ascending id order (Section 6.1)
            $idsToLock = [$reauthChallengeId];
            if ($mode !== 'firebase' && $newChallengeId !== null) {
                $idsToLock[] = $newChallengeId;
            }
            $ph = implode(',', array_fill(0, count($idsToLock), '?'));
            $lockedRows = Database::fetchAll(
                "SELECT * FROM otp_attempts WHERE challenge_id IN ({$ph}) ORDER BY id ASC FOR UPDATE",
                $idsToLock
            );
            $byChallenge = [];
            foreach ($lockedRows as $r) {
                $byChallenge[(string) $r['challenge_id']] = $r;
            }

            $reauth = $byChallenge[$reauthChallengeId] ?? null;
            if (
                $reauth === null
                || (int) $reauth['user_id'] !== $userId
                || (string) $reauth['purpose'] !== 'reauth'
                || (int) $reauth['is_verified'] !== 1
                || $reauth['consumed_at'] !== null
                || strtotime((string) $reauth['expires_at'] . ' UTC') < time()
            ) {
                throw new ApiException(401, 'REAUTH_INVALID', 'Re-verification grant is invalid or expired. Please verify your current number again.');
            }

            if ($mode !== 'firebase') {
                $newRow = $byChallenge[(string) $newChallengeId] ?? null;
                if (
                    $newRow === null
                    || (int) $newRow['user_id'] !== $userId
                    || (string) $newRow['purpose'] !== 'change_phone'
                    || (string) $newRow['phone'] !== $newPhone
                    || (int) $newRow['is_verified'] === 1
                    || $newRow['consumed_at'] !== null
                    || empty($newRow['otp_hash'])
                    || strtotime((string) $newRow['expires_at'] . ' UTC') < time()
                ) {
                    throw new ApiException(422, 'INVALID_OTP', 'Invalid or expired OTP for the new phone number.');
                }
                $hmac = \ManasFresh\Core\Crypto::hmac(trim((string) $newOtpCode), 'otp:' . $newPhone);
                if (!password_verify($hmac, (string) $newRow['otp_hash'])) {
                    throw new ApiException(422, 'INVALID_OTP', 'Incorrect OTP for the new phone number.');
                }
            }

            // Check phone conflict BEFORE consuming grants (so rollback preserves reauth grant)
            $conflict = Database::fetchOne('SELECT id FROM users WHERE phone = ? AND id != ? LIMIT 1', [$newPhone, $userId]);
            if ($conflict !== null) {
                throw new ApiException(409, 'PHONE_IN_USE', 'This mobile number is already registered to another account.');
            }

            $now = Time::nowUtcSql();
            Database::execute('UPDATE otp_attempts SET consumed_at = ? WHERE id = ?', [$now, (int) $reauth['id']]);
            if ($mode !== 'firebase' && isset($byChallenge[(string) $newChallengeId])) {
                Database::execute(
                    'UPDATE otp_attempts SET is_verified = 1, verified_at = ?, consumed_at = ? WHERE id = ?',
                    [$now, $now, (int) $byChallenge[(string) $newChallengeId]['id']]
                );
            }

            Database::execute(
                'UPDATE users SET phone = ?, session_version = session_version + 1 WHERE id = ?',
                [$newPhone, $userId]
            );

            return Database::fetchOne('SELECT * FROM users WHERE id = ?', [$userId]) ?? [];
        });
    }

    /**
     * Logs out every device by incrementing session_version after consuming a single-use reauth grant.
     */
    public static function logoutAll(int $userId, string $reauthChallengeId): void
    {
        Database::transaction(static function () use ($userId, $reauthChallengeId): void {
            self::consumeReauthGrant($userId, $reauthChallengeId);
            Database::execute('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$userId]);
        });
    }

    /**
     * Self-service (or admin) account anonymization after verifying no open orders and zero wallet balance.
     */
    public static function anonymizeAccount(int $userId, ?string $reauthChallengeId = null, bool $isAdmin = false, ?int $adminId = null, ?string $adminName = null): void
    {
        Database::transaction(static function () use ($userId, $reauthChallengeId, $isAdmin, $adminId, $adminName): void {
            $user = Database::fetchOne('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null) {
                throw new ApiException(404, 'USER_NOT_FOUND', 'User not found.');
            }
            if ((int) $user['is_admin'] === 1) {
                throw new ApiException(403, 'ADMIN_CANNOT_ANONYMIZE', 'Admin accounts cannot be deleted via this action.');
            }
            if (!$isAdmin) {
                self::consumeReauthGrant($userId, (string) $reauthChallengeId);
            }

            // Check open orders (pending through shipped)
            $openOrders = (int) Database::fetchValue(
                "SELECT COUNT(*) FROM orders WHERE user_id = ? AND order_status IN ('pending','confirmed','processing','shipped')",
                [$userId]
            );
            if ($openOrders > 0) {
                throw new ApiException(409, 'OPEN_ORDERS_EXIST', 'You have open orders in progress. Please wait for them to be delivered or cancelled before deleting your account.');
            }

            $walletPaise = Money::toPaise((string) $user['wallet_balance']);
            if ($walletPaise > 0) {
                throw new ApiException(409, 'WALLET_BALANCE_EXISTS', 'Please withdraw your remaining wallet balance of ' . Money::formatInr($walletPaise) . ' before deleting your account.');
            }

            $pendingWithdrawals = (int) Database::fetchValue(
                "SELECT COUNT(*) FROM wallet_requests WHERE user_id = ? AND status = 'pending'",
                [$userId]
            );
            if ($pendingWithdrawals > 0) {
                throw new ApiException(409, 'PENDING_WALLET_REQUESTS', 'Please resolve or cancel your pending wallet requests before deleting your account.');
            }

            $now = Time::nowUtcSql();
            Database::execute('DELETE FROM addresses WHERE user_id = ?', [$userId]);
            Database::execute('DELETE FROM cart WHERE user_id = ?', [$userId]);
            Database::execute(
                "UPDATE users
                 SET name = 'Deleted user', email = NULL, phone = NULL, last_login_ip = NULL,
                     status = 'inactive', anonymized_at = ?, session_version = session_version + 1
                 WHERE id = ?",
                [$now, $userId]
            );

            if ($isAdmin) {
                Audit::log($adminId, $adminName, 'user.anonymized', 'user', (string) $userId, ['status' => $user['status']], ['anonymized_at' => $now]);
            }
        });
    }

    private static function consumeReauthGrant(int $userId, string $reauthChallengeId): void
    {
        $row = Database::fetchOne('SELECT * FROM otp_attempts WHERE challenge_id = ? FOR UPDATE', [trim($reauthChallengeId)]);
        if (
            $row === null
            || (int) $row['user_id'] !== $userId
            || (string) $row['purpose'] !== 'reauth'
            || (int) $row['is_verified'] !== 1
            || $row['consumed_at'] !== null
            || strtotime((string) $row['expires_at'] . ' UTC') < time()
        ) {
            throw new ApiException(401, 'REAUTH_INVALID', 'Re-verification grant is invalid or expired. Please verify your mobile number again.');
        }
        Database::execute('UPDATE otp_attempts SET consumed_at = ? WHERE id = ?', [Time::nowUtcSql(), (int) $row['id']]);
    }
}
