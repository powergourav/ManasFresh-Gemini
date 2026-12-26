<?php
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;
?>
<div class="container py-4">
    <h1 class="h2 mf-serif mb-4">Checkout</h1>
    <div id="mf-checkout-alert"></div>
    <div class="row g-4">
        <div class="col-lg-7">
            <div class="mf-card p-4 mb-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0">1. Delivery Address</h2>
                    <button type="button" class="btn btn-sm btn-mf-outline" data-bs-toggle="collapse" data-bs-target="#new-addr-box">+ Add New Address</button>
                </div>
                <div id="addr-list" class="d-grid gap-2 mb-3"><div class="text-muted small">Loading addresses...</div></div>

                <div class="collapse border-top pt-3" id="new-addr-box">
                    <form id="new-addr-form" class="row g-2">
                        <div class="col-md-6"><label class="form-label small">Full Name *</label><input class="form-control form-control-sm" name="name" required></div>
                        <div class="col-md-6"><label class="form-label small">Mobile (+91) *</label><input class="form-control form-control-sm" name="phone" required placeholder="9876543210"></div>
                        <div class="col-12"><label class="form-label small">Address Line 1 *</label><input class="form-control form-control-sm" name="address_line1" required></div>
                        <div class="col-12"><label class="form-label small">Address Line 2</label><input class="form-control form-control-sm" name="address_line2"></div>
                        <div class="col-md-4"><label class="form-label small">City *</label><input class="form-control form-control-sm" name="city" required></div>
                        <div class="col-md-4">
                            <label class="form-label small">State *</label>
                            <select class="form-select form-select-sm" name="state_code" required>
                                <option value="">Select state</option>
                                <?php foreach ($states as $st): ?>
                                    <option value="<?= Page::e($st['code']) ?>"><?= Page::e($st['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label small">Pincode *</label><input class="form-control form-control-sm" name="pincode" maxlength="6" pattern="[1-9][0-9]{5}" required></div>
                        <div class="col-md-6"><label class="form-label small">Company Name (B2B optional)</label><input class="form-control form-control-sm" name="company_name"></div>
                        <div class="col-md-6"><label class="form-label small">GSTIN (B2B optional)</label><input class="form-control form-control-sm" name="gstin" maxlength="15" placeholder="27AAAAA0000A1Z5"></div>
                        <div class="col-12"><button type="submit" class="btn btn-sm btn-mf-primary mt-2">Save &amp; Use Address</button></div>
                    </form>
                </div>
            </div>

            <div class="mf-card p-4 mb-4">
                <h2 class="h5 mb-3">2. Payment Plan &amp; Method</h2>
                <div id="payment-options-root"><div class="text-muted small">Select a delivery address to load available payment plans.</div></div>
            </div>

            <div class="mf-card p-4">
                <label class="form-label fw-semibold" for="order-notes">3. Order Notes (optional)</label>
                <textarea id="order-notes" class="form-control" rows="2" maxlength="500" placeholder="Delivery instructions or notes..."></textarea>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="mf-card p-4 sticky-lg-top" style="top:84px">
                <h2 class="h5 mf-serif mb-3">Order &amp; Tax Breakdown</h2>
                <div id="quote-root"><div class="text-muted small">Select an address to calculate shipping and GST.</div></div>
                <button type="button" id="place-order-btn" class="btn btn-mf-primary btn-lg w-100 mt-3" disabled>Place Order</button>
            </div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    let addresses = [];
    let selectedAddressId = 0;
    let selectedPlan = 'full';
    let selectedMethod = '';
    let selectedBalanceMode = 'cod';
    let acceptPolicy = false;
    let lastQuote = null;
    let placeKey = MFApi.makeIdempotencyKey('ord');

    const alertEl = document.getElementById('mf-checkout-alert');
    const addrList = document.getElementById('addr-list');
    const payRoot = document.getElementById('payment-options-root');
    const quoteRoot = document.getElementById('quote-root');
    const placeBtn = document.getElementById('place-order-btn');

    function setAlert(msg) {
        alertEl.innerHTML = msg ? '<div class="alert alert-danger">' + MFApi.esc(msg) + '</div>' : '';
    }

    async function loadAddresses(selectId) {
        const res = await MFApi.get('api/user/addresses.php');
        addresses = res.items || [];
        if (!addresses.length) {
            addrList.innerHTML = '<div class="text-muted small">No saved addresses yet. Add one below.</div>';
            document.getElementById('new-addr-box').classList.add('show');
            return;
        }
        if (selectId) selectedAddressId = selectId;
        else if (!selectedAddressId) selectedAddressId = (addresses.find(a => a.is_default) || addresses[0]).id;

        addrList.innerHTML = addresses.map(a =>
            '<label class="mf-plan-card d-flex gap-2 align-items-start ' + (a.id === selectedAddressId ? 'selected' : '') + '">'
            + '<input type="radio" class="form-check-input mt-1" name="addr" value="' + a.id + '" ' + (a.id === selectedAddressId ? 'checked' : '') + '>'
            + '<div class="small"><strong>' + MFApi.esc(a.name) + '</strong> &middot; ' + MFApi.esc(a.phone)
            + (a.gstin ? ' <span class="badge bg-secondary-subtle text-dark ms-1">B2B: ' + MFApi.esc(a.gstin) + '</span>' : '')
            + '<br>' + MFApi.esc(a.address_line1) + (a.address_line2 ? ', ' + MFApi.esc(a.address_line2) : '')
            + ', ' + MFApi.esc(a.city) + ', ' + MFApi.esc(a.state) + ' - <strong>' + MFApi.esc(a.pincode) + '</strong></div></label>'
        ).join('');

        addrList.querySelectorAll('input[name="addr"]').forEach(r => {
            r.addEventListener('change', () => {
                selectedAddressId = Number(r.value);
                placeKey = MFApi.makeIdempotencyKey('ord');
                loadAddresses(selectedAddressId);
                refreshQuote();
            });
        });
        await refreshQuote();
    }

    function methodLabel(m) {
        return { wallet: 'ManasFresh Wallet', upi: 'UPI (QR / App)', bank_transfer: 'Bank Transfer (NEFT/IMPS)', cod: 'Cash on Delivery (COD)' }[m] || m;
    }

    function renderPaymentOptions(opts) {
        let html = '<div class="d-grid gap-3">';
        // Full payment section
        html += '<div class="border rounded-3 p-3">'
            + '<div class="form-check mb-2"><input class="form-check-input" type="radio" name="pay_plan" id="plan-full" value="full" ' + (selectedPlan === 'full' ? 'checked' : '') + '>'
            + '<label class="form-check-label fw-semibold" for="plan-full">Full Payment (Pay 100% now or COD)</label></div>'
            + '<div class="d-grid gap-2 ps-4">';
        (opts.full || []).forEach(fo => {
            const active = selectedPlan === 'full' && selectedMethod === fo.method;
            html += '<label class="mf-plan-card py-2 ' + (active ? 'selected' : '') + ' ' + (!fo.available ? 'disabled' : '') + '">'
                + '<div class="d-flex justify-content-between align-items-center">'
                + '<span><input class="form-check-input me-2" type="radio" name="full_method" value="' + MFApi.esc(fo.method) + '" ' + (active ? 'checked' : '') + ' ' + (!fo.available ? 'disabled' : '') + '>'
                + MFApi.esc(methodLabel(fo.method)) + '</span>'
                + '<strong class="small">' + MFApi.formatInr(fo.final_amount) + '</strong></div>'
                + (!fo.available && fo.reason ? '<div class="small text-danger mt-1">' + MFApi.esc(fo.reason) + '</div>' : '')
                + '</label>';
        });
        html += '</div></div>';

        // Partial advance section
        const pa = opts.partial_advance || {};
        html += '<div class="border rounded-3 p-3 ' + (!pa.available ? 'opacity-75' : '') + '">'
            + '<div class="form-check mb-2"><input class="form-check-input" type="radio" name="pay_plan" id="plan-pa" value="partial_advance" ' + (selectedPlan === 'partial_advance' ? 'checked' : '') + ' ' + (!pa.available ? 'disabled' : '') + '>'
            + '<label class="form-check-label fw-semibold" for="plan-pa">Partial Advance (Pay part now, rest later)</label></div>';
        if (!pa.available) {
            html += '<div class="small text-muted ps-4">' + MFApi.esc(pa.reason || 'Unavailable for this order.') + '</div>';
        } else {
            html += '<div class="ps-4 d-grid gap-2">';
            (pa.modes || []).forEach(mo => {
                const active = selectedBalanceMode === mo.balance_mode;
                html += '<label class="mf-plan-card py-2 ' + (selectedPlan === 'partial_advance' && active ? 'selected' : '') + ' ' + (!mo.available ? 'disabled' : '') + '">'
                    + '<div class="d-flex justify-content-between"><span><input class="form-check-input me-2" type="radio" name="pa_mode" value="' + MFApi.esc(mo.balance_mode) + '" ' + (active ? 'checked' : '') + ' ' + (!mo.available ? 'disabled' : '') + '>'
                    + (mo.balance_mode === 'cod' ? 'Balance on Delivery (COD)' : 'Balance Online before Dispatch') + '</span>'
                    + '<strong class="small">Total ' + MFApi.formatInr(mo.final_amount) + '</strong></div>'
                    + (mo.advance_amount ? '<div class="small text-muted mt-1">Advance now: <strong>' + MFApi.formatInr(mo.advance_amount) + '</strong> &middot; Balance: <strong>' + MFApi.formatInr(mo.balance_amount) + '</strong></div>' : '')
                    + (!mo.available && mo.reason ? '<div class="small text-danger mt-1">' + MFApi.esc(mo.reason) + '</div>' : '')
                    + '</label>';
            });
            if (selectedPlan === 'partial_advance') {
                html += '<div class="mt-2 small fw-semibold">Advance Payment Method:</div><div class="d-flex flex-wrap gap-2">';
                (pa.advance_methods || []).forEach(am => {
                    html += '<label class="btn btn-sm ' + (selectedMethod === am.method ? 'btn-mf-primary' : 'btn-outline-secondary') + (!am.available ? ' disabled' : '') + '">'
                        + '<input type="radio" class="d-none" name="pa_method" value="' + MFApi.esc(am.method) + '" ' + (!am.available ? 'disabled' : '') + '>'
                        + MFApi.esc(methodLabel(am.method)) + '</label>';
                });
                html += '</div>';
                if (pa.policy_text) {
                    html += '<div class="small text-muted border rounded p-2 bg-light mt-2">' + pa.policy_text + '</div>';
                }
                html += '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="accept-pa-policy" ' + (acceptPolicy ? 'checked' : '') + '>'
                    + '<label class="form-check-label small" for="accept-pa-policy">I agree to the partial advance and RTO deduction policy.</label></div>';
            }
            html += '</div>';
        }
        html += '</div></div>';

        payRoot.innerHTML = html;

        payRoot.querySelectorAll('input[name="pay_plan"]').forEach(el => {
            el.addEventListener('change', () => {
                selectedPlan = el.value;
                selectedMethod = '';
                refreshQuote();
            });
        });
        payRoot.querySelectorAll('input[name="full_method"]').forEach(el => {
            el.addEventListener('change', () => {
                selectedPlan = 'full';
                selectedMethod = el.value;
                refreshQuote();
            });
        });
        payRoot.querySelectorAll('input[name="pa_mode"]').forEach(el => {
            el.addEventListener('change', () => {
                selectedPlan = 'partial_advance';
                selectedBalanceMode = el.value;
                refreshQuote();
            });
        });
        payRoot.querySelectorAll('input[name="pa_method"]').forEach(el => {
            el.addEventListener('change', () => {
                selectedMethod = el.value;
                renderPaymentOptions(lastQuote.payment_options);
                updatePlaceButton();
            });
        });
        const pol = document.getElementById('accept-pa-policy');
        if (pol) pol.addEventListener('change', () => { acceptPolicy = pol.checked; updatePlaceButton(); });
    }

    function updatePlaceButton() {
        const ready = lastQuote && selectedAddressId > 0 && selectedMethod !== ''
            && (selectedPlan === 'full' || acceptPolicy);
        placeBtn.disabled = !ready;
    }

    async function refreshQuote() {
        if (!selectedAddressId) return;
        setAlert('');
        try {
            const q = await MFApi.post('api/checkout/quote.php', {
                address_id: selectedAddressId,
                payment_plan: selectedPlan,
                payment_method: selectedMethod || undefined,
                balance_mode: selectedPlan === 'partial_advance' ? selectedBalanceMode : undefined,
            });
            lastQuote = q;

            // Auto-select first available method if none picked
            if (selectedPlan === 'full' && !selectedMethod) {
                const first = (q.payment_options.full || []).find(f => f.available);
                if (first) selectedMethod = first.method;
            }
            if (selectedPlan === 'partial_advance') {
                const firstAdv = (q.payment_options.partial_advance.advance_methods || []).find(a => a.available);
                if (!selectedMethod && firstAdv) selectedMethod = firstAdv.method;
                if (q.selected_balance_mode) selectedBalanceMode = q.selected_balance_mode;
            }

            renderPaymentOptions(q.payment_options);
            const s = q.shipping;
            let html = '<div class="small mb-3">';
            (q.items || []).forEach(it => {
                html += '<div class="d-flex justify-content-between py-1 border-bottom">'
                    + '<span>' + MFApi.esc(it.name) + ' &times; ' + it.quantity + '</span>'
                    + '<strong>' + MFApi.formatInr(it.total) + '</strong></div>';
            });
            html += '</div>'
                + '<div class="small d-grid gap-1 mb-3">'
                + '<div class="d-flex justify-content-between"><span>Items Subtotal (incl. GST)</span><span>' + MFApi.formatInr(q.subtotal) + '</span></div>'
                + '<div class="d-flex justify-content-between"><span>Shipping (' + MFApi.esc(s.rate_type.toUpperCase()) + ', ' + MFApi.esc(s.chargeable_weight_kg) + ' kg)</span><span>' + MFApi.formatInr(s.cost) + '</span></div>'
                + '<div class="text-muted ps-2" style="font-size:.76rem">Zone: ' + MFApi.esc(s.zone_name) + ' &middot; Slab: ' + MFApi.esc(s.slab_kg) + ' kg &middot; Actual: ' + MFApi.esc(s.actual_weight_kg) + ' kg &middot; Vol: ' + MFApi.esc(s.volumetric_weight_kg) + ' kg'
                + (Number(s.cod_handling_fee) > 0 ? ' &middot; COD fee: ' + MFApi.formatInr(s.cod_handling_fee) : '') + '</div>'
                + '<div class="d-flex justify-content-between text-muted"><span>Taxable Value</span><span>' + MFApi.formatInr(q.taxable_amount) + '</span></div>'
                + (q.intra_state
                    ? '<div class="d-flex justify-content-between text-muted"><span>CGST + SGST</span><span>' + MFApi.formatInr(q.cgst_amount) + ' + ' + MFApi.formatInr(q.sgst_amount) + '</span></div>'
                    : '<div class="d-flex justify-content-between text-muted"><span>IGST</span><span>' + MFApi.formatInr(q.igst_amount) + '</span></div>')
                + '</div>'
                + '<div class="d-flex justify-content-between align-items-center border-top pt-2"><span class="fw-bold">Grand Total</span><span class="h4 mb-0 fw-bold" style="color:var(--mf-forest)">' + MFApi.formatInr(q.final_amount) + '</span></div>';

            if (selectedPlan === 'partial_advance' && Number(q.advance_amount) > 0) {
                html += '<div class="alert alert-success py-2 small mt-3 mb-0">'
                    + 'Pay Advance Now: <strong>' + MFApi.formatInr(q.advance_amount) + '</strong><br>'
                    + 'Balance Later: <strong>' + MFApi.formatInr(q.balance_amount) + '</strong></div>';
            }
            quoteRoot.innerHTML = html;
            updatePlaceButton();
        } catch (e) {
            setAlert(e.message);
            quoteRoot.innerHTML = '<div class="text-danger small">' + MFApi.esc(e.message) + '</div>';
            placeBtn.disabled = true;
        }
    }

    document.getElementById('new-addr-form').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        const fd = new FormData(ev.target);
        const body = {};
        fd.forEach((v, k) => { if (String(v).trim() !== '') body[k] = String(v).trim(); });
        body.is_default = true;
        try {
            const created = await MFApi.post('api/user/addresses.php', body);
            MFApi.toast('Address saved.', 'success');
            document.getElementById('new-addr-box').classList.remove('show');
            ev.target.reset();
            await loadAddresses(created.id);
        } catch (e) { setAlert(e.message); }
    });

    placeBtn.addEventListener('click', async function () {
        placeBtn.disabled = true;
        placeBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Placing Order...';
        try {
            const order = await MFApi.post('api/checkout/place-order.php', {
                address_id: selectedAddressId,
                payment_plan: selectedPlan,
                payment_method: selectedMethod,
                balance_mode: selectedPlan === 'partial_advance' ? selectedBalanceMode : undefined,
                accept_advance_policy: selectedPlan === 'partial_advance' ? acceptPolicy : false,
                notes: document.getElementById('order-notes').value.trim(),
            }, { idempotencyKey: placeKey });
            location.href = MFApi.url('user/order.php?id=' + order.id + '&placed=1');
        } catch (e) {
            setAlert(e.message);
            placeBtn.disabled = false;
            placeBtn.textContent = 'Place Order';
        }
    });

    await loadAddresses();
});
</script>
