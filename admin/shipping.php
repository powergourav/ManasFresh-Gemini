<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Validator;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Audit;
use ManasFresh\Services\SettingsService;

$admin = AdminPage::boot(true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'unmapped') {
            $warnings = SettingsService::saveBatch([
                'unmapped_pincode_prepaid' => !empty($_POST['unmapped_pincode_prepaid']) ? '1' : '0',
                'unmapped_pincode_cod_policy' => (string) ($_POST['unmapped_pincode_cod_policy'] ?? 'none'),
            ], (int) $admin['id'], (string) $admin['name']);
            AdminPage::flash($warnings ? 'warning' : 'success', $warnings ? implode(' ', $warnings) : 'Unmapped pincode rules saved.');
        } elseif ($action === 'add_zone') {
            $name = Validator::cleanSingleLine((string) ($_POST['zone_name'] ?? ''), 150);
            if ($name === '') {
                throw new RuntimeException('Zone name is required.');
            }
            $courier = Validator::cleanSingleLine((string) ($_POST['courier_name'] ?? ''), 150) ?: null;
            $eta = Validator::cleanSingleLine((string) ($_POST['estimated_delivery_days'] ?? ''), 50) ?: null;
            Database::execute(
                "INSERT INTO shipping_zones (zone_name, courier_name, estimated_delivery_days, is_fallback, status)
                 VALUES (?, ?, ?, 0, 'active')",
                [$name, $courier, $eta]
            );
            Audit::log((int) $admin['id'], (string) $admin['name'], 'shipping.zone_created', 'shipping_zone', (string) Database::lastInsertId(), null, ['zone_name' => $name]);
            AdminPage::flash('success', 'Shipping zone created. Add at least one active slab below.');
        } elseif ($action === 'toggle_zone') {
            $zid = (int) ($_POST['zone_id'] ?? 0);
            $zone = Database::fetchOne('SELECT * FROM shipping_zones WHERE id = ?', [$zid]);
            if ($zone !== null) {
                if ($zone['status'] === 'active') {
                    if ((int) $zone['is_fallback'] === 1) {
                        throw new RuntimeException('Cannot deactivate the active fallback zone. Assign another active fallback zone first.');
                    }
                    Database::execute("UPDATE shipping_zones SET status = 'inactive' WHERE id = ?", [$zid]);
                } else {
                    Database::execute("UPDATE shipping_zones SET status = 'active' WHERE id = ?", [$zid]);
                }
                Audit::log((int) $admin['id'], (string) $admin['name'], 'shipping.zone_toggled', 'shipping_zone', (string) $zid);
                AdminPage::flash('success', 'Zone status updated.');
            }
        } elseif ($action === 'set_fallback') {
            $zid = (int) $_POST['zone_id'];
            $hasSlab = (int) Database::fetchValue("SELECT COUNT(*) FROM shipping_rates WHERE zone_id = ? AND status = 'active'", [$zid]);
            if ($hasSlab === 0) {
                throw new RuntimeException('Fallback zone must have at least one active rate slab.');
            }
            Database::transaction(static function () use ($zid): void {
                Database::execute('UPDATE shipping_zones SET is_fallback = 0');
                Database::execute("UPDATE shipping_zones SET is_fallback = 1, status = 'active' WHERE id = ?", [$zid]);
            });
            Audit::log((int) $admin['id'], (string) $admin['name'], 'shipping.fallback_changed', 'shipping_zone', (string) $zid);
            AdminPage::flash('success', 'Active fallback zone updated.');
        } elseif ($action === 'toggle_slab') {
            $sid = (int) $_POST['slab_id'];
            $slab = Database::fetchOne('SELECT * FROM shipping_rates WHERE id = ?', [$sid]);
            if ($slab !== null) {
                if ($slab['status'] === 'active') {
                    $otherActive = (int) Database::fetchValue("SELECT COUNT(*) FROM shipping_rates WHERE zone_id = ? AND status = 'active' AND id != ?", [(int) $slab['zone_id'], $sid]);
                    if ($otherActive === 0) {
                        throw new RuntimeException('Cannot disable the last active slab of a zone.');
                    }
                    Database::execute("UPDATE shipping_rates SET status = 'inactive' WHERE id = ?", [$sid]);
                } else {
                    Database::execute("UPDATE shipping_rates SET status = 'active' WHERE id = ?", [$sid]);
                }
                Audit::log((int) $admin['id'], (string) $admin['name'], 'shipping.slab_toggled', 'shipping_rate', (string) $sid);
                AdminPage::flash('success', 'Slab status updated.');
            }
        } elseif ($action === 'add_slab') {
            $zid = (int) ($_POST['zone_id'] ?? 0);
            $slabKg = number_format(max(0.1, (float) ($_POST['slab_kg'] ?? 0)), 2, '.', '');
            $prepaid = number_format(max(0, (float) ($_POST['prepaid_rate'] ?? 0)), 2, '.', '');
            $cod = number_format(max(0, (float) ($_POST['cod_rate'] ?? 0)), 2, '.', '');
            $preEx = number_format(max(0, (float) ($_POST['prepaid_extra_per_kg'] ?? 0)), 2, '.', '');
            $codEx = number_format(max(0, (float) ($_POST['cod_extra_per_kg'] ?? 0)), 2, '.', '');
            $codFee = number_format(max(0, (float) ($_POST['cod_handling_fee'] ?? 0)), 2, '.', '');
            $minChg = number_format(max(0, (float) ($_POST['minimum_shipping_charge'] ?? 0)), 2, '.', '');
            Database::execute(
                "INSERT INTO shipping_rates (zone_id, slab_kg, prepaid_rate, cod_rate, prepaid_extra_per_kg, cod_extra_per_kg, cod_handling_fee, minimum_shipping_charge, status)
                 VALUES (?,?,?,?,?,?,?,?,'active')
                 ON DUPLICATE KEY UPDATE prepaid_rate=VALUES(prepaid_rate), cod_rate=VALUES(cod_rate), prepaid_extra_per_kg=VALUES(prepaid_extra_per_kg), cod_extra_per_kg=VALUES(cod_extra_per_kg), cod_handling_fee=VALUES(cod_handling_fee), minimum_shipping_charge=VALUES(minimum_shipping_charge), status='active'",
                [$zid, $slabKg, $prepaid, $cod, $preEx, $codEx, $codFee, $minChg]
            );
            Audit::log((int) $admin['id'], (string) $admin['name'], 'shipping.slab_saved', 'shipping_rate', $zid . ':' . $slabKg, null, ['prepaid' => $prepaid, 'cod' => $cod]);
            AdminPage::flash('success', 'Shipping slab saved.');
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('shipping.php');
}

