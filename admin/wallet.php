<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Wallet;

$admin = AdminPage::boot(true);
$revealedDetails = null;
$revealedId = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    $rid = (int) ($_POST['request_id'] ?? 0);
    try {
        if ($action === 'approve') {
            Wallet::adminApprove($rid, (int) $admin['id'], (string) $admin['name'], (string) ($_POST['payout_reference'] ?? ''), (string) ($_POST['admin_notes'] ?? ''));
            AdminPage::flash('success', "Request WR-{$rid} approved.");
            AdminPage::redirect('wallet.php');
        } elseif ($action === 'reject') {
            Wallet::adminReject($rid, (int) $admin['id'], (string) $admin['name'], (string) ($_POST['reason'] ?? ''));
            AdminPage::flash('warning', "Request WR-{$rid} rejected.");
            AdminPage::redirect('wallet.php');
        } elseif ($action === 'reveal') {
            $revealedDetails = Wallet::revealPayoutDetailsForAdmin($rid, (int) $admin['id'], (string) $admin['name']);
            $revealedId = $rid;
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
        AdminPage::redirect('wallet.php');
    }
}

$statusFilter = (string) ($_GET['status'] ?? '');
$params = [];
$where = '1=1';
if ($statusFilter !== '') {
    $where = 'wr.status = ?';
    $params[] = $statusFilter;
}
$requests = Database::fetchAll(
    "SELECT wr.*, u.name AS user_name, u.phone AS user_phone
     FROM wallet_requests wr INNER JOIN users u ON u.id = wr.user_id
     WHERE {$where} ORDER BY wr.id DESC LIMIT 100",
    $params
);
$mismatches = Wallet::reconciliationMismatches();

ob_start();
?>
<?php if ($revealedDetails !== null): ?>
    <div class="alert alert-info small">
        <strong>Decrypted Payout Details for WR-<?= $revealedId ?> (logged in audit):</strong>
        <code><?= AdminPage::e(json_encode($revealedDetails, JSON_UNESCAPED_SLASHES)) ?></code>
    </div>
<?php endif; ?>

<div class="mfa-card p-3 mb-4">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 class="h6 fw-semibold mb-0">Wallet Reconciliation Report</h2>
        <span class="badge bg-<?= $mismatches === [] ? 'success' : 'danger' ?>"><?= $mismatches === [] ? 'All balances match ledger' : count($mismatches) . ' mismatch(es)' ?></span>
    </div>
    <?php if ($mismatches !== []): ?>
        <table class="table table-sm small mb-0"><thead><tr><th>User</th><th>Stored</th><th>Ledger</th><th>Diff</th></tr></thead><tbody>
        <?php foreach ($mismatches as $m): ?><tr><td>#<?= $m['user_id'] ?> <?= AdminPage::e($m['name']) ?></td><td>₹<?= AdminPage::e($m['stored_balance']) ?></td><td>₹<?= AdminPage::e($m['ledger_balance']) ?></td><td class="text-danger">₹<?= AdminPage::e($m['difference']) ?></td></tr><?php endforeach; ?>
        </tbody></table>
    <?php endif; ?>
</div>

<div class="mfa-card p-3 table-responsive">
    <table class="table table-sm small align-middle mb-0">
        <thead><tr><th>Ref</th><th>User</th><th>Type</th><th>Amount</th><th>Status</th><th>Proof / Payout</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($requests as $r): ?>
            <tr>
                <td><strong>WR-<?= (int) $r['id'] ?></strong><div class="text-muted"><?= AdminPage::e(Time::formatStore((string) $r['created_at'], 'd M Y')) ?></div></td>
                <td><?= AdminPage::e($r['user_name'] ?: '—') ?><div class="text-muted"><?= AdminPage::e($r['user_phone'] ?: '') ?></div></td>
                <td class="text-capitalize"><?= AdminPage::e($r['request_type']) ?></td>
                <td><strong><?= AdminPage::e(Money::formatInr(Money::toPaise((string) $r['amount']))) ?></strong></td>
                <td><span class="badge bg-light text-dark border"><?= AdminPage::e($r['status']) ?></span><?php if ($r['receipt_number']): ?><div><a target="_blank" href="<?= AdminPage::e(Url::to('user/receipt.php?wallet_request_id=' . (int) $r['id'])) ?>"><?= AdminPage::e($r['receipt_number']) ?></a></div><?php endif; ?></td>
                <td>
                    <?php if ($r['payment_proof']): ?><a href="<?= AdminPage::e(Url::to('admin/proof.php?wallet_request_id=' . (int) $r['id'])) ?>">Download Proof</a><?php endif; ?>
                    <?php if ($r['request_type'] === 'withdrawal' && !empty($r['payout_details'])): ?>
                        <form method="post" class="d-inline"><?= Csrf::inputField() ?><input type="hidden" name="action" value="reveal"><input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary py-0">Reveal Details</button></form>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($r['status'] === 'pending'): ?>
                        <form method="post" class="d-flex gap-1 mb-1"><?= Csrf::inputField() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                            <?php if ($r['request_type'] === 'withdrawal'): ?><input class="form-control form-control-sm" name="payout_reference" placeholder="UTR *" required style="width:120px"><?php endif; ?>
                            <button class="btn btn-sm btn-success py-0">Approve</button></form>
                        <form method="post" class="d-flex gap-1"><?= Csrf::inputField() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>"><input class="form-control form-control-sm" name="reason" placeholder="Reason *" required style="width:120px"><button class="btn btn-sm btn-danger py-0">Reject</button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($requests === []): ?><tr><td colspan="7" class="text-center text-muted py-4">No wallet requests found.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Wallet Requests & Reconciliation';
$activeNav = 'wallet';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
