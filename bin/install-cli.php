#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Install\Installer;
use ManasFresh\Install\Migrator;

// Secrets read ONLY from environment variables (never CLI args).
if (Config::isInstalled()) {
    fwrite(STDERR, "Already installed. Remove install.lock via reset workflow before reinstalling.\n");
    exit(1);
}

$dbHost = getenv('MF_DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('MF_DB_PORT') ?: 3306);
$dbName = getenv('MF_DB_NAME') ?: '';
$dbUser = getenv('MF_DB_USER') ?: '';
$dbPass = getenv('MF_DB_PASS') ?: '';
$baseUrl = getenv('MF_BASE_URL') ?: '';
$env = getenv('MF_APP_ENV') ?: 'production';

if ($dbName === '' || $dbUser === '' || $baseUrl === '') {
    fwrite(STDERR, "Required env vars: MF_DB_NAME, MF_DB_USER, MF_DB_PASS, MF_BASE_URL, MF_ADMIN_NAME, MF_ADMIN_EMAIL, MF_ADMIN_PHONE, MF_ADMIN_PASS\n");
    exit(1);
}

$baseUrl = Installer::validateBaseUrl($baseUrl, $env);
$pdo = Database::createConnection($dbHost, $dbPort, $dbName, $dbUser, $dbPass);
$counts = Migrator::installFreshSchemaAndSeed($pdo, $dbName);
Migrator::runPendingMigrations($pdo);

Installer::createAdmin($pdo, [
    'name' => getenv('MF_ADMIN_NAME') ?: 'Admin',
    'email' => getenv('MF_ADMIN_EMAIL') ?: '',
    'phone' => getenv('MF_ADMIN_PHONE') ?: '',
    'password' => getenv('MF_ADMIN_PASS') ?: '',
]);

$secretKey = Installer::applyStoreSettings($pdo, [
    'timezone' => getenv('MF_TIMEZONE') ?: 'Asia/Kolkata',
    'seller_legal_name' => getenv('MF_SELLER_LEGAL_NAME') ?: 'ManasFresh',
    'seller_state_code' => getenv('MF_SELLER_STATE_CODE') ?: '27',
    'seller_gstin' => getenv('MF_SELLER_GSTIN') ?: '',
    'seller_address' => getenv('MF_SELLER_ADDRESS') ?: '',
    'invoice_prefix' => getenv('MF_INVOICE_PREFIX') ?: 'MF',
    'otp_mode' => getenv('MF_OTP_MODE') ?: 'disabled',
    'dummy_otp' => getenv('MF_DUMMY_OTP') ?: '',
    'unmapped_pincode_prepaid' => '1',
    'unmapped_pincode_cod_policy' => 'none',
    'wallet_enabled' => '1',
], $env, $baseUrl);

$trustedRaw = trim((string) (getenv('MF_TRUSTED_PROXIES') ?: ''));
$trusted = $trustedRaw !== '' ? array_values(array_filter(array_map('trim', explode(',', $trustedRaw)))) : [];

$config = [
    'db' => [
        'host' => $dbHost,
        'port' => $dbPort,
        'name' => $dbName,
        'user' => $dbUser,
        'pass' => $dbPass,
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'env' => $env,
        'base_url' => $baseUrl,
        'base_path' => Config::extractBasePathFromUrl($baseUrl),
        'timezone' => getenv('MF_TIMEZONE') ?: 'Asia/Kolkata',
        'secret_key' => $secretKey,
        'trusted_proxies' => $trusted,
        'debug' => $env === 'development',
    ],
    'paths' => [
        'private_dir' => Config::privateDir(),
    ],
    'installed_at' => Time::nowUtc()->format('Y-m-d\TH:i:s\Z'),
    'schema_version' => 3,
];

$verify = Installer::verifyInstallation($pdo, $dbName);
if (!$verify['ok']) {
    fwrite(STDERR, "Verification failed: " . json_encode($verify['items']) . "\n");
    exit(1);
}

Installer::finalizeInstallLock($config);
echo "ManasFresh installed successfully ({$counts['tables']} tables, {$counts['triggers']} triggers).\n";
