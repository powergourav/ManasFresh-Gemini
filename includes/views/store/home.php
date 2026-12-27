<?php
use ManasFresh\Core\Money;
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;

$heroSlides = $slides !== [] ? $slides : [[
    'image_url' => Url::asset('img/hero-default.jpg'),
    'title' => 'Pure Indian Organic Harvest, Delivered Fresh',
    'subtitle' => 'Small-batch spices, cold-pressed oils, raw honey, and farm staples — transparently priced with GST included and pan-India delivery.',
    'button_text' => 'Explore Collection',
    'button_link' => Url::to('products.php'),
]];
$hasMultipleSlides = count($heroSlides) > 1;
$basePath = Url::basePath();
?>
<section class="container pt-4 pb-3" aria-label="Featured promotions">
    <div id="mfHeroCarousel"
         class="carousel slide carousel-fade mf-hero-carousel"
         <?= $hasMultipleSlides ? 'data-bs-ride="carousel" data-bs-interval="5000" data-bs-pause="hover" data-bs-touch="true"' : '' ?>
         role="region"
         aria-roledescription="carousel"
         aria-label="ManasFresh featured banners">
        <?php if ($hasMultipleSlides): ?>
            <div class="carousel-indicators mf-hero-indicators">
                <?php foreach ($heroSlides as $idx => $slide): ?>
                    <button type="button"
                            data-bs-target="#mfHeroCarousel"
                            data-bs-slide-to="<?= (int) $idx ?>"
                            class="<?= $idx === 0 ? 'active' : '' ?>"
                            <?= $idx === 0 ? 'aria-current="true"' : '' ?>
                            aria-label="Slide <?= (int) ($idx + 1) ?>: <?= Page::e($slide['title'] ?? '') ?>"></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="carousel-inner">
            <?php foreach ($heroSlides as $idx => $slide): ?>
                <?php
                $sImg = !empty($slide['image_url']) ? $slide['image_url'] : Url::asset('img/hero-default.jpg');
                $sTitle = !empty($slide['title']) ? $slide['title'] : 'Pure Indian Organic Harvest, Delivered Fresh';
                $sSubtitle = !empty($slide['subtitle']) ? $slide['subtitle'] : '';
                $sBtnText = !empty($slide['button_text']) ? $slide['button_text'] : 'Explore Collection';
                $rawLink = !empty($slide['button_link']) ? (string) $slide['button_link'] : '';
                if ($rawLink === '') {
                    $sBtnLink = Url::to('products.php');
                } elseif ($basePath !== '' && str_starts_with($rawLink, $basePath . '/')) {
                    $sBtnLink = $rawLink;
                } else {
                    $sBtnLink = Url::to($rawLink);
                }
                ?>
                <div class="carousel-item <?= $idx === 0 ? 'active' : '' ?>" role="group" aria-roledescription="slide" aria-label="<?= (int) ($idx + 1) ?> of <?= count($heroSlides) ?>">
                    <div class="mf-hero" style="background-image:url('<?= Page::e($sImg) ?>')">
                        <div class="mf-hero-overlay"></div>
                        <div class="mf-hero-content">
                            <?php if ($idx === 0): ?>
                                <h1 class="mf-hero-title"><?= Page::e($sTitle) ?></h1>
                            <?php else: ?>
                                <h2 class="mf-hero-title"><?= Page::e($sTitle) ?></h2>
                            <?php endif; ?>
                            <?php if ($sSubtitle !== ''): ?>
                                <p><?= Page::e($sSubtitle) ?></p>
                            <?php endif; ?>
                            <div class="d-flex flex-wrap gap-2">
                                <a href="<?= Page::e($sBtnLink) ?>" class="btn btn-mf-gold btn-lg px-4"><?= Page::e($sBtnText) ?></a>
                                <a href="<?= Page::e(Url::to('about.php')) ?>" class="btn btn-outline-light btn-lg px-4 rounded-3">Our Promise</a>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($hasMultipleSlides): ?>
            <button class="carousel-control-prev mf-hero-control" type="button" data-bs-target="#mfHeroCarousel" data-bs-slide="prev" aria-label="Previous slide">
                <span class="mf-hero-control-icon" aria-hidden="true"><i class="bi bi-chevron-left"></i></span>
            </button>
            <button class="carousel-control-next mf-hero-control" type="button" data-bs-target="#mfHeroCarousel" data-bs-slide="next" aria-label="Next slide">
                <span class="mf-hero-control-icon" aria-hidden="true"><i class="bi bi-chevron-right"></i></span>
            </button>
        <?php endif; ?>
    </div>
