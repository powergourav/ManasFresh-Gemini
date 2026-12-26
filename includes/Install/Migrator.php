<?php

declare(strict_types=1);

namespace ManasFresh\Install;

use ManasFresh\Core\Time;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Runs fresh schema/seed installation (with resume + binlog/SUPER check)
 * and additive-only NNNN_*.sql migrations (Section 21 & 22.4).
 */
final class Migrator
{
    public const EXPECTED_TABLES = 23;
    public const EXPECTED_TRIGGERS = 2;

    /**
     * Checks if database allows creating triggers when binary logging is enabled.
     *
     * @return array{ok: bool, log_bin: int, trust_creators: int, has_super: bool, message: string|null}
     */
    public static function checkTriggerPermission(PDO $pdo): array
    {
        $logBin = 0;
        $trust = 0;
        try {
            $row = $pdo->query('SELECT @@log_bin AS lb, @@log_bin_trust_function_creators AS tc')->fetch();
            if (is_array($row)) {
                $logBin = (int) ($row['lb'] ?? 0);
                $trust = (int) ($row['tc'] ?? 0);
            }
        } catch (Throwable) {
            return ['ok' => true, 'log_bin' => 0, 'trust_creators' => 0, 'has_super' => true, 'message' => null];
        }

        if ($logBin === 0 || $trust === 1) {
            return ['ok' => true, 'log_bin' => $logBin, 'trust_creators' => $trust, 'has_super' => false, 'message' => null];
        }

        $hasSuper = false;
        try {
            $grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($grants as $g) {
                $upper = strtoupper((string) $g);
                if (str_contains($upper, 'ALL PRIVILEGES ON *.*') || str_contains($upper, ' SUPER') || str_contains($upper, 'SYSTEM_VARIABLES_ADMIN')) {
                    $hasSuper = true;
                    break;
                }
            }
        } catch (Throwable) {
            $hasSuper = false;
        }

        if ($hasSuper) {
            return ['ok' => true, 'log_bin' => $logBin, 'trust_creators' => $trust, 'has_super' => true, 'message' => null];
        }

        return [
            'ok' => false,
            'log_bin' => $logBin,
            'trust_creators' => $trust,
            'has_super' => false,
            'message' => 'Binary logging is enabled (@@log_bin=1), @@log_bin_trust_function_creators=0, and this DB user lacks SUPER privilege. Ask your host/DBA to run `SET GLOBAL log_bin_trust_function_creators = 1;` (or grant SUPER), then click Resume Installation.',
        ];
    }

    /**
     * Installs database/schema.sql and database/seed.sql with resume support.
     * Refuses foreign databases that contain non-ManasFresh tables.
     *
     * @return array{tables: int, triggers: int}
     */
    public static function installFreshSchemaAndSeed(PDO $pdo, string $dbName): array
    {
        $schemaPath = MANASFRESH_ROOT . '/database/schema.sql';
        $seedPath = MANASFRESH_ROOT . '/database/seed.sql';
        $schemaSql = (string) file_get_contents($schemaPath);
        $seedSql = (string) file_get_contents($seedPath);
        $schemaChecksum = hash('sha256', $schemaSql);
        $seedChecksum = hash('sha256', $seedSql);

        $existingTables = self::listTables($pdo, $dbName);
        $knownTables = [
            'schema_migrations', 'users', 'settings', 'categories', 'products',
            'shipping_zones', 'shipping_rates', 'pincodes', 'addresses', 'cart',
            'orders', 'order_items', 'order_status_logs', 'document_sequences',
            'wallet_requests', 'wallet_transactions', 'order_payments', 'blog_posts',
            'hero_slides', 'otp_attempts', 'idempotency_keys', 'admin_audit_logs', 'email_outbox',
        ];

        $foreign = array_diff($existingTables, $knownTables);
        if ($foreign !== []) {
            throw new RuntimeException('Selected database contains unrelated tables (' . implode(', ', array_slice($foreign, 0, 5)) . '). Use an empty dedicated database.');
        }

        $schemaStatements = SqlSplitter::split($schemaSql);

        // Execute statement 1 (schema_migrations) first if absent
        if (!in_array('schema_migrations', $existingTables, true)) {
            $pdo->exec($schemaStatements[0]);
            $existingTables[] = 'schema_migrations';
        }

        // Check if 0001_schema already applied
        $schemaRow = self::getMigration($pdo, '0001_schema');
        if ($schemaRow === null || $schemaRow['status'] !== 'applied') {
            self::markMigration($pdo, '0001_schema', $schemaChecksum, 'running');
            $step = 0;
            try {
                foreach ($schemaStatements as $stmt) {
                    $step++;
                    if (preg_match('/^CREATE\s+TABLE\s+`?([a-zA-Z0-9_]+)`?/i', $stmt, $m)) {
                        $tbl = $m[1];
                        if (in_array($tbl, $existingTables, true)) {
                            continue; // Resume: skip already-created table
                        }
                        $pdo->exec($stmt);
                        $existingTables[] = $tbl;
                    } elseif (preg_match('/^CREATE\s+TRIGGER\s+`?([a-zA-Z0-9_]+)`?/i', $stmt, $m)) {
                        $trg = $m[1];
                        if (self::triggerExists($pdo, $dbName, $trg)) {
                            continue;
                        }
                        $perm = self::checkTriggerPermission($pdo);
                        if (!$perm['ok']) {
                            throw new RuntimeException((string) $perm['message']);
                        }
                        $pdo->exec($stmt);
                    } else {
                        $pdo->exec($stmt);
                    }
                }
                self::markMigration($pdo, '0001_schema', $schemaChecksum, 'applied');
            } catch (Throwable $e) {
                self::markMigration($pdo, '0001_schema', $schemaChecksum, 'failed', $step, $e->getMessage());
                throw $e;
            }
        }

        // Execute seed.sql once
        $seedRow = self::getMigration($pdo, '0002_seed');
        if ($seedRow === null || $seedRow['status'] !== 'applied') {
            self::markMigration($pdo, '0002_seed', $seedChecksum, 'running');
            $seedStatements = SqlSplitter::split($seedSql);
            $step = 0;
            try {
                $existingSettingsCount = (int) $pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn();
                if ($existingSettingsCount === 0) {
                    foreach ($seedStatements as $stmt) {
                        $step++;
                        $pdo->exec($stmt);
                    }
                }
                self::markMigration($pdo, '0002_seed', $seedChecksum, 'applied');
            } catch (Throwable $e) {
                self::markMigration($pdo, '0002_seed', $seedChecksum, 'failed', $step, $e->getMessage());
                throw $e;
            }
        }

        return [
            'tables' => count(self::listTables($pdo, $dbName)),
            'triggers' => count(self::listTriggers($pdo, $dbName)),
        ];
    }

