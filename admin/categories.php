<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Validator;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Audit;
use ManasFresh\Services\Upload;

$admin = AdminPage::boot(true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $id = (int) ($_POST['id'] ?? 0);
            $name = Validator::cleanSingleLine((string) ($_POST['name'] ?? ''), 150);
            if ($name === '') {
                throw new RuntimeException('Category name is required.');
            }
            $slug = Validator::slugify((string) (($_POST['slug'] ?? '') ?: $name));
            $parentId = !empty($_POST['parent_id']) && (int) $_POST['parent_id'] !== $id ? (int) $_POST['parent_id'] : null;
            $order = max(0, (int) ($_POST['display_order'] ?? 0));
            $status = in_array((string) ($_POST['status'] ?? 'active'), ['active', 'inactive'], true) ? (string) $_POST['status'] : 'active';
            $image = $id > 0 ? Database::fetchValue('SELECT image FROM categories WHERE id = ?', [$id]) : null;
            if (!empty($_FILES['image']['name'])) {
                $image = Upload::savePublicImage($_FILES['image'], 'categories');
            }
            $description = Validator::cleanText((string) ($_POST['description'] ?? ''), 1000);
            if ($id > 0) {
                Database::execute(
                    'UPDATE categories SET parent_id=?, name=?, slug=?, description=?, image=?, display_order=?, status=? WHERE id=?',
                    [$parentId, $name, $slug, $description !== '' ? $description : null, $image, $order, $status, $id]
                );
                Audit::log((int) $admin['id'], (string) $admin['name'], 'category.updated', 'category', (string) $id, null, ['name' => $name, 'status' => $status]);
            } else {
                Database::execute(
                    'INSERT INTO categories (parent_id, name, slug, description, image, display_order, status) VALUES (?,?,?,?,?,?,?)',
                    [$parentId, $name, $slug, $description !== '' ? $description : null, $image, $order, $status]
                );
                Audit::log((int) $admin['id'], (string) $admin['name'], 'category.created', 'category', (string) Database::lastInsertId(), null, ['name' => $name]);
            }
            AdminPage::flash('success', 'Category saved.');
        } elseif ($action === 'toggle') {
            $id = (int) ($_POST['id'] ?? 0);
            $cur = (string) Database::fetchValue('SELECT status FROM categories WHERE id = ?', [$id]);
            $next = $cur === 'active' ? 'inactive' : 'active';
            Database::execute('UPDATE categories SET status = ? WHERE id = ?', [$next, $id]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'category.toggled', 'category', (string) $id, ['status' => $cur], ['status' => $next]);
            AdminPage::flash('success', 'Category status updated.');
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            $used = (int) Database::fetchValue('SELECT COUNT(*) FROM products WHERE category_id = ?', [$id]);
            if ($used > 0) {
                throw new RuntimeException('Cannot delete category containing products.');
            }
            Database::execute('DELETE FROM categories WHERE id = ?', [$id]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'category.deleted', 'category', (string) $id);
            AdminPage::flash('success', 'Category deleted.');
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('categories.php');
}

$editId = (int) ($_GET['edit'] ?? 0);
$edit = $editId > 0 ? Database::fetchOne('SELECT * FROM categories WHERE id = ?', [$editId]) : null;
$cats = Database::fetchAll('SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS prod_count FROM categories c ORDER BY c.display_order ASC, c.id ASC');
ob_start();
?>
<div class="mfa-card p-3 mb-4">
    <h2 class="h6 fw-semibold mb-2"><?= $edit ? 'Edit Category' : 'Add Category' ?></h2>
    <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end">
        <?= Csrf::inputField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="col-md-3"><label class="form-label small">Name *</label><input class="form-control form-control-sm" name="name" value="<?= AdminPage::e($edit['name'] ?? '') ?>" required></div>
        <div class="col-md-2"><label class="form-label small">Parent</label><select class="form-select form-select-sm" name="parent_id"><option value="">Top-level</option><?php foreach ($cats as $c): if ($edit && (int) $c['id'] === (int) $edit['id']) continue; ?><option value="<?= (int) $c['id'] ?>" <?= (int) ($edit['parent_id'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>><?= AdminPage::e($c['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small">Status</label><select class="form-select form-select-sm" name="status"><option value="active" <?= ($edit['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>active</option><option value="inactive" <?= ($edit['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>inactive</option></select></div>
        <div class="col-md-2"><label class="form-label small">Order</label><input class="form-control form-control-sm" type="number" name="display_order" value="<?= (int) ($edit['display_order'] ?? 0) ?>"></div>
        <div class="col-md-3"><label class="form-label small">Image</label><input class="form-control form-control-sm" type="file" name="image" accept=".jpg,.jpeg,.png,.webp"></div>
        <div class="col-md-10"><label class="form-label small">Description</label><input class="form-control form-control-sm" name="description" value="<?= AdminPage::e($edit['description'] ?? '') ?>" maxlength="500"></div>
        <div class="col-md-2 d-flex gap-1"><button class="btn btn-sm btn-dark flex-grow-1"><?= $edit ? 'Update' : 'Add' ?></button><?php if ($edit): ?><a href="categories.php" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?></div>
    </form>
</div>
<div class="mfa-card p-3 table-responsive"><table class="table table-sm small align-middle mb-0">
    <thead><tr><th>Name</th><th>Slug</th><th>Order</th><th>Products</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($cats as $c): ?><tr>
        <td><div class="d-flex align-items-center gap-2"><?php if (!empty($c['image'])): ?><img src="<?= AdminPage::e(\ManasFresh\Core\Url::image('categories', (string) $c['image'])) ?>" alt="" style="width:36px;height:36px;object-fit:cover;border-radius:6px;flex-shrink:0"><?php endif; ?><div><strong><?= AdminPage::e($c['name']) ?></strong><?php if (!empty($c['description'])): ?><div class="text-muted"><?= AdminPage::e($c['description']) ?></div><?php endif; ?></div></div></td>
        <td><code><?= AdminPage::e($c['slug']) ?></code></td>
        <td><?= (int) $c['display_order'] ?></td>
        <td><?= (int) $c['prod_count'] ?></td>
        <td><span class="badge bg-<?= $c['status'] === 'active' ? 'success' : 'secondary' ?>"><?= AdminPage::e($c['status']) ?></span></td>
        <td><div class="d-flex gap-1">
            <a href="?edit=<?= (int) $c['id'] ?>" class="btn btn-sm btn-outline-primary py-0">Edit</a>
            <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-sm btn-outline-secondary py-0">Toggle</button></form>
            <form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-sm btn-outline-danger py-0" <?= (int) $c['prod_count'] > 0 ? 'disabled' : 'data-confirm="Delete this category?"' ?>>Delete</button></form>
        </div></td>
    </tr><?php endforeach; ?>
    </tbody></table></div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Categories';
$activeNav = 'categories';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
