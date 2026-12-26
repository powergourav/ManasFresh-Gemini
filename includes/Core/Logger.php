<?php

declare(strict_types=1);

namespace ManasFresh\Core;

final class Logger
{
    /** @var string[] */
    private const SENSITIVE_KEYS = [
        'password', 'pass', 'otp', 'dummy_otp', 'token', 'id_token', 'firebase_id_token',
        'sms_webhook_token', 'smtp_password', 'secret_key', 'app_secret_key',
        'authorization', 'csrf_token', 'setup_token', 'bank_account_number',
        'payout_details', 'upi_id', 'bank_ifsc', 'bank_account_name',
    ];

    /**
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        $dir = MANASFRESH_ROOT . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $file = $dir . '/app-' . Time::nowUtc()->format('Y-m-d') . '.log';
        $entry = [
            'ts' => Time::nowUtc()->format('Y-m-d\TH:i:s\Z'),
            'level' => strtoupper($level),
            'message' => $message,
            'context' => self::redact($context),
        ];

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /** @param array<string, mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        self::log('INFO', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        self::log('WARNING', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        self::log('ERROR', $message, $context);
    }

    /**
     * Recursively masks sensitive keys before logging or storing audit JSON.
     */
    public static function redact(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $out = [];
        foreach ($data as $k => $v) {
            $keyLower = strtolower((string) $k);
            if (in_array($keyLower, self::SENSITIVE_KEYS, true) || str_contains($keyLower, 'password') || str_contains($keyLower, 'secret') || str_contains($keyLower, 'token')) {
                $out[$k] = ($v === null || $v === '') ? '' : '[REDACTED]';
                continue;
            }
            $out[$k] = is_array($v) ? self::redact($v) : $v;
        }
        return $out;
    }
}