</section>

<section class="container py-3">
    <div class="row g-3">
        <div class="col-6 col-lg-3">
            <div class="mf-trust-item h-100">
                <div class="mf-trust-icon"><i class="bi bi-shield-check"></i></div>
                <div><div class="fw-semibold small">GST-Inclusive Pricing</div><div class="text-muted small">Proper Tax Invoice</div></div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="mf-trust-item h-100">
                <div class="mf-trust-icon"><i class="bi bi-truck"></i></div>
                <div>
                    <div class="fw-semibold small">Pan-India Delivery</div>
                    <?php $homeWaUrl = \ManasFresh\Services\WhatsApp::generalOrderLink(); ?>
                    <?php if ($homeWaUrl !== null): ?>
                        <a href="<?= Page::e($homeWaUrl) ?>" target="_blank" rel="noopener noreferrer" class="small mf-wa-link"><i class="bi bi-whatsapp me-1"></i>Order on WhatsApp</a>
                    <?php else: ?>
                        <div class="text-muted small">Check pincode live</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="mf-trust-item h-100">
                <div class="mf-trust-icon"><i class="bi bi-wallet2"></i></div>
                <div><div class="fw-semibold small">Flexible Payments</div><div class="text-muted small">Wallet, UPI, COD &amp; Advance</div></div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="mf-trust-item h-100">
                <div class="mf-trust-icon"><i class="bi bi-patch-check"></i></div>
                <div><div class="fw-semibold small">Authentic Organic</div><div class="text-muted small">Carefully sourced</div></div>
            </div>
        </div>
    </div>
</section>

