<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <h1 class="h3 mf-serif mb-3">My Orders</h1>
            <div id="orders-root"><div class="mf-card p-4 text-muted">Loading orders...</div></div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const root = document.getElementById('orders-root');
    try {
        const res = await MFApi.get('api/user/orders.php');
        if (!res.items || !res.items.length) {
            root.innerHTML = '<div class="mf-card p-5 text-center text-muted">You have not placed any orders yet.<br><a href="' + MFApi.url('products.php') + '" class="btn btn-mf-primary mt-3">Start Shopping</a></div>';
            return;
        }
        root.innerHTML = '<div class="d-grid gap-3">' + res.items.map(o =>
            '<div class="mf-card p-3 p-md-4">'
            + '<div class="d-flex justify-content-between align-items-start flex-wrap gap-2">'
            + '<div><a class="h6 fw-bold text-decoration-none" style="color:var(--mf-forest)" href="' + MFApi.url('user/order.php?id=' + o.id) + '">' + MFApi.esc(o.order_number) + '</a>'
            + '<div class="small text-muted">' + MFApi.esc(new Date(o.created_at).toLocaleString('en-IN')) + ' &middot; ' + MFApi.esc(o.payment_plan.replace('_', ' ')) + ' (' + MFApi.esc(o.payment_method) + ')</div></div>'
            + '<div class="text-end"><div class="fw-bold">' + MFApi.formatInr(o.final_amount) + '</div>'
            + '<span class="badge bg-secondary-subtle text-dark me-1">' + MFApi.esc(o.order_status) + '</span>'
            + '<span class="badge bg-info-subtle text-dark">' + MFApi.esc(o.payment_status) + '</span></div></div>'
            + '<div class="mt-3 d-flex gap-2">'
            + '<a href="' + MFApi.url('user/order.php?id=' + o.id) + '" class="btn btn-sm btn-mf-outline">View Details</a>'
            + (o.invoice_number ? '<a target="_blank" href="' + MFApi.url('user/invoice.php?order_id=' + o.id) + '" class="btn btn-sm btn-outline-secondary">Invoice ' + MFApi.esc(o.invoice_number) + '</a>' : '')
            + '</div></div>'
        ).join('') + '</div>';
    } catch (e) { root.innerHTML = '<div class="alert alert-danger">' + MFApi.esc(e.message) + '</div>'; }
});
</script>
