<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use RuntimeException;

/**
 * Exact integer-paise monetary arithmetic. Floats are never used.
 */
final class Money
{
    public static function fromPaise(int $paise): int
    {
        return $paise;
    }

    /**
     * Parses a decimal INR string (e.g. "1120.50", "-5", "100.5") into integer paise.
     * Half-up rounding is applied if more than 2 decimal digits are supplied.
     */
    public static function toPaise(string|int $amount): int
    {
        if (is_int($amount)) {
            return $amount * 100;
        }

        $str = trim($amount);
        if ($str === '') {
            throw new RuntimeException('Amount cannot be empty.');
        }

        $negative = false;
        if (str_starts_with($str, '-')) {
            $negative = true;
            $str = substr($str, 1);
        } elseif (str_starts_with($str, '+')) {
            $str = substr($str, 1);
        }

        if (!preg_match('/^\d+(?:\.\d+)?$/', $str)) {
            throw new RuntimeException('Invalid monetary amount format: ' . $amount);
        }

        $parts = explode('.', $str, 2);
        $rupees = (int) $parts[0];
        $frac = $parts[1] ?? '';

        if (strlen($frac) <= 2) {
            $paisePart = (int) str_pad($frac, 2, '0');
        } else {
            $paisePart = (int) substr($frac, 0, 2);
            if ((int) $frac[2] >= 5) {
                $paisePart++;
            }
        }

        $total = $rupees * 100 + $paisePart;
        return $negative ? -$total : $total;
    }

    /**
     * Formats integer paise as decimal string "1120.00" (for DB & JSON API).
     */
    public static function toDecimal(int $paise): string
    {
        $negative = $paise < 0;
        $abs = abs($paise);
        $rupees = intdiv($abs, 100);
        $rem = $abs % 100;
        return ($negative ? '-' : '') . $rupees . '.' . str_pad((string) $rem, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Formats integer paise with INR symbol using Indian grouping (e.g. ₹1,12,000.00).
     */
    public static function formatInr(int $paise, string $symbol = '₹', bool $showZeroPaise = true): string
    {
        $negative = $paise < 0;
        $abs = abs($paise);
        $rupees = (string) intdiv($abs, 100);
        $rem = $abs % 100;

        $formattedRupees = self::indianGroup($rupees);
        $sign = $negative ? '-' : '';

        if (!$showZeroPaise && $rem === 0) {
            return $sign . $symbol . $formattedRupees;
        }

        return $sign . $symbol . $formattedRupees . '.' . str_pad((string) $rem, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Half-up integer division: round(numerator / denominator).
     * Both numerator >= 0 and denominator > 0 required for exact positive rounding.
     */
    public static function divRoundHalfUp(int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            throw new RuntimeException('Division denominator must be positive.');
        }
        if ($numerator < 0) {
            return -self::divRoundHalfUp(-$numerator, $denominator);
        }
        return intdiv($numerator * 2 + $denominator, 2 * $denominator);
    }

    /**
     * Ceiling integer division: ceil(numerator / denominator) for non-negative numerator.
     */
    public static function divCeil(int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            throw new RuntimeException('Division denominator must be positive.');
        }
        if ($numerator <= 0) {
            return 0;
        }
        return intdiv($numerator + $denominator - 1, $denominator);
    }

    /**
     * Rounds paise UP to the next whole rupee (multiple of 100 paise).
     */
    public static function ceilToRupee(int $paise): int
    {
        if ($paise <= 0) {
            return 0;
        }
        return self::divCeil($paise, 100) * 100;
    }

    /**
     * Converts a percentage string (e.g. "5", "0.25", "18", "2.5") to basis points (rate * 100).
     */
    public static function percentToBasisPoints(string|int $percent): int
    {
        return self::toPaise($percent);
    }

    /**
     * Computes ceil_to_rupee(total_paise * percent / 100) without floating point.
     */
    public static function percentCeilRupee(int $totalPaise, int $percentWholeOrBp, bool $isBasisPoints = false): int
    {
        if ($totalPaise <= 0 || $percentWholeOrBp <= 0) {
            return 0;
        }
        // If whole percent (e.g. 20), exact rupees ceil = ceil(totalPaise * percent / 10000)
        $denom = $isBasisPoints ? 1_000_000 : 10_000;
        return self::divCeil($totalPaise * $percentWholeOrBp, $denom) * 100;
    }

    private static function indianGroup(string $digits): string
    {
        $len = strlen($digits);
        if ($len <= 3) {
            return $digits;
        }
        $last3 = substr($digits, -3);
        $rest = substr($digits, 0, -3);
        $rest = (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        return $rest . ',' . $last3;
    }
}
