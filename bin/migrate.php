#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Install\Migrator;

if (!Config::isInstalled()) {
    fwrite(STDERR, "ManasFresh is not installed yet.\n");
    exit(1);
}

$applied = Migrator::runPendingMigrations(Database::connection());
if ($applied === []) {
    echo "Database is already up to date.\n";
} else {
    echo "Applied migrations: " . implode(', ', $applied) . "\n";
}
