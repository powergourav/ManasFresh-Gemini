<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <h1 class="h3 mf-serif mb-3">Wallet &amp; Payouts</h1>
            <div class="mf-card p-4 mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div><div class="text-muted small">Available Balance</div><div class="h2 fw-bold mb-0" style="color:var(--mf-forest)" id="w-bal">₹0.00</div></div>
                <div class="d-flex gap-2">
                    <button class="btn btn-mf-primary" data-bs-toggle="collapse" data-bs-target="#topup-box">Add Money</button>
                    <button class="btn btn-mf-outline" data-bs-toggle="collapse" data-bs-target="#withdraw-box">Withdraw</button>
                </div>
            </div>

            <div class="collapse mb-4" id="topup-box"><div class="mf-card p-4">
                <h2 class="h6 fw-semibold mb-3">Top-Up via UPI</h2>
                <div id="topup-qr-wrap" class="mb-3 small text-muted"></div>
                <form id="topup-form" class="row g-2">
                    <div class="col-md-4"><label class="form-label small">Amount (₹) *</label><input type="number" step="0.01" min="1" class="form-control form-control-sm" name="amount" required></div>
                    <div class="col-md-8"><label class="form-label small">UTR / Reference Note</label><input class="form-control form-control-sm" name="reference_note" maxlength="255"></div>
                    <div class="col-12"><label class="form-label small">Payment Screenshot / PDF (max 5 MB) *</label><input type="file" class="form-control form-control-sm" name="file" accept=".jpg,.jpeg,.png,.webp,.pdf" required></div>
                    <div class="col-12"><button type="submit" class="btn btn-sm btn-mf-primary mt-2">Submit Top-Up Request</button></div>
                </form>
            </div></div>

            <div class="collapse mb-4" id="withdraw-box"><div class="mf-card p-4">
                <h2 class="h6 fw-semibold mb-3">Request Withdrawal</h2>
                <form id="wd-form" class="row g-2">
                    <div class="col-md-4"><label class="form-label small">Amount (₹) *</label><input type="number" step="0.01" min="1" class="form-control form-control-sm" name="amount" required></div>
                    <div class="col-md-4"><label class="form-label small">Payout Method *</label><select class="form-select form-select-sm" name="payout_method" id="wd-method"><option value="upi">UPI</option><option value="bank_transfer">Bank Transfer</option></select></div>
                    <div class="col-md-4" id="wd-upi-wrap"><label class="form-label small">UPI ID *</label><input class="form-control form-control-sm" name="upi_id" placeholder="name@upi"></div>
                    <div class="col-12 row g-2 d-none" id="wd-bank-wrap">
                        <div class="col-md-4"><label class="form-label small">Account Holder Name *</label><input class="form-control form-control-sm" name="bank_account_name"></div>
                        <div class="col-md-4"><label class="form-label small">Account Number *</label><input class="form-control form-control-sm" name="bank_account_number"></div>
                        <div class="col-md-4"><label class="form-label small">IFSC *</label><input class="form-control form-control-sm" name="bank_ifsc" maxlength="11"></div>
                    </div>
                    <div class="col-12"><button type="submit" class="btn btn-sm btn-mf-primary mt-2">Submit Withdrawal</button></div>
                </form>
            </div></div>

            <div class="mf-card p-4 mb-4"><h2 class="h6 fw-semibold mb-3">Requests (Top-Ups &amp; Withdrawals)</h2><div id="w-reqs" class="small text-muted">Loading...</div></div>
            <div class="mf-card p-4"><h2 class="h6 fw-semibold mb-3">Wallet Ledger</h2><div id="w-txs" class="small text-muted">Loading...</div></div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const wdSel = document.getElementById('wd-method');
    wdSel.addEventListener('change', () => {
        const isBank = wdSel.value === 'bank_transfer';
        document.getElementById('wd-upi-wrap').classList.toggle('d-none', isBank);
        document.getElementById('wd-bank-wrap').classList.toggle('d-none', !isBank);
    });

    async function load() {
        const [tx, rq] = await Promise.all([MFApi.get('api/wallet/transactions.php'), MFApi.get('api/wallet/requests.php')]);
        document.getElementById('w-bal').textContent = MFApi.formatInr(tx.wallet_balance);
        if (rq.topup_instructions && rq.topup_instructions.upi_id) {
            document.getElementById('topup-qr-wrap').innerHTML = 'Send UPI payment to <strong>' + MFApi.esc(rq.topup_instructions.upi_id) + '</strong> (' + MFApi.esc(rq.topup_instructions.upi_payee_name) + ') and attach proof below.';
        }
        document.getElementById('w-reqs').innerHTML = rq.items.length ? '<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Ref</th><th>Type</th><th>Amount</th><th>Status</th><th>Action</th></tr></thead><tbody>'
            + rq.items.map(r => '<tr><td>' + MFApi.esc(r.reference) + '</td><td class="text-capitalize">' + MFApi.esc(r.request_type) + '</td><td>' + MFApi.formatInr(r.amount) + '</td><td><span class="badge bg-light text-dark border">' + MFApi.esc(r.status) + '</span>' + (r.receipt_url ? ' <a target="_blank" href="' + MFApi.esc(r.receipt_url) + '">Receipt</a>' : '') + '</td><td>'
            + (r.status === 'pending' ? '<button class="btn btn-sm btn-outline-danger py-0" data-cancel-wr="' + r.id + '">Cancel</button>' : '') + '</td></tr>').join('')
            + '</tbody></table></div>' : 'No wallet requests yet.';
        document.querySelectorAll('[data-cancel-wr]').forEach(btn => btn.addEventListener('click', async () => {
            if (!confirm('Cancel this pending wallet request?')) return;
            try { await MFApi.post('api/wallet/cancel-request.php', { request_id: Number(btn.dataset.cancelWr) }, { idempotencyKey: MFApi.makeIdempotencyKey('wrc') }); MFApi.toast('Request cancelled.', 'success'); load(); }
            catch (e) { MFApi.toast(e.message, 'error'); }
        }));

        document.getElementById('w-txs').innerHTML = tx.items.length ? '<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Date</th><th>Description</th><th>Type</th><th class="text-end">Amount</th><th class="text-end">Balance</th></tr></thead><tbody>'
            + tx.items.map(t => '<tr><td>' + MFApi.esc(new Date(t.created_at).toLocaleDateString('en-IN')) + '</td><td>' + MFApi.esc(t.description) + '</td><td>' + MFApi.esc(t.type) + '</td><td class="text-end fw-semibold ' + (t.type === 'credit' ? 'text-success' : 'text-danger') + '">' + (t.type === 'credit' ? '+' : '-') + MFApi.formatInr(t.amount) + '</td><td class="text-end">' + MFApi.formatInr(t.balance_after) + '</td></tr>').join('')
            + '</tbody></table></div>' : 'No wallet transactions yet.';
    }

    document.getElementById('topup-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            await MFApi.post('api/wallet/requests.php', new FormData(ev.target), { idempotencyKey: MFApi.makeIdempotencyKey('tup') });
            MFApi.toast('Top-up request submitted.', 'success');
            ev.target.reset(); load();
        } catch (e) { MFApi.toast(e.message, 'error'); }
    });
    document.getElementById('wd-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const fd = new FormData(ev.target);
        const body = { amount: fd.get('amount'), payout_method: fd.get('payout_method') };
        if (body.payout_method === 'upi') body.upi_id = fd.get('upi_id');
        else { body.bank_account_name = fd.get('bank_account_name'); body.bank_account_number = fd.get('bank_account_number'); body.bank_ifsc = fd.get('bank_ifsc'); }
        try {
            await MFApi.post('api/wallet/withdrawals.php', body, { idempotencyKey: MFApi.makeIdempotencyKey('wdl') });
            MFApi.toast('Withdrawal requested.', 'success');
            ev.target.reset(); load();
        } catch (e) { MFApi.toast(e.message, 'error'); }
    });
    load();
});
</script>
