<?php

declare(strict_types=1);

namespace ManasFresh\Core;

final class Validator
{
    /** @var string[] */
    public const FORBIDDEN_CLIENT_FIELDS = [
        'price', 'sale_price', 'unit_price', 'total', 'subtotal', 'final_amount',
        'tax', 'tax_amount', 'taxable_amount', 'cgst', 'sgst', 'igst',
        'cgst_amount', 'sgst_amount', 'igst_amount', 'gst_percent',
        'shipping_cost', 'shipping', 'shipping_fee', 'cod_fee',
        'advance_amount', 'balance_amount', 'amount_paid',
        'status', 'order_status', 'payment_status', 'discount', 'coupon', 'coupon_code',
    ];

    /** @var string */
    private const GSTIN_CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function cleanText(?string $value, int $maxLength = 255): string
    {
        if ($value === null) {
            return '';
        }
        // Remove ASCII control chars except tab, LF, CR (or strip all for single-line)
        $cleaned = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        $cleaned = trim($cleaned);
        if (mb_strlen($cleaned) > $maxLength) {
            return mb_substr($cleaned, 0, $maxLength);
        }
        return $cleaned;
    }

    public static function cleanSingleLine(?string $value, int $maxLength = 255): string
    {
        if ($value === null) {
            return '';
        }
        $cleaned = (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value);
        $cleaned = (string) preg_replace('/\s+/', ' ', trim($cleaned));
        if (mb_strlen($cleaned) > $maxLength) {
            return mb_substr($cleaned, 0, $maxLength);
        }
        return $cleaned;
    }

    /**
     * Rejects any unknown field or forbidden client-computed financial/status field.
     *
     * @param array<string, mixed> $input
     * @param string[] $allowedKeys
     * @param bool $checkForbidden
     */
    public static function assertAllowedFields(array $input, array $allowedKeys, bool $checkForbidden = true): void
    {
        $errors = [];
        foreach (array_keys($input) as $key) {
            $k = (string) $key;
            if ($checkForbidden && in_array($k, self::FORBIDDEN_CLIENT_FIELDS, true) && !in_array($k, $allowedKeys, true)) {
                $errors[$k] = 'This field is calculated by the server and cannot be supplied by the client.';
                continue;
            }
            if (!in_array($k, $allowedKeys, true)) {
                $errors[$k] = 'Unknown or unsupported field.';
            }
        }
        if ($errors !== []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Invalid or unexpected fields supplied.', $errors);
        }
    }

    public static function isValidPincode(string $pincode): bool
    {
        return (bool) preg_match('/^[1-9]\d{5}$/', trim($pincode));
    }

    /**
     * Validates a 15-character Indian GSTIN format, mod-36 checksum, and optional state code prefix.
     */
    public static function isValidGstin(string $gstin, ?string $expectedStateCode = null): bool
    {
        $gstin = strtoupper(trim($gstin));
        if (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $gstin)) {
            return false;
        }

        $stateCode = substr($gstin, 0, 2);
        if (!IndianStates::isValidCode($stateCode)) {
            return false;
        }
        if ($expectedStateCode !== null && $stateCode !== trim($expectedStateCode)) {
            return false;
        }

