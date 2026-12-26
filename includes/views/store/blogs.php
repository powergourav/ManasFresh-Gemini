<?php
use ManasFresh\Core\Time;
use ManasFresh\Http\Page;
$totalPages = max(1, (int) ceil($blogs['total'] / max(1, $blogs['page_size'])));
?>
<div class="container py-4">
    <h1 class="h2 mf-serif mb-4">Organic Journal</h1>
    <?php if ($blogs['items'] === []): ?>
        <div class="mf-card p-5 text-center text-muted">No published articles yet.</div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($blogs['items'] as $b): ?>
                <div class="col-md-4">
                    <article class="mf-card h-100 overflow-hidden d-flex flex-column">
                        <a href="<?= Page::e($b['url']) ?>"><img src="<?= Page::e($b['image_url']) ?>" alt="<?= Page::e($b['title']) ?>" class="w-100" style="aspect-ratio:16/10;object-fit:cover"></a>
                        <div class="p-3 d-flex flex-column flex-grow-1">
                            <h2 class="h5 fw-semibold"><a href="<?= Page::e($b['url']) ?>" class="text-decoration-none text-dark"><?= Page::e($b['title']) ?></a></h2>
                            <?php if (!empty($b['excerpt'])): ?><p class="small text-muted mb-3"><?= Page::e($b['excerpt']) ?></p><?php endif; ?>
                            <a href="<?= Page::e($b['url']) ?>" class="mt-auto small fw-semibold text-decoration-none" style="color:var(--mf-forest)">Read Article &rarr;</a>
                        </div>
                    </article>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($totalPages > 1): ?>
            <nav class="mt-4"><ul class="pagination justify-content-center">
                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                    <li class="page-item <?= $p === $blogs['page'] ? 'active' : '' ?>"><a class="page-link" href="?page=<?= $p ?>"><?= $p ?></a></li>
                <?php endfor; ?>
            </ul></nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
