<div class="container py-5">
    <div class="mf-card p-5 text-center mx-auto" style="max-width:520px">
        <i class="bi bi-compass fs-1 text-muted d-block mb-3"></i>
        <h1 class="h3 mf-serif mb-2"><?= \ManasFresh\Http\Page::e($pageTitle ?? 'Page Not Found') ?></h1>
        <p class="text-muted mb-4">The page or product you requested could not be found.</p>
        <a href="<?= \ManasFresh\Http\Page::e(\ManasFresh\Core\Url::to('/')) ?>" class="btn btn-mf-primary">Back to Home</a>
    </div>
</div>
