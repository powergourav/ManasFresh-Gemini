<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <h1 class="h3 mf-serif mb-3 text-danger">Delete Account</h1>
            <div class="mf-card p-4" style="max-width:560px">
                <div id="da-msg"></div>
                <p class="small">Deleting your account removes your name, mobile number, email, and saved addresses permanently. You must have <strong>no open orders</strong> and a <strong>₹0.00 wallet balance</strong>.</p>
                <p class="small text-muted">Orders, invoices, payment proofs, and ledger records remain archived for the statutory period required by tax law (CGST Act).</p>
                <button id="da-send" class="btn btn-sm btn-outline-danger mb-3">Send Re-verification OTP</button>
                <form id="da-form" class="d-none">
                    <div class="mb-2"><input id="da-otp" class="form-control form-control-sm" maxlength="6" placeholder="6-digit OTP" required></div>
                    <button type="submit" class="btn btn-danger btn-sm">Permanently Delete My Account</button>
                </form>
            </div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const profile = await MFApi.get('api/user/profile.php');
    let cid = '';
    const msg = (t, k) => document.getElementById('da-msg').innerHTML = t ? '<div class="alert alert-' + (k || 'danger') + ' small">' + MFApi.esc(t) + '</div>' : '';
    document.getElementById('da-send').addEventListener('click', async () => {
        try { const r = await MFApi.post('api/auth/request-otp.php', { phone: profile.phone, purpose: 'reauth' }); cid = r.challenge_id; document.getElementById('da-form').classList.remove('d-none'); msg('OTP sent.', 'success'); }
        catch (e) { msg(e.message); }
    });
    document.getElementById('da-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        if (!confirm('Are you absolutely sure? This cannot be undone.')) return;
        try {
            const g = await MFApi.post('api/auth/reauth.php', { challenge_id: cid, otp: document.getElementById('da-otp').value.trim() });
            await MFApi.post('api/user/delete-account.php', { reauth_challenge_id: g.reauth_challenge_id });
            alert('Your account has been deleted.');
            location.href = MFApi.url('/');
        } catch (e) { msg(e.message); }
    });
});
</script>
