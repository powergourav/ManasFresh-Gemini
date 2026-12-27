<?php
use ManasFresh\Core\Money;
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;

$totalPages = max(1, (int) ceil($result['total'] / max(1, $result['page_size'])));
?>
<div class="container py-4">
    <div class="row g-4">
        <aside class="col-lg-3">
            <div class="mf-card p-3 sticky-lg-top" style="top:84px">
                <h1 class="h5 mf-serif mb-3">Filter Products</h1>
                <form method="get" action="<?= Page::e(Url::to('products.php')) ?>">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="f-q">Search</label>
                        <input id="f-q" class="form-control form-control-sm" name="q" value="<?= Page::e($_GET['q'] ?? '') ?>" placeholder="Name or SKU">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="f-cat">Category</label>
                        <select id="f-cat" class="form-select form-select-sm" name="category">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= Page::e($c['slug']) ?>" <?= ($_GET['category'] ?? '') === $c['slug'] ? 'selected' : '' ?>><?= Page::e($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-semibold" for="f-min">Min ₹</label>
                            <input id="f-min" class="form-control form-control-sm" name="min_price" value="<?= Page::e($_GET['min_price'] ?? '') ?>" placeholder="0">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold" for="f-max">Max ₹</label>
                            <input id="f-max" class="form-control form-control-sm" name="max_price" value="<?= Page::e($_GET['max_price'] ?? '') ?>" placeholder="5000">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="f-sort">Sort by</label>
                        <select id="f-sort" class="form-select form-select-sm" name="sort">
                            <?php foreach (['newest'=>'Newest','popular'=>'Popular','price_asc'=>'Price: Low to High','price_desc'=>'Price: High to Low','name_asc'=>'Name: A–Z'] as $sv => $sl): ?>
                                <option value="<?= $sv ?>" <?= ($_GET['sort'] ?? 'newest') === $sv ? 'selected' : '' ?>><?= $sl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="in_stock" value="1" id="f-stock" <?= !empty($_GET['in_stock']) ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="f-stock">In stock only</label>
                    </div>
                    <button type="submit" class="btn btn-sm btn-mf-primary w-100 mb-2">Apply Filters</button>
                    <a href="<?= Page::e(Url::to('products.php')) ?>" class="btn btn-sm btn-outline-secondary w-100">Reset</a>
                </form>
            </div>
        </aside>

        <div class="col-lg-9">
            <?php if ($filterError): ?>
                <div class="alert alert-danger"><?= Page::e($filterError) ?></div>
            <?php endif; ?>

            <div class="d-flex justify-content-between align-items-center mb-3">
                <div class="text-muted small">Showing <strong><?= count($result['items']) ?></strong> of <strong><?= (int) $result['total'] ?></strong> products</div>
            </div>

            <?php if ($result['items'] === []): ?>
                <div class="mf-card p-5 text-center text-muted">
                    <i class="bi bi-search fs-1 opacity-50 d-block mb-2"></i>
                    No products matched your filters.
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($result['items'] as $prod): ?>
                        <?php
                        $badgeText = 'SALE';
                        if ($prod['sale_price'] !== null) {
                            $listP = Money::toPaise($prod['price']);
                            $saleP = Money::toPaise($prod['sale_price']);
                            if ($listP > 0 && $saleP < $listP) {
                                $pctOff = (int) round((($listP - $saleP) / $listP) * 100);
                                if ($pctOff >= 1) $badgeText = $pctOff . '% OFF';
                            }
                        }
                        ?>
                        <div class="col-6 col-md-4">
                            <div class="mf-card mf-product-card">
                                <a href="<?= Page::e($prod['url']) ?>" class="mf-product-img-wrap d-block">
                                    <?php if ($prod['sale_price'] !== null): ?><span class="mf-sale-badge"><?= Page::e($badgeText) ?></span><?php endif; ?>
                                    <img src="<?= Page::e($prod['main_image_url']) ?>" alt="<?= Page::e($prod['name']) ?>" loading="lazy">
                                    <span class="mf-hover-pill"><i class="bi bi-eye me-1"></i>View Details</span>
                                </a>
                                <div class="p-3 d-flex flex-column flex-grow-1">
                                    <h2 class="h6 fw-semibold mb-1"><a href="<?= Page::e($prod['url']) ?>" class="text-decoration-none text-dark"><?= Page::e($prod['name']) ?></a></h2>
                                    <?php if (!empty($prod['unit_label'])): ?><div class="small text-muted mb-2"><?= Page::e($prod['unit_label']) ?></div><?php endif; ?>
                                    <div class="mt-auto">
                                        <div class="mb-2">
                                            <span class="mf-price"><?= Page::e(Money::formatInr(Money::toPaise($prod['effective_price']), $currencySymbol, false)) ?></span>
                                            <?php if ($prod['sale_price'] !== null): ?>
                                                <span class="mf-mrp"><?= Page::e(Money::formatInr(Money::toPaise($prod['price']), $currencySymbol, false)) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($prod['in_stock']): ?>
                                            <button type="button" class="btn btn-sm btn-mf-primary w-100" data-add-to-cart data-product-id="<?= (int) $prod['id'] ?>">Add to Cart</button>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-sm btn-outline-secondary w-100" disabled>Out of Stock</button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="mt-4" aria-label="Pagination">
                        <ul class="pagination justify-content-center">
                            <?php for ($p = 1; $p <= $totalPages; $p++):
                                $qs = array_merge($_GET, ['page' => $p]); ?>
                                <li class="page-item <?= $p === $result['page'] ? 'active' : '' ?>">
                                    <a class="page-link" href="?<?= Page::e(http_build_query($qs)) ?>"><?= $p ?></a>
                                </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
