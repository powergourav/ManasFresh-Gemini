#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Validator;
use ManasFresh\Services\Audit;

if (!Config::isInstalled()) {
    fwrite(STDERR, "ManasFresh is not installed yet.\n");
    exit(1);
}

$email = strtolower(trim((string) (getenv('MF_RESET_ADMIN_EMAIL') ?: '')));
$newPassword = (string) (getenv('MF_RESET_ADMIN_PASSWORD') ?: '');

if (!Validator::isValidEmail($email)) {
    fwrite(STDERR, "Set MF_RESET_ADMIN_EMAIL to the admin's email address.\n");
    exit(1);
}
if (!Validator::isValidAdminPassword($newPassword)) {
    fwrite(STDERR, "Set MF_RESET_ADMIN_PASSWORD (min 12 chars, letters and digits).\n");
    exit(1);
}

$admin = Database::fetchOne('SELECT id, name FROM users WHERE LOWER(email) = ? AND is_admin = 1 LIMIT 1', [$email]);
if ($admin === null) {
    fwrite(STDERR, "Admin account not found.\n");
    exit(1);
}

$hash = password_hash($newPassword, PASSWORD_DEFAULT);
Database::execute(
    'UPDATE users SET password = ?, session_version = session_version + 1 WHERE id = ?',
    [$hash, (int) $admin['id']]
);
Audit::log((int) $admin['id'], (string) ($admin['name'] ?? 'Admin'), 'admin.password_reset_cli', 'user', (string) $admin['id'], null, ['reset_via' => 'cli'], '127.0.0.1');

echo "Admin password updated and existing sessions revoked.\n";
