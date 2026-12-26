<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use Throwable;

final class ErrorHandler
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        error_reporting(E_ALL);
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(static function (Throwable $e): void {
            $status = $e instanceof ApiException ? $e->statusCode() : 500;
            if ($status >= 500) {
                Logger::error('Uncaught exception: ' . $e->getMessage(), [
                    'type' => get_class($e),
                    'file' => basename($e->getFile()),
                    'line' => $e->getLine(),
                ]);
            }

            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
                exit(1);
            }

            if (!headers_sent()) {
                http_response_code($status);
            }

            $isApi = str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/api/');
            if ($isApi) {
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                }
                echo json_encode([
                    'success' => false,
                    'message' => ($e instanceof ApiException || Config::env() === 'development') ? $e->getMessage() : 'An unexpected error occurred.',
                    'data' => null,
                    'error_code' => $e instanceof ApiException ? $e->errorCode() : 'INTERNAL_ERROR',
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (!headers_sent()) {
                header('Content-Type: text/html; charset=utf-8');
            }
            $msg = ($e instanceof ApiException || Config::env() === 'development')
                ? htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
                : 'Something went wrong. Please try again shortly.';
            $title = $status === 403 ? 'Access Denied' : ($status >= 500 ? 'Temporarily unavailable' : 'Request Error');
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . ' — ManasFresh</title></head>'
                . '<body style="font-family:system-ui,sans-serif;max-width:600px;margin:80px auto;padding:24px;color:#1e2923">'
                . '<h1>' . $title . '</h1><p>' . $msg . '</p></body></html>';
        });
    }
}
