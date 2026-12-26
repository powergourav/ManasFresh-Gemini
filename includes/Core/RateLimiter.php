<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * File-based sliding-window rate limiter using flock() in storage/cache/ratelimit/.
 */
final class RateLimiter
{
    public static function hit(string $endpoint, string $ip, int $maxRequests, int $windowSeconds = 3600): void
    {
        if (!self::attempt($endpoint, $ip, $maxRequests, $windowSeconds)) {
            throw new ApiException(429, 'RATE_LIMITED', 'Too many requests. Please wait a moment and try again.');
        }
    }

    public static function attempt(string $endpoint, string $ip, int $maxRequests, int $windowSeconds = 3600): bool
    {
        $dir = self::dir();
        $key = hash('sha256', $ip . '|' . $endpoint);
        $file = $dir . '/' . $key . '.json';

        $fh = fopen($file, 'c+');
        if ($fh === false) {
            return true; // Fail open only if filesystem is temporarily unwritable
        }

        try {
            if (!flock($fh, LOCK_EX)) {
                return true;
            }
            $raw = stream_get_contents($fh);
            $now = time();
            $cutoff = $now - $windowSeconds;
            $timestamps = [];
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $ts) {
                        if (is_int($ts) && $ts >= $cutoff) {
                            $timestamps[] = $ts;
                        }
                    }
                }
            }

            if (count($timestamps) >= $maxRequests) {
                return false;
            }

            $timestamps[] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($timestamps));
            fflush($fh);
            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public static function dir(): string
    {
        $dir = MANASFRESH_ROOT . '/storage/cache/ratelimit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }
}
