<?php

declare(strict_types=1);

namespace ManasFresh\Core;

final class Url
{
    public static function basePath(): string
    {
        $configured = Config::basePath();
        if ($configured !== '') {
            return $configured;
        }
        // Fallback auto-detection (useful during installer before config.php exists)
        if (isset($_SERVER['SCRIPT_NAME'])) {
            $script = str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']);
            $earliest = null;
            foreach (['/api/', '/install/', '/admin/', '/user/'] as $marker) {
                $pos = strpos($script, $marker);
                if ($pos !== false && ($earliest === null || $pos < $earliest)) {
                    $earliest = $pos;
                }
            }
            if ($earliest !== null) {
                return rtrim(substr($script, 0, $earliest), '/');
            }
            $dir = rtrim(dirname($script), '/');
            return $dir === '.' || $dir === '/' ? '' : $dir;
        }
        return '';
    }

    public static function to(string $path = ''): string
    {
        $base = self::basePath();
        $clean = ltrim($path, '/');
        if ($clean === '') {
            return $base === '' ? '/' : $base . '/';
        }
        return $base . '/' . $clean;
    }

    public static function absolute(string $path = ''): string
    {
        $baseUrl = Config::baseUrl();
        if ($baseUrl !== '') {
            $clean = ltrim($path, '/');
            return $clean === '' ? $baseUrl . '/' : $baseUrl . '/' . $clean;
        }
        $scheme = Request::isHttps() ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $scheme . '://' . $host . self::to($path);
    }

    public static function asset(string $path): string
    {
        $clean = ltrim($path, '/');
        $url = self::to('assets/' . $clean);
        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        if (($ext === 'css' || $ext === 'js') && defined('MANASFRESH_ROOT')) {
            $full = MANASFRESH_ROOT . '/assets/' . $clean;
            $mtime = @filemtime($full);
            if ($mtime !== false) {
                $url .= '?v=' . $mtime;
            }
        }
        return $url;
    }

    public static function image(string $folder, ?string $filename): string
    {
        if ($filename === null || trim($filename) === '') {
            return self::asset('img/placeholder.jpg');
        }
        $safe = basename($filename);
        return self::to('uploads/images/' . trim($folder, '/') . '/' . rawurlencode($safe));
    }

    /**
     * Validates a redirect target so only same-site relative paths are accepted (prevents open redirects).
     */
    public static function safeNextPath(?string $next, string $default = '/'): string
    {
        if ($next === null) {
            return $default;
        }
        $next = trim($next);
        if ($next === '' || str_starts_with($next, '//') || str_contains($next, '://') || str_contains($next, '\\')) {
            return $default;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $next)) {
            return $default;
        }
        if (!str_starts_with($next, '/')) {
            return $default;
        }
        // Reject scheme smuggling like "/\example.com" or javascript:
        if (preg_match('/^\/[a-zA-Z]+:/', $next)) {
            return $default;
        }
        return $next;
    }
}
