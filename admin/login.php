<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AdminAuth;

AdminPage::boot(false);
if (Auth::admin() !== null) {
    AdminPage::redirect('index.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        Csrf::assertValidFromForm();
        $admin = AdminAuth::attemptLogin((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
        Auth::loginAdmin($admin);
        AdminPage::redirect('index.php');
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Sign In — ManasFresh</title>
    <link rel="stylesheet" href="<?= AdminPage::e(Url::asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= AdminPage::e(Url::asset('css/admin.css')) ?>">
</head>
<body class="d-flex align-items-center justify-content-center" style="min-height:100vh;background:#162e20">
<div class="card shadow-lg border-0 rounded-4 p-4 p-md-5 mx-3" style="width:100%;max-width:420px">
    <h1 class="h4 fw-bold text-center mb-1" style="font-family:Georgia,serif;color:#162e20">ManasFresh Admin</h1>
    <p class="small text-muted text-center mb-4">Sign in to manage orders, catalog, and settings.</p>
    <?php if (!empty($_GET['installed'])): ?><div class="alert alert-success small">Installation complete! Please sign in.</div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger small"><?= AdminPage::e($error) ?></div><?php endif; ?>
    <form method="post">
        <?= Csrf::inputField() ?>
        <div class="mb-3"><label class="form-label small fw-semibold">Email</label><input class="form-control" type="email" name="email" required autocomplete="username"></div>
        <div class="mb-4"><label class="form-label small fw-semibold">Password</label><input class="form-control" type="password" name="password" required autocomplete="current-password"></div>
        <button type="submit" class="btn btn-dark w-100 py-2" style="background:#1f402c;border-color:#1f402c">Sign In</button>
    </form>
</div>
</body>
</html>
