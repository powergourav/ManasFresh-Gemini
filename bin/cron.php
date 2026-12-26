#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Services\Cron;

if (!Config::isInstalled()) {
    exit(0);
}

$result = Cron::run();
echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
