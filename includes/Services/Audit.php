<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Database;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Request;

final class Audit
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public static function log(
        ?int $adminId,
        ?string $adminName,
        string $action,
        string $resourceType,
        ?string $resourceId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $ip = null
    ): void {
        $beforeJson = $before !== null
            ? json_encode(Logger::redact($before), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
        $afterJson = $after !== null
            ? json_encode(Logger::redact($after), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        Database::execute(
            'INSERT INTO admin_audit_logs
             (admin_id, admin_name, action, resource_type, resource_id, before_data, after_data, ip_address, request_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $adminId,
                $adminName,
                $action,
                $resourceType,
                $resourceId,
                $beforeJson,
                $afterJson,
                $ip ?? (PHP_SAPI === 'cli' ? '127.0.0.1' : Request::clientIp()),
                self::uuidV4(),
            ]
        );
    }

    private static function uuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
