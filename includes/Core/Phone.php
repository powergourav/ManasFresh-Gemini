<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Normalizes and validates India-only mobile numbers (+91 followed by 10 digits, starting 6-9).
 */
final class Phone
{
    public static function normalize(string $input): ?string
    {
        // Strip whitespace, dashes, parentheses, dots
        $clean = (string) preg_replace('/[\s\-\(\)\.]+/', '', trim($input));
        if ($clean === '') {
            return null;
        }

        if (str_starts_with($clean, '+')) {
            $digits = substr($clean, 1);
            if (!ctype_digit($digits)) {
                return null;
            }
            if (str_starts_with($digits, '91') && strlen($digits) === 12) {
                $local = substr($digits, 2);
            } else {
                return null;
            }
        } else {
            if (!ctype_digit($clean)) {
                return null;
            }
            if (strlen($clean) === 10) {
                $local = $clean;
            } elseif (strlen($clean) === 11 && str_starts_with($clean, '0')) {
                $local = substr($clean, 1);
            } elseif (strlen($clean) === 12 && str_starts_with($clean, '91')) {
                $local = substr($clean, 2);
            } elseif (strlen($clean) === 13 && str_starts_with($clean, '091')) {
                $local = substr($clean, 3);
            } else {
                return null;
            }
        }

        if (!preg_match('/^[6-9]\d{9}$/', $local)) {
            return null;
        }

        return '+91' . $local;
    }

    public static function isValid(string $phone): bool
    {
        return (bool) preg_match('/^\+91[6-9]\d{9}$/', $phone);
    }

    public static function mask(string $phone): string
    {
        if (strlen($phone) < 6) {
            return '***';
        }
        return substr($phone, 0, 5) . '****' . substr($phone, -4);
    }
}
