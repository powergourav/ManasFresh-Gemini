<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Url;
use ManasFresh\Core\Validator;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\Audit;
use ManasFresh\Services\Upload;

$admin = AdminPage::boot(true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'add' || $action === 'save') {
            $slideId = (int) ($_POST['id'] ?? 0);
            $title = Validator::cleanSingleLine((string) ($_POST['title'] ?? ''), 190);
            $subtitle = Validator::cleanText((string) ($_POST['subtitle'] ?? ''), 500);
            $btnText = Validator::cleanSingleLine((string) ($_POST['button_text'] ?? ''), 80);
            $link = Url::safeNextPath((string) ($_POST['button_link'] ?? ''), '/products.php');
            $order = (int) ($_POST['display_order'] ?? 0);
            $status = in_array((string) ($_POST['status'] ?? 'active'), ['active', 'inactive'], true) ? (string) $_POST['status'] : 'active';
            if ($title === '') {
                throw new RuntimeException('Slide title is required.');
            }

            if ($slideId > 0) {
                $existing = Database::fetchOne('SELECT image FROM hero_slides WHERE id = ?', [$slideId]);
                if (!$existing) {
                    throw new RuntimeException('Slide not found.');
                }
                $img = !empty($_FILES['image']['name'])
                    ? Upload::savePublicImage($_FILES['image'], 'slides')
                    : (string) $existing['image'];
                Database::execute(
                    'UPDATE hero_slides SET title = ?, subtitle = ?, image = ?, button_text = ?, button_link = ?, display_order = ?, status = ? WHERE id = ?',
                    [$title, $subtitle, $img, $btnText, $link, $order, $status, $slideId]
                );
                Audit::log((int) $admin['id'], (string) $admin['name'], 'slide.updated', 'hero_slide', (string) $slideId, null, ['title' => $title, 'status' => $status, 'display_order' => $order]);
                AdminPage::flash('success', 'Slide updated.');
            } else {
                $img = Upload::savePublicImage($_FILES['image'] ?? [], 'slides');
                Database::execute(
                    'INSERT INTO hero_slides (title, subtitle, image, button_text, button_link, display_order, status) VALUES (?,?,?,?,?,?,?)',
                    [$title, $subtitle, $img, $btnText, $link, $order, $status]
                );
                Audit::log((int) $admin['id'], (string) $admin['name'], 'slide.created', 'hero_slide', (string) Database::lastInsertId(), null, ['title' => $title, 'status' => $status]);
                AdminPage::flash('success', 'Slide added.');
            }
        } elseif ($action === 'toggle') {
            $slideId = (int) ($_POST['id'] ?? 0);
            $cur = (string) Database::fetchValue('SELECT status FROM hero_slides WHERE id = ?', [$slideId]);
            $next = $cur === 'active' ? 'inactive' : 'active';
            Database::execute('UPDATE hero_slides SET status = ? WHERE id = ?', [$next, $slideId]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'slide.toggled', 'hero_slide', (string) $slideId, ['status' => $cur], ['status' => $next]);
            AdminPage::flash('success', 'Slide status updated.');
        } elseif ($action === 'delete') {
            $slideId = (int) ($_POST['id'] ?? 0);
            Database::execute('DELETE FROM hero_slides WHERE id = ?', [$slideId]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'slide.deleted', 'hero_slide', (string) $slideId);
            AdminPage::flash('success', 'Slide removed.');
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('slides.php');
}
$editId = (int) ($_GET['edit'] ?? 0);
$edit = $editId > 0 ? Database::fetchOne('SELECT * FROM hero_slides WHERE id = ?', [$editId]) : null;
$slides = Database::fetchAll('SELECT * FROM hero_slides ORDER BY display_order ASC, id ASC');
ob_start();
?>
<div class="mfa-card p-3 mb-4">
    <h2 class="h6 fw-semibold mb-2"><?= $edit ? 'Edit Hero Slide #' . (int) $edit['id'] : 'Add Hero Slide' ?></h2>
    <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end">
        <?= Csrf::inputField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="col-md-4"><label class="form-label small">Title *</label><input class="form-control form-control-sm" name="title" value="<?= AdminPage::e($edit['title'] ?? '') ?>" required></div>
        <div class="col-md-5"><label class="form-label small">Subtitle</label><input class="form-control form-control-sm" name="subtitle" value="<?= AdminPage::e($edit['subtitle'] ?? '') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Order</label><input class="form-control form-control-sm" type="number" name="display_order" value="<?= (int) ($edit['display_order'] ?? (count($slides) + 1)) ?>"></div>
        <div class="col-md-3"><label class="form-label small">Button Text</label><input class="form-control form-control-sm" name="button_text" value="<?= AdminPage::e($edit['button_text'] ?? 'Shop Now') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Link</label><input class="form-control form-control-sm" name="button_link" value="<?= AdminPage::e($edit['button_link'] ?? '/products.php') ?>"></div>
        <div class="col-md-2"><label class="form-label small">Status</label><select class="form-select form-select-sm" name="status"><option value="active" <?= ($edit['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>active</option><option value="inactive" <?= ($edit['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>inactive</option></select></div>
        <div class="col-md-4"><label class="form-label small">Image <?= $edit ? '(optional to keep current)' : '*' ?></label><input class="form-control form-control-sm" type="file" name="image" accept=".jpg,.jpeg,.png,.webp" <?= $edit ? '' : 'required' ?>></div>
        <div class="col-12 d-flex gap-2 align-items-center mt-2">
            <button class="btn btn-sm btn-dark"><?= $edit ? 'Update Slide' : 'Add Slide' ?></button>
            <?php if ($edit): ?><a href="slides.php" class="btn btn-sm btn-link">Cancel</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="mfa-card p-3 table-responsive"><table class="table table-sm small align-middle mb-0">
    <thead><tr><th>Preview</th><th>Slide</th><th>Button</th><th>Order</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($slides as $s): ?>
        <tr>
            <td style="width:110px"><img src="<?= AdminPage::e(Url::image('slides', (string) $s['image'])) ?>" alt="" style="width:96px;height:54px;object-fit:cover;border-radius:6px"></td>
            <td><strong><?= AdminPage::e($s['title']) ?></strong><div class="text-muted"><?= AdminPage::e($s['subtitle']) ?></div></td>
            <td><?= AdminPage::e($s['button_text']) ?> &rarr; <code><?= AdminPage::e($s['button_link']) ?></code></td>
            <td><?= (int) $s['display_order'] ?></td>
            <td><span class="badge bg-<?= $s['status'] === 'active' ? 'success' : 'secondary' ?>"><?= AdminPage::e($s['status']) ?></span></td>
            <td><div class="d-flex gap-1"><a class="btn btn-sm btn-outline-primary py-0" href="?edit=<?= (int) $s['id'] ?>">Edit</a><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button class="btn btn-sm btn-outline-secondary py-0">Toggle</button></form><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button class="btn btn-sm btn-outline-danger py-0" data-confirm="Delete this hero slide?">Delete</button></form></div></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Hero Slides';
$activeNav = 'slides';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
