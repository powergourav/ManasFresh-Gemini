<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Settings;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\SettingsService;

$admin = AdminPage::boot(true);
$tabs = [
    'general' => 'General',
    'gst' => 'Seller & GST',
    'payments' => 'Payments',
    'partial' => 'Partial Advance',
    'wallet' => 'Wallet',
    'otp' => 'OTP',
    'email' => 'Email (SMTP)',
    'retention' => 'Retention',
    'legal' => 'Legal & Grievance',
];
$tab = isset($tabs[$_GET['tab'] ?? 'general']) ? (string) ($_GET['tab'] ?? 'general') : 'general';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $postTab = (string) ($_POST['_tab'] ?? 'general');
    unset($_POST['_csrf_token'], $_POST['_tab']);
    // Handle unchecked checkboxes explicitly per tab
    $boolMap = [
        'general' => ['customer_panel_enabled', 'whatsapp_enabled'],
        'gst' => ['gst_enabled', 'allow_interstate_without_gstin'],
        'payments' => ['wallet_enabled', 'upi_enabled', 'bank_enabled', 'cod_enabled'],
        'partial' => ['partial_advance_enabled', 'partial_advance_required_for_cod'],
        'wallet' => ['wallet_withdrawal_enabled'],
        'email' => ['smtp_enabled'],
    ];
    foreach ($boolMap[$postTab] ?? [] as $bk) {
        $_POST[$bk] = !empty($_POST[$bk]) ? '1' : '0';
    }
    try {
        $warnings = SettingsService::saveBatch($_POST, (int) $admin['id'], (string) $admin['name']);
        AdminPage::flash($warnings ? 'warning' : 'success', $warnings ? 'Saved with warnings: ' . implode(' ', $warnings) : 'Settings saved successfully.');
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('settings.php?tab=' . rawurlencode($postTab));
}

$g = static fn(string $k): string => AdminPage::e(Settings::get($k, ''));
$chk = static fn(string $k): string => Settings::getBool($k, false) ? 'checked' : '';
$opt = static fn(string $k, string $v): string => Settings::get($k, '') === $v ? 'selected' : '';

ob_start();
?>
<ul class="nav nav-tabs mb-3 small">
    <?php foreach ($tabs as $tk => $tl): ?>
        <li class="nav-item"><a class="nav-link <?= $tab === $tk ? 'active fw-semibold' : '' ?>" href="?tab=<?= $tk ?>"><?= AdminPage::e($tl) ?></a></li>
    <?php endforeach; ?>
</ul>

