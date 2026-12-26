<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Crypto;
use ManasFresh\Core\Database;
use ManasFresh\Core\Request;
use ManasFresh\Core\Time;

/**
 * Admin authentication with 5 failed attempts / 15 min throttle keyed by HMAC email fingerprint (Section 6.2).
 */
final class AdminAuth
{
    public const MAX_FAILED_ATTEMPTS = 5;
    public const THROTTLE_WINDOW_SECONDS = 900; // 15 minutes

    /**
     * @return array<string, mixed>
     */
    public static function attemptLogin(string $email, string $password): array
    {
        $normEmail = strtolower(trim($email));
        $fingerprint = Crypto::hmac($normEmail, 'admin-login-throttle');
        $ip = Request::clientIp();
        $cutoff = Time::addSecondsSql(-self::THROTTLE_WINDOW_SECONDS);

        $failedCount = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM admin_audit_logs
             WHERE action = 'admin.login_failed' AND resource_id = ? AND created_at >= ?",
            [$fingerprint, $cutoff]
        );
        if ($failedCount >= self::MAX_FAILED_ATTEMPTS) {
            throw new ApiException(429, 'LOGIN_THROTTLED', 'Too many failed sign-in attempts. Please wait 15 minutes before trying again.');
        }

        $admin = Database::fetchOne(
            'SELECT * FROM users WHERE LOWER(email) = ? AND is_admin = 1 LIMIT 1',
            [$normEmail]
        );

        if ($admin === null || $admin['status'] !== 'active' || empty($admin['password']) || !password_verify($password, (string) $admin['password'])) {
            Audit::log(null, null, 'admin.login_failed', 'auth', $fingerprint, null, ['reason' => 'invalid_credentials'], $ip);
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Invalid email or password.');
        }

        $now = Time::nowUtcSql();
        Database::execute('UPDATE users SET last_login_at = ?, last_login_ip = ? WHERE id = ?', [$now, $ip, (int) $admin['id']]);
        Audit::log((int) $admin['id'], (string) ($admin['name'] ?? 'Admin'), 'admin.login_success', 'auth', (string) $admin['id'], null, ['logged_in' => true], $ip);

        return $admin;
    }
}
