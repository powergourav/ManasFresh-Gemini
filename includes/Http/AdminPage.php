<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Core\Url;

/**
 * Helper for server-rendered admin panel pages.
 */
final class AdminPage
{
    /**
     * @return array<string, mixed>
     */
    public static function boot(bool $requireAuth = true): array
    {
        if (!Config::isInstalled()) {
            header('Location: ' . Url::to('install/'));
            exit;
        }

        SecurityHeaders::send();
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        Session::start(Session::ADMIN);
        Csrf::token();

        $admin = Auth::admin();
        if ($requireAuth && $admin === null) {
            header('Location: ' . Url::to('admin/login.php'));
            exit;
        }
        return $admin ?? [];
    }

    public static function flash(string $type, string $message): void
    {
        Session::set('_admin_flash', ['type' => $type, 'message' => $message]);
    }

    /**
     * @return array{type: string, message: string}|null
     */
    public static function pullFlash(): ?array
    {
        $f = Session::get('_admin_flash');
        Session::remove('_admin_flash');
        return is_array($f) ? $f : null;
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . Url::to('admin/' . ltrim($path, '/')));
        exit;
    }

    /**
     * @param array<string, mixed> $vars
     */
    public static function render(string $title, string $activeNav, string $view, array $vars = []): void
    {
        $admin = Auth::admin();
        $flash = self::pullFlash();
        $pageTitle = $title;
        extract($vars, EXTR_SKIP);

        ob_start();
        require MANASFRESH_ROOT . '/includes/views/admin/' . $view . '.php';
        $content = (string) ob_get_clean();

        require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
    }

    public static function e(mixed $val): string
    {
        return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
