<?php use ManasFresh\Http\Page; ?>
<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
        <div class="col-lg-9">
            <h1 class="h3 mf-serif mb-3">Profile Settings</h1>
            <div class="mf-card p-4 mb-4">
                <form id="profile-form" class="row g-3" style="max-width:520px">
                    <div class="col-12"><label class="form-label small fw-semibold">Mobile Number</label><input class="form-control" id="pf-phone" disabled></div>
                    <div class="col-12"><label class="form-label small fw-semibold">Full Name *</label><input class="form-control" id="pf-name" name="name" required></div>
                    <div class="col-12"><label class="form-label small fw-semibold">Email (optional, for order &amp; invoice emails)</label><input class="form-control" type="email" id="pf-email" name="email"></div>
                    <div class="col-12"><button type="submit" class="btn btn-mf-primary">Save Profile</button></div>
                </form>
            </div>

            <div class="mf-card p-4">
                <h2 class="h6 fw-semibold mb-2">Sign Out of All Devices</h2>
                <p class="small text-muted mb-3">Requires OTP re-verification on your current registered number.</p>
                <button type="button" id="logout-all-start" class="btn btn-sm btn-outline-danger">Send Re-verification OTP</button>
                <form id="logout-all-form" class="d-none mt-3" style="max-width:340px">
                    <div class="input-group input-group-sm">
                        <input class="form-control" id="la-otp" maxlength="6" placeholder="6-digit OTP" required>
                        <button type="submit" class="btn btn-danger">Confirm Logout All</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const p = await MFApi.get('api/user/profile.php');
    document.getElementById('pf-phone').value = p.phone || '';
    document.getElementById('pf-name').value = p.name || '';
    document.getElementById('pf-email').value = p.email || '';

    document.getElementById('profile-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            await MFApi.patch('api/user/profile.php', {
                name: document.getElementById('pf-name').value.trim(),
                email: document.getElementById('pf-email').value.trim(),
            });
            MFApi.toast('Profile saved.', 'success');
        } catch (e) { MFApi.toast(e.message, 'error'); }
    });

    let reauthCid = '';
    document.getElementById('logout-all-start').addEventListener('click', async () => {
        try {
            const res = await MFApi.post('api/auth/request-otp.php', { phone: p.phone, purpose: 'reauth' });
            reauthCid = res.challenge_id;
            document.getElementById('logout-all-form').classList.remove('d-none');
            MFApi.toast('OTP sent to your registered phone.', 'success');
        } catch (e) { MFApi.toast(e.message, 'error'); }
    });
    document.getElementById('logout-all-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            const grant = await MFApi.post('api/auth/reauth.php', { challenge_id: reauthCid, otp: document.getElementById('la-otp').value.trim() });
            await MFApi.post('api/auth/logout-all.php', { reauth_challenge_id: grant.reauth_challenge_id });
            location.href = MFApi.url('login.php');
        } catch (e) { MFApi.toast(e.message, 'error'); }
    });
});
</script>
