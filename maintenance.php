<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Url;

http_response_code(503);
$siteName = Config::isInstalled() ? Settings::get('site_name', 'ManasFresh') : 'ManasFresh';
$message = Config::isInstalled() ? Settings::get('maintenance_message', 'We are updating the store. Please check back soon.') : 'Store setup is in progress.';
$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Maintenance — <?= $e($siteName) ?></title>
    <link rel="stylesheet" href="<?= $e(Url::asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= $e(Url::asset('css/store.css')) ?>">
</head>
<body class="d-flex align-items-center justify-content-center" style="min-height:100vh">
<div class="mf-card p-5 text-center mx-3" style="max-width:520px">
    <h1 class="h3 mf-serif mb-3"><?= $e($siteName) ?></h1>
    <p class="text-muted mb-4"><?= $e($message) ?></p>
    <div class="small">
        <a href="<?= $e(Url::to('page.php?slug=privacy')) ?>" class="me-3">Privacy Policy</a>
        <a href="<?= $e(Url::to('page.php?slug=account-deletion')) ?>">Account Deletion</a>
    </div>
</div>
</body>
</html>
