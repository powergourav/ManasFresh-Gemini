<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Crypto;
use ManasFresh\Core\Database;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;

/**
 * Mobile OTP engine (Section 6.1): disabled | dummy (dev only) | sms_webhook | firebase.
 * Anti-enumeration: admin or blocked phones receive an identical response + random challenge_id
 * with NO SMS sent and NO DB row created.
 */
final class Otp
{
    public const REAUTH_GRANT_MINUTES = 10;

    public static function mode(): string
    {
        $mode = Settings::get('otp_mode', 'disabled');
        if ($mode === 'dummy' && Config::isProduction()) {
            return 'disabled';
        }
        return in_array($mode, ['disabled', 'dummy', 'sms_webhook', 'firebase'], true) ? $mode : 'disabled';
    }

    /**
     * Requests a server-side OTP challenge (dummy or sms_webhook).
     *
     * @return array{challenge_id: string, cooldown_seconds: int, expires_in_seconds: int}
     */
    public static function requestOtp(string $rawPhone, string $purpose, string $ip, ?array $signedInUser = null): array
    {
        $mode = self::mode();
        if ($mode === 'disabled') {
            throw new ApiException(503, 'OTP_DISABLED', 'Mobile OTP sign-in is currently disabled.');
        }
        if ($mode === 'firebase') {
            throw new ApiException(422, 'OTP_MODE_MISMATCH', 'Use Firebase Phone Auth for this store.');
        }
        if (!in_array($purpose, ['login', 'change_phone', 'reauth'], true)) {
            throw new ApiException(422, 'INVALID_PURPOSE', 'Invalid OTP purpose.');
        }

        $phone = Phone::normalize($rawPhone);
        if ($phone === null) {
            throw new ApiException(422, 'INVALID_PHONE', 'Enter a valid 10-digit Indian mobile number.');
        }

        if ($purpose === 'reauth') {
            if ($signedInUser === null) {
                throw new ApiException(401, 'UNAUTHENTICATED', 'Please sign in first.');
            }
            if ((string) $signedInUser['phone'] !== $phone) {
                throw new ApiException(422, 'PHONE_MISMATCH', 'Re-verification OTP must be sent to your current registered mobile number.');
            }
        } elseif ($purpose === 'change_phone') {
            if ($signedInUser === null) {
                throw new ApiException(401, 'UNAUTHENTICATED', 'Please sign in first.');
            }
            if ((string) $signedInUser['phone'] === $phone) {
                throw new ApiException(422, 'SAME_PHONE', 'New phone number must be different from your current number.');
            }
        }

        $cooldown = max(15, Settings::getInt('otp_resend_cooldown_seconds', 60));
        $expiryMinutes = max(1, Settings::getInt('otp_expiry_minutes', 5));
        $maxPhonePerHour = max(1, Settings::getInt('otp_max_per_phone_per_hour', 5));
        $maxIpPerHour = max(1, Settings::getInt('otp_max_per_ip_per_hour', 20));
        $hourAgo = Time::addSecondsSql(-3600);

        // Rate limits from otp_attempts
        $phoneCount = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM otp_attempts WHERE phone = ? AND created_at >= ?',
            [$phone, $hourAgo]
        );
        if ($phoneCount >= $maxPhonePerHour) {
            throw new ApiException(429, 'OTP_RATE_LIMIT', 'Too many OTP requests for this number. Please try again later.');
        }
        $ipCount = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM otp_attempts WHERE ip_address = ? AND created_at >= ?',
            [$ip, $hourAgo]
        );
        if ($ipCount >= $maxIpPerHour) {
            throw new ApiException(429, 'OTP_RATE_LIMIT', 'Too many OTP requests from this network. Please try again later.');
        }

        // Anti-enumeration check for login: admin or inactive/blocked accounts NEVER receive SMS or DB row
        $fakeChallengeId = Crypto::randomHex(32);
        if ($purpose === 'login') {
            $existing = Database::fetchOne('SELECT id, is_admin, status, anonymized_at FROM users WHERE phone = ? LIMIT 1', [$phone]);
            if ($existing !== null && ((int) $existing['is_admin'] === 1 || $existing['status'] !== 'active' || $existing['anonymized_at'] !== null)) {
                return [
                    'challenge_id' => $fakeChallengeId,
                    'cooldown_seconds' => $cooldown,
                    'expires_in_seconds' => $expiryMinutes * 60,
                ];
            }
        }

        // Resend cooldown check
        $lastSent = Database::fetchValue(
            'SELECT created_at FROM otp_attempts WHERE phone = ? ORDER BY id DESC LIMIT 1',
            [$phone]
        );
        if (is_string($lastSent)) {
            $elapsed = time() - strtotime($lastSent . ' UTC');
            if ($elapsed < $cooldown) {
                throw new ApiException(429, 'OTP_COOLDOWN', 'Please wait ' . ($cooldown - $elapsed) . ' seconds before requesting another OTP.');
            }
        }

        $code = $mode === 'dummy'
            ? (Settings::get('dummy_otp', '123456') ?: '123456')
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $hmac = Crypto::hmac($code, 'otp:' . $phone);
        $otpHash = password_hash($hmac, PASSWORD_DEFAULT);
        $challengeId = Crypto::randomHex(32);
        $expiresAt = Time::addSecondsSql($expiryMinutes * 60);
        $userId = ($purpose === 'login') ? null : (int) $signedInUser['id'];

        Database::execute(
            "INSERT INTO otp_attempts
             (user_id, challenge_id, phone, ip_address, otp_hash, purpose, send_status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)",
            [$userId, $challengeId, $phone, $ip, $otpHash, $purpose, $expiresAt]
        );
        $rowId = Database::lastInsertId();

        if ($mode === 'dummy') {
            Database::execute("UPDATE otp_attempts SET send_status = 'sent' WHERE id = ?", [$rowId]);
        } else {
            $ok = self::sendSmsWebhook($phone, $code, $expiryMinutes);
            Database::execute(
                'UPDATE otp_attempts SET send_status = ? WHERE id = ?',
                [$ok ? 'sent' : 'failed', $rowId]
            );
            if (!$ok) {
                throw new ApiException(502, 'SMS_SEND_FAILED', 'Unable to deliver OTP SMS right now. Please try again shortly.');
            }
        }

        return [
            'challenge_id' => $challengeId,
            'cooldown_seconds' => $cooldown,
            'expires_in_seconds' => $expiryMinutes * 60,
        ];
    }

    /**
     * Verifies an OTP challenge row with FOR UPDATE row lock.
     * Enforces exact match of purpose, normalized phone, and optional user_id.
     *
     * @return array<string, mixed> Verified otp_attempts row
     */
    public static function verifyChallenge(
        string $challengeId,
        string $rawPhone,
        string $otpCode,
        string $expectedPurpose,
        ?int $expectedUserId = null,
        bool $convertToReauthGrant = false
    ): array {
        $mode = self::mode();
        if ($mode === 'firebase') {
            throw new ApiException(422, 'OTP_MODE_MISMATCH', 'Use Firebase token verification for this store.');
        }
        if ($mode === 'disabled') {
            throw new ApiException(503, 'OTP_DISABLED', 'OTP sign-in is disabled.');
        }

        $phone = Phone::normalize($rawPhone);
        $code = trim($otpCode);
        if ($phone === null || !preg_match('/^\d{6}$/', $code) || strlen(trim($challengeId)) !== 64) {
            throw new ApiException(422, 'INVALID_OTP', 'Invalid OTP code or expired challenge.');
        }

        $maxAttempts = max(1, Settings::getInt('otp_max_verify_attempts', 5));

        return Database::transaction(static function () use ($challengeId, $phone, $code, $expectedPurpose, $expectedUserId, $maxAttempts, $convertToReauthGrant): array {
            $row = Database::fetchOne(
                'SELECT * FROM otp_attempts WHERE challenge_id = ? FOR UPDATE',
                [trim($challengeId)]
            );
            if (
                $row === null
                || (string) $row['purpose'] !== $expectedPurpose
                || (string) $row['phone'] !== $phone
                || ($expectedUserId !== null && (int) $row['user_id'] !== $expectedUserId)
                || (int) $row['is_verified'] === 1
                || $row['consumed_at'] !== null
                || empty($row['otp_hash'])
                || strtotime((string) $row['expires_at'] . ' UTC') < time()
            ) {
                throw new ApiException(422, 'INVALID_OTP', 'Invalid or expired OTP.');
            }

            if ((int) $row['verify_attempts'] >= $maxAttempts) {
                throw new ApiException(429, 'OTP_MAX_ATTEMPTS', 'Too many wrong attempts. Please request a new OTP.');
            }

            $hmac = Crypto::hmac($code, 'otp:' . $phone);
            if (!password_verify($hmac, (string) $row['otp_hash'])) {
                Database::execute(
                    'UPDATE otp_attempts SET verify_attempts = verify_attempts + 1 WHERE id = ?',
                    [(int) $row['id']]
                );
                throw new ApiException(422, 'INVALID_OTP', 'Incorrect OTP code.');
            }

            $now = Time::nowUtcSql();
            $newExpiry = $convertToReauthGrant ? Time::addSecondsSql(self::REAUTH_GRANT_MINUTES * 60) : (string) $row['expires_at'];
            Database::execute(
                'UPDATE otp_attempts
                 SET is_verified = 1, verified_at = ?, expires_at = ?, verify_attempts = verify_attempts + 1
                 WHERE id = ?',
                [$now, $newExpiry, (int) $row['id']]
            );

            $row['is_verified'] = 1;
            $row['verified_at'] = $now;
            $row['expires_at'] = $newExpiry;
            return $row;
        });
    }

    /**
     * Issues a 10-minute, single-use reauth grant from a verified Firebase token (otp_hash = NULL).
     *
     * @return array{reauth_challenge_id: string, expires_at: string}
     */
    public static function createFirebaseReauthGrant(int $userId, string $phone, string $ip): array
    {
        $challengeId = Crypto::randomHex(32);
        $now = Time::nowUtcSql();
        $expiresAt = Time::addSecondsSql(self::REAUTH_GRANT_MINUTES * 60);

        Database::execute(
            "INSERT INTO otp_attempts
             (user_id, challenge_id, phone, ip_address, otp_hash, purpose, send_status, is_verified, verified_at, expires_at)
             VALUES (?, ?, ?, ?, NULL, 'reauth', 'sent', 1, ?, ?)",
            [$userId, $challengeId, $phone, $ip, $now, $expiresAt]
        );

        return [
            'reauth_challenge_id' => $challengeId,
            'expires_at' => (string) Time::toApiTimestamp($expiresAt),
        ];
    }

    private static function sendSmsWebhook(string $phone, string $code, int $expiryMinutes): bool
    {
        $url = trim(Settings::get('sms_webhook_url', ''));
        $token = trim(Settings::get('sms_webhook_token', ''));
        $senderId = trim(Settings::get('sms_sender_id', 'MANASF'));
        if ($url === '') {
            Logger::error('SMS webhook URL not configured.');
            return false;
        }

        $siteName = Settings::get('site_name', 'ManasFresh');
        $payload = json_encode([
            'to' => $phone,
            'message' => "Your {$siteName} OTP is {$code}. Valid for {$expiryMinutes} minutes. Do not share it.",
            'sender_id' => $senderId,
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '' || $httpCode < 200 || $httpCode >= 300) {
            Logger::warning('SMS webhook failed', ['http_code' => $httpCode]);
            return false;
        }
        return true;
    }
}
