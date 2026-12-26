<?php

declare(strict_types=1);

namespace ManasFresh\Core;

final class Csrf
{
    private const SESSION_KEY = '_csrf_token';

    public static function token(): string
    {
        $existing = Session::get(self::SESSION_KEY);
        if (is_string($existing) && strlen($existing) >= 32) {
            return $existing;
        }
        $token = bin2hex(random_bytes(32));
        Session::set(self::SESSION_KEY, $token);
        return $token;
    }

    public static function rotate(): string
    {
        $token = bin2hex(random_bytes(32));
        Session::set(self::SESSION_KEY, $token);
        return $token;
    }

    public static function verify(?string $provided): bool
    {
        $expected = Session::get(self::SESSION_KEY);
        if (!is_string($expected) || $expected === '' || !is_string($provided) || $provided === '') {
            return false;
        }
        return hash_equals($expected, trim($provided));
    }

    public static function assertValidFromApi(): void
    {
        $header = Request::header('X-CSRF-Token');
        if (!self::verify($header)) {
            throw new ApiException(403, 'CSRF_INVALID', 'Invalid or missing CSRF token. Please refresh and try again.');
        }
    }

    public static function assertValidFromForm(): void
    {
        $field = isset($_POST['_csrf_token']) ? (string) $_POST['_csrf_token'] : null;
        if (!self::verify($field)) {
            throw new ApiException(403, 'CSRF_INVALID', 'Security token mismatch. Please reload the form and try again.');
        }
    }

    public static function inputField(): string
    {
        return '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}
