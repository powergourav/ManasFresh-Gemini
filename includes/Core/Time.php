<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use DateTimeImmutable;
use DateTimeZone;

final class Time
{
    private static string $storeTimezone = 'Asia/Kolkata';

    public static function initDefault(string $tz = 'Asia/Kolkata'): void
    {
        self::setStoreTimezone($tz);
    }

    public static function setStoreTimezone(string $tz): void
    {
        try {
            new DateTimeZone($tz);
            self::$storeTimezone = $tz;
        } catch (\Throwable) {
            self::$storeTimezone = 'Asia/Kolkata';
        }
    }

    public static function storeTimezone(): string
    {
        return self::$storeTimezone;
    }

    public static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function nowUtcSql(): string
    {
        return self::nowUtc()->format('Y-m-d H:i:s');
    }

    public static function toApiTimestamp(?string $utcSql): ?string
    {
        if ($utcSql === null || trim($utcSql) === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($utcSql, new DateTimeZone('UTC'));
            return $dt->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function toStoreDateTime(?string $utcSql, ?string $tz = null): ?DateTimeImmutable
    {
        if ($utcSql === null || trim($utcSql) === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($utcSql, new DateTimeZone('UTC'));
            return $dt->setTimezone(new DateTimeZone($tz ?? self::$storeTimezone));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function formatStore(?string $utcSql, string $format = 'd M Y, h:i A', ?string $tz = null): string
    {
        $dt = self::toStoreDateTime($utcSql, $tz);
        return $dt !== null ? $dt->format($format) : '—';
    }

    /**
     * Returns Indian financial year code (e.g. "2627" for 1 Apr 2026 – 31 Mar 2027) in store timezone.
     */
    public static function fiscalYear(?DateTimeImmutable $utcMoment = null, ?string $tz = null): string
    {
        $dt = ($utcMoment ?? self::nowUtc())->setTimezone(new DateTimeZone($tz ?? self::$storeTimezone));
        $year = (int) $dt->format('Y');
        $month = (int) $dt->format('n');

        $startYear = $month >= 4 ? $year : $year - 1;
        $endYear = $startYear + 1;

        return sprintf('%02d%02d', $startYear % 100, $endYear % 100);
    }

    public static function orderDateCode(?DateTimeImmutable $utcMoment = null, ?string $tz = null): string
    {
        $dt = ($utcMoment ?? self::nowUtc())->setTimezone(new DateTimeZone($tz ?? self::$storeTimezone));
        return $dt->format('ymd');
    }

    /**
     * Returns [startUtcSql, endUtcSql] for today / this week (Mon start) / this month in store timezone.
     *
     * @return array{0: string, 1: string}
     */
    public static function storePeriodRangeUtc(string $period, ?DateTimeImmutable $nowUtc = null, ?string $tz = null): array
    {
        $zone = new DateTimeZone($tz ?? self::$storeTimezone);
        $utc = new DateTimeZone('UTC');
        $localNow = ($nowUtc ?? self::nowUtc())->setTimezone($zone);

        $startLocal = match ($period) {
            'today' => $localNow->setTime(0, 0, 0),
            'week' => $localNow->modify('monday this week')->setTime(0, 0, 0),
            'month' => $localNow->setDate((int) $localNow->format('Y'), (int) $localNow->format('n'), 1)->setTime(0, 0, 0),
            default => $localNow->setTime(0, 0, 0),
        };
        $endLocal = match ($period) {
            'today' => $startLocal->modify('+1 day'),
            'week' => $startLocal->modify('+7 days'),
            'month' => $startLocal->modify('+1 month'),
            default => $startLocal->modify('+1 day'),
        };

        return [
            $startLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
            $endLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    public static function addSecondsSql(int $seconds, ?DateTimeImmutable $from = null): string
    {
        $dt = ($from ?? self::nowUtc())->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds');
        return $dt->format('Y-m-d H:i:s');
    }

    public static function addHoursSql(int $hours, ?DateTimeImmutable $from = null): string
    {
        return self::addSecondsSql($hours * 3600, $from);
    }

    public static function addDaysSql(int $days, ?DateTimeImmutable $from = null): string
    {
        return self::addSecondsSql($days * 86400, $from);
    }
}
