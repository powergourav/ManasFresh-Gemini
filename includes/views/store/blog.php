<?php
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;
?>
<div class="container py-4" style="max-width:860px">
    <a href="<?= Page::e(Url::to('blogs.php')) ?>" class="small text-decoration-none text-muted d-inline-block mb-3">&larr; Back to Journal</a>
    <article class="mf-card overflow-hidden">
        <?php if (!empty($blog['image'])): ?>
            <img src="<?= Page::e($blog['image_url']) ?>" alt="<?= Page::e($blog['title']) ?>" class="w-100" style="max-height:420px;object-fit:cover">
        <?php endif; ?>
        <div class="p-4 p-md-5">
            <h1 class="h2 mf-serif mb-3"><?= Page::e($blog['title']) ?></h1>
            <div class="mf-prose"><?= $blog['content'] ?></div>
        </div>
    </article>
</div>
