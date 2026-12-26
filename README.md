# ManasFresh — Organic E-Commerce Website (India)

Complete, framework-free **PHP 8.1–8.4 + MySQL/MariaDB** e-commerce website for organic products in India.

## Highlights
- **Currency & GST**: All prices in INR (`₹`), GST-inclusive. Exact integer-paise arithmetic (`Money`, `Gst`) with zero floating-point errors. Automatic **Tax Invoice**, **Bill of Supply**, **Sales Bill**, **Payment Receipt**, and **Credit Note** allocation (`document_sequences`, FY-scoped, ≤ 16 chars).
- **Exact Shipping Engine**: Integer-gram actual vs volumetric weight, slab lookup + extra kg + COD handling fee + minimum shipping charge, single active fallback zone, configurable unmapped pincode prepaid/COD policies.
- **Payments & Partial Advance**: Wallet (append-only ledger with DB triggers), UPI (exact-amount `upi://pay?...` link + vendored QR), Bank Transfer (manual proof), COD, and **Partial Advance** (COD or online balance modes, single-refund cancellation, capped RTO deduction).
- **Security**: Isolated cookies (`MFSESS`, `MFADMIN`, `MFINSTALL`), CSRF tokens, `session_version` revocation, AES-256-GCM encrypted withdrawal payout details, strict HTML sanitizer, GD image re-encoding + animated WebP rejection, private PDF proof storage, file-based rate limiter, dynamic CSP + HSTS.
- **Zero CDN / Zero Build Step**: Vendored Bootstrap 5.3.3, Bootstrap Icons 1.11.3, and `qrcode-generator` 1.4.4.

## Architecture
- `includes/Core/` — Config, Database, Money, Time, Phone, IndianStates, Crypto, Validator, RateLimiter, Request, Settings, Session, Csrf, Auth, Url, Logger, ErrorHandler, SecurityHeaders, ApiException
- `includes/Http/` — Api, ApiContext, Page, AdminPage
- `includes/Services/` — Gst, Shipping, PartialAdvance, DocumentNumber, Upi, HtmlSanitizer, Audit, Idempotency, Email, Upload, Wallet, Payment, Order, Catalog, Cart, Address, Firebase, Otp, User, AdminAuth, Content, Cron, Cleanup, Invoice, SettingsService
- `includes/Install/` — SqlSplitter, Migrator, Installer
- `database/` — Exact 23-table schema + 2 triggers (`schema.sql`), `seed.sql`, `reset.sql`, `migrations/`
- `api/` — Full JSON API envelope routes (`auth/`, `init/`, `catalog/`, `cart/`, `checkout/`, `user/`, `wallet/`)
- `user/` — Customer account pages + printable A4/80mm documents + owner-only proof download
- `admin/` — Complete server-rendered admin panel with audit logs and wallet reconciliation
- `install/` — 6-step web installer (returns 404 after `install.lock`) + gated `reset.php`
- `bin/` — `install-cli.php`, `migrate.php`, `cron.php`, `cleanup.php`, `admin-password.php`

## Verification
```bash
composer install
composer lint
bash tests/tools/security-scan.sh
./vendor/bin/phpunit --testsuite Unit
```

## Assumptions
- Composer dependencies were pinned to patched v7 releases (`firebase/php-jwt: ^7.0`, `phpmailer/phpmailer: ^7.0`) because Composer's security advisory audit blocked older v6 releases.
- `assets/img/hero-default.jpg` and `assets/img/placeholder.jpg` are bundled locally so the storefront looks polished immediately after a fresh install.