$zones = Database::fetchAll('SELECT * FROM shipping_zones ORDER BY id ASC');
$slabs = Database::fetchAll('SELECT r.*, z.zone_name FROM shipping_rates r INNER JOIN shipping_zones z ON z.id = r.zone_id ORDER BY r.zone_id ASC, r.slab_kg ASC');
$unmappedCod = Settings::get('unmapped_pincode_cod_policy', 'none');
$codEnabled = Settings::getBool('cod_enabled', false);
$partialEnabled = Settings::getBool('partial_advance_enabled', false);

ob_start();
?>
<div class="mfa-card p-3 mb-4">
    <h2 class="h6 fw-semibold mb-2">Unmapped Pincodes (List में न होने वाले pincodes)</h2>
    <?php if (in_array($unmappedCod, ['full', 'advance_only'], true) && !$codEnabled): ?>
        <div class="alert alert-warning py-2 small">Warning: COD is currently disabled in Settings, so <code><?= AdminPage::e($unmappedCod) ?></code> will not be visible to customers.</div>
    <?php elseif ($unmappedCod === 'advance_only' && !$partialEnabled): ?>
        <div class="alert alert-warning py-2 small">Warning: Partial Advance is currently disabled in Settings, so <code>advance_only</code> will not be visible to customers.</div>
    <?php endif; ?>
    <form method="post" class="row g-2 align-items-end">
        <?= Csrf::inputField() ?><input type="hidden" name="action" value="unmapped">
        <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" name="unmapped_pincode_prepaid" value="1" id="um-pre" <?= Settings::getBool('unmapped_pincode_prepaid', true) ? 'checked' : '' ?>><label class="form-check-label small" for="um-pre">Allow Full Prepaid (Wallet/UPI/Bank)</label></div></div>
        <div class="col-md-4"><label class="form-label small mb-1">Unmapped COD Policy</label><select class="form-select form-select-sm" name="unmapped_pincode_cod_policy"><?php foreach (['none','advance_only','full'] as $pol): ?><option value="<?= $pol ?>" <?= $unmappedCod === $pol ? 'selected' : '' ?>><?= $pol ?></option><?php endforeach; ?></select></div>
        <div class="col-md-4"><button class="btn btn-sm btn-dark">Save Unmapped Rules</button></div>
    </form>
</div>

