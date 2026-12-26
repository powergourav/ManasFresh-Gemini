<?php
use ManasFresh\Core\Settings;
use ManasFresh\Http\Page;
$otpMode = Settings::get('otp_mode', 'disabled');
?>
<div class="container py-5">
    <div class="mf-card p-4 p-md-5 mx-auto" style="max-width:440px">
        <div class="text-center mb-4">
            <span class="mf-brand-mark mx-auto mb-2" style="width:48px;height:48px;font-size:1.4rem"><i class="bi bi-flower1"></i></span>
            <h1 class="h3 mf-serif mb-1">Sign In or Join</h1>
            <p class="text-muted small mb-0">Enter your Indian mobile number (+91) to continue.</p>
        </div>

        <div id="login-alert"></div>

        <?php if ($otpMode === 'disabled'): ?>
            <div class="alert alert-warning small">Mobile OTP login is currently disabled by the store administrator.</div>
        <?php elseif ($otpMode === 'firebase'): ?>
            <div class="alert alert-info small">Firebase Phone Auth mode is active. Ensure your Firebase web credentials are configured in Admin Settings and authorized domains include this host.</div>
            <div id="recaptcha-container" class="mb-2"></div>
        <?php else: ?>
            <form id="otp-req-form">
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="login-phone">Mobile Number</label>
                    <div class="input-group input-group-lg">
                        <span class="input-group-text">+91</span>
                        <input id="login-phone" class="form-control" inputmode="numeric" maxlength="10" pattern="[6-9][0-9]{9}" placeholder="9876543210" required autocomplete="tel-national">
                    </div>
                </div>
                <button type="submit" id="send-otp-btn" class="btn btn-mf-primary btn-lg w-100">Send OTP</button>
            </form>

            <form id="otp-ver-form" class="d-none mt-3">
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="login-otp">Enter 6-digit OTP</label>
                    <input id="login-otp" class="form-control form-control-lg text-center tracking-widest" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" placeholder="••••••" required autocomplete="one-time-code">
                </div>
                <button type="submit" id="ver-otp-btn" class="btn btn-mf-primary btn-lg w-100 mb-2">Verify &amp; Sign In</button>
                <button type="button" id="resend-otp-btn" class="btn btn-sm btn-link w-100 text-muted" disabled>Resend OTP</button>
            </form>
        <?php endif; ?>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', function () {
    const reqForm = document.getElementById('otp-req-form');
    if (!reqForm) return;
    const verForm = document.getElementById('otp-ver-form');
    const alertEl = document.getElementById('login-alert');
    const resendBtn = document.getElementById('resend-otp-btn');
    const nextUrl = <?= json_encode($next) ?>;
    let challengeId = '';
    let phoneVal = '';
    let timer = null;

    function showErr(msg, type) {
        alertEl.innerHTML = msg ? '<div class="alert alert-' + (type || 'danger') + ' small">' + MFApi.esc(msg) + '</div>' : '';
    }
    function startCooldown(sec) {
        clearInterval(timer);
        let rem = sec;
        resendBtn.disabled = true;
        resendBtn.textContent = 'Resend OTP in ' + rem + 's';
        timer = setInterval(() => {
            rem--;
            if (rem <= 0) {
                clearInterval(timer);
                resendBtn.disabled = false;
                resendBtn.textContent = 'Resend OTP';
            } else {
                resendBtn.textContent = 'Resend OTP in ' + rem + 's';
            }
        }, 1000);
    }

    async function sendOtp() {
        phoneVal = document.getElementById('login-phone').value.trim();
        showErr('');
        const res = await MFApi.post('api/auth/request-otp.php', { phone: phoneVal, purpose: 'login' }, { redirectOn401: false });
        challengeId = res.challenge_id;
        verForm.classList.remove('d-none');
        showErr('If eligible, an OTP has been sent to +91' + phoneVal + '.', 'success');
        startCooldown(res.cooldown_seconds || 60);
        document.getElementById('login-otp').focus();
    }

    reqForm.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try { await sendOtp(); } catch (e) { showErr(e.message); }
    });
    resendBtn.addEventListener('click', async () => {
        try { await sendOtp(); } catch (e) { showErr(e.message); }
    });
    verForm.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        showErr('');
        const otp = document.getElementById('login-otp').value.trim();
        try {
            await MFApi.post('api/auth/verify-otp.php', { challenge_id: challengeId, phone: phoneVal, otp }, { redirectOn401: false });
            location.href = nextUrl;
        } catch (e) {
            showErr(e.message);
        }
    });
});
</script>
