<?php
use ManasFresh\Core\Settings;
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;

$e = [Page::class, 'e'];
$siteName = Settings::get('site_name', 'ManasFresh');
$siteTagline = Settings::get('site_tagline', 'Pure Organic, Pure Life');
$metaTitle = isset($pageTitle) && $pageTitle !== '' ? $pageTitle . ' — ' . $siteName : $siteName . ' — ' . $siteTagline;
$metaDesc = isset($metaDescription) && $metaDescription !== '' ? $metaDescription : 'Shop pure, authentic organic products across India with GST invoicing and flexible payments.';
$canonicalUrl = isset($canonical) && $canonical !== '' ? $canonical : Url::absolute(ltrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/'));
$sellerLegal = Settings::get('seller_legal_name', $siteName);
$sellerAddress = Settings::get('seller_address', Settings::get('site_address', 'India'));
$sellerGstin = Settings::get('seller_gstin', '');
$grievanceName = Settings::get('grievance_officer_name', '');
$grievanceEmail = Settings::get('grievance_officer_email', '');
$siteAddress = Settings::get('site_address', 'India');
$siteEmail = Settings::get('site_email', '');
$sitePhone = Settings::get('site_phone', '');
$waDigits = \ManasFresh\Services\WhatsApp::numberDigits();
$waOrderUrl = \ManasFresh\Services\WhatsApp::generalOrderLink();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Page::e($metaTitle) ?></title>
    <meta name="description" content="<?= Page::e($metaDesc) ?>">
    <link rel="icon" type="image/svg+xml" href="<?= Page::e(Url::asset('img/favicon.svg')) ?>">
    <link rel="canonical" href="<?= Page::e($canonicalUrl) ?>">
    <link rel="stylesheet" href="<?= Page::e(Url::asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= Page::e(Url::asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= Page::e(Url::asset('css/store.css')) ?>">
    <?php if (!empty($jsonLd)): ?>
        <script type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>
    <script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
        window.MF_CONFIG = <?= json_encode([
            'basePath' => Url::basePath(),
            'baseUrl' => $baseUrl ?? '',
            'siteName' => $siteName,
            'csrfToken' => $csrfToken ?? '',
            'loggedIn' => $customer !== null,
            'otpMode' => Settings::get('otp_mode', 'disabled'),
            'whatsappDigits' => $waDigits,
            'firebase' => [
                'apiKey' => Settings::get('firebase_web_api_key', ''),
                'authDomain' => Settings::get('firebase_auth_domain', ''),
                'projectId' => Settings::get('firebase_project_id', ''),
                'appId' => Settings::get('firebase_app_id', ''),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    </script>
</head>
<body>
<a href="#main-content" class="skip-link">Skip to main content</a>

<div class="mf-topbar d-none d-md-block">
    <div class="container d-flex justify-content-between align-items-center">
        <span><i class="bi bi-patch-check-fill text-warning me-1"></i>100% Authentic Organic &middot; All prices inclusive of GST</span>
        <span>
            <i class="bi bi-truck me-1"></i>Pan-India Shipping
            <?php if ($waOrderUrl !== null): ?>
                &middot; <a href="<?= Page::e($waOrderUrl) ?>" target="_blank" rel="noopener noreferrer" class="mf-wa-topbar-link"><i class="bi bi-whatsapp me-1"></i>Order on WhatsApp</a>
            <?php endif; ?>
            <?php if ($sitePhone !== ''): ?> &middot; <i class="bi bi-telephone ms-2 me-1"></i><?= Page::e($sitePhone) ?><?php endif; ?>
        </span>
    </div>
</div>

<nav class="navbar navbar-expand-lg mf-navbar sticky-top" aria-label="Main navigation">
    <div class="container">
        <a class="navbar-brand mf-brand" href="<?= Page::e(Url::to('/')) ?>">
            <span class="mf-brand-mark"><i class="bi bi-flower1"></i></span>
            <span><?= Page::e($siteName) ?></span>
        </a>
        <div class="d-flex align-items-center gap-2 d-lg-none">
            <a class="btn btn-sm btn-outline-secondary position-relative" href="<?= Page::e(Url::to('cart.php')) ?>" aria-label="Cart">
                <i class="bi bi-bag"></i>
                <span class="mf-cart-count position-absolute top-0 start-100 translate-middle" data-cart-count style="display:none">0</span>
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mfNavbar" aria-controls="mfNavbar" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
        </div>
        <div class="collapse navbar-collapse" id="mfNavbar">
            <ul class="navbar-nav me-auto ms-lg-3 gap-1">
                <li class="nav-item"><a class="nav-link" href="<?= Page::e(Url::to('/')) ?>">Home</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= Page::e(Url::to('products.php')) ?>">Shop</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= Page::e(Url::to('blogs.php')) ?>">Journal</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= Page::e(Url::to('about.php')) ?>">About</a></li>
            </ul>
            <form class="d-flex me-lg-3 my-2 my-lg-0" action="<?= Page::e(Url::to('products.php')) ?>" method="get" role="search">
                <input class="form-control form-control-sm rounded-start-pill border-end-0 ps-3" type="search" name="q" placeholder="Search organic goods..." aria-label="Search products">
                <button class="btn btn-sm btn-outline-secondary rounded-end-pill border-start-0 pe-3" type="submit" aria-label="Search"><i class="bi bi-search"></i></button>
            </form>
            <div class="d-flex align-items-center gap-2">
                <a class="btn btn-sm btn-mf-outline d-none d-lg-inline-flex align-items-center gap-2" href="<?= Page::e(Url::to('cart.php')) ?>">
                    <i class="bi bi-bag"></i> Cart
                    <span class="mf-cart-count" data-cart-count style="display:none">0</span>
                </a>
                <?php if ($customer !== null): ?>
                    <a class="btn btn-sm btn-mf-primary d-inline-flex align-items-center gap-2" href="<?= Page::e(Url::to('user/orders.php')) ?>">
                        <i class="bi bi-person-circle"></i>
                        <span><?= Page::e($customer['name'] ?: 'Account') ?></span>
                    </a>
                <?php else: ?>
                    <a class="btn btn-sm btn-mf-primary" href="<?= Page::e(Url::to('login.php')) ?>">
                        <i class="bi bi-box-arrow-in-right me-1"></i>Sign In
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>

<main id="main-content" class="flex-grow-1">
    <?= $content ?>
</main>

<footer class="mf-footer">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-4">
                <div class="mf-serif h4 text-white mb-2"><i class="bi bi-flower1 me-2 text-warning"></i><?= Page::e($siteName) ?></div>
                <p class="small mb-2 opacity-75"><?= Page::e($siteTagline) ?></p>
                <p class="small mb-1"><i class="bi bi-geo-alt me-2 text-warning"></i><?= Page::e($siteAddress) ?></p>
                <?php if ($siteEmail !== ''): ?><p class="small mb-1"><i class="bi bi-envelope me-2 text-warning"></i><a href="mailto:<?= Page::e($siteEmail) ?>"><?= Page::e($siteEmail) ?></a></p><?php endif; ?>
                <?php if ($sitePhone !== ''): ?><p class="small mb-1"><i class="bi bi-telephone me-2 text-warning"></i><?= Page::e($sitePhone) ?></p><?php endif; ?>
                <?php if ($waOrderUrl !== null): ?><p class="small mb-0"><i class="bi bi-whatsapp me-2" style="color:#5ae28a"></i><a href="<?= Page::e($waOrderUrl) ?>" target="_blank" rel="noopener noreferrer">Order on WhatsApp (Pan-India)</a></p><?php endif; ?>
            </div>
            <div class="col-6 col-lg-2">
                <h6 class="text-white fw-semibold mb-3">Shop</h6>
                <ul class="list-unstyled small d-grid gap-2">
                    <li><a href="<?= Page::e(Url::to('products.php')) ?>">All Products</a></li>
                    <li><a href="<?= Page::e(Url::to('products.php?sort=popular')) ?>">Bestsellers</a></li>
                    <li><a href="<?= Page::e(Url::to('blogs.php')) ?>">Organic Journal</a></li>
                    <li><a href="<?= Page::e(Url::to('about.php')) ?>">Our Story</a></li>
                </ul>
            </div>
            <div class="col-6 col-lg-3">
                <h6 class="text-white fw-semibold mb-3">Customer Policies</h6>
                <ul class="list-unstyled small d-grid gap-2">
                    <li><a href="<?= Page::e(Url::to('page.php?slug=privacy')) ?>">Privacy Policy</a></li>
                    <li><a href="<?= Page::e(Url::to('page.php?slug=terms')) ?>">Terms &amp; Conditions</a></li>
                    <li><a href="<?= Page::e(Url::to('page.php?slug=refund')) ?>">Refund &amp; Cancellation</a></li>
                    <li><a href="<?= Page::e(Url::to('page.php?slug=shipping')) ?>">Shipping Policy</a></li>
                    <li><a href="<?= Page::e(Url::to('page.php?slug=grievance')) ?>">Grievance Officer</a></li>
                    <li><a href="<?= Page::e(Url::to('page.php?slug=account-deletion')) ?>">Delete Account</a></li>
                </ul>
            </div>
            <div class="col-lg-3">
                <h6 class="text-white fw-semibold mb-3">My Account</h6>
                <ul class="list-unstyled small d-grid gap-2">
                    <li><a href="<?= Page::e(Url::to('user/orders.php')) ?>">Orders &amp; Invoices</a></li>
                    <li><a href="<?= Page::e(Url::to('user/wallet.php')) ?>">Wallet &amp; Top-Up</a></li>
                    <li><a href="<?= Page::e(Url::to('user/addresses.php')) ?>">Saved Addresses</a></li>
                    <li><a href="<?= Page::e(Url::to('user/profile.php')) ?>">Profile Settings</a></li>
                </ul>
            </div>
        </div>
        <div class="mf-footer-legal d-flex flex-column flex-md-row justify-content-between gap-2">
            <div>
                <strong><?= Page::e($sellerLegal) ?></strong> &middot; <?= Page::e($sellerAddress) ?>
                <?php if ($sellerGstin !== ''): ?> &middot; GSTIN: <code><?= Page::e($sellerGstin) ?></code><?php endif; ?>
                <?php if ($grievanceName !== ''): ?>
                    <br>Grievance Officer: <?= Page::e($grievanceName) ?>
                    <?php if ($grievanceEmail !== ''): ?> (<?= Page::e($grievanceEmail) ?>)<?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="text-md-end">&copy; <?= date('Y') ?> <?= Page::e($siteName) ?>. Made in India.</div>
        </div>
    </div>
</footer>

<?php if ($waOrderUrl !== null): ?>
    <a href="<?= Page::e($waOrderUrl) ?>"
       target="_blank"
       rel="noopener noreferrer"
       class="mf-wa-float"
       aria-label="Order on WhatsApp — Pan-India Shipping">
        <i class="bi bi-whatsapp" aria-hidden="true"></i>
        <span class="mf-wa-float-label">Order on WhatsApp</span>
    </a>
<?php endif; ?>

<script src="<?= Page::e(Url::asset('vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= Page::e(Url::asset('vendor/qrcode-generator/qrcode.min.js')) ?>"></script>
<script src="<?= Page::e(Url::asset('js/api-client.js')) ?>"></script>
<script src="<?= Page::e(Url::asset('js/store.js')) ?>"></script>
<?php if (!empty($extraScripts)) echo $extraScripts; ?>
</body>
</html>
