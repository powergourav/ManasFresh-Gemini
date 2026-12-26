<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;

/**
 * Idempotency-Key persistence (Section 20.1).
 * Stores SHA-256 of client key and canonical request hash inside the same transaction.
 */
final class Idempotency
{
    public const EXPIRY_HOURS = 48;

    public static function hashKey(string $clientKey): string
    {
        return hash('sha256', trim($clientKey));
    }

    /**
     * Canonical JSON hash (sorted keys recursively).
     *
     * @param array<string, mixed> $data
     */
    public static function hashJson(array $data): string
    {
        self::sortRecursive($data);
        return hash('sha256', (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Multipart hash: sorted text fields + SHA-256 of each uploaded file (independent of boundary).
     *
     * @param array<string, mixed> $fields
     * @param array<string, array<string, mixed>> $files
     */
    public static function hashMultipart(array $fields, array $files): string
    {
        ksort($fields);
        ksort($files);
        $fileHashes = [];
        foreach ($files as $name => $file) {
            if (!empty($file['tmp_name']) && is_string($file['tmp_name']) && is_file($file['tmp_name'])) {
                $fileHashes[$name] = hash_file('sha256', $file['tmp_name']);
            } else {
                $fileHashes[$name] = null;
            }
        }
        $canonical = ['fields' => $fields, 'files' => $fileHashes];
        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Begins or replays an idempotent operation inside the current DB transaction.
     * Returns ['replayed' => true, 'status' => int, 'body' => array] if already completed,
     * or ['replayed' => false, 'id' => int, 'key_hash' => string] if reserved for execution.
     *
     * @return array{replayed: bool, status?: int, body?: array<string, mixed>, id?: int, key_hash?: string}
     */
    public static function begin(int $actorId, string $operation, string $clientKey, string $requestHash): array
    {
        $keyHash = self::hashKey($clientKey);
        $pdo = Database::connection();

        $sel = $pdo->prepare(
            'SELECT * FROM idempotency_keys
             WHERE actor_id = ? AND operation = ? AND idempotency_key = ?
             FOR UPDATE'
        );
        $sel->execute([$actorId, $operation, $keyHash]);
        $existing = $sel->fetch();

        if (is_array($existing)) {
            if ((string) $existing['request_hash'] !== $requestHash) {
                throw new ApiException(409, 'IDEMPOTENCY_CONFLICT', 'This Idempotency-Key was already used with a different request payload.');
            }
            if ($existing['status'] === 'completed' && $existing['response_body'] !== null) {
                $decoded = json_decode((string) $existing['response_body'], true);
                return [
                    'replayed' => true,
                    'status' => (int) ($existing['response_code'] ?? 200),
                    'body' => is_array($decoded) ? $decoded : [],
                ];
            }
            if ($existing['status'] === 'processing') {
                throw new ApiException(409, 'REQUEST_IN_PROGRESS', 'A request with this Idempotency-Key is currently being processed.');
            }
        }

        $expiresAt = Time::addHoursSql(self::EXPIRY_HOURS);
        $ins = $pdo->prepare(
            "INSERT INTO idempotency_keys
             (actor_id, operation, idempotency_key, request_hash, status, expires_at)
             VALUES (?, ?, ?, ?, 'processing', ?)
             ON DUPLICATE KEY UPDATE request_hash = VALUES(request_hash), status = 'processing', expires_at = VALUES(expires_at)"
        );
        $ins->execute([$actorId, $operation, $keyHash, $requestHash, $expiresAt]);
        $id = is_array($existing) ? (int) $existing['id'] : (int) $pdo->lastInsertId();

        return [
            'replayed' => false,
            'id' => $id,
            'key_hash' => $keyHash,
        ];
    }

    /**
     * @param array<string, mixed> $responseData
     */
    public static function complete(
        int $id,
        int $statusCode,
        array $responseData,
        ?string $resourceType = null,
        ?string $resourceId = null
    ): void {
        Database::execute(
            "UPDATE idempotency_keys
             SET status = 'completed', response_code = ?, response_body = ?, resource_type = ?, resource_id = ?
             WHERE id = ?",
            [
                $statusCode,
                json_encode($responseData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $resourceType,
                $resourceId,
                $id,
            ]
        );
    }

    private static function sortRecursive(array &$arr): void
    {
        if (!array_is_list($arr)) {
            ksort($arr);
        }
        foreach ($arr as &$value) {
            if (is_array($value)) {
                self::sortRecursive($value);
            }
        }
    }
}
