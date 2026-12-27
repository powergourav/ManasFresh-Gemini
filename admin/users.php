<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Validator;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Audit;
use ManasFresh\Services\User;
use ManasFresh\Services\Wallet;

$admin = AdminPage::boot(true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    $uid = (int) ($_POST['user_id'] ?? 0);
    try {
        if ($action === 'status') {
            $st = (string) ($_POST['status'] ?? 'active');
            if (!in_array($st, ['active','inactive','blocked'], true)) throw new RuntimeException('Invalid status.');
            Database::execute('UPDATE users SET status = ?, session_version = session_version + 1 WHERE id = ? AND is_admin = 0', [$st, $uid]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'user.status_changed', 'user', (string) $uid, null, ['status' => $st]);
            AdminPage::flash('success', 'User status updated and sessions revoked.');
        } elseif ($action === 'change_phone') {
            $phone = Phone::normalize((string) ($_POST['new_phone'] ?? ''));
            $reason = Validator::cleanText((string) ($_POST['reason'] ?? ''), 500);
            if ($phone === null) throw new RuntimeException('Invalid +91 mobile number.');
            if (mb_strlen($reason) < 5) throw new RuntimeException('Reason (min 5 chars) required.');
            $exists = Database::fetchValue('SELECT id FROM users WHERE phone = ? AND id != ? LIMIT 1', [$phone, $uid]);
            if ($exists !== null) throw new RuntimeException('This phone number is already used by another account.');
            $old = Database::fetchValue('SELECT phone FROM users WHERE id = ?', [$uid]);
            Database::execute('UPDATE users SET phone = ?, session_version = session_version + 1 WHERE id = ? AND is_admin = 0', [$phone, $uid]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'user.phone_changed', 'user', (string) $uid, ['phone' => $old], ['phone' => $phone, 'reason' => $reason]);
            AdminPage::flash('success', 'Phone updated and user sessions revoked.');
        } elseif ($action === 'wallet_adjust') {
            $type = (string) ($_POST['type'] ?? 'credit');
            $paise = Money::toPaise((string) ($_POST['amount'] ?? '0'));
            $reason = Validator::cleanText((string) ($_POST['reason'] ?? ''), 500);
            if (mb_strlen($reason) < 5) throw new RuntimeException('Reason (min 5 chars) required.');
            Database::transaction(static function () use ($uid, $paise, $type, $reason, $admin): void {
                Wallet::applyTransaction($uid, 'manual_adj:' . bin2hex(random_bytes(8)), $paise, $type, 'Admin adjustment: ' . $reason, 'manual_adjustment', null, null, null, (int) $admin['id']);
            });
            Audit::log((int) $admin['id'], (string) $admin['name'], 'user.wallet_adjusted', 'user', (string) $uid, null, ['type' => $type, 'amount' => Money::toDecimal($paise), 'reason' => $reason]);
            AdminPage::flash('success', 'Wallet adjusted.');
        } elseif ($action === 'anonymize') {
            User::anonymizeAccount($uid, null, true, (int) $admin['id'], (string) $admin['name']);
            AdminPage::flash('warning', 'User account anonymized.');
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('users.php');
}

$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') {
    $like = '%' . $q . '%';
    $users = Database::fetchAll(
        'SELECT id, name, email, phone, is_admin, wallet_balance, status, anonymized_at, created_at
         FROM users WHERE name LIKE ? OR email LIKE ? OR phone LIKE ? ORDER BY id DESC LIMIT 100',
        [$like, $like, $like]
    );
} else {
    $users = Database::fetchAll('SELECT id, name, email, phone, is_admin, wallet_balance, status, anonymized_at, created_at FROM users ORDER BY id DESC LIMIT 100');
}
ob_start();
?>
<div class="mfa-card p-3 mb-3">
    <form method="get" class="d-flex gap-2 align-items-center" style="max-width:420px">
        <input class="form-control form-control-sm" name="q" value="<?= AdminPage::e($q) ?>" placeholder="Search name, email, or phone">
        <button class="btn btn-sm btn-dark">Search</button>
        <?php if ($q !== ''): ?><a href="users.php" class="btn btn-sm btn-link px-1">Clear</a><?php endif; ?>
    </form>
</div>
<div class="mfa-card p-3 table-responsive"><table class="table table-sm small align-middle mb-0">
    <thead><tr><th>User</th><th>Phone</th><th>Wallet</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($users as $u): ?>
        <tr>
            <td><strong><?= AdminPage::e($u['name'] ?: '—') ?></strong> <?= $u['is_admin'] ? '<span class="badge bg-dark">ADMIN</span>' : '' ?><div class="text-muted"><?= AdminPage::e($u['email'] ?: '') ?></div></td>
            <td><?= AdminPage::e($u['phone'] ?: 'Deleted') ?></td>
            <td>₹<?= AdminPage::e($u['wallet_balance']) ?></td>
            <td><span class="badge bg-light text-dark border"><?= AdminPage::e($u['status']) ?></span></td>
            <td>
                <?php if (!$u['is_admin'] && !$u['anonymized_at']): ?>
                    <div class="d-flex flex-wrap gap-1 align-items-center">
                        <?php if ($u['status'] === 'active'): ?><a href="manual-order.php?user_id=<?= (int) $u['id'] ?>" class="btn btn-sm btn-outline-success py-0" title="Create WhatsApp / Manual Order"><i class="bi bi-whatsapp me-1"></i>+ Order</a><?php endif; ?>
                        <form method="post" class="d-flex gap-1"><?= Csrf::inputField() ?><input type="hidden" name="action" value="status"><input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>"><select name="status" class="form-select form-select-sm py-0" style="width:92px"><?php foreach (['active','inactive','blocked'] as $st): ?><option value="<?= $st ?>" <?= $u['status'] === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-dark py-0">Set</button></form>
                        <form method="post" class="d-flex gap-1"><?= Csrf::inputField() ?><input type="hidden" name="action" value="change_phone"><input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>"><input name="new_phone" class="form-control form-control-sm py-0" style="width:112px" placeholder="+91 new phone" required><input name="reason" class="form-control form-control-sm py-0" style="width:105px" placeholder="Reason *" required><button class="btn btn-sm btn-outline-secondary py-0">Phone</button></form>
                        <form method="post" class="d-flex gap-1"><?= Csrf::inputField() ?><input type="hidden" name="action" value="wallet_adjust"><input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>"><select name="type" class="form-select form-select-sm py-0" style="width:52px"><option value="credit">+</option><option value="debit">-</option></select><input name="amount" class="form-control form-control-sm py-0" style="width:66px" placeholder="₹" required><input name="reason" class="form-control form-control-sm py-0" style="width:95px" placeholder="Reason *" required><button class="btn btn-sm btn-outline-primary py-0">Adj</button></form>
                        <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="anonymize"><input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>"><button class="btn btn-sm btn-outline-danger py-0" data-confirm="Anonymize this customer?">Anonymize</button></form>
                    </div>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Users';
$activeNav = 'users';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
