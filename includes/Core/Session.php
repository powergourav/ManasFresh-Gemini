<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Manages isolated sessions: MFSESS (customer), MFADMIN (admin), MFINSTALL (installer).
 */
final class Session
{
    public const CUSTOMER = 'MFSESS';
    public const ADMIN = 'MFADMIN';
    public const INSTALL = 'MFINSTALL';

    public const ADMIN_IDLE_TIMEOUT_SECONDS = 7200; // 2 hours

    private static ?string $activeName = null;

    public static function start(string $name = self::CUSTOMER): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (self::$activeName === $name) {
                return;
            }
            session_write_close();
            $switching = true;
        } else {
            $switching = false;
        }

        $basePath = Url::basePath();
        $cookiePath = $basePath === '' ? '/' : $basePath . '/';

        session_name($name);
        if ($switching) {
            $cookieVal = isset($_COOKIE[$name]) ? (string) $_COOKIE[$name] : '';
            if ($cookieVal !== '' && preg_match('/^[A-Za-z0-9,\-]{16,128}$/', $cookieVal) === 1) {
                session_id($cookieVal);
            } else {
                session_id(session_create_id());
            }
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $cookiePath,
            'domain' => '',
            'secure' => Request::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');

        session_start();
        self::$activeName = $name;

        if ($name === self::ADMIN) {
            $now = time();
            $lastActive = (int) ($_SESSION['_last_activity'] ?? 0);
            if ($lastActive > 0 && ($now - $lastActive) > self::ADMIN_IDLE_TIMEOUT_SECONDS) {
                self::clear();
            } else {
                $_SESSION['_last_activity'] = $now;
            }
        }
    }

    public static function activeName(): ?string
    {
        return self::$activeName;
    }

    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public static function clear(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 42000,
                    'path' => $params['path'] ?? '/',
                    'domain' => $params['domain'] ?? '',
                    'secure' => (bool) ($params['secure'] ?? false),
                    'httponly' => (bool) ($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?? 'Lax',
                ]
            );
        }
        session_destroy();
        self::$activeName = null;
    }
}
