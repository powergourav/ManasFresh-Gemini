<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use PDO;
use PDOException;
use Throwable;

final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $db = Config::get('db');
        if (!is_array($db) || empty($db['name']) || empty($db['user'])) {
            throw new \RuntimeException('Database configuration is missing.');
        }

        self::$pdo = self::createConnection(
            (string) ($db['host'] ?? '127.0.0.1'),
            (int) ($db['port'] ?? 3306),
            (string) $db['name'],
            (string) $db['user'],
            (string) ($db['pass'] ?? ''),
            (string) ($db['charset'] ?? 'utf8mb4')
        );

        return self::$pdo;
    }

    public static function setConnectionForTests(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function createConnection(
        string $host,
        int $port,
        string $name,
        string $user,
        string $pass,
        string $charset = 'utf8mb4',
        bool $selectDatabase = true
    ): PDO {
        $dsn = $selectDatabase
            ? sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset)
            : sprintf('mysql:host=%s;port=%d;charset=%s', $host, $port, $charset);

        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_FOUND_ROWS => true,
        ]);

        // Every timestamp in the database is UTC.
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

        return $pdo;
    }

    /**
     * Executes a callback inside a DB transaction, retrying up to 4 times on MySQL deadlock (1213).
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(callable $callback, int $maxRetries = 4): mixed
    {
        $pdo = self::connection();
        $nested = $pdo->inTransaction();
        if ($nested) {
            return $callback($pdo);
        }

        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $pdo->beginTransaction();
                $result = $callback($pdo);
                $pdo->commit();
                return $result;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                if (in_array($driverCode, [1213, 1205], true) && $attempt < $maxRetries) {
                    usleep(random_int(15000, 60000) * $attempt);
                    continue;
                }
                throw $e;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public static function fetchAll(string $sql, array $params = []): array
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll();
        return $rows;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param list<mixed> $params
     */
    public static function fetchValue(string $sql, array $params = []): mixed
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();
        return $val === false ? null : $val;
    }

    /**
     * @param list<mixed> $params
     */
    public static function execute(string $sql, array $params = []): int
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public static function lastInsertId(): int
    {
        return (int) self::connection()->lastInsertId();
    }
}
