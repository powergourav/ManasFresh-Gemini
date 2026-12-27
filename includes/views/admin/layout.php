<?php
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;

$nav = [
    'dashboard' => ['Dashboard', 'bi-speedometer2', 'index.php'],
    'orders' => ['Orders', 'bi-box-seam', 'orders.php'],
    'manual_order' => ['WhatsApp / Manual Order', 'bi-whatsapp', 'manual-order.php'],
    'products' => ['Products', 'bi-grid', 'products.php'],
    'categories' => ['Categories', 'bi-tags', 'categories.php'],
    'slides' => ['Hero Slides', 'bi-images', 'slides.php'],
    'blog' => ['Blog', 'bi-journal-text', 'blog.php'],
    'pages' => ['Policy Pages', 'bi-file-text', 'pages.php'],
    'shipping' => ['Shipping Zones', 'bi-truck', 'shipping.php'],
    'pincodes' => ['Pincodes', 'bi-geo-alt', 'pincodes.php'],
    'wallet' => ['Wallet Requests', 'bi-wallet2', 'wallet.php'],
    'users' => ['Users', 'bi-people', 'users.php'],
    'settings' => ['Settings', 'bi-gear', 'settings.php'],
    'emails' => ['Email Outbox', 'bi-envelope', 'emails.php'],
    'audit' => ['Audit Logs', 'bi-shield-lock', 'audit.php'],
    'maintenance' => ['Maintenance', 'bi-tools', 'maintenance.php'],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= AdminPage::e($pageTitle ?? 'Admin') ?> — ManasFresh Admin</title>
    <link rel="icon" type="image/svg+xml" href="<?= AdminPage::e(Url::asset('img/favicon.svg')) ?>">
    <link rel="stylesheet" href="<?= AdminPage::e(Url::asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= AdminPage::e(Url::asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= AdminPage::e(Url::asset('css/admin.css')) ?>">
</head>
<body>
<div class="mfa-wrap">
    <aside class="mfa-sidebar">
        <div class="brand"><i class="bi bi-flower1 text-warning me-2"></i>ManasFresh</div>
        <ul class="mfa-nav">
            <?php foreach ($nav as $key => [$label, $icon, $file]): ?>
                <li><a href="<?= AdminPage::e(Url::to('admin/' . $file)) ?>" class="<?= ($activeNav ?? '') === $key ? 'active' : '' ?>"><i class="bi <?= $icon ?>"></i><span><?= AdminPage::e($label) ?></span></a></li>
            <?php endforeach; ?>
        </ul>
        <div class="p-3 border-top border-secondary border-opacity-25 small">
            <a href="<?= AdminPage::e(Url::to('/')) ?>" target="_blank" class="text-light text-decoration-none d-block mb-2"><i class="bi bi-box-arrow-up-right me-1"></i>View Storefront</a>
            <form method="post" action="<?= AdminPage::e(Url::to('admin/logout.php')) ?>">
                <?= Csrf::inputField() ?>
                <button type="submit" class="btn btn-sm btn-outline-light w-100">Sign Out</button>
            </form>
        </div>
    </aside>
    <div class="mfa-main">
        <header class="mfa-topbar">
            <h1 class="h5 mb-0 fw-semibold"><?= AdminPage::e($pageTitle ?? 'Dashboard') ?></h1>
            <div class="small text-muted"><i class="bi bi-person-badge me-1"></i><?= AdminPage::e($admin['name'] ?? 'Admin') ?></div>
        </header>
        <main class="mfa-content">
            <?php if (!empty($flash)): ?>
                <div class="alert alert-<?= AdminPage::e($flash['type'] === 'error' ? 'danger' : $flash['type']) ?> alert-dismissible fade show">
                    <?= AdminPage::e($flash['message']) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?= $content ?>
        </main>
    </div>
</div>
<script src="<?= AdminPage::e(Url::asset('vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= AdminPage::e(Url::asset('js/admin.js')) ?>"></script>
</body>
</html>