    /**
     * Runs pending additive-only migrations from database/migrations/NNNN_*.sql.
     *
     * @return list<string> Applied migration IDs
     */
    public static function runPendingMigrations(PDO $pdo): array
    {
        $dir = MANASFRESH_ROOT . '/database/migrations';
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . '/[0-9][0-9][0-9][0-9]_*.sql') ?: [];
        sort($files);

        $applied = [];
        foreach ($files as $file) {
            $id = basename($file, '.sql');
            $sql = (string) file_get_contents($file);
            $checksum = hash('sha256', $sql);

            $existing = self::getMigration($pdo, $id);
            if ($existing !== null && $existing['status'] === 'applied') {
                if ((string) $existing['checksum'] !== $checksum) {
                    throw new RuntimeException("Migration {$id} checksum mismatch! File was modified after applying.");
                }
                continue;
            }

            $statements = SqlSplitter::split($sql);
            foreach ($statements as $stmt) {
                if (preg_match('/^\s*(DROP|TRUNCATE|DELETE)\b/i', $stmt)) {
                    throw new RuntimeException("Migration {$id} rejected: destructive DROP/TRUNCATE/DELETE statements are forbidden.");
                }
            }

            self::markMigration($pdo, $id, $checksum, 'running');
            $step = 0;
            try {
                foreach ($statements as $stmt) {
                    $step++;
                    $pdo->exec($stmt);
                }
                self::markMigration($pdo, $id, $checksum, 'applied');
                $applied[] = $id;
            } catch (Throwable $e) {
                self::markMigration($pdo, $id, $checksum, 'failed', $step, $e->getMessage());
                throw $e;
            }
        }

        return $applied;
    }

    /**
     * Runs destructive reset.sql and always restores FOREIGN_KEY_CHECKS = 1 in finally.
     */
    public static function resetDatabase(PDO $pdo): void
    {
        $resetSql = (string) file_get_contents(MANASFRESH_ROOT . '/database/reset.sql');
        $statements = SqlSplitter::split($resetSql);
        try {
            foreach ($statements as $stmt) {
                $pdo->exec($stmt);
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return string[]
     */
    public static function listTables(PDO $pdo, string $dbName): array
    {
        $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = \'BASE TABLE\'');
        $stmt->execute([$dbName]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return string[]
     */
    public static function listTriggers(PDO $pdo, string $dbName): array
    {
        $stmt = $pdo->prepare('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?');
        $stmt->execute([$dbName]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function triggerExists(PDO $pdo, string $dbName, string $triggerName): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ? LIMIT 1');
        $stmt->execute([$dbName, $triggerName]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function getMigration(PDO $pdo, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM schema_migrations WHERE migration_id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private static function markMigration(PDO $pdo, string $id, string $checksum, string $status, ?int $failedStep = null, ?string $error = null): void
    {
        $now = Time::nowUtcSql();
        $completedAt = $status === 'applied' ? $now : null;
        $err = $error !== null ? mb_substr($error, 0, 490) : null;
        $stmt = $pdo->prepare(
            'INSERT INTO schema_migrations (migration_id, checksum, status, failed_step, started_at, completed_at, error_message)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), status = VALUES(status),
               failed_step = VALUES(failed_step), completed_at = VALUES(completed_at), error_message = VALUES(error_message)'
        );
        $stmt->execute([$id, $checksum, $status, $failedStep, $now, $completedAt, $err]);
    }
}
