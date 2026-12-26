<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Http\AdminPage;
use ManasFresh\Install\Migrator;
use ManasFresh\Services\Audit;
use ManasFresh\Services\SettingsService;

$admin = AdminPage::boot(true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'maintenance') {
            SettingsService::saveBatch([
                'maintenance_mode' => !empty($_POST['maintenance_mode']) ? '1' : '0',
                'maintenance_message' => trim((string) ($_POST['maintenance_message'] ?? '')),
            ], (int) $admin['id'], (string) $admin['name']);
            AdminPage::flash('success', 'Maintenance mode updated.');
        } elseif ($action === 'migrate') {
            $applied = Migrator::runPendingMigrations(Database::connection());
            Audit::log((int) $admin['id'], (string) $admin['name'], 'system.migrations_run', 'system', null, null, ['applied' => $applied]);
            AdminPage::flash('success', $applied ? 'Applied migrations: ' . implode(', ', $applied) : 'Database already up to date.');
        } elseif ($action === 'enable_reset') {
            $pwd = (string) ($_POST['admin_password'] ?? '');
            $hash = (string) Database::fetchValue('SELECT password FROM users WHERE id = ?', [(int) $admin['id']]);
            if (!password_verify($pwd, $hash)) {
                throw new RuntimeException('Incorrect admin password.');
            }
            $marker = Config::privateDir() . '/reset-enabled.until';
            file_put_contents($marker, (string) (time() + 1800), LOCK_EX);
            @chmod($marker, 0600);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'system.reset_mode_enabled', 'system', null, null, ['expires_in' => 1800]);
            AdminPage::flash('warning', 'Reset mode enabled for 30 minutes at /install/reset.php.');
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('maintenance.php');
}

ob_start();
?>
<div class="row g-3">
    <div class="col-md-6"><div class="mfa-card p-3">
        <h2 class="h6 fw-semibold mb-2">Maintenance Mode (HTTP 503)</h2>
        <p class="small text-muted">Policy pages (privacy, account-deletion), admin panel, and robots.txt remain accessible.</p>
        <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="maintenance">
            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="maintenance_mode" value="1" id="mm-en" <?= Settings::isMaintenanceMode() ? 'checked' : '' ?>><label class="form-check-label small" for="mm-en">Enable Maintenance Mode</label></div>
            <textarea class="form-control form-control-sm mb-2" name="maintenance_message" rows="2"><?= AdminPage::e(Settings::get('maintenance_message', '')) ?></textarea>
            <button class="btn btn-sm btn-dark">Save</button>
        </form>
    </div></div>
    <div class="col-md-6"><div class="mfa-card p-3 mb-3">
        <h2 class="h6 fw-semibold mb-2">Database Upgrade (Additive Migrations)</h2>
        <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="migrate"><button class="btn btn-sm btn-outline-primary">Run Pending Migrations</button></form>
    </div>
    <div class="mfa-card p-3 border-danger">
        <h2 class="h6 fw-semibold text-danger mb-2">Enable Reset Mode (30 minutes)</h2>
        <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="enable_reset">
            <input class="form-control form-control-sm mb-2" type="password" name="admin_password" placeholder="Re-enter admin password *" required>
            <button class="btn btn-sm btn-outline-danger" data-confirm="Temporarily enable destructive /install/reset.php for 30 min?">Enable Reset Mode</button>
        </form>
    </div></div>
</div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Maintenance & Upgrades';
$activeNav = 'maintenance';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
