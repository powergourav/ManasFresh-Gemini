<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h1 class="h3 mf-serif mb-0">Saved Addresses</h1>
                <button class="btn btn-sm btn-mf-primary" data-bs-toggle="collapse" data-bs-target="#add-addr-box">+ Add Address</button>
            </div>
            <div class="collapse mb-4" id="add-addr-box"><div class="mf-card p-4">
                <form id="addr-form" class="row g-2">
                    <div class="col-md-6"><label class="form-label small">Name *</label><input class="form-control form-control-sm" name="name" required></div>
                    <div class="col-md-6"><label class="form-label small">Mobile (+91) *</label><input class="form-control form-control-sm" name="phone" required></div>
                    <div class="col-12"><label class="form-label small">Address Line 1 *</label><input class="form-control form-control-sm" name="address_line1" required></div>
                    <div class="col-12"><label class="form-label small">Address Line 2</label><input class="form-control form-control-sm" name="address_line2"></div>
                    <div class="col-md-4"><label class="form-label small">City *</label><input class="form-control form-control-sm" name="city" required></div>
                    <div class="col-md-4"><label class="form-label small">State *</label><select class="form-select form-select-sm" name="state_code" required><option value="">Select</option><?php foreach ($states as $st): ?><option value="<?= Page::e($st['code']) ?>"><?= Page::e($st['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-4"><label class="form-label small">Pincode *</label><input class="form-control form-control-sm" name="pincode" maxlength="6" required></div>
                    <div class="col-md-6"><label class="form-label small">Company Name (B2B)</label><input class="form-control form-control-sm" name="company_name"></div>
                    <div class="col-md-6"><label class="form-label small">GSTIN (B2B)</label><input class="form-control form-control-sm" name="gstin" maxlength="15"></div>
                    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_default" value="1" id="addr-def"><label class="form-check-label small" for="addr-def">Set as default address</label></div></div>
                    <div class="col-12"><button type="submit" class="btn btn-sm btn-mf-primary mt-2">Save Address</button></div>
                </form>
            </div></div>
            <div id="addr-cards" class="d-grid gap-3"><div class="mf-card p-4 text-muted">Loading...</div></div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', function () {
    async function load() {
        const res = await MFApi.get('api/user/addresses.php');
        const items = res.items || [];
        document.getElementById('addr-cards').innerHTML = items.length ? items.map(a =>
            '<div class="mf-card p-3"><div class="d-flex justify-content-between align-items-start">'
            + '<div class="small"><strong>' + MFApi.esc(a.name) + '</strong>' + (a.is_default ? ' <span class="badge bg-success-subtle text-success ms-1">Default</span>' : '')
            + ' &middot; ' + MFApi.esc(a.phone) + '<br>' + MFApi.esc(a.address_line1) + (a.address_line2 ? ', ' + MFApi.esc(a.address_line2) : '')
            + '<br>' + MFApi.esc(a.city) + ', ' + MFApi.esc(a.state) + ' - <strong>' + MFApi.esc(a.pincode) + '</strong>'
            + (a.gstin ? '<br>GSTIN: <code>' + MFApi.esc(a.gstin) + '</code>' : '') + '</div>'
            + '<button class="btn btn-sm btn-outline-danger" data-del-addr="' + a.id + '"><i class="bi bi-trash"></i></button></div></div>'
        ).join('') : '<div class="mf-card p-4 text-muted">No addresses saved yet.</div>';
        document.querySelectorAll('[data-del-addr]').forEach(b => b.addEventListener('click', async () => {
            if (!confirm('Delete this address?')) return;
            try { await MFApi.del('api/user/addresses.php?id=' + b.dataset.delAddr); load(); } catch (e) { MFApi.toast(e.message, 'error'); }
        }));
    }
    document.getElementById('addr-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const fd = new FormData(ev.target);
        const body = {};
        fd.forEach((v, k) => { if (String(v).trim() !== '') body[k] = k === 'is_default' ? true : String(v).trim(); });
        try { await MFApi.post('api/user/addresses.php', body); ev.target.reset(); MFApi.toast('Address saved.', 'success'); load(); }
        catch (e) { MFApi.toast(e.message, 'error'); }
    });
    load();
});
</script>
