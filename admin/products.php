<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Validator;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Audit;
use ManasFresh\Services\HtmlSanitizer;
use ManasFresh\Services\Upload;

$admin = AdminPage::boot(true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $id = (int) ($_POST['id'] ?? 0);
            $name = Validator::cleanSingleLine((string) ($_POST['name'] ?? ''), 190);
            $sku = strtoupper(Validator::cleanSingleLine((string) ($_POST['sku'] ?? ''), 80));
            $slugRaw = trim((string) ($_POST['slug'] ?? ''));
            if ($slugRaw === '' && $id > 0) {
                $slugRaw = (string) (Database::fetchValue('SELECT slug FROM products WHERE id = ?', [$id]) ?? '');
            }
            $slug = Validator::slugify($slugRaw !== '' ? $slugRaw : $name);
            $pricePaise = Money::toPaise((string) ($_POST['price'] ?? '0'));
            $saleRaw = trim((string) ($_POST['sale_price'] ?? ''));
            $salePaise = $saleRaw !== '' ? Money::toPaise($saleRaw) : null;
            if ($salePaise !== null && ($salePaise <= 0 || $salePaise >= $pricePaise)) {
                $salePaise = null;
            }
            $weight = (string) ($_POST['weight'] ?? '0');
            $length = (string) ($_POST['length'] ?? '0');
            $width = (string) ($_POST['width'] ?? '0');
            $height = (string) ($_POST['height'] ?? '0');
            $status = in_array((string) ($_POST['status'] ?? 'draft'), ['active', 'inactive', 'draft'], true) ? (string) $_POST['status'] : 'draft';
            $hsn = trim((string) ($_POST['hsn_code'] ?? ''));
            $gst = number_format((float) ($_POST['gst_percent'] ?? 0), 2, '.', '');

            if ($name === '' || $sku === '') {
                throw new RuntimeException('Product name and SKU are required.');
            }
            if (!Validator::isValidHsn($hsn)) {
                throw new RuntimeException('HSN must be 4, 6, or 8 digits.');
            }
            if (!Validator::isValidGstPercent($gst)) {
                throw new RuntimeException('Invalid GST rate.');
            }
            if ($status === 'active' && ((float) $weight <= 0 || (float) $length <= 0 || (float) $width <= 0 || (float) $height <= 0)) {
                throw new RuntimeException('Active products require weight > 0 and length/width/height > 0.');
            }

            $existingImages = [];
            if ($id > 0) {
                $old = Database::fetchOne('SELECT images FROM products WHERE id = ?', [$id]);
                $existingImages = json_decode((string) ($old['images'] ?? '[]'), true) ?: [];
            }
            if (!empty($_FILES['image']['name']) && count($existingImages) < 8) {
                $existingImages[] = Upload::savePublicImage($_FILES['image'], 'products');
            }

            $params = [
                !empty($_POST['category_id']) ? (int) $_POST['category_id'] : null,
                $sku, $name, $slug,
                Validator::cleanSingleLine((string) ($_POST['unit_label'] ?? ''), 40) ?: null,
                Validator::cleanText((string) ($_POST['short_description'] ?? ''), 500) ?: null,
                HtmlSanitizer::sanitize((string) ($_POST['description'] ?? '')),
                Money::toDecimal($pricePaise),
                $salePaise !== null ? Money::toDecimal($salePaise) : null,
                max(0, (int) ($_POST['stock'] ?? 0)),
                $weight, $length, $width, $height,
                $hsn !== '' ? $hsn : null, $gst,
                json_encode($existingImages),
                $status,
                !empty($_POST['is_featured']) ? 1 : 0,
            ];

            if ($id > 0) {
                $params[] = $id;
                Database::execute(
                    'UPDATE products SET category_id=?, sku=?, name=?, slug=?, unit_label=?, short_description=?, description=?,
                     price=?, sale_price=?, stock=?, weight=?, length=?, width=?, height=?, hsn_code=?, gst_percent=?, images=?, status=?, is_featured=?
                     WHERE id=?',
                    $params
                );
                Audit::log((int) $admin['id'], (string) $admin['name'], 'product.updated', 'product', (string) $id, null, ['name' => $name, 'status' => $status]);
            } else {
                Database::execute(
                    'INSERT INTO products (category_id, sku, name, slug, unit_label, short_description, description,
                     price, sale_price, stock, weight, length, width, height, hsn_code, gst_percent, images, status, is_featured)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    $params
                );
                Audit::log((int) $admin['id'], (string) $admin['name'], 'product.created', 'product', (string) Database::lastInsertId(), null, ['name' => $name, 'sku' => $sku]);
            }
            AdminPage::flash('success', 'Product saved.');
        } elseif ($action === 'stock') {
            $id = (int) ($_POST['id'] ?? 0);
            $newStock = max(0, (int) ($_POST['stock'] ?? 0));
            $oldStock = Database::fetchValue('SELECT stock FROM products WHERE id = ?', [$id]);
            Database::execute('UPDATE products SET stock = ? WHERE id = ?', [$newStock, $id]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'product.stock_adjusted', 'product', (string) $id, ['stock' => $oldStock], ['stock' => $newStock]);
            AdminPage::flash('success', 'Stock updated.');
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            $ordered = (int) Database::fetchValue('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$id]);
            if ($ordered > 0) {
                Database::execute("UPDATE products SET status = 'inactive' WHERE id = ?", [$id]);
                Audit::log((int) $admin['id'], (string) $admin['name'], 'product.deactivated', 'product', (string) $id, null, ['reason' => 'has_orders']);
                AdminPage::flash('warning', 'Product has existing orders so it was set to inactive instead of deleted.');
            } else {
                Database::execute('DELETE FROM products WHERE id = ?', [$id]);
                Audit::log((int) $admin['id'], (string) $admin['name'], 'product.deleted', 'product', (string) $id);
                AdminPage::flash('success', 'Product deleted.');
            }
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('products.php');
}

$lowStockOnly = !empty($_GET['low_stock']);
$q = trim((string) ($_GET['q'] ?? ''));
$catFilter = (int) ($_GET['category_id'] ?? 0);
$statusFilter = in_array((string) ($_GET['status'] ?? ''), ['active', 'draft', 'inactive'], true) ? (string) $_GET['status'] : '';
$threshold = Settings::getInt('low_stock_threshold', 5);
$categories = Database::fetchAll('SELECT id, name FROM categories ORDER BY name ASC');
$editId = (int) ($_GET['edit'] ?? 0);
$edit = $editId > 0 ? Database::fetchOne('SELECT * FROM products WHERE id = ?', [$editId]) : null;
$where = [];
$whereParams = [];
if ($lowStockOnly) {
    $where[] = "p.status = 'active' AND p.stock <= {$threshold}";
}
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = '(p.name LIKE ? OR p.sku LIKE ?)';
    $whereParams[] = $like;
    $whereParams[] = $like;
}
if ($catFilter > 0) {
    $where[] = 'p.category_id = ?';
    $whereParams[] = $catFilter;
}
if ($statusFilter !== '') {
    $where[] = 'p.status = ?';
    $whereParams[] = $statusFilter;
}
$whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
$products = Database::fetchAll(
    'SELECT p.*, c.name AS cat_name FROM products p LEFT JOIN categories c ON c.id = p.category_id'
    . $whereSql
    . ' ORDER BY p.id DESC LIMIT 200',
    $whereParams
);

