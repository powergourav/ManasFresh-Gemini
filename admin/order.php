<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Order;
use ManasFresh\Services\PartialAdvance;
use ManasFresh\Services\Payment;

$admin = AdminPage::boot(true);
$orderId = (int) ($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    $rv = (int) ($_POST['row_version'] ?? 0);
    try {
        if ($action === 'verify_payment') {
            Payment::adminVerifyRow($orderId, (int) $_POST['payment_id'], $rv, (int) $admin['id'], (string) $admin['name'], !empty($_POST['manual_override']), (string) ($_POST['reason'] ?? ''));
            AdminPage::flash('success', 'Payment verified.');
        } elseif ($action === 'reject_payment') {
            Payment::adminRejectRow($orderId, (int) $_POST['payment_id'], $rv, (int) $admin['id'], (string) $admin['name'], (string) ($_POST['reason'] ?? ''));
            AdminPage::flash('warning', 'Payment proof rejected.');
        } elseif ($action === 'processing') {
            Order::adminTransition($orderId, 'processing', $rv, (int) $admin['id'], (string) $admin['name']);
            AdminPage::flash('success', 'Order moved to processing.');
        } elseif ($action === 'ship') {
            $res = Order::adminTransition($orderId, 'shipped', $rv, (int) $admin['id'], (string) $admin['name'], [
                'courier_name' => (string) ($_POST['courier_name'] ?? ''),
                'tracking_number' => (string) ($_POST['tracking_number'] ?? ''),
            ]);
            $msg = 'Order dispatched. Invoice: ' . ($res['invoice_number'] ?? '');
            if (!empty($res['eway_warning'])) {
                $msg .= ' WARNING: Order exceeds e-way bill threshold — generate e-way bill on the GST portal before dispatch!';
            }
            AdminPage::flash(!empty($res['eway_warning']) ? 'warning' : 'success', $msg);
        } elseif ($action === 'deliver') {
            Order::adminTransition($orderId, 'delivered', $rv, (int) $admin['id'], (string) $admin['name']);
            AdminPage::flash('success', 'Order marked delivered.');
        } elseif ($action === 'cancel') {
            Order::cancelOrder($orderId, 'admin', (string) ($_POST['reason'] ?? ''), null, (int) $admin['id'], (string) $admin['name'], $rv);
            AdminPage::flash('warning', 'Order cancelled and refunded to wallet (if paid).');
        } elseif ($action === 'rto') {
            $cn = Order::adminReturnRto($orderId, $rv, (int) $admin['id'], (string) $admin['name'], !empty($_POST['restock']), Money::toPaise((string) ($_POST['deduction'] ?? '0')), (string) ($_POST['reason'] ?? ''));
            AdminPage::flash('warning', 'Order marked RTO.' . ($cn !== '' ? ' Credit Note: ' . $cn : ''));
        } elseif ($action === 'override_shipping') {
            Order::adminOverrideShipping($orderId, $rv, Money::toPaise((string) ($_POST['new_shipping'] ?? '0')), (string) ($_POST['reason'] ?? ''), (int) $admin['id'], (string) $admin['name']);
            AdminPage::flash('success', 'Shipping overridden and GST recalculated.');
        } elseif ($action === 'admin_note') {
            $note = trim((string) ($_POST['admin_notes'] ?? ''));
            Database::execute('UPDATE orders SET admin_notes = ? WHERE id = ?', [$note, $orderId]);
            AdminPage::flash('success', 'Admin note saved.');
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('order.php?id=' . $orderId);
}

$order = Database::fetchOne('SELECT * FROM orders WHERE id = ?', [$orderId]);
if ($order === null) {
    AdminPage::flash('error', 'Order not found.');
    AdminPage::redirect('orders.php');
}
$items = Database::fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC', [$orderId]);
$payments = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC', [$orderId]);
$logs = Database::fetchAll('SELECT * FROM order_status_logs WHERE order_id = ? ORDER BY id DESC', [$orderId]);
$addr = json_decode((string) $order['shipping_address'], true) ?: [];
$rv = (int) $order['row_version'];
$rtoCapPaise = PartialAdvance::rtoDeductionCapPaise((string) $order['payment_plan'], Settings::get('partial_advance_rto_deduction', 'shipping_cost'), Money::toPaise((string) $order['amount_paid']), Money::toPaise((string) $order['shipping_cost']));

ob_start();
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div><h2 class="h4 mb-0"><?= AdminPage::e($order['order_number']) ?></h2><span class="badge bg-primary me-1"><?= AdminPage::e($order['order_status']) ?></span><span class="badge bg-info text-dark"><?= AdminPage::e($order['payment_status']) ?></span> <span class="small text-muted">v<?= $rv ?></span></div>
    <div class="d-flex gap-2">
        <a target="_blank" class="btn btn-sm btn-outline-secondary" href="<?= AdminPage::e(Url::to('user/invoice.php?order_id=' . $orderId)) ?>"><?= $order['invoice_number'] ? 'Print Invoice (' . AdminPage::e($order['invoice_number']) . ')' : 'Packing Slip' ?></a>
        <?php if (!empty($order['credit_note_number'])): ?><a target="_blank" class="btn btn-sm btn-outline-warning" href="<?= AdminPage::e(Url::to('user/credit-note.php?order_id=' . $orderId)) ?>">Credit Note</a><?php endif; ?>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="mfa-card p-3 mb-3">
            <h3 class="h6 fw-semibold mb-3">Payments Panel</h3>
            <?php foreach ($payments as $p): ?>
                <div class="border rounded p-2 mb-2 small">
                    <div class="d-flex justify-content-between"><strong><?= AdminPage::e(ucfirst($p['purpose'])) ?> &middot; <?= AdminPage::e($p['method'] ?: 'unselected') ?></strong><strong><?= AdminPage::e(Money::formatInr(Money::toPaise((string) $p['amount']))) ?></strong></div>
                    <div class="text-muted mb-2">Status: <strong><?= AdminPage::e($p['status']) ?></strong> <?= $p['bank_reference'] ? ' &middot; Ref: ' . AdminPage::e($p['bank_reference']) : '' ?>
                        <?php if ($p['proof_file']): ?> &middot; <a href="<?= AdminPage::e(Url::to('admin/proof.php?payment_id=' . (int) $p['id'])) ?>">Download Proof</a><?php endif; ?>
                        <?php if ($p['receipt_number']): ?> &middot; <a target="_blank" href="<?= AdminPage::e(Url::to('user/receipt.php?payment_id=' . (int) $p['id'])) ?>">Receipt <?= AdminPage::e($p['receipt_number']) ?></a><?php endif; ?>
                    </div>
                    <?php if (!in_array($p['status'], ['verified', 'cancelled'], true) && !in_array($order['order_status'], ['cancelled','returned'], true)): ?>
                        <div class="d-flex flex-wrap gap-2">
                            <form method="post" class="d-flex gap-1"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="verify_payment"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>"><input class="form-control form-control-sm" name="reason" placeholder="Reason if override"><label class="small d-flex align-items-center gap-1"><input type="checkbox" name="manual_override" value="1">Override</label><button class="btn btn-sm btn-success">Verify</button></form>
                            <?php if ($p['status'] === 'proof_uploaded'): ?>
                                <form method="post" class="d-flex gap-1"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="reject_payment"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>"><input class="form-control form-control-sm" name="reason" placeholder="Reject reason *" required><button class="btn btn-sm btn-danger">Reject</button></form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="mfa-card p-3 mb-3">
            <h3 class="h6 fw-semibold mb-2">Items &amp; Totals</h3>
            <table class="table table-sm small"><thead><tr><th>Item</th><th class="text-center">Qty</th><th class="text-end">Price</th><th class="text-end">Tax</th><th class="text-end">Total</th></tr></thead><tbody>
                <?php foreach ($items as $it): ?>
                    <tr><td><?= AdminPage::e($it['product_name']) ?> (<?= AdminPage::e($it['product_sku']) ?>)</td><td class="text-center"><?= (int) $it['quantity'] ?></td><td class="text-end"><?= AdminPage::e($it['unit_price']) ?></td><td class="text-end"><?= AdminPage::e($it['tax_amount']) ?></td><td class="text-end"><?= AdminPage::e($it['total']) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table>
            <div class="small text-end">Subtotal: ₹<?= AdminPage::e($order['subtotal']) ?> | Shipping: ₹<?= AdminPage::e($order['shipping_cost']) ?> | Tax: ₹<?= AdminPage::e($order['tax_amount']) ?> | <strong>Total: ₹<?= AdminPage::e($order['final_amount']) ?></strong> | Paid: ₹<?= AdminPage::e($order['amount_paid']) ?></div>
        </div>

        <div class="mfa-card p-3">
            <h3 class="h6 fw-semibold mb-2">Status &amp; Audit History</h3>
            <ul class="list-unstyled small mb-0">
                <?php foreach ($logs as $lg): ?>
                    <li class="border-bottom py-1"><strong><?= AdminPage::e($lg['status_type']) ?>:</strong> <?= AdminPage::e($lg['old_status'] ?: '—') ?> &rarr; <?= AdminPage::e($lg['new_status']) ?> <span class="text-muted">(<?= AdminPage::e($lg['actor']) ?> <?= AdminPage::e($lg['admin_name'] ?: '') ?> &middot; <?= AdminPage::e(Time::formatStore($lg['created_at'])) ?>)</span> <?= $lg['reason'] ? '<div class="text-muted">' . AdminPage::e($lg['reason']) . '</div>' : '' ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="mfa-card p-3 mb-3 small">
            <h3 class="h6 fw-semibold">Actions</h3>
            <?php if ($order['order_status'] === 'confirmed'): ?>
                <form method="post" class="mb-2"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="processing"><button class="btn btn-sm btn-primary w-100">Move to Processing</button></form>
            <?php endif; ?>
            <?php if ($order['order_status'] === 'processing'): ?>
                <form method="post" class="mb-3 border rounded p-2"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="ship">
                    <input class="form-control form-control-sm mb-1" name="courier_name" placeholder="Courier Name *" required>
                    <input class="form-control form-control-sm mb-2" name="tracking_number" placeholder="Tracking Number *" required>
                    <button class="btn btn-sm btn-success w-100">Ship &amp; Generate Invoice</button>
                </form>
            <?php endif; ?>
            <?php if ($order['order_status'] === 'shipped'): ?>
                <form method="post" class="mb-3"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="deliver"><button class="btn btn-sm btn-success w-100" data-confirm="Mark delivered and auto-verify COD cash?">Mark Delivered</button></form>
                <form method="post" class="border border-warning rounded p-2"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="rto">
                    <div class="fw-semibold mb-1">Mark Returned (RTO)</div>
                    <div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="restock" value="1" id="rto-rs" checked><label class="form-check-label" for="rto-rs">Restock items</label></div>
                    <input class="form-control form-control-sm mb-1" type="number" step="0.01" min="0" max="<?= AdminPage::e(Money::toDecimal($rtoCapPaise)) ?>" name="deduction" value="0.00" placeholder="Deduction (max <?= AdminPage::e(Money::toDecimal($rtoCapPaise)) ?>)">
                    <div class="text-muted mb-1">Max deduction: ₹<?= AdminPage::e(Money::toDecimal($rtoCapPaise)) ?></div>
                    <input class="form-control form-control-sm mb-2" name="reason" placeholder="RTO reason *" required>
                    <button class="btn btn-sm btn-warning w-100">Process RTO &amp; Credit Note</button>
                </form>
            <?php endif; ?>
            <?php if (in_array($order['order_status'], ['pending','confirmed','processing'], true)): ?>
                <form method="post" class="mt-3 border-top pt-2"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="cancel">
                    <input class="form-control form-control-sm mb-1" name="reason" placeholder="Cancel reason *" required>
                    <button class="btn btn-sm btn-outline-danger w-100" data-confirm="Cancel this order and refund paid amount to wallet?">Cancel Order</button>
                </form>
                <?php if (Money::toPaise((string) $order['amount_paid']) === 0): ?>
                    <form method="post" class="mt-3 border-top pt-2"><?= Csrf::inputField() ?><input type="hidden" name="row_version" value="<?= $rv ?>"><input type="hidden" name="action" value="override_shipping">
                        <div class="fw-semibold mb-1">Override Shipping</div>
                        <input class="form-control form-control-sm mb-1" type="number" step="0.01" min="0" name="new_shipping" value="<?= AdminPage::e($order['shipping_cost']) ?>" required>
                        <input class="form-control form-control-sm mb-1" name="reason" placeholder="Reason (min 5 chars) *" required>
                        <button class="btn btn-sm btn-outline-dark w-100">Update Shipping</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="mfa-card p-3 mb-3 small">
            <h3 class="h6 fw-semibold">Shipping Address</h3>
            <strong><?= AdminPage::e($addr['name'] ?? '') ?></strong> (<?= AdminPage::e($addr['phone'] ?? '') ?>)<br>
            <?= AdminPage::e($addr['address_line1'] ?? '') ?> <?= AdminPage::e($addr['address_line2'] ?? '') ?><br>
            <?= AdminPage::e($addr['city'] ?? '') ?>, <?= AdminPage::e($addr['state'] ?? '') ?> - <?= AdminPage::e($addr['pincode'] ?? '') ?>
            <?php if (!empty($order['buyer_gstin'])): ?><br>Buyer GSTIN: <code><?= AdminPage::e($order['buyer_gstin']) ?></code><?php endif; ?>
        </div>

        <div class="mfa-card p-3 small">
            <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="admin_note"><label class="fw-semibold mb-1">Internal Note</label><textarea class="form-control form-control-sm mb-2" name="admin_notes" rows="2"><?= AdminPage::e($order['admin_notes'] ?? '') ?></textarea><button class="btn btn-sm btn-dark w-100">Save Note</button></form>
        </div>
    </div>
</div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Order ' . $order['order_number'];
$activeNav = 'orders';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