        // Exact GSTN mod-36 checksum verification
        $factor = 1;
        $sum = 0;
        $mod = 36;
        for ($i = 0; $i < 14; $i++) {
            $codePoint = strpos(self::GSTIN_CHARS, $gstin[$i]);
            if ($codePoint === false) {
                return false;
            }
            $digit = $factor * $codePoint;
            $factor = ($factor === 1) ? 2 : 1;
            $digit = intdiv($digit, $mod) + ($digit % $mod);
            $sum += $digit;
        }
        $checkCodePoint = ($mod - ($sum % $mod)) % $mod;
        return self::GSTIN_CHARS[$checkCodePoint] === $gstin[14];
    }

    /**
     * Computes valid GSTIN check character for a 14-char prefix (useful in tests & tools).
     */
    public static function gstinCheckChar(string $prefix14): string
    {
        $prefix = strtoupper($prefix14);
        $factor = 1;
        $sum = 0;
        $mod = 36;
        for ($i = 0; $i < 14; $i++) {
            $codePoint = strpos(self::GSTIN_CHARS, $prefix[$i]);
            if ($codePoint === false) {
                throw new \InvalidArgumentException('Invalid GSTIN character.');
            }
            $digit = $factor * $codePoint;
            $factor = ($factor === 1) ? 2 : 1;
            $digit = intdiv($digit, $mod) + ($digit % $mod);
            $sum += $digit;
        }
        $checkCodePoint = ($mod - ($sum % $mod)) % $mod;
        return self::GSTIN_CHARS[$checkCodePoint];
    }

    public static function isValidIfsc(string $ifsc): bool
    {
        return (bool) preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper(trim($ifsc)));
    }

    public static function isValidBankAccount(string $account): bool
    {
        return (bool) preg_match('/^\d{9,18}$/', trim($account));
    }

    public static function isValidUpiId(string $upiId): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9._-]{2,256}@[a-zA-Z]{2,64}$/', trim($upiId));
    }

    public static function isValidDummyOtp(string $otp): bool
    {
        return (bool) preg_match('/^\d{6}$/', trim($otp));
    }

    public static function isValidEmail(string $email): bool
    {
        return $email !== '' && mb_strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function isValidAdminPassword(string $password): bool
    {
        return strlen($password) >= 12
            && preg_match('/[a-zA-Z]/', $password) === 1
            && preg_match('/\d/', $password) === 1;
    }

    public static function isValidInvoicePrefix(string $prefix): bool
    {
        return (bool) preg_match('/^[A-Z]{1,3}$/', strtoupper(trim($prefix)));
    }

    public static function isValidHsn(?string $hsn): bool
    {
        if ($hsn === null || trim($hsn) === '') {
            return true;
        }
        return (bool) preg_match('/^(?:\d{4}|\d{6}|\d{8})$/', trim($hsn));
    }

    public static function isValidGstPercent(string|int|float $rate): bool
    {
        $normalized = number_format((float) $rate, 2, '.', '');
        return in_array($normalized, ['0.00', '0.25', '3.00', '5.00', '12.00', '18.00', '28.00', '40.00'], true);
    }

    public static function isValidSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) && strlen($slug) <= 190;
    }

    public static function slugify(string $text): string
    {
        $slug = strtolower(trim($text));
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');
        return $slug !== '' ? substr($slug, 0, 180) : 'item-' . bin2hex(random_bytes(3));
    }

    public static function isValidIdempotencyKey(string $key): bool
    {
        $len = strlen($key);
        return $len >= 8 && $len <= 128 && (bool) preg_match('/^[A-Za-z0-9._\-:]+$/', $key);
    }

    public static function isValidPositiveDimension(string $val, int $maxCm = 1000): bool
    {
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', trim($val))) {
            return false;
        }
        $cm100 = Money::toPaise($val); // exact cm * 100
        return $cm100 > 0 && $cm100 <= $maxCm * 100;
    }

    /**
     * Converts kg DECIMAL string (e.g. "1.250") to exact integer grams (1250).
     */
    public static function kgToGrams(string $kg): int
    {
        $str = trim($kg);
        if (!preg_match('/^\d+(?:\.\d+)?$/', $str)) {
            return 0;
        }
        $parts = explode('.', $str, 2);
        $whole = (int) $parts[0];
        $frac = str_pad(substr($parts[1] ?? '', 0, 3), 3, '0');
        $grams = $whole * 1000 + (int) $frac;
        if (isset($parts[1][3]) && (int) $parts[1][3] >= 5) {
            $grams++;
        }
        return $grams;
    }
}
