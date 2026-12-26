<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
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
            $title = Validator::cleanSingleLine((string) ($_POST['title'] ?? ''), 190);
            $slug = Validator::slugify((string) (($_POST['slug'] ?? '') ?: $title));
            $status = in_array((string) ($_POST['status'] ?? 'draft'), ['draft','published','inactive'], true) ? (string) $_POST['status'] : 'draft';
            $content = HtmlSanitizer::sanitize((string) ($_POST['content'] ?? ''));
            $excerpt = Validator::cleanText((string) ($_POST['excerpt'] ?? ''), 500);
            $img = $id > 0 ? Database::fetchValue('SELECT image FROM blog_posts WHERE id = ?', [$id]) : null;
            if (!empty($_FILES['image']['name'])) {
                $img = Upload::savePublicImage($_FILES['image'], 'blog');
            }
            $pubAt = $status === 'published' ? Time::nowUtcSql() : null;
            if ($id > 0) {
                Database::execute('UPDATE blog_posts SET title=?, slug=?, excerpt=?, content=?, image=?, status=?, published_at=COALESCE(published_at,?) WHERE id=?', [$title, $slug, $excerpt, $content, $img, $status, $pubAt, $id]);
            } else {
                Database::execute('INSERT INTO blog_posts (title, slug, excerpt, content, image, status, published_at, created_by_admin_id) VALUES (?,?,?,?,?,?,?,?)', [$title, $slug, $excerpt, $content, $img, $status, $pubAt, (int) $admin['id']]);
            }
            Audit::log((int) $admin['id'], (string) $admin['name'], 'blog.saved', 'blog_post', (string) $id, null, ['title' => $title, 'status' => $status]);
            AdminPage::flash('success', 'Blog post saved.');
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            Database::execute('DELETE FROM blog_posts WHERE id = ?', [$id]);
            Audit::log((int) $admin['id'], (string) $admin['name'], 'blog.deleted', 'blog_post', (string) $id);
            AdminPage::flash('success', 'Blog post deleted.');
        }
    } catch (Throwable $e) {
        AdminPage::flash('error', $e->getMessage());
    }
    AdminPage::redirect('blog.php');
}

$editId = (int) ($_GET['edit'] ?? 0);
$edit = $editId > 0 ? Database::fetchOne('SELECT * FROM blog_posts WHERE id = ?', [$editId]) : null;
$posts = Database::fetchAll('SELECT * FROM blog_posts ORDER BY id DESC');
ob_start();
?>
<div class="mfa-card p-3 mb-4">
    <h2 class="h6 fw-semibold mb-2"><?= $edit ? 'Edit Blog Post' : 'New Blog Post' ?></h2>
    <form method="post" enctype="multipart/form-data" class="row g-2">
        <?= Csrf::inputField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="col-md-5"><label class="form-label small">Title *</label><input class="form-control form-control-sm" name="title" value="<?= AdminPage::e($edit['title'] ?? '') ?>" required></div>
        <div class="col-md-3"><label class="form-label small">Status</label><select class="form-select form-select-sm" name="status"><?php foreach (['published'=>'Published','draft'=>'Draft','inactive'=>'Inactive'] as $sv => $sl): ?><option value="<?= $sv ?>" <?= ($edit['status'] ?? 'published') === $sv ? 'selected' : '' ?>><?= $sl ?></option><?php endforeach; ?></select></div>
        <div class="col-md-4"><label class="form-label small">Cover Image</label><input class="form-control form-control-sm" type="file" name="image" accept=".jpg,.jpeg,.png,.webp"></div>
        <div class="col-12"><label class="form-label small">Excerpt</label><input class="form-control form-control-sm" name="excerpt" value="<?= AdminPage::e($edit['excerpt'] ?? '') ?>" maxlength="500"></div>
        <div class="col-12"><label class="form-label small">Content (HTML sanitized)</label><textarea class="form-control form-control-sm" name="content" rows="4" required><?= AdminPage::e($edit['content'] ?? '') ?></textarea></div>
        <div class="col-12 d-flex gap-2"><button class="btn btn-sm btn-dark"><?= $edit ? 'Update Post' : 'Publish / Save Post' ?></button><?php if ($edit): ?><a href="blog.php" class="btn btn-sm btn-link">Cancel</a><?php endif; ?></div>
    </form>
</div>
<div class="mfa-card p-3 table-responsive"><table class="table table-sm small align-middle mb-0">
    <thead><tr><th>Title</th><th>Status</th><th>Views</th><th>Published</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($posts as $b): ?><tr><td><div class="d-flex align-items-center gap-2"><?php if (!empty($b['image'])): ?><img src="<?= AdminPage::e(\ManasFresh\Core\Url::image('blog', (string) $b['image'])) ?>" alt="" style="width:52px;height:34px;object-fit:cover;border-radius:6px;flex-shrink:0"><?php endif; ?><div><strong><?= AdminPage::e($b['title']) ?></strong></div></div></td><td><span class="badge bg-<?= $b['status'] === 'published' ? 'success' : 'secondary' ?>"><?= AdminPage::e($b['status']) ?></span></td><td><?= (int) $b['views'] ?></td><td><?= AdminPage::e(Time::formatStore($b['published_at'])) ?></td><td><div class="d-flex gap-1"><a class="btn btn-sm btn-outline-primary py-0" href="?edit=<?= (int) $b['id'] ?>">Edit</a><form method="post"><?= Csrf::inputField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>"><button class="btn btn-sm btn-outline-danger py-0" data-confirm="Delete this blog post?">Del</button></form></div></td></tr><?php endforeach; ?>
    </tbody></table></div>
<?php
$content = (string) ob_get_clean();
$flash = AdminPage::pullFlash();
$pageTitle = 'Blog Posts';
$activeNav = 'blog';
require MANASFRESH_ROOT . '/includes/views/admin/layout.php';
