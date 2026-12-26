# Database Migrations

This directory starts empty. On a fresh install, the installer runs:

1. `database/schema.sql` — recorded in `schema_migrations` as `0001_schema`
2. `database/seed.sql` — recorded in `schema_migrations` as `0002_seed`

## Future Migrations

- Name new migration files `NNNN_description.sql` starting at `0003_`.
- Migrations must be **additive only** (`CREATE TABLE`, `ALTER TABLE ... ADD`, `INSERT IGNORE` for new settings).
- The migrator rejects migrations containing `DROP`, `TRUNCATE`, or `DELETE` statements.
- Every migration's SHA-256 checksum is recorded in `schema_migrations` so modified files are detected.
- Run upgrades via `php bin/migrate.php` or Admin → Maintenance → Upgrade.

### Optional future mobile-app migration

To add the mobile app later without changing this baseline:
- Add an `access_tokens` table
- Add `orders.is_review_order`
- Insert app settings (`app_min_version_*`, `app_store_url_*`, `retention_token_days`, `review_login_enabled`, `review_phone`, `review_otp`) via `INSERT IGNORE`
