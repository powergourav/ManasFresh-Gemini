<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\ManualOrder;

$admin = AdminPage::boot(true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    try {
        $result = ManualOrder::create($_POST, (int) $admin['id'], (string) $admin['name']);
        $msg = 'Order ' . $result['order_number'] . ' created (Total: ' . Money::formatInr(Money::toPaise($result['final_amount'])) . ').';
        if (!empty($result['receipt_number'])) {
            $msg .= ' Receipt ' . $result['receipt_number'] . ' issued.';
        }
        AdminPage::flash('success', $msg);
        AdminPage::redirect('order.php?id=' . (int) $result['order_id']);
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
        AdminPage::redirect('manual-order.php');
    }
}

$buyers = Database::fetchAll(
    "SELECT id, name, phone, email FROM users WHERE is_admin = 0 AND anonymized_at IS NULL AND status = 'active' ORDER BY name ASC, id DESC LIMIT 300"
);
$addressesRaw = Database::fetchAll(
    'SELECT id, user_id, name, phone, address_line1, address_line2, city, state, state_code, pincode, company_name, gstin, is_default
     FROM addresses ORDER BY is_default DESC, id DESC'
);
$addressesByUser = [];
foreach ($addressesRaw as $a) {
    $uid = (int) $a['user_id'];
    $addressesByUser[$uid][] = [
        'id' => (int) $a['id'],
        'label' => trim($a['name'] . ' — ' . $a['address_line1'] . ', ' . $a['city'] . ' (' . $a['pincode'] . ')'),
    ];
}

$products = Database::fetchAll(
    "SELECT id, sku, name, unit_label, price, sale_price, stock, gst_percent
     FROM products WHERE status = 'active' AND stock > 0 ORDER BY name ASC"
);
$productOptions = [];
foreach ($products as $p) {
    $list = Money::toPaise((string) $p['price']);
    $sale = ($p['sale_price'] !== null && (string) $p['sale_price'] !== '') ? Money::toPaise((string) $p['sale_price']) : null;
    $eff = ($sale !== null && $sale > 0 && $sale < $list) ? $sale : $list;
    $productOptions[] = [
        'id' => (int) $p['id'],
        'label' => $p['sku'] . ' — ' . $p['name'] . ($p['unit_label'] ? ' (' . $p['unit_label'] . ')' : '') . ' — ₹' . Money::toDecimal($eff) . ' [Stock: ' . (int) $p['stock'] . ']',
        'price' => Money::toDecimal($eff),
        'stock' => (int) $p['stock'],
    ];
}

$paType = Settings::get('partial_advance_type', 'percent');
$paValue = Settings::get('partial_advance_value', '20');
$paMinAdv = Settings::get('partial_advance_min_amount', '100');

$moData = [
    'addressesByUser' => $addressesByUser,
    'products' => $productOptions,
    'partialAdvance' => [
        'type' => $paType,
        'value' => (float) $paValue,
        'minAmount' => (float) $paMinAdv,
    ],
];

$preselectUser = (int) ($_GET['user_id'] ?? 0);

ob_start();
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <p class="small text-muted mb-0">
        Record orders received on <strong>WhatsApp, Phone, Instagram, or Walk-in</strong> for repeat or new buyers. Stock, GST, Receipts (<code>MFP/...</code>) &amp; Tax Invoices (<code>MFI/...</code>) are handled automatically.
    </p>
    <a href="orders.php" class="btn btn-sm btn-outline-secondary">&larr; Back to Orders</a>
</div>

