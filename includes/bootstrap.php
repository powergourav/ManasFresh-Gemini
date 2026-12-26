<?php

declare(strict_types=1);

define('MANASFRESH_ROOT', dirname(__DIR__));

$autoload = MANASFRESH_ROOT . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
} else {
    // Minimal PSR-4 fallback only if vendor is missing during early requirements check
    spl_autoload_register(static function (string $class): void {
        $prefix = 'ManasFresh\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $file = MANASFRESH_ROOT . '/includes/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

use ManasFresh\Core\ErrorHandler;
use ManasFresh\Core\Time;

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

ErrorHandler::register();
Time::initDefault();
