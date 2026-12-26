<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;

AdminPage::boot(true);
$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') {
    $like = '%' . $q . '%';
    $rows = Database::fetchAll(
        'SELECT * FROM admin_audit_logs WHERE admin_name LIKE ? OR action LIKE ? OR resource_type LIKE ? OR resource_id LIKE ? ORDER BY id DESC LIMIT 150',
        [$like, $like, $like, $like]
    );
} else {
    $rows = Database::fetchAll('SELECT * FROM admin_audit_logs ORDER BY id DESC LIMIT 150');
}
ob_start();
?>
<div class="mfa-card p-3 mb-3">
    <form method="get" class="d-flex gap-2 align-items-center" style="max-width:420px">
        <input class="form-control form-control-sm" name="q" value="<?= AdminPage::e($q) ?>" placeholder="Search action, resource, or admin">
        <button class="btn btn-sm btn-dark">Filter</button>
        <?php if ($q !== ''): ?><a href="audit.php" class="btn btn-sm btn-link px-1">Clear</a><?php endif; ?>
    </form>
</div>
<div class="mfa-card p-3 table-responsive"><table class="table table-sm small mb-0">
    <thead><tr><th>Time</th><th>Admin</th><th>Action</th><th>Resource</th><th>IP</th><th>Changes</th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><?= AdminPage::e(Time::formatStore($r['created_at'])) ?></td><td><?= AdminPage::e($r['admin_name'] ?: 'System') ?></td><td><code><?= AdminPage::e($r['action']) ?></code></td><td><?= AdminPage::e($r['resource_type']) ?> #<?= AdminPage::e($r['resource_id']) ?></td><td><?= AdminPage::e($r['ip_address']) ?></td><td class="text-muted" style="max-width:280px;overflow-wrap:anywhere"><?= AdminPage::e($r['after_data'] ?: '—') ?></td></tr><?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="6" class="text-center text-muted py-4">No matching audit entries.</td></tr><?php endif; ?>
    </tbody></table></div>
<?php
$content = (string) ob_get_clean();
$admin = ManasFresh\Core\Auth::admin();
$flash = AdminPage::pullFlash();
$pageTitle = 'Audit Logs';
$activeNav = 'audit';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