<?php if ($categories !== []): ?>
<section class="container py-4">
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <h2 class="mf-section-title mb-0">Shop by Category</h2>
            <p class="mf-section-sub mb-0">Curated farm essentials for everyday kitchens</p>
        </div>
        <a href="<?= Page::e(Url::to('products.php')) ?>" class="btn btn-sm btn-mf-outline">View All</a>
    </div>
    <div class="row g-3">
        <?php foreach (array_slice($categories, 0, 6) as $cat): ?>
            <div class="col-6 col-md-4 col-lg-2">
                <a href="<?= Page::e(Url::to('products.php?category=' . rawurlencode($cat['slug']))) ?>" class="text-decoration-none text-dark">
                    <div class="mf-card mf-cat-card text-center p-3 h-100">
                        <div class="mf-cat-img-wrap mb-2">
                            <img src="<?= Page::e($cat['image_url']) ?>" alt="<?= Page::e($cat['name']) ?>" class="w-100 h-100" style="object-fit:cover;">
                        </div>
                        <div class="fw-semibold small"><?= Page::e($cat['name']) ?></div>
                    </div>
                </a>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="container py-4">
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <h2 class="mf-section-title mb-0">Featured Harvest</h2>
            <p class="mf-section-sub mb-0">Loved by households across India</p>
        </div>
        <a href="<?= Page::e(Url::to('products.php')) ?>" class="btn btn-sm btn-mf-outline">Browse Catalog</a>
    </div>
    <?php if ($featured === []): ?>
        <div class="mf-card p-5 text-center text-muted">
            <i class="bi bi-basket fs-1 mb-2 d-block opacity-50"></i>
            <p class="mb-0">New organic products are being stocked. Please check back soon!</p>
        </div>
    <?php else: ?>
        <div class="row g-3 g-md-4">
            <?php foreach ($featured as $prod): ?>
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
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="mf-card mf-product-card">
                        <a href="<?= Page::e($prod['url']) ?>" class="mf-product-img-wrap d-block">
                            <?php if ($prod['sale_price'] !== null): ?>
                                <span class="mf-sale-badge"><?= Page::e($badgeText) ?></span>
                            <?php endif; ?>
                            <img src="<?= Page::e($prod['main_image_url']) ?>" alt="<?= Page::e($prod['name']) ?>" loading="lazy">
                            <span class="mf-hover-pill"><i class="bi bi-eye me-1"></i>View Details</span>
                        </a>
                        <div class="p-3 d-flex flex-column flex-grow-1">
                            <?php if (!empty($prod['category_name'])): ?>
                                <div class="text-muted small mb-1"><?= Page::e($prod['category_name']) ?></div>
                            <?php endif; ?>
                            <h3 class="h6 fw-semibold mb-1">
                                <a href="<?= Page::e($prod['url']) ?>" class="text-decoration-none text-dark"><?= Page::e($prod['name']) ?></a>
                            </h3>
                            <?php if (!empty($prod['unit_label'])): ?>
                                <div class="text-muted small mb-2"><?= Page::e($prod['unit_label']) ?></div>
                            <?php endif; ?>
                            <div class="mt-auto">
                                <div class="mb-2">
                                    <span class="mf-price"><?= Page::e(Money::formatInr(Money::toPaise($prod['effective_price']), $currencySymbol, false)) ?></span>
                                    <?php if ($prod['sale_price'] !== null): ?>
                                        <span class="mf-mrp"><?= Page::e(Money::formatInr(Money::toPaise($prod['price']), $currencySymbol, false)) ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($prod['in_stock']): ?>
                                    <button type="button" class="btn btn-sm btn-mf-primary w-100" data-add-to-cart data-product-id="<?= (int) $prod['id'] ?>">
                                        <i class="bi bi-bag-plus me-1"></i>Add to Cart
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary w-100" disabled>Out of Stock</button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($latestBlogs !== []): ?>
<section class="container py-4 mb-4">
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <h2 class="mf-section-title mb-0">From Our Journal</h2>
            <p class="mf-section-sub mb-0">Stories, recipes, and organic living tips</p>
        </div>
        <a href="<?= Page::e(Url::to('blogs.php')) ?>" class="btn btn-sm btn-mf-outline">Read All</a>
    </div>
    <div class="row g-3 g-md-4">
        <?php foreach ($latestBlogs as $b): ?>
            <div class="col-md-4">
                <article class="mf-card mf-blog-card h-100 overflow-hidden d-flex flex-column">
                    <a href="<?= Page::e($b['url']) ?>" class="mf-blog-img-wrap d-block">
                        <img src="<?= Page::e($b['image_url']) ?>" alt="<?= Page::e($b['title']) ?>" class="w-100 h-100" style="object-fit:cover;" loading="lazy">
                    </a>
                    <div class="p-3 d-flex flex-column flex-grow-1">
                        <h3 class="h6 fw-semibold"><a href="<?= Page::e($b['url']) ?>" class="text-decoration-none text-dark"><?= Page::e($b['title']) ?></a></h3>
                        <?php if (!empty($b['excerpt'])): ?><p class="text-muted small mb-3"><?= Page::e($b['excerpt']) ?></p><?php endif; ?>
                        <a href="<?= Page::e($b['url']) ?>" class="mt-auto small fw-semibold text-decoration-none" style="color:var(--mf-forest)">Read Story <i class="bi bi-arrow-right"></i></a>
                    </div>
                </article>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
