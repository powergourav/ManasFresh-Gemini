<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Validator;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Audit;

$admin = AdminPage::boot(true);
$csvReport = [];

if (($_GET['export'] ?? '') === 'csv') {
    $all = Database::fetchAll('SELECT pincode, zone_id, city, state_code, cod_policy, status FROM pincodes ORDER BY id ASC');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="manasfresh-pincodes.csv"');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fputcsv($out, ['pincode', 'zone_id', 'city', 'state_code', 'cod_policy', 'status']);
        foreach ($all as $row) {
            fputcsv($out, [$row['pincode'], $row['zone_id'] ?? '', $row['city'] ?? '', $row['state_code'] ?? '', $row['cod_policy'], $row['status']]);
        }
        fclose($out);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'upsert') {
            $pin = trim((string) ($_POST['pincode'] ?? ''));
            $sc = trim((string) ($_POST['state_code'] ?? ''));
            $pol = (string) ($_POST['cod_policy'] ?? 'none');
            if (!Validator::isValidPincode($pin)) throw new RuntimeException('Invalid 6-digit pincode.');
            $state = $sc !== '' ? IndianStates::name($sc) : null;
            $zid = !empty($_POST['zone_id']) ? (int) $_POST['zone_id'] : null;
            $city = Validator::cleanSingleLine((string) ($_POST['city'] ?? ''), 120) ?: null;
            $stVal = in_array((string) ($_POST['status'] ?? 'active'), ['active','inactive'], true) ? (string) $_POST['status'] : 'active';
            Database::execute(
                "INSERT INTO pincodes (pincode, zone_id, city, state, state_code, cod_policy, status)
                 VALUES (?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE zone_id=VALUES(zone_id), city=VALUES(city), state=VALUES(state), state_code=VALUES(state_code), cod_policy=VALUES(cod_policy), status=VALUES(status)",
                [$pin, $zid, $city, $state, $sc ?: null, in_array($pol, ['none','full','advance_only'], true) ? $pol : 'none', $stVal]
            );
            Audit::log((int) $admin['id'], (string) $admin['name'], 'pincode.upserted', 'pincode', $pin, null, ['cod_policy' => $pol, 'status' => $stVal]);
            AdminPage::flash('success', "Pincode {$pin} saved.");
            AdminPage::redirect('pincodes.php');
        } elseif ($action === 'toggle') {
            $id = (int) ($_POST['id'] ?? 0);
            $cur = (string) Database::fetchValue('SELECT status FROM pincodes WHERE id = ?', [$id]);
            $next = $cur === 'active' ? 'inactive' : 'active';
            Database::execute('UPDATE pincodes SET status = ? WHERE id = ?', [$next, $id]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'pincode.toggled', 'pincode', (string) $id, ['status' => $cur], ['status' => $next]);
            AdminPage::flash('success', 'Pincode status updated.');
            AdminPage::redirect('pincodes.php');
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            $pin = (string) Database::fetchValue('SELECT pincode FROM pincodes WHERE id = ?', [$id]);
            Database::execute('DELETE FROM pincodes WHERE id = ?', [$id]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'pincode.deleted', 'pincode', $pin ?: (string) $id);
            AdminPage::flash('success', 'Pincode deleted.');
            AdminPage::redirect('pincodes.php');
        } elseif ($action === 'csv' && !empty($_FILES['csv']['tmp_name'])) {
            $fh = fopen((string) $_FILES['csv']['tmp_name'], 'r');
            $lineNo = 0;
            $ok = 0;
            while ($fh !== false && ($row = fgetcsv($fh)) !== false) {
                $lineNo++;
                if ($lineNo === 1 && strtolower(trim((string) ($row[0] ?? ''))) === 'pincode') continue;
                $pin = trim((string) ($row[0] ?? ''));
                $zid = trim((string) ($row[1] ?? ''));
                $city = trim((string) ($row[2] ?? ''));
                $sc = trim((string) ($row[3] ?? ''));
                $pol = strtolower(trim((string) ($row[4] ?? 'none')));
                if (!Validator::isValidPincode($pin)) { $csvReport[] = "Row {$lineNo}: Invalid pincode '{$pin}'"; continue; }
                if ($sc !== '' && !IndianStates::isValidCode($sc)) { $csvReport[] = "Row {$lineNo}: Invalid state_code '{$sc}'"; continue; }
                if (!in_array($pol, ['none','full','advance_only'], true)) { $csvReport[] = "Row {$lineNo}: Invalid cod_policy '{$pol}'"; continue; }
                Database::execute(
                    "INSERT INTO pincodes (pincode, zone_id, city, state, state_code, cod_policy, status)
                     VALUES (?,?,?,?,?,?,'active')
                     ON DUPLICATE KEY UPDATE zone_id=VALUES(zone_id), city=VALUES(city), state=VALUES(state), state_code=VALUES(state_code), cod_policy=VALUES(cod_policy), status='active'",
                    [$pin, $zid !== '' ? (int) $zid : null, $city !== '' ? $city : null, $sc !== '' ? IndianStates::name($sc) : null, $sc !== '' ? $sc : null, $pol]
                );
                $ok++;
            }
            if ($fh !== false) fclose($fh);
            AdminPage::flash('success', "Imported {$ok} pincodes." . ($csvReport ? ' ' . count($csvReport) . ' errors below.' : ''));
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
}

$q = trim((string) ($_GET['q'] ?? ''));
$where = '1=1';
$params = [];
if ($q !== '') {
    $like = '%' . $q . '%';
    $where = '(p.pincode LIKE ? OR p.city LIKE ? OR p.state LIKE ?)';
    $params = [$like, $like, $like];
}
$zones = Database::fetchAll('SELECT id, zone_name FROM shipping_zones ORDER BY id ASC');
$pincodes = Database::fetchAll("SELECT p.*, z.zone_name FROM pincodes p LEFT JOIN shipping_zones z ON z.id = p.zone_id WHERE {$where} ORDER BY p.id DESC LIMIT 200", $params);
ob_start();
?>
<?php if ($csvReport): ?><div class="alert alert-warning small"><?php foreach ($csvReport as $err): ?><div><?= AdminPage::e($err) ?></div><?php endforeach; ?></div><?php endif; ?>
<div class="row g-3 mb-4">
    <div class="col-lg-7"><div class="mfa-card p-3">
        <h2 class="h6 fw-semibold mb-2">Add / Update Single Pincode</h2>
        <form method="post" class="row g-2 align-items-end"><?= Csrf::inputField() ?><input type="hidden" name="action" value="upsert">
            <div class="col-md-3"><label class="form-label small">Pincode *</label><input class="form-control form-control-sm" name="pincode" maxlength="6" required></div>
            <div class="col-md-3"><label class="form-label small">Zone</label><select class="form-select form-select-sm" name="zone_id"><option value="">Fallback</option><?php foreach ($zones as $z): ?><option value="<?= (int) $z['id'] ?>"><?= AdminPage::e($z['zone_name']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><label class="form-label small">State</label><select class="form-select form-select-sm" name="state_code"><option value="">Optional</option><?php foreach (IndianStates::list() as $st): ?><option value="<?= AdminPage::e($st['code']) ?>"><?= AdminPage::e($st['code'] . ' ' . $st['name']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><label class="form-label small">COD Policy</label><select class="form-select form-select-sm" name="cod_policy"><option value="none">none</option><option value="advance_only">advance_only</option><option value="full">full</option></select></div>
            <div class="col-md-4"><label class="form-label small">City</label><input class="form-control form-control-sm" name="city"></div>
            <div class="col-md-4"><label class="form-label small">Status</label><select class="form-select form-select-sm" name="status"><option value="active">active</option><option value="inactive">inactive</option></select></div>
            <div class="col-md-4"><button class="btn btn-sm btn-dark w-100">Save Pincode</button></div>
        </form>
    </div></div>
    <div class="col-lg-5"><div class="mfa-card p-3 h-100">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="h6 fw-semibold mb-0">Bulk CSV Upsert</h2>
            <a class="btn btn-sm btn-outline-secondary py-0" href="?export=csv">Export CSV</a>
        </div>
        <p class="small text-muted mb-2">Columns: <code>pincode,zone_id,city,state_code,cod_policy</code></p>
        <form method="post" enctype="multipart/form-data"><?= Csrf::inputField() ?><input type="hidden" name="action" value="csv"><input type="file" class="form-control form-control-sm mb-2" name="csv" accept=".csv,text/csv" required><button class="btn btn-sm btn-outline-dark">Upload CSV</button></form>
    </div></div>
</div>
<div class="mfa-card p-3">
    <form method="get" class="d-flex gap-2 mb-3 align-items-center" style="max-width:420px">
        <input class="form-control form-control-sm" name="q" value="<?= AdminPage::e($q) ?>" placeholder="Search pincode, city, or state">
        <button class="btn btn-sm btn-dark">Search</button>
        <?php if ($q !== ''): ?><a href="pincodes.php" class="btn btn-sm btn-link px-1">Clear</a><?php endif; ?>
    </form>
    <div class="table-responsive"><table class="table table-sm small align-middle mb-0">
    <thead><tr><th>Pincode</th><th>Zone</th><th>City / State</th><th>COD Policy</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($pincodes as $p): ?><tr><td><code><?= AdminPage::e($p['pincode']) ?></code></td><td><?= AdminPage::e($p['zone_name'] ?: 'Unmapped/Fallback') ?></td><td><?= AdminPage::e(trim(($p['city'] ?? '') . ($p['state'] ? ', ' . $p['state'] : ''))) ?></td><td><?= AdminPage::e($p['cod_policy']) ?></td><td><span class="badge bg-<?= $p['status'] === 'active' ? 'success' : 'secondary' ?>"><?= AdminPage::e($p['status']) ?></span></td><td><div class="d-flex gap-1"><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-outline-secondary py-0">Toggle</button></form><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-outline-danger py-0" data-confirm="Delete pincode <?= AdminPage::e($p['pincode']) ?>?">Del</button></form></div></td></tr><?php endforeach; ?>
    <?php if ($pincodes === []): ?><tr><td colspan="6" class="text-center text-muted py-3">No matching pincodes.</td></tr><?php endif; ?>
    </tbody></table></div>
</div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Pincodes';
$activeNav = 'pincodes';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
