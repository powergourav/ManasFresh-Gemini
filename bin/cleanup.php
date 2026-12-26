#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Services\Cleanup;

if (!Config::isInstalled()) {
    exit(0);
}

$stats = Cleanup::run();
echo json_encode($stats, JSON_UNESCAPED_SLASHES) . "\n";