<form method="post" class="mfa-card p-4">
    <?= Csrf::inputField() ?>
    <input type="hidden" name="_tab" value="<?= AdminPage::e($tab) ?>">
    <div class="row g-3">
    <?php if ($tab === 'general'): ?>
        <div class="col-md-6"><label class="form-label small">Site Name</label><input class="form-control form-control-sm" name="site_name" value="<?= $g('site_name') ?>"></div>
        <div class="col-md-6"><label class="form-label small">Tagline</label><input class="form-control form-control-sm" name="site_tagline" value="<?= $g('site_tagline') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Contact Email</label><input class="form-control form-control-sm" name="site_email" value="<?= $g('site_email') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Contact Phone</label><input class="form-control form-control-sm" name="site_phone" value="<?= $g('site_phone') ?>"></div>
        <div class="col-md-4"><label class="form-label small">WhatsApp Order Number</label><input class="form-control form-control-sm" name="whatsapp_number" value="<?= $g('whatsapp_number') ?>" placeholder="Blank = Contact Phone"></div>
        <div class="col-md-4"><label class="form-label small">Timezone</label><input class="form-control form-control-sm" name="timezone" value="<?= $g('timezone') ?>"></div>
        <div class="col-md-8"><label class="form-label small">Contact Address (site_address)</label><input class="form-control form-control-sm" name="site_address" value="<?= $g('site_address') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Low Stock Threshold</label><input class="form-control form-control-sm" type="number" name="low_stock_threshold" value="<?= $g('low_stock_threshold') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Volumetric Divisor</label><input class="form-control form-control-sm" type="number" name="volumetric_divisor" value="<?= $g('volumetric_divisor') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Weight Rounding</label><select class="form-select form-select-sm" name="weight_rounding_mode"><option value="next_0_5kg" <?= $opt('weight_rounding_mode','next_0_5kg') ?>>next_0_5kg</option><option value="next_1kg" <?= $opt('weight_rounding_mode','next_1kg') ?>>next_1kg</option><option value="next_0_1kg" <?= $opt('weight_rounding_mode','next_0_1kg') ?>>next_0_1kg</option></select></div>
        <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="customer_panel_enabled" value="1" <?= $chk('customer_panel_enabled') ?>><label class="form-check-label small">Customer panel enabled</label></div></div>
        <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="whatsapp_enabled" value="1" <?= Settings::get('whatsapp_enabled', '1') !== '0' ? 'checked' : '' ?>><label class="form-check-label small">Show WhatsApp Order Connect links (Pan-India Shipping)</label></div></div>

    <?php elseif ($tab === 'gst'): ?>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="gst_enabled" value="1" <?= $chk('gst_enabled') ?>><label class="form-check-label small fw-semibold">Enable GST calculation (requires valid seller GSTIN)</label></div></div>
        <div class="col-md-6"><label class="form-label small">Seller Legal Name</label><input class="form-control form-control-sm" name="seller_legal_name" value="<?= $g('seller_legal_name') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Seller GSTIN</label><input class="form-control form-control-sm" name="seller_gstin" maxlength="15" value="<?= $g('seller_gstin') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Invoice Prefix (1–3 A-Z)</label><input class="form-control form-control-sm" name="invoice_prefix" maxlength="3" value="<?= $g('invoice_prefix') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Seller State</label><select class="form-select form-select-sm" name="seller_state_code"><option value="">Select</option><?php foreach (IndianStates::list() as $st): ?><option value="<?= AdminPage::e($st['code']) ?>" <?= $opt('seller_state_code', $st['code']) ?>><?= AdminPage::e($st['code'] . ' — ' . $st['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-4"><label class="form-label small">Shipping GST Mode</label><select class="form-select form-select-sm" name="shipping_gst_mode"><option value="principal_rate" <?= $opt('shipping_gst_mode','principal_rate') ?>>principal_rate (composite)</option><option value="none" <?= $opt('shipping_gst_mode','none') ?>>none (0%)</option></select></div>
        <div class="col-md-4"><label class="form-label small">E-Way Bill Threshold (₹)</label><input class="form-control form-control-sm" type="number" name="eway_bill_threshold" value="<?= $g('eway_bill_threshold') ?>"></div>
        <div class="col-12"><label class="form-label small">Seller Legal Address</label><input class="form-control form-control-sm" name="seller_address" value="<?= $g('seller_address') ?>"></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="allow_interstate_without_gstin" value="1" <?= $chk('allow_interstate_without_gstin') ?>><label class="form-check-label small">Allow inter-state orders without GSTIN</label></div></div>

    <?php elseif ($tab === 'payments'): ?>
        <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="wallet_enabled" value="1" <?= $chk('wallet_enabled') ?>><label class="form-check-label small">Wallet Enabled</label></div></div>
        <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="upi_enabled" value="1" <?= $chk('upi_enabled') ?>><label class="form-check-label small">UPI Enabled</label></div></div>
        <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="bank_enabled" value="1" <?= $chk('bank_enabled') ?>><label class="form-check-label small">Bank Transfer Enabled</label></div></div>
        <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="cod_enabled" value="1" <?= $chk('cod_enabled') ?>><label class="form-check-label small">COD Enabled</label></div></div>
        <div class="col-md-4"><label class="form-label small">UPI ID</label><input class="form-control form-control-sm" name="upi_id" value="<?= $g('upi_id') ?>"></div>
        <div class="col-md-4"><label class="form-label small">UPI Payee Name</label><input class="form-control form-control-sm" name="upi_payee_name" value="<?= $g('upi_payee_name') ?>"></div>
        <div class="col-md-4"><label class="form-label small">UPI Number</label><input class="form-control form-control-sm" name="upi_number" value="<?= $g('upi_number') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Bank Name</label><input class="form-control form-control-sm" name="bank_name" value="<?= $g('bank_name') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Account Holder Name</label><input class="form-control form-control-sm" name="bank_account_name" value="<?= $g('bank_account_name') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Account Number</label><input class="form-control form-control-sm" name="bank_account_number" value="<?= $g('bank_account_number') ?>"></div>
        <div class="col-md-4"><label class="form-label small">IFSC</label><input class="form-control form-control-sm" name="bank_ifsc" value="<?= $g('bank_ifsc') ?>"></div>
        <div class="col-md-4"><label class="form-label small">COD Max Order Amount (0 = no limit)</label><input class="form-control form-control-sm" type="number" name="cod_max_order_amount" value="<?= $g('cod_max_order_amount') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Unpaid Expiry (hours)</label><input class="form-control form-control-sm" type="number" name="unpaid_order_expiry_hours" value="<?= $g('unpaid_order_expiry_hours') ?>"></div>

    <?php elseif ($tab === 'partial'): ?>
        <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="partial_advance_enabled" value="1" <?= $chk('partial_advance_enabled') ?>><label class="form-check-label small fw-semibold">Enable Partial Advance</label></div></div>
        <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="partial_advance_required_for_cod" value="1" <?= $chk('partial_advance_required_for_cod') ?>><label class="form-check-label small">Require Partial Advance for all COD orders</label></div></div>
        <div class="col-md-3"><label class="form-label small">Type</label><select class="form-select form-select-sm" name="partial_advance_type"><option value="percent" <?= $opt('partial_advance_type','percent') ?>>percent</option><option value="fixed" <?= $opt('partial_advance_type','fixed') ?>>fixed</option></select></div>
        <div class="col-md-3"><label class="form-label small">Value (% 1-90 or ₹)</label><input class="form-control form-control-sm" type="number" name="partial_advance_value" value="<?= $g('partial_advance_value') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Min Advance (₹)</label><input class="form-control form-control-sm" type="number" name="partial_advance_min_amount" value="<?= $g('partial_advance_min_amount') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Min Order Value (₹)</label><input class="form-control form-control-sm" type="number" name="partial_advance_min_order_value" value="<?= $g('partial_advance_min_order_value') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Balance Modes</label><select class="form-select form-select-sm" name="partial_advance_balance_modes"><option value="cod" <?= $opt('partial_advance_balance_modes','cod') ?>>cod</option><option value="online" <?= $opt('partial_advance_balance_modes','online') ?>>online</option><option value="both" <?= $opt('partial_advance_balance_modes','both') ?>>both</option></select></div>
        <div class="col-md-4"><label class="form-label small">RTO Deduction</label><select class="form-select form-select-sm" name="partial_advance_rto_deduction"><option value="shipping_cost" <?= $opt('partial_advance_rto_deduction','shipping_cost') ?>>shipping_cost</option><option value="none" <?= $opt('partial_advance_rto_deduction','none') ?>>none</option></select></div>
        <div class="col-md-4"><label class="form-label small">Online Balance Due (days)</label><input class="form-control form-control-sm" type="number" name="partial_balance_due_days" value="<?= $g('partial_balance_due_days') ?>"></div>
        <div class="col-12"><label class="form-label small">Policy Text (sanitized HTML)</label><textarea class="form-control form-control-sm" name="partial_advance_policy_text" rows="3"><?= $g('partial_advance_policy_text') ?></textarea></div>
        <div class="col-12"><div class="border rounded p-3 bg-light small"><strong>Live Calculator:</strong> Enter sample order ₹ <input type="number" id="pa-calc-amount" value="1120" style="width:100px" class="form-control form-control-sm d-inline-block mx-2"> &rarr; <span id="pa-calc-result" class="fw-semibold text-success"></span></div></div>

    <?php elseif ($tab === 'wallet'): ?>
        <div class="col-md-4"><label class="form-label small">Min Top-Up (₹)</label><input class="form-control form-control-sm" type="number" name="wallet_min_addition" value="<?= $g('wallet_min_addition') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Max Top-Up (₹)</label><input class="form-control form-control-sm" type="number" name="wallet_max_addition" value="<?= $g('wallet_max_addition') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Min Withdrawal (₹)</label><input class="form-control form-control-sm" type="number" name="wallet_min_withdrawal" value="<?= $g('wallet_min_withdrawal') ?>"></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="wallet_withdrawal_enabled" value="1" <?= $chk('wallet_withdrawal_enabled') ?>><label class="form-check-label small">Allow wallet withdrawals</label></div></div>

    <?php elseif ($tab === 'otp'): ?>
        <div class="col-md-4"><label class="form-label small">OTP Mode</label><select class="form-select form-select-sm" name="otp_mode"><option value="disabled" <?= $opt('otp_mode','disabled') ?>>disabled</option><option value="dummy" <?= $opt('otp_mode','dummy') ?>>dummy (dev only)</option><option value="sms_webhook" <?= $opt('otp_mode','sms_webhook') ?>>sms_webhook</option><option value="firebase" <?= $opt('otp_mode','firebase') ?>>firebase</option></select></div>
        <div class="col-md-4"><label class="form-label small">Dummy OTP (leave blank to keep)</label><input class="form-control form-control-sm" type="password" name="dummy_otp" placeholder="••••••" autocomplete="new-password"></div>
        <div class="col-md-4"><label class="form-label small">Expiry (minutes)</label><input class="form-control form-control-sm" type="number" name="otp_expiry_minutes" value="<?= $g('otp_expiry_minutes') ?>"></div>
        <div class="col-md-6"><label class="form-label small">SMS Webhook URL</label><input class="form-control form-control-sm" name="sms_webhook_url" value="<?= $g('sms_webhook_url') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Webhook Token (blank=keep)</label><input class="form-control form-control-sm" type="password" name="sms_webhook_token" autocomplete="new-password"></div>
        <div class="col-md-3"><label class="form-label small">Sender ID</label><input class="form-control form-control-sm" name="sms_sender_id" value="<?= $g('sms_sender_id') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Firebase API Key (public)</label><input class="form-control form-control-sm" name="firebase_web_api_key" value="<?= $g('firebase_web_api_key') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Firebase Auth Domain</label><input class="form-control form-control-sm" name="firebase_auth_domain" value="<?= $g('firebase_auth_domain') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Firebase Project ID</label><input class="form-control form-control-sm" name="firebase_project_id" value="<?= $g('firebase_project_id') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Firebase App ID</label><input class="form-control form-control-sm" name="firebase_app_id" value="<?= $g('firebase_app_id') ?>"></div>

    <?php elseif ($tab === 'email'): ?>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="smtp_enabled" value="1" <?= $chk('smtp_enabled') ?>><label class="form-check-label small fw-semibold">Enable SMTP Email Sending</label></div></div>
        <div class="col-md-5"><label class="form-label small">SMTP Host</label><input class="form-control form-control-sm" name="smtp_host" value="<?= $g('smtp_host') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Port</label><input class="form-control form-control-sm" type="number" name="smtp_port" value="<?= $g('smtp_port') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Encryption</label><select class="form-select form-select-sm" name="smtp_encryption"><option value="tls" <?= $opt('smtp_encryption','tls') ?>>tls</option><option value="ssl" <?= $opt('smtp_encryption','ssl') ?>>ssl</option><option value="none" <?= $opt('smtp_encryption','none') ?>>none</option></select></div>
        <div class="col-md-4"><label class="form-label small">Username</label><input class="form-control form-control-sm" name="smtp_username" value="<?= $g('smtp_username') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Password (blank=keep)</label><input class="form-control form-control-sm" type="password" name="smtp_password" autocomplete="new-password"></div>
        <div class="col-md-4"><label class="form-label small">Admin Alert Email</label><input class="form-control form-control-sm" name="admin_notification_email" value="<?= $g('admin_notification_email') ?>"></div>
        <div class="col-md-6"><label class="form-label small">From Email</label><input class="form-control form-control-sm" name="smtp_from_email" value="<?= $g('smtp_from_email') ?>"></div>
        <div class="col-md-6"><label class="form-label small">From Name</label><input class="form-control form-control-sm" name="smtp_from_name" value="<?= $g('smtp_from_name') ?>"></div>

    <?php elseif ($tab === 'retention'): ?>
        <?php foreach (['retention_otp_days'=>'OTP Days','retention_temp_upload_hours'=>'Temp Upload Hours','retention_proof_days'=>'Proof Days (GST min 2190)','retention_payout_details_days'=>'Payout Details Days','retention_email_days'=>'Email Logs Days','retention_audit_days'=>'Audit Logs Days'] as $rk => $rl): ?>
            <div class="col-md-4"><label class="form-label small"><?= AdminPage::e($rl) ?></label><input class="form-control form-control-sm" type="number" name="<?= $rk ?>" value="<?= $g($rk) ?>"></div>
        <?php endforeach; ?>

    <?php elseif ($tab === 'legal'): ?>
        <div class="col-md-4"><label class="form-label small">Grievance Officer Name</label><input class="form-control form-control-sm" name="grievance_officer_name" value="<?= $g('grievance_officer_name') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Grievance Officer Email</label><input class="form-control form-control-sm" name="grievance_officer_email" value="<?= $g('grievance_officer_email') ?>"></div>
        <div class="col-md-4"><label class="form-label small">Grievance Officer Phone</label><input class="form-control form-control-sm" name="grievance_officer_phone" value="<?= $g('grievance_officer_phone') ?>"></div>
    <?php endif; ?>
    </div>
    <div class="mt-4"><button class="btn btn-dark px-4">Save <?= AdminPage::e($tabs[$tab]) ?> Settings</button></div>
</form>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Store Settings';
$activeNav = 'settings';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
