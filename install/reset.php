<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Core\Url;
use ManasFresh\Install\Installer;
use ManasFresh\Install\Migrator;

SecurityHeaders::send();
header('Cache-Control: no-store, no-cache, must-revalidate, private');

// Reset endpoint is only accessible when reset-mode marker file exists and has not expired (30 min window)
$resetMarker = Config::privateDir() . '/reset-enabled.until';
$markerActive = false;
if (is_file($resetMarker)) {
    $until = (int) trim((string) file_get_contents($resetMarker));
    $markerActive = ($until > time());
}
if (!$markerActive) {
    http_response_code(404);
    echo '<!doctype html><html><body><h1>404 Not Found</h1></body></html>';
    exit;
}

Session::start(Session::INSTALL);
$error = null;
$done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    try {
        $token = (string) ($_POST['setup_token'] ?? '');
        $email = strtolower(trim((string) ($_POST['admin_email'] ?? '')));
        $password = (string) ($_POST['admin_password'] ?? '');
        $typedDb = trim((string) ($_POST['confirm_db_name'] ?? ''));
        $dedicated = !empty($_POST['confirm_dedicated']);
        $backup = !empty($_POST['confirm_backup']);
        $doubleConfirm = !empty($_POST['confirm_irreversible']);

        if (!Installer::verifySetupToken($token)) {
            throw new RuntimeException('Invalid setup token.');
        }
        if (!$dedicated || !$backup || !$doubleConfirm) {
            throw new RuntimeException('You must confirm all safety checkboxes before resetting.');
        }
        $dbName = (string) Config::get('db.name', '');
        if ($dbName === '' || !hash_equals($dbName, $typedDb)) {
            throw new RuntimeException('Typed database name does not match the installed database.');
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT password FROM users WHERE LOWER(email) = ? AND is_admin = 1 LIMIT 1');
        $stmt->execute([$email]);
        $hash = $stmt->fetchColumn();
        if (!is_string($hash) || !password_verify($password, $hash)) {
            throw new RuntimeException('Admin credentials could not be verified.');
        }

        Migrator::resetDatabase($pdo);
        @unlink(Config::installLockPath());
        @unlink($resetMarker);
        Session::clear();
        $done = true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ManasFresh Database Reset</title>
    <link rel="stylesheet" href="<?= $e(Url::asset('vendor/bootstrap/bootstrap.min.css')) ?>">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width:640px">
    <div class="card border-danger shadow-sm">
        <div class="card-header bg-danger text-white"><h1 class="h5 mb-0">Destructive Database Reset</h1></div>
        <div class="card-body p-4">
            <?php if ($done): ?>
                <div class="alert alert-success">Database reset completed and <code>install.lock</code> removed. <a href="<?= $e(Url::to('install/')) ?>">Start fresh install</a>.</div>
            <?php else: ?>
                <?php if ($error): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif; ?>
                <p class="text-danger fw-semibold">This permanently drops all 23 ManasFresh tables and all data.</p>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <div class="mb-3"><label class="form-label">Setup Token</label><input class="form-control" type="password" name="setup_token" required></div>
                    <div class="mb-3"><label class="form-label">Admin Email</label><input class="form-control" type="email" name="admin_email" required></div>
                    <div class="mb-3"><label class="form-label">Admin Password</label><input class="form-control" type="password" name="admin_password" required></div>
                    <div class="mb-3"><label class="form-label">Type Exact Database Name to Confirm</label><input class="form-control" name="confirm_db_name" required></div>
                    <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="confirm_dedicated" value="1" id="c1" required><label class="form-check-label" for="c1">This is a dedicated database used only by ManasFresh.</label></div>
                    <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="confirm_backup" value="1" id="c2" required><label class="form-check-label" for="c2">I have taken a full backup of this database.</label></div>
                    <div class="form-check mb-4"><input class="form-check-input" type="checkbox" name="confirm_irreversible" value="1" id="c3" required><label class="form-check-label" for="c3">I understand all data will be permanently deleted.</label></div>
                    <button type="submit" class="btn btn-danger w-100">Permanently Reset Database</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
