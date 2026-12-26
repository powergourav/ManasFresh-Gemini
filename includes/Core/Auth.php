<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Validates customer & admin session identity against live DB state and session_version.
 */
final class Auth
{
    /** @var array<string, mixed>|null */
    private static ?array $customer = null;

    /** @var array<string, mixed>|null */
    private static ?array $admin = null;

    public static function resetCache(): void
    {
        self::$customer = null;
        self::$admin = null;
    }

    /**
     * Loads and verifies the signed-in customer for the active MFSESS session.
     *
     * @return array<string, mixed>|null
     */
    public static function customer(): ?array
    {
        if (self::$customer !== null) {
            return self::$customer;
        }
        $userId = (int) Session::get('user_id', 0);
        $sessionVersion = (int) Session::get('session_version', 0);
        if ($userId <= 0 || $sessionVersion <= 0) {
            return null;
        }

        $row = Database::fetchOne(
            'SELECT id, name, email, phone, is_admin, wallet_balance, status, session_version,
                    last_login_at, anonymized_at, created_at, updated_at
             FROM users WHERE id = ? LIMIT 1',
            [$userId]
        );

        if (
            $row === null
            || (int) $row['is_admin'] === 1
            || $row['status'] !== 'active'
            || $row['anonymized_at'] !== null
            || (int) $row['session_version'] !== $sessionVersion
        ) {
            Session::remove('user_id');
            Session::remove('session_version');
            return null;
        }

        self::$customer = $row;
        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public static function requireCustomer(): array
    {
        $user = self::customer();
        if ($user === null) {
            throw new ApiException(401, 'UNAUTHENTICATED', 'Please sign in to continue.');
        }
        return $user;
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function loginCustomer(array $user): void
    {
        Session::regenerate();
        Session::set('user_id', (int) $user['id']);
        Session::set('session_version', (int) $user['session_version']);
        Session::set('auth_time', time());
        Csrf::rotate();
        self::$customer = $user;
    }

    public static function logoutCustomer(): void
    {
        self::$customer = null;
        Session::clear();
    }

    /**
     * Loads and verifies the signed-in admin for the active MFADMIN session.
     *
     * @return array<string, mixed>|null
     */
    public static function admin(): ?array
    {
        if (self::$admin !== null) {
            return self::$admin;
        }
        $adminId = (int) Session::get('admin_id', 0);
        $sessionVersion = (int) Session::get('admin_session_version', 0);
        if ($adminId <= 0 || $sessionVersion <= 0) {
            return null;
        }

        $row = Database::fetchOne(
            'SELECT id, name, email, phone, is_admin, status, session_version, last_login_at, created_at
             FROM users WHERE id = ? LIMIT 1',
            [$adminId]
        );

        if (
            $row === null
            || (int) $row['is_admin'] !== 1
            || $row['status'] !== 'active'
            || (int) $row['session_version'] !== $sessionVersion
        ) {
            Session::remove('admin_id');
            Session::remove('admin_session_version');
            return null;
        }

        self::$admin = $row;
        return $row;
    }

    /**
     * @param array<string, mixed> $admin
     */
    public static function loginAdmin(array $admin): void
    {
        Session::regenerate();
        Session::set('admin_id', (int) $admin['id']);
        Session::set('admin_session_version', (int) $admin['session_version']);
        Session::set('_last_activity', time());
        Csrf::rotate();
        self::$admin = $admin;
    }

    public static function logoutAdmin(): void
    {
        self::$admin = null;
        Session::clear();
    }

    /**
     * Checks whether an admin session cookie currently maps to an active admin (e.g. for maintenance bypass).
     */
    public static function hasActiveAdminInParallelSession(): bool
    {
        if (empty($_COOKIE[Session::ADMIN])) {
            return false;
        }
        $prev = Session::activeName();
        Session::start(Session::ADMIN);
        $admin = self::admin();
        if ($prev !== null && $prev !== Session::ADMIN) {
            Session::start($prev);
        }
        return $admin !== null;
    }

    /**
     * Formats customer row safely for API responses (never password or internals).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function formatCustomer(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'name' => $user['name'] !== null ? (string) $user['name'] : null,
            'email' => $user['email'] !== null ? (string) $user['email'] : null,
            'phone' => $user['phone'] !== null ? (string) $user['phone'] : null,
            'wallet_balance' => Money::toDecimal(Money::toPaise((string) ($user['wallet_balance'] ?? '0.00'))),
            'status' => (string) ($user['status'] ?? 'active'),
            'profile_complete' => trim((string) ($user['name'] ?? '')) !== '',
            'created_at' => Time::toApiTimestamp(isset($user['created_at']) ? (string) $user['created_at'] : null),
        ];
    }
}