ob_start();
?>
<div class="mfa-card p-3 mb-4">
    <h2 class="h6 fw-semibold mb-3"><?= $edit ? 'Edit Product' : 'Add New Product' ?></h2>
    <form method="post" enctype="multipart/form-data" class="row g-2">
        <?= Csrf::inputField() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="col-md-4"><label class="form-label small">Name *</label><input class="form-control form-control-sm" name="name" value="<?= AdminPage::e($edit['name'] ?? '') ?>" required></div>
        <div class="col-md-2"><label class="form-label small">SKU *</label><input class="form-control form-control-sm" name="sku" value="<?= AdminPage::e($edit['sku'] ?? '') ?>" required></div>
        <div class="col-md-3"><label class="form-label small">Category</label><select class="form-select form-select-sm" name="category_id"><option value="">None</option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) ($edit['category_id'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>><?= AdminPage::e($c['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label small">Unit Label</label><input class="form-control form-control-sm" name="unit_label" value="<?= AdminPage::e($edit['unit_label'] ?? '') ?>" placeholder="500 g, 1 L"></div>
        <div class="col-md-2"><label class="form-label small">MRP ₹ *</label><input class="form-control form-control-sm" type="number" step="0.01" name="price" value="<?= AdminPage::e($edit['price'] ?? '') ?>" required></div>
        <div class="col-md-2"><label class="form-label small">Sale Price ₹</label><input class="form-control form-control-sm" type="number" step="0.01" name="sale_price" value="<?= AdminPage::e($edit['sale_price'] ?? '') ?>"></div>
        <div class="col-md-2"><label class="form-label small">Stock *</label><input class="form-control form-control-sm" type="number" name="stock" value="<?= (int) ($edit['stock'] ?? 0) ?>" required></div>
        <div class="col-md-2"><label class="form-label small">HSN (4/6/8 digits)</label><input class="form-control form-control-sm" name="hsn_code" value="<?= AdminPage::e($edit['hsn_code'] ?? '') ?>"></div>
        <div class="col-md-2"><label class="form-label small">GST %</label><select class="form-select form-select-sm" name="gst_percent"><?php foreach (['0.00','0.25','3.00','5.00','12.00','18.00','28.00','40.00'] as $r): ?><option value="<?= $r ?>" <?= number_format((float) ($edit['gst_percent'] ?? 5), 2, '.', '') === $r ? 'selected' : '' ?>><?= $r ?>%</option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small">Status</label><select class="form-select form-select-sm" name="status"><?php foreach (['active','draft','inactive'] as $s): ?><option value="<?= $s ?>" <?= ($edit['status'] ?? 'active') === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small">Weight (kg) *</label><input class="form-control form-control-sm" type="number" step="0.001" name="weight" value="<?= AdminPage::e($edit['weight'] ?? '0.500') ?>" required></div>
        <div class="col-md-2"><label class="form-label small">L (cm) *</label><input class="form-control form-control-sm" type="number" step="0.01" name="length" value="<?= AdminPage::e($edit['length'] ?? '10') ?>" required></div>
        <div class="col-md-2"><label class="form-label small">W (cm) *</label><input class="form-control form-control-sm" type="number" step="0.01" name="width" value="<?= AdminPage::e($edit['width'] ?? '10') ?>" required></div>
        <div class="col-md-2"><label class="form-label small">H (cm) *</label><input class="form-control form-control-sm" type="number" step="0.01" name="height" value="<?= AdminPage::e($edit['height'] ?? '10') ?>" required></div>
        <div class="col-md-4"><label class="form-label small">Upload Image (JPEG/PNG/WebP)</label><input type="file" class="form-control form-control-sm" name="image" accept=".jpg,.jpeg,.png,.webp"></div>
        <div class="col-md-12"><label class="form-label small">Short Description</label><input class="form-control form-control-sm" name="short_description" value="<?= AdminPage::e($edit['short_description'] ?? '') ?>" maxlength="500"></div>
        <div class="col-md-12"><label class="form-label small">Full Description (HTML sanitized)</label><textarea class="form-control form-control-sm" name="description" rows="2"><?= AdminPage::e($edit['description'] ?? '') ?></textarea></div>
        <?php
        $editImages = $edit ? (json_decode((string) ($edit['images'] ?? '[]'), true) ?: []) : [];
        if ($editImages !== []):
        ?>
            <div class="col-12 d-flex flex-wrap gap-2 align-items-center">
                <span class="small text-muted">Current:</span>
                <?php foreach ($editImages as $ei): ?>
                    <img src="<?= AdminPage::e(\ManasFresh\Core\Url::image('products', (string) $ei)) ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:6px;border:1px solid #ddd">
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="col-12 d-flex gap-3 align-items-center mt-2"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_featured" value="1" id="pf-feat" <?= !empty($edit['is_featured']) ? 'checked' : '' ?>><label class="form-check-label small" for="pf-feat">Featured on home</label></div><button class="btn btn-sm btn-dark">Save Product</button><?php if ($edit): ?><a href="products.php" class="btn btn-sm btn-link">Cancel</a><?php endif; ?></div>
    </form>
</div>

<div class="mfa-card p-3">
    <form method="get" class="row g-2 mb-3 align-items-center">
        <div class="col-md-4"><input class="form-control form-control-sm" name="q" value="<?= AdminPage::e($q) ?>" placeholder="Search name or SKU"></div>
        <div class="col-md-3"><select class="form-select form-select-sm" name="category_id"><option value="">All Categories</option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $catFilter === (int) $c['id'] ? 'selected' : '' ?>><?= AdminPage::e($c['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><select class="form-select form-select-sm" name="status"><option value="">All Status</option><?php foreach (['active','draft','inactive'] as $s): ?><option value="<?= $s ?>" <?= $statusFilter === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3 d-flex gap-2">
            <button class="btn btn-sm btn-dark">Filter</button>
            <?php if ($q !== '' || $catFilter > 0 || $statusFilter !== '' || $lowStockOnly): ?><a href="products.php" class="btn btn-sm btn-link px-1">Clear</a><?php endif; ?>
        </div>
    </form>
    <div class="table-responsive">
    <table class="table table-sm align-middle small mb-0">
        <thead><tr><th>SKU</th><th>Product</th><th>Price</th><th>GST</th><th>Stock (Quick Adjust)</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($products as $p):
            $pImgs = json_decode((string) ($p['images'] ?? '[]'), true) ?: [];
            $pThumb = \ManasFresh\Core\Url::image('products', (string) ($pImgs[0] ?? ''));
        ?>
            <tr>
                <td><code><?= AdminPage::e($p['sku']) ?></code></td>
                <td><div class="d-flex align-items-center gap-2"><img src="<?= AdminPage::e($pThumb) ?>" alt="" style="width:36px;height:36px;object-fit:cover;border-radius:6px;flex-shrink:0"><div><strong><?= AdminPage::e($p['name']) ?></strong><div class="text-muted"><?= AdminPage::e($p['cat_name'] ?: '—') ?></div></div></div></td>
                <td>₹<?= AdminPage::e($p['sale_price'] ?: $p['price']) ?></td>
                <td><?= AdminPage::e($p['gst_percent']) ?>%</td>
                <td><form method="post" class="d-flex gap-1"><?= Csrf::inputField() ?><input type="hidden" name="action" value="stock"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input class="form-control form-control-sm" style="width:70px" type="number" name="stock" value="<?= (int) $p['stock'] ?>"><button class="btn btn-sm btn-outline-dark">Set</button></form></td>
                <td><span class="badge bg-<?= $p['status'] === 'active' ? 'success' : 'secondary' ?>"><?= AdminPage::e($p['status']) ?></span></td>
                <td><div class="d-flex gap-1"><a class="btn btn-sm btn-outline-primary" href="?edit=<?= (int) $p['id'] ?>">Edit</a><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-outline-danger" data-confirm="Delete or deactivate this product?">Del</button></form></div></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($products === []): ?><tr><td colspan="7" class="text-center text-muted py-3">No matching products.</td></tr><?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = $lowStockOnly ? 'Low Stock Products' : 'Products';
$activeNav = 'products';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
