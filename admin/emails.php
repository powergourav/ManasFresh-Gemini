<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Email;

AdminPage::boot(true);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'retry') {
    Csrf::assertValidFromForm();
    Email::retry((int) $_POST['email_id']);
    AdminPage::flash('success', 'Email re-queued for delivery.');
    AdminPage::redirect('emails.php');
}
$statusFilter = (string) ($_GET['status'] ?? '');
$allowedStatuses = ['pending', 'sent', 'failed', 'skipped'];
if (in_array($statusFilter, $allowedStatuses, true)) {
    $rows = Database::fetchAll('SELECT id, to_email, subject, template, status, attempts, last_error, created_at, sent_at FROM email_outbox WHERE status = ? ORDER BY id DESC LIMIT 100', [$statusFilter]);
} else {
    $statusFilter = '';
    $rows = Database::fetchAll('SELECT id, to_email, subject, template, status, attempts, last_error, created_at, sent_at FROM email_outbox ORDER BY id DESC LIMIT 100');
}
ob_start();
?>
<div class="mfa-card p-3 mb-3">
    <form method="get" class="d-flex gap-2 align-items-center" style="max-width:320px">
        <select class="form-select form-select-sm" name="status">
            <option value="">All statuses</option>
            <?php foreach ($allowedStatuses as $st): ?><option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-dark">Filter</button>
    </form>
</div>
<div class="mfa-card p-3 table-responsive"><table class="table table-sm small mb-0">
    <thead><tr><th>To</th><th>Subject</th><th>Status</th><th>Attempts</th><th>Date</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><?= AdminPage::e($r['to_email']) ?></td><td><?= AdminPage::e($r['subject']) ?><?= $r['last_error'] ? '<div class="text-danger">' . AdminPage::e($r['last_error']) . '</div>' : '' ?></td><td><span class="badge bg-light text-dark border"><?= AdminPage::e($r['status']) ?></span></td><td><?= (int) $r['attempts'] ?></td><td><?= AdminPage::e(Time::formatStore($r['created_at'])) ?></td><td><?php if ($r['status'] === 'failed'): ?><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="email_id" value="<?= (int) $r['id'] ?>"><button class="btn btn-sm btn-outline-primary py-0">Retry</button></form><?php endif; ?></td></tr><?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="6" class="text-center text-muted py-4">Outbox is empty.</td></tr><?php endif; ?>
    </tbody></table></div>
<?php
$content = (string) ob_get_clean();
$admin = ManasFresh\Core\Auth::admin();
$flash = AdminPage::pullFlash();
$pageTitle = 'Email Outbox';
$activeNav = 'emails';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
