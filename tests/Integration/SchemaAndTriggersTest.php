<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Integration;

use ManasFresh\Core\Database;
use ManasFresh\Install\Migrator;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests running against real MySQL/MariaDB when MF_TEST_DB_NAME is set.
 */
final class SchemaAndTriggersTest extends TestCase
{
    public function testFreshSchemaAndAppendOnlyTriggers(): void
    {
        $dbName = (string) (getenv('MF_TEST_DB_NAME') ?: '');
        if ($dbName === '') {
            self::markTestSkipped('Set MF_TEST_DB_NAME to run real MySQL/MariaDB integration tests.');
        }

        $pdo = Database::createConnection(
            (string) (getenv('MF_TEST_DB_HOST') ?: '127.0.0.1'),
            (int) (getenv('MF_TEST_DB_PORT') ?: 3306),
            $dbName,
            (string) (getenv('MF_TEST_DB_USER') ?: 'root'),
            (string) (getenv('MF_TEST_DB_PASS') ?: '')
        );

        Migrator::resetDatabase($pdo);
        $counts = Migrator::installFreshSchemaAndSeed($pdo, $dbName);
        self::assertSame(23, $counts['tables']);
        self::assertSame(2, $counts['triggers']);

        // Calling again resumes cleanly without error
        $counts2 = Migrator::installFreshSchemaAndSeed($pdo, $dbName);
        self::assertSame(23, $counts2['tables']);
        self::assertSame(2, $counts2['triggers']);
    }
}
