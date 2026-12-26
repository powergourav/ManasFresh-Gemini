<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Url;

/**
 * Helper for server-rendered storefront and customer-shell pages.
 */
final class Page
{
    public static function boot(bool $maintenanceExempt = false, bool $requireCustomer = false): void
    {
        if (!Config::isInstalled()) {
            header('Location: ' . Url::to('install/'));
            exit;
        }

        $isFirebase = Settings::isFirebaseMode();
        $authDomain = Settings::get('firebase_auth_domain', '') ?: null;
        SecurityHeaders::send($authDomain, $isFirebase);

        if (!$maintenanceExempt && Settings::isMaintenanceMode() && !Auth::hasActiveAdminInParallelSession()) {
            http_response_code(503);
            require MANASFRESH_ROOT . '/maintenance.php';
            exit;
        }

        Session::start(Session::CUSTOMER);
        Csrf::token();

        if ($requireCustomer && Auth::customer() === null) {
            $next = Url::safeNextPath((string) ($_SERVER['REQUEST_URI'] ?? '/'), Url::to('/'));
            header('Location: ' . Url::to('login.php?next=' . rawurlencode($next)));
            exit;
        }
    }

    /**
     * Renders a view wrapped in the shared storefront header/footer layout.
     *
     * @param array<string, mixed> $vars
     */
    public static function render(string $view, array $vars = [], string $layout = 'store/layout'): void
    {
        $siteName = Settings::get('site_name', 'ManasFresh');
        $siteTagline = Settings::get('site_tagline', 'Pure Organic, Pure Life');
        $currencySymbol = Settings::get('currency_symbol', '₹');
        $customer = Auth::customer();
        $csrfToken = Csrf::token();
        $baseUrl = Config::baseUrl();
        $basePath = Url::basePath();

        extract($vars, EXTR_SKIP);

        ob_start();
        require MANASFRESH_ROOT . '/includes/views/' . $view . '.php';
        $content = (string) ob_get_clean();

        require MANASFRESH_ROOT . '/includes/views/' . $layout . '.php';
    }

    /**
     * Escapes HTML output safely.
     */
    public static function e(mixed $val): string
    {
        return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