<script type="application/json" id="mo-data"><?= json_encode($moData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>

<form method="post" id="mo-form" class="row g-3">
    <?= Csrf::inputField() ?>

    <!-- 1. Source & Buyer -->
    <div class="col-lg-6">
        <div class="mfa-card p-3 h-100">
            <h2 class="h6 fw-semibold mb-3"><i class="bi bi-person-lines-fill me-1 text-success"></i>1. Order Source &amp; Buyer</h2>
            <div class="row g-2">
                <div class="col-md-5">
                    <label class="form-label small">Order Source</label>
                    <select class="form-select form-select-sm" name="source">
                        <?php foreach (ManualOrder::SOURCES as $src): ?>
                            <option value="<?= AdminPage::e($src) ?>"><?= AdminPage::e($src) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-7 d-flex align-items-end gap-3 pb-1">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="customer_mode" id="mo-mode-existing" value="existing" checked>
                        <label class="form-check-label small fw-semibold" for="mo-mode-existing">Existing Buyer</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="customer_mode" id="mo-mode-new" value="new">
                        <label class="form-check-label small fw-semibold" for="mo-mode-new">New Buyer</label>
                    </div>
                </div>

                <div id="mo-existing-wrap" class="col-12 mt-2">
                    <label class="form-label small">Select Repeat Buyer *</label>
                    <select class="form-select form-select-sm" name="user_id" id="mo-user-select">
                        <option value="">-- Choose buyer --</option>
                        <?php foreach ($buyers as $b):
                            $cnt = count($addressesByUser[(int) $b['id']] ?? []);
                        ?>
                            <option value="<?= (int) $b['id'] ?>" <?= $preselectUser === (int) $b['id'] ? 'selected' : '' ?>>
                                <?= AdminPage::e(($b['name'] ?: 'Buyer #' . $b['id']) . ' — ' . ($b['phone'] ?: 'No phone') . ($cnt > 0 ? " ({$cnt} addr)" : '')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="mo-new-wrap" class="col-12 mt-2 d-none">
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label small">Buyer Full Name *</label>
                            <input class="form-control form-control-sm" name="new_name" placeholder="e.g. Rajesh Patel">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">Mobile (+91) *</label>
                            <input class="form-control form-control-sm" name="new_phone" placeholder="+91 98XXXXXXXX">
                        </div>
                        <div class="col-12">
                            <label class="form-label small">Email (optional, for order updates)</label>
                            <input class="form-control form-control-sm" type="email" name="new_email" placeholder="buyer@example.com">
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 2. Delivery Address -->
    <div class="col-lg-6">
        <div class="mfa-card p-3 h-100">
            <h2 class="h6 fw-semibold mb-3"><i class="bi bi-geo-alt-fill me-1 text-success"></i>2. Delivery Address</h2>
            <div id="mo-saved-addr-wrap" class="mb-2 d-none">
                <label class="form-label small">Saved Address (or choose "Enter new address below")</label>
                <select class="form-select form-select-sm" name="address_id" id="mo-address-select">
                    <option value="0">-- Enter new address below --</option>
                </select>
            </div>
            <div id="mo-new-addr-wrap" class="row g-2">
                <div class="col-md-6">
                    <label class="form-label small">Recipient Name</label>
                    <input class="form-control form-control-sm" name="addr_name" placeholder="Blank = buyer name">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Delivery Phone</label>
                    <input class="form-control form-control-sm" name="addr_phone" placeholder="Blank = buyer phone">
                </div>
                <div class="col-12">
                    <label class="form-label small">Address Line 1 *</label>
                    <input class="form-control form-control-sm" name="addr_line1" placeholder="Flat / House No., Street, Area">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Address Line 2</label>
                    <input class="form-control form-control-sm" name="addr_line2">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Landmark</label>
                    <input class="form-control form-control-sm" name="addr_landmark">
                </div>
                <div class="col-md-4">
                    <label class="form-label small">City *</label>
                    <input class="form-control form-control-sm" name="addr_city">
                </div>
                <div class="col-md-5">
                    <label class="form-label small">State *</label>
                    <select class="form-select form-select-sm" name="addr_state_code">
                        <option value="">Select state</option>
                        <?php foreach (IndianStates::list() as $st): ?>
                            <option value="<?= AdminPage::e($st['code']) ?>"><?= AdminPage::e($st['code'] . ' — ' . $st['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small">Pincode *</label>
                    <input class="form-control form-control-sm" name="addr_pincode" maxlength="6" placeholder="400001">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Company Name (B2B optional)</label>
                    <input class="form-control form-control-sm" name="addr_company">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Buyer GSTIN (optional)</label>
                    <input class="form-control form-control-sm" name="addr_gstin" maxlength="15">
                </div>
                <div class="col-12">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="save_address" value="1" id="mo-save-addr" checked>
                        <label class="form-check-label small" for="mo-save-addr">Save this address to buyer's account for future orders</label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 3. Products -->
    <div class="col-12">
        <div class="mfa-card p-3">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h6 fw-semibold mb-0"><i class="bi bi-basket2-fill me-1 text-success"></i>3. Order Items</h2>
                <button type="button" class="btn btn-sm btn-outline-dark" id="mo-add-item"><i class="bi bi-plus-lg me-1"></i>Add Product</button>
            </div>
            <div id="mo-items-list" class="d-grid gap-2"></div>
            <div class="d-flex justify-content-end mt-3 small">
                <div class="text-end">
                    <div>Items Subtotal (incl. GST): <strong id="mo-subtotal-preview">₹0.00</strong></div>
                    <div class="text-muted">Exact pincode shipping &amp; CGST/SGST/IGST split are computed atomically on save.</div>
                </div>
            </div>
        </div>
    </div>

    <!-- 4. Payment & Shipping -->
    <div class="col-12">
        <div class="mfa-card p-3">
            <h2 class="h6 fw-semibold mb-3"><i class="bi bi-cash-coin me-1 text-success"></i>4. Payment, Advance &amp; Shipping</h2>
            <div class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label small">Payment Plan</label>
                    <select class="form-select form-select-sm" name="payment_plan" id="mo-plan">
                        <option value="full">Full Payment</option>
                        <option value="partial_advance">Partial Advance</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small">Payment Method</label>
                    <select class="form-select form-select-sm" name="payment_method" id="mo-method">
                        <option value="upi">UPI</option>
                        <option value="bank_transfer">Bank Transfer</option>
                        <option value="cod">COD (Full only)</option>
                    </select>
                </div>
                <div class="col-md-3 d-none" id="mo-balance-mode-wrap">
                    <label class="form-label small">Balance Mode</label>
                    <select class="form-select form-select-sm" name="balance_mode">
                        <option value="cod">COD at delivery</option>
                        <option value="online">Online before ship</option>
                    </select>
                </div>
                <div class="col-md-3 d-none" id="mo-custom-adv-wrap">
                    <label class="form-label small">Custom Advance ₹</label>
                    <input class="form-control form-control-sm" type="number" step="1" min="1" name="custom_advance" id="mo-custom-adv" placeholder="Auto (<?= AdminPage::e($paValue . ($paType === 'percent' ? '%' : '₹')) ?>)">
                </div>
                <div class="col-md-3">
                    <label class="form-label small">Custom Shipping ₹</label>
                    <input class="form-control form-control-sm" type="number" step="0.01" min="0" name="custom_shipping" id="mo-custom-ship" placeholder="Blank = Auto">
                </div>
                <div class="col-md-5" id="mo-mark-paid-wrap">
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="checkbox" name="mark_paid" value="1" id="mo-mark-paid" checked>
                        <label class="form-check-label small fw-semibold" for="mo-mark-paid">Payment already received (verify &amp; issue Receipt)</label>
                    </div>
                    <input class="form-control form-control-sm" name="payment_reference" placeholder="UTR / Bank / WhatsApp payment ref">
                </div>
                <div class="col-md-8">
                    <label class="form-label small">Order Notes (saved with source tag)</label>
                    <input class="form-control form-control-sm" name="notes" placeholder="e.g. Confirmed via WhatsApp chat, pack glass jars carefully">
                </div>
                <div class="col-md-4 text-md-end">
                    <div id="mo-estimate-note" class="small text-success fw-semibold mb-1"></div>
                    <button type="submit" class="btn btn-dark px-4"><i class="bi bi-check2-circle me-1"></i>Create Order</button>
                </div>
            </div>
        </div>
    </div>
</form>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'WhatsApp / Manual Order';
$activeNav = 'manual_order';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
