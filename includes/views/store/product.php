<?php
use ManasFresh\Core\Money;
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;
?>
<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb small">
            <li class="breadcrumb-item"><a href="<?= Page::e(Url::to('/')) ?>">Home</a></li>
            <li class="breadcrumb-item"><a href="<?= Page::e(Url::to('products.php')) ?>">Shop</a></li>
            <?php if (!empty($product['category_name'])): ?>
                <li class="breadcrumb-item"><a href="<?= Page::e(Url::to('products.php?category=' . rawurlencode((string) $product['category_slug']))) ?>"><?= Page::e($product['category_name']) ?></a></li>
            <?php endif; ?>
            <li class="breadcrumb-item active" aria-current="page"><?= Page::e($product['name']) ?></li>
        </ol>
    </nav>

    <div class="mf-card p-3 p-md-4">
        <div class="row g-4">
            <div class="col-md-5">
                <div class="rounded-3 overflow-hidden bg-light border mb-2" style="aspect-ratio:1/1">
                    <img id="mf-main-prod-img" src="<?= Page::e($product['main_image_url']) ?>" alt="<?= Page::e($product['name']) ?>" class="w-100 h-100" style="object-fit:cover">
                </div>
                <?php if (count($product['image_urls']) > 1): ?>
                    <div class="d-flex gap-2 flex-wrap">
                        <?php foreach ($product['image_urls'] as $imgUrl): ?>
                            <img src="<?= Page::e($imgUrl) ?>" alt="" class="rounded border" style="width:68px;height:68px;object-fit:cover;cursor:pointer" data-thumb-src="<?= Page::e($imgUrl) ?>">
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-md-7">
                <?php if (!empty($product['category_name'])): ?>
                    <div class="small text-uppercase fw-semibold mb-1" style="color:var(--mf-forest)"><?= Page::e($product['category_name']) ?></div>
                <?php endif; ?>
                <h1 class="h2 mf-serif mb-2"><?= Page::e($product['name']) ?></h1>
                <div class="text-muted small mb-3">
                    SKU: <code><?= Page::e($product['sku']) ?></code>
                    <?php if (!empty($product['unit_label'])): ?> &middot; Pack: <strong><?= Page::e($product['unit_label']) ?></strong><?php endif; ?>
                    &middot; Weight: <?= Page::e($product['weight']) ?> kg
                </div>

                <div class="mb-3">
                    <span class="h3 fw-bold" style="color:var(--mf-forest)"><?= Page::e(Money::formatInr(Money::toPaise($product['effective_price']), $currencySymbol)) ?></span>
                    <?php if ($product['sale_price'] !== null): ?>
                        <span class="mf-mrp fs-6"><?= Page::e(Money::formatInr(Money::toPaise($product['price']), $currencySymbol)) ?></span>
                    <?php endif; ?>
                    <div class="small text-muted">Inclusive of all taxes (GST <?= Page::e($product['gst_percent']) ?>%)</div>
                </div>

                <?php if (!empty($product['short_description'])): ?>
                    <p class="mb-3"><?= Page::e($product['short_description']) ?></p>
                <?php endif; ?>

                <div class="mb-3">
                    <?php if ($product['in_stock']): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">
                            <i class="bi bi-check-circle me-1"></i>In Stock (<?= (int) $product['stock'] ?> available)
                        </span>
                    <?php else: ?>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-3 py-2">Out of Stock</span>
                    <?php endif; ?>
                </div>

                <?php
                $prodPriceFormatted = Money::formatInr(Money::toPaise($product['effective_price']), $currencySymbol);
                $prodAbsUrl = Url::absolute('product.php?slug=' . rawurlencode((string) $product['slug']));
                $prodWaUrl = \ManasFresh\Services\WhatsApp::productOrderLink($product, $prodPriceFormatted, $prodAbsUrl, 1);
                ?>
                <div class="d-flex flex-wrap gap-2 align-items-center mb-4">
                    <?php if ($product['in_stock']): ?>
                        <label for="prod-qty" class="visually-hidden">Quantity</label>
                        <input type="number" id="prod-qty" class="form-control" style="width:90px" value="1" min="1" max="<?= min((int) $product['stock'], 50) ?>">
                        <button type="button" class="btn btn-mf-primary btn-lg px-4" data-add-to-cart data-product-id="<?= (int) $product['id'] ?>" data-qty-input="prod-qty">
                            <i class="bi bi-bag-plus me-2"></i>Add to Cart
                        </button>
                    <?php endif; ?>
                    <?php if ($prodWaUrl !== null): ?>
                        <a id="mf-prod-wa-btn"
                           href="<?= Page::e($prodWaUrl) ?>"
                           target="_blank"
                           rel="noopener noreferrer"
                           class="btn btn-mf-whatsapp btn-lg px-4">
                            <i class="bi bi-whatsapp me-2"></i><?= $product['in_stock'] ? 'Order on WhatsApp' : 'Enquire on WhatsApp' ?>
                        </a>
                    <?php endif; ?>
                </div>

                <div class="border rounded-3 p-3 bg-light">
                    <h2 class="h6 fw-semibold mb-2"><i class="bi bi-geo-alt me-1"></i>Check Delivery &amp; COD Availability</h2>
                    <form id="mf-pincode-form" class="d-flex gap-2" style="max-width:340px">
                        <label for="mf-pincode-input" class="visually-hidden">Pincode</label>
                        <input id="mf-pincode-input" class="form-control form-control-sm" maxlength="6" pattern="[1-9][0-9]{5}" placeholder="Enter 6-digit pincode" required>
                        <button type="submit" class="btn btn-sm btn-mf-outline">Check</button>
                    </form>
                    <div id="mf-pincode-result"></div>
                    <?php if ($prodWaUrl !== null): ?>
                        <div class="small text-muted mt-2">
                            <i class="bi bi-truck me-1"></i>Pan-India shipping available &middot;
                            <a href="<?= Page::e($prodWaUrl) ?>" target="_blank" rel="noopener noreferrer" class="mf-wa-link">
                                <i class="bi bi-whatsapp me-1"></i>Confirm shipping on WhatsApp
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($product['description'])): ?>
            <hr class="my-4">
            <h2 class="h5 mf-serif mb-3">Product Details</h2>
            <div class="mf-prose"><?= $product['description'] ?></div>
        <?php endif; ?>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.querySelectorAll('[data-thumb-src]').forEach(function (el) {
    el.addEventListener('click', function () {
        document.getElementById('mf-main-prod-img').src = el.getAttribute('data-thumb-src');
    });
});
(function () {
    const qtyEl = document.getElementById('prod-qty');
    const waBtn = document.getElementById('mf-prod-wa-btn');
    if (!qtyEl || !waBtn) return;
    const baseHref = waBtn.getAttribute('href') || '';
    qtyEl.addEventListener('input', function () {
        const q = Math.max(1, Math.min(50, parseInt(qtyEl.value, 10) || 1));
        try {
            const u = new URL(baseHref);
            const txt = u.searchParams.get('text') || '';
            u.searchParams.set('text', txt.replace(/Quantity: \d+/, 'Quantity: ' + q));
            waBtn.setAttribute('href', u.toString());
        } catch (_) {}
    });
})();
</script>
