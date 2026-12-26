# ManasFresh Quickstart (Shared Hosting & Local)

## 1. Requirements
- PHP 8.1 – 8.4 with extensions: `pdo_mysql, json, mbstring, openssl, fileinfo, curl, gd` (JPEG, PNG, WebP)
- MySQL 5.7+ or MariaDB 10.3+ (InnoDB, utf8mb4)
- Apache 2.4 (`AllowOverride All`, `mod_rewrite`, `mod_headers`)

## 2. Shared Hosting Setup (Web Installer)
1. Upload the project files to your web root (or a sub-directory such as `/shop/`).
2. Run `composer install --no-dev --optimize-autoloader` (or upload pre-built `vendor/`).
3. Create an empty MySQL/MariaDB database and user with `CREATE, ALTER, INDEX, REFERENCES, TRIGGER` privileges.
4. Set environment variable `MANASFRESH_SETUP_TOKEN` (or create `<private_dir>/setup-token.txt` with a strong random string).
5. Open `https://your-domain.com/install/` in your browser and complete Steps 1–6.
6. After finishing, `/install/` automatically returns HTTP 404.

## 3. Cron Jobs
Add these two cron entries (replace path to PHP and project root):
```cron
*/15 * * * * php /path/to/manasfresh/bin/cron.php >/dev/null 2>&1
0 3 * * *    php /path/to/manasfresh/bin/cleanup.php >/dev/null 2>&1
```

## 4. CLI Installer (Headless)
Set env vars from `.env.example` (never pass secrets as CLI arguments), then run:
```bash
php bin/install-cli.php
```

## 5. Resetting Forgotten Admin Password
```bash
MF_RESET_ADMIN_EMAIL="admin@example.com" MF_RESET_ADMIN_PASSWORD="StrongNewPassword123" php bin/admin-password.php
```

## 6. Optional Ayurvedic Demo Catalog
The baseline installer imports only the minimal `database/seed.sql`. To load the complete Ayurvedic demo dataset (3 hero slides, 6 categories, 24 products with HSN/GST/dimensions, 30 pan-India pincodes, 6 blog posts, and complete Ayurvedic store policies), import the optional seed file after completing installation:
```bash
mysql -h 127.0.0.1 -u YOUR_DB_USER -p YOUR_DB_NAME < database/demo-ayurvedic-seed.sql
```
