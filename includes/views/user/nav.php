<?php
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;
$active = $activeTab ?? 'orders';
$items = [
    'orders' => ['Orders & Invoices', 'bi-box-seam', 'user/orders.php'],
    'wallet' => ['Wallet & Payouts', 'bi-wallet2', 'user/wallet.php'],
    'addresses' => ['Addresses', 'bi-geo-alt', 'user/addresses.php'],
    'profile' => ['Profile', 'bi-person', 'user/profile.php'],
    'change-phone' => ['Change Phone', 'bi-phone', 'user/change-phone.php'],
    'delete-account' => ['Delete Account', 'bi-person-x', 'user/delete-account.php'],
];
?>
<div class="list-group mf-account-nav mf-card overflow-hidden">
    <?php foreach ($items as $key => [$label, $icon, $path]): ?>
        <a href="<?= Page::e(Url::to($path)) ?>" class="list-group-item list-group-item-action <?= $active === $key ? 'active' : '' ?>">
            <i class="bi <?= $icon ?> me-2"></i><?= Page::e($label) ?>
        </a>
    <?php endforeach; ?>
    <button type="button" id="mf-logout-btn" class="list-group-item list-group-item-action text-danger">
        <i class="bi bi-box-arrow-right me-2"></i>Sign Out
    </button>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', () => {
    const b = document.getElementById('mf-logout-btn');
    if (b) b.addEventListener('click', async () => {
        try { await MFApi.post('api/auth/logout.php', {}); } catch (e) {}
        location.href = MFApi.url('/');
    });
});
</script>
