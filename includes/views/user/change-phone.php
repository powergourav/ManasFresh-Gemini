<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <h1 class="h3 mf-serif mb-3">Change Mobile Number</h1>
            <div class="mf-card p-4" style="max-width:520px">
                <div id="cp-msg"></div>
                <p class="small text-muted">Step 1: Verify your current number. Step 2: Verify your new +91 number.</p>
                <div id="cp-step1">
                    <button id="cp-send-cur" class="btn btn-mf-primary btn-sm mb-3">Send OTP to Current Number</button>
                    <form id="cp-ver-cur" class="d-none">
                        <div class="input-group input-group-sm"><input id="cp-cur-otp" class="form-control" maxlength="6" placeholder="Current OTP" required><button class="btn btn-mf-primary" type="submit">Verify Current</button></div>
                    </form>
                </div>
                <div id="cp-step2" class="d-none border-top pt-3 mt-3">
                    <form id="cp-send-new" class="mb-3">
                        <label class="form-label small fw-semibold">New Mobile Number (+91)</label>
                        <div class="input-group input-group-sm"><span class="input-group-text">+91</span><input id="cp-new-phone" class="form-control" maxlength="10" required><button class="btn btn-mf-outline" type="submit">Send OTP</button></div>
                    </form>
                    <form id="cp-ver-new" class="d-none">
                        <div class="input-group input-group-sm"><input id="cp-new-otp" class="form-control" maxlength="6" placeholder="New number OTP" required><button class="btn btn-success" type="submit">Update Mobile Number</button></div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const profile = await MFApi.get('api/user/profile.php');
    let curCid = '', reauthGrant = '', newCid = '';
    const msg = (t, k) => document.getElementById('cp-msg').innerHTML = t ? '<div class="alert alert-' + (k || 'danger') + ' small">' + MFApi.esc(t) + '</div>' : '';

    document.getElementById('cp-send-cur').addEventListener('click', async () => {
        try { const r = await MFApi.post('api/auth/request-otp.php', { phone: profile.phone, purpose: 'reauth' }); curCid = r.challenge_id; document.getElementById('cp-ver-cur').classList.remove('d-none'); msg('OTP sent to current number.', 'success'); }
        catch (e) { msg(e.message); }
    });
    document.getElementById('cp-ver-cur').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try { const g = await MFApi.post('api/auth/reauth.php', { challenge_id: curCid, otp: document.getElementById('cp-cur-otp').value.trim() }); reauthGrant = g.reauth_challenge_id; document.getElementById('cp-step2').classList.remove('d-none'); msg('Verified! Now enter your new number.', 'success'); }
        catch (e) { msg(e.message); }
    });
    document.getElementById('cp-send-new').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try { const r = await MFApi.post('api/auth/request-otp.php', { phone: document.getElementById('cp-new-phone').value.trim(), purpose: 'change_phone' }); newCid = r.challenge_id; document.getElementById('cp-ver-new').classList.remove('d-none'); msg('OTP sent to new number.', 'success'); }
        catch (e) { msg(e.message); }
    });
    document.getElementById('cp-ver-new').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            await MFApi.post('api/user/change-phone.php', { reauth_challenge_id: reauthGrant, challenge_id: newCid, new_phone: document.getElementById('cp-new-phone').value.trim(), otp: document.getElementById('cp-new-otp').value.trim() });
            MFApi.toast('Mobile number changed!', 'success'); location.href = MFApi.url('user/profile.php');
        } catch (e) { msg(e.message); }
    });
});
</script>
