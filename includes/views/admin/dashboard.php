<?php
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
?>
<div class="row g-3 mb-4">
    <div class="col-md-4"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php')) ?>"><div class="lbl">Sales Today</div><div class="val"><?= AdminPage::e(Money::formatInr(Money::toPaise($metrics['today']['total']))) ?></div><div class="small text-muted"><?= $metrics['today']['count'] ?> orders</div></a></div>
    <div class="col-md-4"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php')) ?>"><div class="lbl">Sales This Week</div><div class="val"><?= AdminPage::e(Money::formatInr(Money::toPaise($metrics['week']['total']))) ?></div><div class="small text-muted"><?= $metrics['week']['count'] ?> orders</div></a></div>
    <div class="col-md-4"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php')) ?>"><div class="lbl">Sales This Month</div><div class="val"><?= AdminPage::e(Money::formatInr(Money::toPaise($metrics['month']['total']))) ?></div><div class="small text-muted"><?= $metrics['month']['count'] ?> orders</div></a></div>

    <div class="col-md-3"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php?proof_status=proof_uploaded')) ?>"><div class="lbl">Proofs to Verify</div><div class="val text-warning"><?= (int) $metrics['proofs_pending'] ?></div></a></div>
    <div class="col-md-3"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php?overdue=1')) ?>"><div class="lbl">Balance Overdue</div><div class="val text-danger"><?= (int) $metrics['balance_overdue'] ?></div></a></div>
    <div class="col-md-3"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php?plan=partial_advance')) ?>"><div class="lbl">Advance (Today / Mo.)</div><div class="val fs-5"><?= AdminPage::e(Money::formatInr(Money::toPaise($metrics['adv_today']), '₹', false)) ?> / <?= AdminPage::e(Money::formatInr(Money::toPaise($metrics['adv_month']), '₹', false)) ?></div></a></div>
    <div class="col-md-3"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php')) ?>"><div class="lbl">COD Receivable</div><div class="val fs-5"><?= AdminPage::e(Money::formatInr(Money::toPaise($metrics['cod_receivable']))) ?></div></a></div>

    <div class="col-md-4"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/wallet.php?status=pending')) ?>"><div class="lbl">Pending Wallet Requests</div><div class="val"><?= (int) $metrics['wallet_pending'] ?></div></a></div>
    <div class="col-md-4"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/products.php?low_stock=1')) ?>"><div class="lbl">Low Stock Products</div><div class="val text-danger"><?= (int) $metrics['low_stock'] ?></div></a></div>
    <div class="col-md-4"><a class="mfa-metric" href="<?= AdminPage::e(Url::to('admin/orders.php?proof_status=rejected')) ?>"><div class="lbl">Proofs Rejected</div><div class="val"><?= (int) $metrics['proofs_rejected'] ?></div></a></div>
</div>

<div class="mfa-card p-3">
    <h2 class="h6 fw-semibold mb-3">Recent Orders</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead><tr><th>Order</th><th>Phone</th><th>Plan</th><th>Order Status</th><th>Payment</th><th class="text-end">Total</th><th>Date</th></tr></thead>
            <tbody>
            <?php foreach ($recentOrders as $ro): ?>
                <tr>
                    <td><a href="<?= AdminPage::e(Url::to('admin/order.php?id=' . (int) $ro['id'])) ?>" class="fw-semibold"><?= AdminPage::e($ro['order_number']) ?></a></td>
                    <td><?= AdminPage::e($ro['phone'] ?: 'Deleted') ?></td>
                    <td><?= AdminPage::e($ro['payment_plan']) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= AdminPage::e($ro['order_status']) ?></span></td>
                    <td><span class="badge bg-info-subtle text-dark"><?= AdminPage::e($ro['payment_status']) ?></span></td>
                    <td class="text-end fw-semibold"><?= AdminPage::e(Money::formatInr(Money::toPaise((string) $ro['final_amount']))) ?></td>
                    <td><?= AdminPage::e(Time::formatStore((string) $ro['created_at'], 'd M, h:i A')) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($recentOrders === []): ?><tr><td colspan="7" class="text-center text-muted py-3">No orders yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
