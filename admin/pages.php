<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Settings;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\SettingsService;

$admin = AdminPage::boot(true);
$pageKeys = [
    'about_us_content' => 'About Us',
    'privacy_policy_content' => 'Privacy Policy',
    'terms_content' => 'Terms & Conditions',
    'refund_policy_content' => 'Refund & Cancellation Policy',
    'shipping_policy_content' => 'Shipping & Delivery Policy',
    'grievance_content' => 'Grievance Redressal Policy',
    'partial_advance_policy_text' => 'Partial Advance Checkout Policy',
    'account_deletion_content' => 'Account Deletion Guide (public URL)',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    try {
        $batch = [];
        foreach (array_keys($pageKeys) as $k) {
            if (array_key_exists($k, $_POST)) {
                $batch[$k] = (string) $_POST[$k];
            }
        }
        SettingsService::saveBatch($batch, (int) $admin['id'], (string) $admin['name']);
        AdminPage::flash('success', 'Policy pages updated and sanitized.');
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('pages.php');
}

ob_start();
?>
<form method="post" class="mfa-card p-4">
    <?= Csrf::inputField() ?>
    <?php foreach ($pageKeys as $k => $label): ?>
        <div class="mb-3"><label class="form-label fw-semibold small"><?= AdminPage::e($label) ?></label>
        <textarea class="form-control form-control-sm" name="<?= AdminPage::e($k) ?>" rows="4"><?= AdminPage::e(Settings::get($k, '')) ?></textarea></div>
    <?php endforeach; ?>
    <button class="btn btn-dark">Save All Pages</button>
</form>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Policy & Content Pages';
$activeNav = 'pages';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
