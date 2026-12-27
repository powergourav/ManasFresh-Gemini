<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;

AdminPage::boot(true);

$where = ['1=1'];
$params = [];
$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = '(o.order_number LIKE ? OR o.invoice_number LIKE ? OR u.phone LIKE ? OR u.name LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
if (!empty($_GET['order_status'])) {
    $where[] = 'o.order_status = ?';
    $params[] = (string) $_GET['order_status'];
}
if (!empty($_GET['payment_status'])) {
    $where[] = 'o.payment_status = ?';
    $params[] = (string) $_GET['payment_status'];
}
if (!empty($_GET['plan'])) {
    $where[] = 'o.payment_plan = ?';
    $params[] = (string) $_GET['plan'];
}
if (!empty($_GET['method'])) {
    $where[] = 'o.payment_method = ?';
    $params[] = (string) $_GET['method'];
}
if (!empty($_GET['proof_status'])) {
    $where[] = 'EXISTS (SELECT 1 FROM order_payments op WHERE op.order_id = o.id AND op.status = ?)';
    $params[] = (string) $_GET['proof_status'];
}
if (!empty($_GET['overdue'])) {
    $where[] = "o.payment_plan = 'partial_advance' AND o.balance_mode = 'online' AND o.order_status IN ('confirmed','processing') AND o.balance_due_by IS NOT NULL AND o.balance_due_by < ? AND EXISTS (SELECT 1 FROM order_payments op WHERE op.order_id = o.id AND op.purpose = 'balance' AND op.status IN ('awaiting_payment','rejected'))";
    $params[] = Time::nowUtcSql();
}

$wSql = implode(' AND ', $where);
$orders = Database::fetchAll(
    "SELECT o.*, u.name AS customer_name, u.phone AS customer_phone
     FROM orders o LEFT JOIN users u ON u.id = o.user_id
     WHERE {$wSql} ORDER BY o.id DESC LIMIT 100",
    $params
);

ob_start();
?>
<div class="d-flex justify-content-end mb-3">
    <a href="<?= AdminPage::e(Url::to('admin/manual-order.php')) ?>" class="btn btn-sm btn-success">
        <i class="bi bi-whatsapp me-1"></i>+ WhatsApp / Manual Order
    </a>
</div>
<form class="mfa-card p-3 mb-3 row g-2 align-items-end" method="get">
    <div class="col-md-3"><label class="form-label small mb-1">Search</label><input class="form-control form-control-sm" name="q" value="<?= AdminPage::e($q) ?>" placeholder="Order no, invoice, phone"></div>
    <div class="col-md-2"><label class="form-label small mb-1">Order Status</label><select class="form-select form-select-sm" name="order_status"><option value="">All</option><?php foreach (['pending','confirmed','processing','shipped','delivered','returned','cancelled'] as $st): ?><option value="<?= $st ?>" <?= ($_GET['order_status'] ?? '') === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small mb-1">Payment Status</label><select class="form-select form-select-sm" name="payment_status"><option value="">All</option><?php foreach (['pending','proof_uploaded','partially_paid','paid','failed','refunded','partially_refunded','retained','void'] as $st): ?><option value="<?= $st ?>" <?= ($_GET['payment_status'] ?? '') === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
    <div class="col-md-1"><label class="form-label small mb-1">Plan</label><select class="form-select form-select-sm" name="plan"><option value="">All</option><option value="full" <?= ($_GET['plan'] ?? '') === 'full' ? 'selected' : '' ?>>Full</option><option value="partial_advance" <?= ($_GET['plan'] ?? '') === 'partial_advance' ? 'selected' : '' ?>>Partial</option></select></div>
    <div class="col-md-1"><label class="form-label small mb-1">Method</label><select class="form-select form-select-sm" name="method"><option value="">All</option><?php foreach (['wallet','upi','bank_transfer','cod'] as $m): ?><option value="<?= $m ?>" <?= ($_GET['method'] ?? '') === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small mb-1">Row Status</label><select class="form-select form-select-sm" name="proof_status"><option value="">Any</option><option value="proof_uploaded" <?= ($_GET['proof_status'] ?? '') === 'proof_uploaded' ? 'selected' : '' ?>>Proof to verify</option><option value="rejected" <?= ($_GET['proof_status'] ?? '') === 'rejected' ? 'selected' : '' ?>>Proof rejected</option></select></div>
    <div class="col-md-1"><button class="btn btn-sm btn-dark w-100">Filter</button></div>
    <div class="col-12"><div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="overdue" value="1" id="f-overdue" <?= !empty($_GET['overdue']) ? 'checked' : '' ?>><label class="form-check-label small" for="f-overdue">Balance overdue only</label></div></div>
</form>

<div class="mfa-card p-3 table-responsive">
    <table class="table table-sm align-middle small mb-0">
        <thead><tr><th>Order</th><th>Customer</th><th>Plan / Method</th><th>Status</th><th>Payment</th><th class="text-end">Total / Paid</th><th>Invoice</th><th>Date</th></tr></thead>
        <tbody>
        <?php foreach ($orders as $o): ?>
            <tr>
                <td><a href="<?= AdminPage::e(Url::to('admin/order.php?id=' . (int) $o['id'])) ?>" class="fw-semibold"><?= AdminPage::e($o['order_number']) ?></a></td>
                <td><?= AdminPage::e($o['customer_name'] ?: '—') ?><div class="text-muted"><?= AdminPage::e($o['customer_phone'] ?: '') ?></div></td>
                <td><?= AdminPage::e($o['payment_plan']) ?><div class="text-muted"><?= AdminPage::e($o['payment_method']) ?><?= $o['balance_mode'] ? ' / ' . AdminPage::e($o['balance_mode']) : '' ?></div></td>
                <td><span class="badge bg-light text-dark border"><?= AdminPage::e($o['order_status']) ?></span></td>
                <td><span class="badge bg-info-subtle text-dark"><?= AdminPage::e($o['payment_status']) ?></span></td>
                <td class="text-end"><strong><?= AdminPage::e(Money::formatInr(Money::toPaise((string) $o['final_amount']))) ?></strong><div class="text-muted">Paid: <?= AdminPage::e($o['amount_paid']) ?></div></td>
                <td><?= AdminPage::e($o['invoice_number'] ?: '—') ?></td>
                <td><?= AdminPage::e(Time::formatStore((string) $o['created_at'], 'd M Y')) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($orders === []): ?><tr><td colspan="8" class="text-center text-muted py-4">No orders match filters.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php
$content = (string) ob_get_clean();
$admin = ManasFresh\Core\Auth::admin();
$flash = AdminPage::pullFlash();
$pageTitle = 'Orders';
$activeNav = 'orders';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
