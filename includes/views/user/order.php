<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <div id="order-root"><div class="mf-card p-4 text-muted">Loading order details...</div></div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const orderId = <?= (int) $orderId ?>;
    const root = document.getElementById('order-root');

    async function load() {
        try {
            const o = await MFApi.get('api/user/order.php?id=' + orderId);
            const rejectedRow = (o.payments || []).find(p => p.status === 'rejected');
            const onlineBalRow = (o.payment_plan === 'partial_advance' && o.balance_mode === 'online')
                ? (o.payments || []).find(p => p.purpose === 'balance' && ['awaiting_payment', 'rejected'].includes(p.status))
                : null;

            let html = '';
            if (rejectedRow) {
                html += '<div class="alert alert-danger d-flex justify-content-between align-items-center flex-wrap gap-2">'
                    + '<div><strong>Payment Proof Rejected (' + MFApi.esc(rejectedRow.purpose) + '):</strong> ' + MFApi.esc(rejectedRow.reject_reason || 'Please upload a clearer proof.') + '</div>'
                    + '<a class="btn btn-sm btn-danger" href="' + MFApi.url('user/pay.php?order_id=' + o.id + '&purpose=' + rejectedRow.purpose) + '">Re-upload Proof</a></div>';
            }

            html += '<div class="mf-card p-4 mb-4">'
                + '<div class="d-flex justify-content-between flex-wrap gap-2 mb-3">'
                + '<div><h1 class="h4 mf-serif mb-1">Order ' + MFApi.esc(o.order_number) + '</h1>'
                + '<div class="small text-muted">Placed ' + MFApi.esc(new Date(o.created_at).toLocaleString('en-IN')) + ' &middot; Plan: ' + MFApi.esc(o.payment_plan) + '</div></div>'
                + '<div class="text-end"><span class="badge bg-primary me-1">' + MFApi.esc(o.order_status) + '</span>'
                + '<span class="badge bg-info text-dark">' + MFApi.esc(o.payment_status) + '</span>'
                + '<div class="h5 fw-bold mt-1 mb-0">' + MFApi.formatInr(o.final_amount) + '</div></div></div>';

            if (o.courier_name || o.tracking_number) {
                html += '<div class="alert alert-light border small mb-3"><strong>Tracking:</strong> ' + MFApi.esc(o.courier_name) + ' &middot; <code>' + MFApi.esc(o.tracking_number) + '</code></div>';
            }

            const waDigits = window.MF_CONFIG && window.MF_CONFIG.whatsappDigits;
            const waOrderSupport = waDigits
                ? 'https://wa.me/' + encodeURIComponent(waDigits) + '?text=' + encodeURIComponent('Namaste ' + ((window.MF_CONFIG && window.MF_CONFIG.siteName) || 'ManasFresh') + '! I have a question about my Order ' + o.order_number + ' (Total: ' + MFApi.formatInr(o.final_amount) + '). Please share the latest update.')
                : '';

            html += '<div class="d-flex flex-wrap gap-2 mb-3">'
                + (o.invoice_url ? '<a target="_blank" class="btn btn-sm btn-mf-outline" href="' + MFApi.esc(o.invoice_url) + '"><i class="bi bi-file-earmark-text me-1"></i>Print Invoice (' + MFApi.esc(o.invoice_number) + ')</a>' : '')
                + (o.credit_note_url ? '<a target="_blank" class="btn btn-sm btn-outline-warning" href="' + MFApi.esc(o.credit_note_url) + '"><i class="bi bi-receipt me-1"></i>Credit Note (' + MFApi.esc(o.credit_note_number) + ')</a>' : '')
                + (waOrderSupport ? '<a target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-mf-whatsapp" href="' + MFApi.esc(waOrderSupport) + '"><i class="bi bi-whatsapp me-1"></i>WhatsApp Order Support</a>' : '')
                + (o.can_cancel ? '<button type="button" id="cancel-ord-btn" class="btn btn-sm btn-outline-danger">Cancel Order</button>' : '')
                + '</div>';

            html += '<h2 class="h6 fw-semibold mt-3">Payment Timeline</h2><div class="table-responsive"><table class="table table-sm small align-middle"><thead><tr><th>Purpose</th><th>Method</th><th>Amount</th><th>Status</th><th>Action / Docs</th></tr></thead><tbody>';
            (o.payments || []).forEach(p => {
                let act = '';
                if (p.receipt_url) act += '<a target="_blank" class="btn btn-xs btn-sm btn-outline-success me-1" href="' + MFApi.esc(p.receipt_url) + '">Receipt ' + MFApi.esc(p.receipt_number) + '</a>';
                if (p.proof_url) act += '<a class="btn btn-sm btn-outline-secondary me-1" href="' + MFApi.esc(p.proof_url) + '">Proof</a>';
                if (['awaiting_payment', 'rejected'].includes(p.status) && ['upi', 'bank_transfer'].includes(p.method) && !['cancelled', 'returned'].includes(o.order_status)) {
                    act += '<a class="btn btn-sm btn-mf-primary" href="' + MFApi.url('user/pay.php?order_id=' + o.id + '&purpose=' + p.purpose) + '">Pay / Upload Proof</a>';
                }
                html += '<tr><td class="text-capitalize">' + MFApi.esc(p.purpose) + '</td>'
                    + '<td>' + MFApi.esc(p.method || 'Choose method') + '</td>'
                    + '<td><strong>' + MFApi.formatInr(p.amount) + '</strong></td>'
                    + '<td><span class="badge bg-light text-dark border">' + MFApi.esc(p.status) + '</span>'
                    + (p.reject_reason ? '<div class="text-danger">' + MFApi.esc(p.reject_reason) + '</div>' : '') + '</td>'
                    + '<td>' + act + '</td></tr>';
            });
            html += '</tbody></table></div>';

            if (onlineBalRow && !['cancelled', 'returned'].includes(o.order_status)) {
                html += '<div class="border rounded-3 p-3 bg-light mt-3">'
                    + '<h3 class="h6 fw-semibold mb-2">Pay Remaining Balance: ' + MFApi.formatInr(onlineBalRow.amount) + '</h3>'
                    + '<div class="d-flex flex-wrap gap-2">'
                    + '<button class="btn btn-sm btn-mf-primary" data-bal-method="wallet">Pay via Wallet</button>'
                    + '<button class="btn btn-sm btn-mf-outline" data-bal-method="upi">Pay via UPI</button>'
                    + '<button class="btn btn-sm btn-mf-outline" data-bal-method="bank_transfer">Pay via Bank Transfer</button>'
                    + '</div></div>';
            }

            html += '</div><div class="mf-card p-4 mb-4"><h2 class="h6 fw-semibold mb-3">Items</h2><div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>Item</th><th class="text-center">Qty</th><th class="text-end">Price</th><th class="text-end">Total</th></tr></thead><tbody>'
                + (o.items || []).map(it => '<tr><td>' + MFApi.esc(it.product_name) + (it.product_unit ? ' <span class="text-muted">(' + MFApi.esc(it.product_unit) + ')</span>' : '') + '</td><td class="text-center">' + it.quantity + '</td><td class="text-end">' + MFApi.formatInr(it.unit_price) + '</td><td class="text-end fw-semibold">' + MFApi.formatInr(it.total) + '</td></tr>').join('')
                + '</tbody></table></div>'
                + '<div class="text-end small mt-3">Subtotal: ' + MFApi.formatInr(o.subtotal) + ' &middot; Shipping: ' + MFApi.formatInr(o.shipping_cost)
                + ' &middot; Tax: ' + MFApi.formatInr(o.tax_amount) + '<br><strong class="fs-6">Total: ' + MFApi.formatInr(o.final_amount) + '</strong></div></div>';

            root.innerHTML = html;

            const cBtn = document.getElementById('cancel-ord-btn');
            if (cBtn) cBtn.addEventListener('click', async () => {
                const reason = prompt('Optional reason for cancelling this order:') ?? '';
                if (!confirm('Cancel this order? Any amount paid will be refunded to your wallet.')) return;
                try {
                    await MFApi.post('api/checkout/cancel.php', { order_id: o.id, reason }, { idempotencyKey: MFApi.makeIdempotencyKey('can') });
                    MFApi.toast('Order cancelled.', 'success');
                    load();
                } catch (e) { MFApi.toast(e.message, 'error'); }
            });

            root.querySelectorAll('[data-bal-method]').forEach(btn => {
                btn.addEventListener('click', async () => {
                    const m = btn.dataset.balMethod;
                    try {
                        await MFApi.post('api/checkout/pay-balance.php', { order_id: o.id, method: m }, { idempotencyKey: MFApi.makeIdempotencyKey('bal') });
                        if (m === 'wallet') { MFApi.toast('Balance paid via wallet!', 'success'); load(); }
                        else { location.href = MFApi.url('user/pay.php?order_id=' + o.id + '&purpose=balance'); }
                    } catch (e) { MFApi.toast(e.message, 'error'); }
                });
            });
        } catch (e) { root.innerHTML = '<div class="alert alert-danger">' + MFApi.esc(e.message) + '</div>'; }
    }
    load();
});
</script>