<div class="mfa-card p-3 mb-4">
    <h2 class="h6 fw-semibold mb-2">Shipping Zones</h2>
    <form method="post" class="row g-2 mb-3 align-items-end">
        <?= Csrf::inputField() ?><input type="hidden" name="action" value="add_zone">
        <div class="col-md-4"><label class="form-label small">New Zone Name *</label><input class="form-control form-control-sm" name="zone_name" required></div>
        <div class="col-md-3"><label class="form-label small">Courier Name</label><input class="form-control form-control-sm" name="courier_name"></div>
        <div class="col-md-3"><label class="form-label small">Est. Delivery Days</label><input class="form-control form-control-sm" name="estimated_delivery_days" placeholder="3-5 days"></div>
        <div class="col-md-2"><button class="btn btn-sm btn-dark w-100">Add Zone</button></div>
    </form>
    <div class="table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Zone</th><th>Courier</th><th>ETA</th><th>Status</th><th>Fallback</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($zones as $z): ?><tr>
            <td><strong><?= AdminPage::e($z['zone_name']) ?></strong></td>
            <td><?= AdminPage::e($z['courier_name']) ?></td>
            <td><?= AdminPage::e($z['estimated_delivery_days']) ?></td>
            <td><span class="badge bg-<?= $z['status'] === 'active' ? 'success' : 'secondary' ?>"><?= AdminPage::e($z['status']) ?></span></td>
            <td><?= $z['is_fallback'] ? '<span class="badge bg-primary">Active Fallback</span>' : '—' ?></td>
            <td class="d-flex gap-1">
                <?php if (!$z['is_fallback']): ?>
                    <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="set_fallback"><input type="hidden" name="zone_id" value="<?= (int) $z['id'] ?>"><button class="btn btn-sm btn-outline-primary py-0">Make Fallback</button></form>
                    <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="toggle_zone"><input type="hidden" name="zone_id" value="<?= (int) $z['id'] ?>"><button class="btn btn-sm btn-outline-secondary py-0"><?= $z['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button></form>
                <?php endif; ?>
            </td>
        </tr><?php endforeach; ?>
    </tbody></table></div>
</div>

<div class="mfa-card p-3 mb-4">
    <h2 class="h6 fw-semibold mb-2">Add / Update Rate Slab</h2>
    <form method="post" class="row g-2 align-items-end">
        <?= Csrf::inputField() ?><input type="hidden" name="action" value="add_slab">
        <div class="col-md-3"><label class="form-label small">Zone *</label><select class="form-select form-select-sm" name="zone_id" required><?php foreach ($zones as $z): ?><option value="<?= (int) $z['id'] ?>"><?= AdminPage::e($z['zone_name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-1"><label class="form-label small">Slab kg</label><input class="form-control form-control-sm" type="number" step="0.1" min="0.1" name="slab_kg" value="2.0" required></div>
        <div class="col-md-2"><label class="form-label small">Prepaid ₹</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="prepaid_rate" value="60.00" required></div>
        <div class="col-md-2"><label class="form-label small">COD ₹</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="cod_rate" value="90.00" required></div>
        <div class="col-md-1"><label class="form-label small">Pre+/kg</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="prepaid_extra_per_kg" value="25.00" required></div>
        <div class="col-md-1"><label class="form-label small">COD+/kg</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="cod_extra_per_kg" value="35.00" required></div>
        <div class="col-md-1"><label class="form-label small">COD Fee</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="cod_handling_fee" value="30.00" required></div>
        <div class="col-md-1"><label class="form-label small">Min ₹</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="minimum_shipping_charge" value="60.00" required></div>
        <div class="col-12"><button class="btn btn-sm btn-dark">Save Rate Slab</button></div>
    </form>
</div>

<div class="mfa-card p-3 table-responsive">
    <h2 class="h6 fw-semibold mb-2">Existing Rate Slabs</h2>
    <table class="table table-sm small align-middle mb-0"><thead><tr><th>Zone</th><th>Slab (kg)</th><th>Prepaid</th><th>COD</th><th>COD Fee</th><th>Min</th><th>Status</th><th></th></tr></thead><tbody>
        <?php foreach ($slabs as $r): ?><tr><td><?= AdminPage::e($r['zone_name']) ?></td><td><?= AdminPage::e($r['slab_kg']) ?></td><td>₹<?= AdminPage::e($r['prepaid_rate']) ?> (+<?= AdminPage::e($r['prepaid_extra_per_kg']) ?>/kg)</td><td>₹<?= AdminPage::e($r['cod_rate']) ?> (+<?= AdminPage::e($r['cod_extra_per_kg']) ?>/kg)</td><td>₹<?= AdminPage::e($r['cod_handling_fee']) ?></td><td>₹<?= AdminPage::e($r['minimum_shipping_charge']) ?></td><td><?= AdminPage::e($r['status']) ?></td><td><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="toggle_slab"><input type="hidden" name="slab_id" value="<?= (int) $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary py-0">Toggle</button></form></td></tr><?php endforeach; ?>
    </tbody></table>
</div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Shipping Zones & Rates';
$activeNav = 'shipping';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
