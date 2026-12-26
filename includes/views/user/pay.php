<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <h1 class="h3 mf-serif mb-3">Complete Payment &amp; Upload Proof</h1>
            <div id="pay-root"><div class="mf-card p-4 text-muted">Loading payment details...</div></div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const orderId = <?= (int) $orderId ?>;
    const reqPurpose = <?= json_encode($purpose) ?>;
    const root = document.getElementById('pay-root');
    try {
        const o = await MFApi.get('api/user/order.php?id=' + orderId);
        const row = (o.payments || []).find(p => (reqPurpose ? p.purpose === reqPurpose : ['awaiting_payment', 'rejected'].includes(p.status)));
        if (!row) { root.innerHTML = '<div class="alert alert-warning">No pending payment found for this order.</div>'; return; }
        const ins = row.payment_instructions || o.payment_instructions || {};

        let html = '<div class="mf-card p-4"><div class="mb-3"><span class="text-muted small">Order ' + MFApi.esc(o.order_number) + ' &middot; ' + MFApi.esc(row.purpose) + '</span>'
            + '<div class="h3 fw-bold" style="color:var(--mf-forest)">' + MFApi.formatInr(row.amount) + '</div></div>';

        if (ins.method === 'upi' && ins.upi_link) {
            html += '<div class="text-center border rounded-3 p-4 bg-light mb-4">'
                + '<div class="mf-qr-box mb-3" id="upi-qr"></div>'
                + '<div class="small mb-2">UPI ID: <strong>' + MFApi.esc(ins.upi_id) + '</strong> (' + MFApi.esc(ins.upi_payee_name) + ')</div>'
                + '<a class="btn btn-mf-primary" href="' + MFApi.esc(ins.upi_link) + '"><i class="bi bi-phone me-1"></i>Pay with UPI App</a>'
                + '<div class="small text-muted mt-2">After paying, upload your payment screenshot or PDF below for verification.</div></div>';
        } else if (ins.method === 'bank_transfer') {
            html += '<div class="border rounded-3 p-3 bg-light mb-4 small">'
                + '<strong>Bank Transfer Details:</strong><br>'
                + 'Bank: ' + MFApi.esc(ins.bank_name) + '<br>'
                + 'Account Name: ' + MFApi.esc(ins.bank_account_name) + '<br>'
                + 'Account No.: <code>' + MFApi.esc(ins.bank_account_number) + '</code><br>'
                + 'IFSC: <code>' + MFApi.esc(ins.bank_ifsc) + '</code><br>'
                + 'Reference Note: <code>' + MFApi.esc(ins.note || o.order_number) + '</code></div>';
        }

        html += '<form id="proof-form">'
            + '<div class="mb-3"><label class="form-label fw-semibold">UTR / Bank Reference (optional)</label><input class="form-control" name="bank_reference" maxlength="150" placeholder="e.g. 412345678901"></div>'
            + '<div class="mb-3"><label class="form-label fw-semibold">Payment Proof (JPEG, PNG, WebP or PDF, max 5 MB) *</label><input type="file" class="form-control" name="file" accept=".jpg,.jpeg,.png,.webp,.pdf" required></div>'
            + '<button type="submit" class="btn btn-mf-primary btn-lg">Submit Payment Proof</button>'
            + ' <a class="btn btn-link" href="' + MFApi.url('user/order.php?id=' + o.id) + '">Back to Order</a></form></div>';

        root.innerHTML = html;
        if (ins.upi_link) MFApi.renderUpiQr(document.getElementById('upi-qr'), ins.upi_link);

        document.getElementById('proof-form').addEventListener('submit', async function (ev) {
            ev.preventDefault();
            const btn = ev.target.querySelector('button[type="submit"]');
            btn.disabled = true;
            const fd = new FormData(ev.target);
            fd.append('order_id', String(o.id));
            fd.append('purpose', row.purpose);
            try {
                await MFApi.post('api/checkout/payment-proof.php', fd, { idempotencyKey: MFApi.makeIdempotencyKey('prf') });
                MFApi.toast('Proof uploaded successfully!', 'success');
                location.href = MFApi.url('user/order.php?id=' + o.id);
            } catch (e) {
                MFApi.toast(e.message, 'error');
                btn.disabled = false;
            }
        });
    } catch (e) { root.innerHTML = '<div class="alert alert-danger">' + MFApi.esc(e.message) + '</div>'; }
});
</script>
