-- ManasFresh v3 fresh-install schema (website only)
-- MySQL 5.7+ / MariaDB 10.3+, InnoDB, utf8mb4. 23 tables + 2 triggers.
-- Run only on a database where none of these tables exist. Contains only CREATE TABLE / CREATE TRIGGER.

-- 1. SCHEMA MIGRATIONS (created first)
CREATE TABLE `schema_migrations` (
  `migration_id`  VARCHAR(100) NOT NULL,
  `checksum`      CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status`        ENUM('running','applied','failed') NOT NULL,
  `failed_step`   INT UNSIGNED NULL,
  `started_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at`  DATETIME NULL,
  `error_message` VARCHAR(500) NULL,
  PRIMARY KEY (`migration_id`),
  KEY `idx_schema_migrations_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. USERS (customers and admins)
CREATE TABLE `users` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`            VARCHAR(150) NULL,
  `email`           VARCHAR(190) NULL,
  `phone`           VARCHAR(16) NULL COMMENT '+91 followed by 10 digits; NULL only after anonymization',
  `password`        VARCHAR(255) NULL COMMENT 'password_hash(); admins only',
  `is_admin`        TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Admins cannot sign in to the storefront with OTP',
  `wallet_balance`  DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `status`          ENUM('active','inactive','blocked') NOT NULL DEFAULT 'active',
  `session_version` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Increment to sign out every session of this user',
  `last_login_at`   DATETIME NULL,
  `last_login_ip`   VARCHAR(45) NULL,
  `anonymized_at`   DATETIME NULL,
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_users_email` (`email`),
  UNIQUE KEY `uniq_users_phone` (`phone`),
  KEY `idx_users_is_admin` (`is_admin`),
  KEY `idx_users_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. SETTINGS
CREATE TABLE `settings` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_key`   VARCHAR(100) NOT NULL,
  `setting_value` LONGTEXT NULL,
  `setting_type`  ENUM('text','number','boolean','json','password','html') NOT NULL DEFAULT 'text',
  `autoload`      TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_settings_key` (`setting_key`),
  KEY `idx_settings_autoload` (`autoload`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. CATEGORIES
CREATE TABLE `categories` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id`     INT UNSIGNED NULL,
  `name`          VARCHAR(150) NOT NULL,
  `slug`          VARCHAR(190) NOT NULL,
  `description`   TEXT NULL,
  `image`         VARCHAR(255) NULL,
  `display_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `status`        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_categories_slug` (`slug`),
  KEY `idx_categories_parent` (`parent_id`),
  KEY `idx_categories_status_order` (`status`, `display_order`),
  CONSTRAINT `fk_categories_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. PRODUCTS
CREATE TABLE `products` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id`       INT UNSIGNED NULL,
  `sku`               VARCHAR(80)  NOT NULL,
  `name`              VARCHAR(190) NOT NULL,
  `slug`              VARCHAR(190) NOT NULL,
  `unit_label`        VARCHAR(40)  NULL COMMENT 'e.g. 500 g, 1 L',
  `short_description` VARCHAR(500) NULL,
  `description`       LONGTEXT NULL COMMENT 'Sanitized HTML',
  `price`             DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'GST-inclusive MRP / list price',
  `sale_price`        DECIMAL(12,2) UNSIGNED NULL COMMENT 'GST-inclusive; <= price',
  `stock`             INT UNSIGNED NOT NULL DEFAULT 0,
  `weight`            DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000 COMMENT 'kg; > 0 for active products',
  `length`            DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'cm',
  `width`             DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'cm',
  `height`            DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'cm',
  `hsn_code`          VARCHAR(8) NULL,
  `gst_percent`       DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `images`            LONGTEXT NULL COMMENT 'JSON array of file names, first = main',
  `status`            ENUM('active','inactive','draft') NOT NULL DEFAULT 'draft',
  `is_featured`       TINYINT(1) NOT NULL DEFAULT 0,
  `views`             INT UNSIGNED NOT NULL DEFAULT 0,
  `sold_count`        INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Units in delivered orders; used by the popular sort',
  `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_products_sku`  (`sku`),
  UNIQUE KEY `uniq_products_slug` (`slug`),
  KEY `idx_products_category` (`category_id`),
  KEY `idx_products_status_category_price` (`status`, `category_id`, `price`),
  KEY `idx_products_stock`    (`stock`),
  KEY `idx_products_featured` (`is_featured`),
  KEY `idx_products_status_sold` (`status`, `sold_count`),
  FULLTEXT KEY `ft_products_search` (`name`, `short_description`),
  CONSTRAINT `fk_products_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. SHIPPING ZONES
CREATE TABLE `shipping_zones` (
  `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `zone_name`               VARCHAR(150) NOT NULL,
  `courier_name`            VARCHAR(150) NULL,
  `estimated_delivery_days` VARCHAR(50)  NULL,
  `is_fallback`             TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Exactly one active fallback zone (enforced by the service)',
  `status`                  ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shipping_zone_name` (`zone_name`),
  KEY `idx_shipping_zones_fallback` (`is_fallback`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. SHIPPING RATES
CREATE TABLE `shipping_rates` (
  `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `zone_id`                 INT UNSIGNED NOT NULL,
  `slab_kg`                 DECIMAL(10,2) UNSIGNED NOT NULL,
  `prepaid_rate`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cod_rate`                DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `prepaid_extra_per_kg`    DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cod_extra_per_kg`        DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cod_handling_fee`        DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `minimum_shipping_charge` DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `status`                  ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shipping_rate_zone_slab` (`zone_id`, `slab_kg`),
  CONSTRAINT `fk_shipping_rates_zone`
    FOREIGN KEY (`zone_id`) REFERENCES `shipping_zones` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. PINCODES
CREATE TABLE `pincodes` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pincode`    CHAR(6) NOT NULL,
  `zone_id`    INT UNSIGNED NULL,
  `city`       VARCHAR(120) NULL,
  `state`      VARCHAR(120) NULL,
  `state_code` CHAR(2) NULL COMMENT 'GST state code',
  `cod_policy` ENUM('none','full','advance_only') NOT NULL DEFAULT 'none'
               COMMENT 'none = prepaid only; full = COD or advance+COD; advance_only = COD only with partial advance',
  `status`     ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pincodes_pincode` (`pincode`),
  KEY `idx_pincodes_zone` (`zone_id`),
  KEY `idx_pincodes_status_cod` (`status`, `cod_policy`),
  CONSTRAINT `fk_pincodes_zone`
    FOREIGN KEY (`zone_id`) REFERENCES `shipping_zones` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. ADDRESSES
CREATE TABLE `addresses` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       INT UNSIGNED NOT NULL,
  `name`          VARCHAR(150) NOT NULL,
  `phone`         VARCHAR(16) NOT NULL,
  `address_line1` VARCHAR(255) NOT NULL,
  `address_line2` VARCHAR(255) NULL,
  `landmark`      VARCHAR(150) NULL,
  `city`          VARCHAR(120) NOT NULL,
  `state`         VARCHAR(120) NOT NULL COMMENT 'Name from the fixed IndianStates list',
  `state_code`    CHAR(2) NOT NULL COMMENT 'GST state code',
  `pincode`       CHAR(6) NOT NULL,
  `country`       VARCHAR(80) NOT NULL DEFAULT 'India',
  `address_type`  ENUM('home','office','other') NOT NULL DEFAULT 'home',
  `company_name`  VARCHAR(190) NULL COMMENT 'B2B buyer, optional',
  `gstin`         VARCHAR(15) NULL COMMENT 'B2B buyer GSTIN, optional; first 2 digits = state_code',
  `is_default`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_addresses_user_default` (`user_id`, `is_default`),
  KEY `idx_addresses_pincode` (`pincode`),
  CONSTRAINT `fk_addresses_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. CART
CREATE TABLE `cart` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `quantity`   INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cart_user_product` (`user_id`, `product_id`),
  KEY `idx_cart_product` (`product_id`),
  CONSTRAINT `fk_cart_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cart_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. ORDERS
CREATE TABLE `orders` (
  `id`                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_number`            VARCHAR(20) NOT NULL,
  `user_id`                 INT UNSIGNED NOT NULL,
  `idempotency_key`         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `row_version`             INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Optimistic lock for admin forms',
  -- amounts (GST-inclusive)
  `subtotal`                DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'Sum of item gross',
  `shipping_cost`           DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'Incl. GST when shipping_gst_percent > 0',
  `shipping_gst_percent`    DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `shipping_taxable_amount` DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `shipping_tax_amount`     DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `shipping_cgst_amount`    DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `shipping_sgst_amount`    DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `shipping_igst_amount`    DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `shipping_hsn_code`       VARCHAR(8) NULL COMMENT 'HSN of the principal item (composite supply)',
  `taxable_amount`          DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'Items + shipping',
  `tax_amount`              DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'Items + shipping',
  `cgst_amount`             DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `sgst_amount`             DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `igst_amount`             DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `final_amount`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'subtotal + shipping_cost',
  -- payment plan
  `payment_plan`            ENUM('full','partial_advance') NOT NULL DEFAULT 'full',
  `payment_method`          ENUM('wallet','upi','bank_transfer','cod') NOT NULL COMMENT 'full: the method; partial: the advance method (never cod)',
  `balance_mode`            ENUM('cod','online') NULL COMMENT 'partial_advance only',
  `advance_amount`          DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '0 for full plan',
  `amount_paid`             DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'Sum of verified order_payments',
  `amount_refunded`         DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `rto_deduction_amount`    DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `payment_status`          ENUM('pending','proof_uploaded','partially_paid','paid','failed','refunded','partially_refunded','retained','void')
                            NOT NULL DEFAULT 'pending',
  `order_status`            ENUM('pending','confirmed','processing','shipped','delivered','returned','cancelled')
                            NOT NULL DEFAULT 'pending',
  `payment_expires_at`      DATETIME NULL COMMENT 'Auto-cancel time while the first required payment is unpaid',
  `balance_due_by`          DATETIME NULL COMMENT 'partial_advance + online balance',
  -- shipping snapshot
  `total_weight_kg`         DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000,
  `volumetric_weight_kg`    DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000,
  `chargeable_weight_kg`    DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000,
  `shipping_rate_type`      ENUM('prepaid','cod') NOT NULL DEFAULT 'prepaid',
  `shipping_breakdown`      LONGTEXT NULL COMMENT 'JSON snapshot: zone, slab, base rate, extra kg charge, COD fee, minimum applied',
  `shipping_address`        LONGTEXT NOT NULL COMMENT 'JSON snapshot',
  `shipping_pincode`        CHAR(6) NOT NULL,
  `shipping_state_code`     CHAR(2) NOT NULL,
  `shipping_zone_id`        INT UNSIGNED NULL,
  `shipping_zone_name`      VARCHAR(150) NULL,
  `courier_name`            VARCHAR(150) NULL,
  `tracking_number`         VARCHAR(150) NULL,
  -- timeline
  `advance_paid_at`         DATETIME NULL,
  `paid_at`                 DATETIME NULL COMMENT 'Fully paid',
  `confirmed_at`            DATETIME NULL,
  `processing_at`           DATETIME NULL,
  `shipped_at`              DATETIME NULL,
  `delivered_at`            DATETIME NULL,
  `returned_at`             DATETIME NULL,
  `cancelled_at`            DATETIME NULL,
  `cancelled_by`            ENUM('customer','admin','system') NULL,
  `cancel_reason`           TEXT NULL,
  `notes`                   TEXT NULL COMMENT 'Customer note',
  `admin_notes`             TEXT NULL,
  -- flags
  `is_shipping_overridden`  TINYINT(1) NOT NULL DEFAULT 0,

  `stock_restored`          TINYINT(1) NOT NULL DEFAULT 0,
  `manual_override_used`    TINYINT(1) NOT NULL DEFAULT 0,
  -- documents, issued at dispatch (GST rule 46: <= 16 chars, consecutive per financial year)
  `invoice_type`            ENUM('tax_invoice','bill_of_supply','sales_bill') NULL,
  `invoice_number`          VARCHAR(16) NULL,
  `invoice_date`            DATETIME NULL,
  `credit_note_number`      VARCHAR(16) NULL,
  `credit_note_date`        DATETIME NULL,
  `seller_legal_name`       VARCHAR(190) NULL,
  `seller_gstin`            VARCHAR(15) NULL,
  `seller_state`            VARCHAR(120) NULL,
  `seller_state_code`       CHAR(2) NULL,
  `seller_address`          VARCHAR(500) NULL,
  `place_of_supply`         VARCHAR(120) NULL,
  `buyer_gstin`             VARCHAR(15) NULL COMMENT 'Snapshot of the address GSTIN',
  `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_orders_order_number` (`order_number`),
  UNIQUE KEY `uniq_orders_invoice_number` (`invoice_number`),
  UNIQUE KEY `uniq_orders_credit_note_number` (`credit_note_number`),
  UNIQUE KEY `uniq_orders_user_idempotency` (`user_id`, `idempotency_key`),
  KEY `idx_orders_user_created` (`user_id`, `created_at`),
  KEY `idx_orders_status_created` (`order_status`, `created_at`),
  KEY `idx_orders_payment_created` (`payment_status`, `created_at`),
  KEY `idx_orders_plan_status` (`payment_plan`, `order_status`),
  KEY `idx_orders_expiry` (`order_status`, `payment_expires_at`),
  KEY `idx_orders_balance_due` (`balance_due_by`),
  KEY `idx_orders_created` (`created_at`),
  KEY `idx_orders_zone` (`shipping_zone_id`),
  CONSTRAINT `fk_orders_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_orders_shipping_zone`
    FOREIGN KEY (`shipping_zone_id`) REFERENCES `shipping_zones` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. ORDER ITEMS (snapshot)
CREATE TABLE `order_items` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`         BIGINT UNSIGNED NOT NULL,
  `product_id`       INT UNSIGNED NULL,
  `product_name`     VARCHAR(190) NOT NULL,
  `product_sku`      VARCHAR(80)  NOT NULL,
  `product_unit`     VARCHAR(40)  NULL,
  `product_hsn_code` VARCHAR(8)   NULL,
  `product_weight`   DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000,
  `product_length`   DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `product_width`    DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `product_height`   DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `quantity`         INT UNSIGNED NOT NULL DEFAULT 1,
  `unit_price`       DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'GST-inclusive',
  `gst_percent`      DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `taxable_amount`   DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `tax_amount`       DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cgst_amount`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `sgst_amount`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `igst_amount`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `total`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'unit_price x quantity',
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order_items_order` (`order_id`),
  KEY `idx_order_items_product` (`product_id`),
  KEY `idx_order_items_sku` (`product_sku`),
  CONSTRAINT `fk_order_items_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_items_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. ORDER STATUS LOGS
CREATE TABLE `order_status_logs` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`           BIGINT UNSIGNED NOT NULL,
  `admin_id`           INT UNSIGNED NULL,
  `admin_name`         VARCHAR(150) NULL,
  `actor`              ENUM('customer','admin','system') NOT NULL DEFAULT 'system',
  `status_type`        ENUM('order_status','payment_status','payment','shipping','wallet','document','system') NOT NULL,
  `old_status`         VARCHAR(80) NULL,
  `new_status`         VARCHAR(80) NOT NULL,
  `reason`             TEXT NULL,
  `is_manual_override` TINYINT(1) NOT NULL DEFAULT 0,
  `ip_address`         VARCHAR(45) NULL,
  `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_osl_order_created` (`order_id`, `created_at`),
  KEY `idx_osl_admin` (`admin_id`),
  KEY `idx_osl_type` (`status_type`),
  KEY `idx_osl_override` (`is_manual_override`),
  CONSTRAINT `fk_osl_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_osl_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. DOCUMENT SEQUENCES (consecutive numbers per document type and financial year)
CREATE TABLE `document_sequences` (
  `doc_type`    ENUM('tax_invoice','bill_of_supply','sales_bill','payment_receipt','credit_note') NOT NULL,
  `fiscal_year` CHAR(4) NOT NULL COMMENT 'e.g. 2627 = 1 Apr 2026 - 31 Mar 2027',
  `last_number` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`doc_type`, `fiscal_year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. WALLET REQUESTS (top-ups and withdrawals)
CREATE TABLE `wallet_requests` (
  `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`               INT UNSIGNED NOT NULL,
  `idempotency_key`       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_type`          ENUM('topup','withdrawal') NOT NULL DEFAULT 'topup',
  `amount`                DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `payment_proof`         VARCHAR(255) NULL COMMENT 'Private file; required for topup',
  `reference_note`        VARCHAR(255) NULL,
  `payout_method`         ENUM('upi','bank_transfer') NULL COMMENT 'withdrawal only',
  `payout_details`        TEXT NULL COMMENT 'AES-256-GCM encrypted JSON (enc1:...); never logged; cleared by retention',
  `payout_reference`      VARCHAR(150) NULL COMMENT 'UTR entered by admin',
  `status`                ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `admin_notes`           TEXT NULL,
  `processed_by_admin_id` INT UNSIGNED NULL,
  `receipt_number`        VARCHAR(16) NULL COMMENT 'Payment receipt for an approved topup',
  `receipt_date`          DATETIME NULL,
  `approved_at`           DATETIME NULL,
  `rejected_at`           DATETIME NULL,
  `cancelled_at`          DATETIME NULL,
  `created_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wr_user_idempotency` (`user_id`, `idempotency_key`),
  UNIQUE KEY `uniq_wr_receipt_number` (`receipt_number`),
  KEY `idx_wr_user_created` (`user_id`, `created_at`),
  KEY `idx_wr_status_type_created` (`status`, `request_type`, `created_at`),
  KEY `idx_wr_admin` (`processed_by_admin_id`),
  CONSTRAINT `fk_wr_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_wr_admin`
    FOREIGN KEY (`processed_by_admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. WALLET TRANSACTIONS (append-only ledger)
CREATE TABLE `wallet_transactions` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`             INT UNSIGNED NOT NULL,
  `operation_key`       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 of e.g. order_refund:123',
  `amount`              DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `type`                ENUM('credit','debit') NOT NULL,
  `description`         VARCHAR(500) NOT NULL,
  `order_id`            BIGINT UNSIGNED NULL,
  `wallet_request_id`   BIGINT UNSIGNED NULL,
  `reference_type`      ENUM('order_payment','order_refund','wallet_topup','withdrawal_hold','withdrawal_reversal','manual_adjustment','system')
                        NOT NULL DEFAULT 'system',
  `reference_id`        VARCHAR(100) NULL,
  `balance_before`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `balance_after`       DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `created_by_admin_id` INT UNSIGNED NULL,
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wt_operation_key` (`operation_key`),
  KEY `idx_wt_user_created` (`user_id`, `created_at`),
  KEY `idx_wt_order` (`order_id`),
  KEY `idx_wt_request` (`wallet_request_id`),
  KEY `idx_wt_admin` (`created_by_admin_id`),
  KEY `idx_wt_reference_type` (`reference_type`),
  CONSTRAINT `fk_wt_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_wt_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_wt_request`
    FOREIGN KEY (`wallet_request_id`) REFERENCES `wallet_requests` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_wt_admin`
    FOREIGN KEY (`created_by_admin_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. ORDER PAYMENTS (full / advance / balance rows; sum of amounts = orders.final_amount)
CREATE TABLE `order_payments` (
  `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`              BIGINT UNSIGNED NOT NULL,
  `user_id`               INT UNSIGNED NOT NULL,
  `purpose`               ENUM('full','advance','balance') NOT NULL,
  `method`                ENUM('wallet','upi','bank_transfer','cod_cash') NULL COMMENT 'NULL = online balance, method not chosen yet',
  `amount`                DECIMAL(12,2) UNSIGNED NOT NULL,
  `status`                ENUM('awaiting_payment','proof_uploaded','verified','rejected','cancelled') NOT NULL DEFAULT 'awaiting_payment',
  `proof_file`            VARCHAR(255) NULL COMMENT 'Private file name',
  `bank_reference`        VARCHAR(150) NULL COMMENT 'UTR / reference entered by customer',
  `proof_uploaded_at`     DATETIME NULL,
  `reject_reason`         VARCHAR(500) NULL,
  `rejected_at`           DATETIME NULL,
  `verified_at`           DATETIME NULL,
  `verified_by_admin_id`  INT UNSIGNED NULL,
  `is_manual_override`    TINYINT(1) NOT NULL DEFAULT 0,
  `wallet_transaction_id` BIGINT UNSIGNED NULL,
  `receipt_number`        VARCHAR(16) NULL COMMENT 'Payment receipt, set when a UPI/bank row is verified',
  `receipt_date`          DATETIME NULL,
  `created_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_op_order_purpose` (`order_id`, `purpose`),
  UNIQUE KEY `uniq_op_wallet_tx` (`wallet_transaction_id`),
  UNIQUE KEY `uniq_op_receipt_number` (`receipt_number`),
  KEY `idx_op_status_created` (`status`, `created_at`),
  KEY `idx_op_user` (`user_id`),
  KEY `idx_op_admin` (`verified_by_admin_id`),
  CONSTRAINT `fk_op_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_op_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_op_admin`
    FOREIGN KEY (`verified_by_admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_op_wallet_tx`
    FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18. BLOG POSTS
CREATE TABLE `blog_posts` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`               VARCHAR(190) NOT NULL,
  `slug`                VARCHAR(190) NOT NULL,
  `excerpt`             VARCHAR(500) NULL,
  `content`             LONGTEXT NOT NULL COMMENT 'Sanitized HTML',
  `image`               VARCHAR(255) NULL,
  `views`               INT UNSIGNED NOT NULL DEFAULT 0,
  `status`              ENUM('draft','published','inactive') NOT NULL DEFAULT 'draft',
  `published_at`        DATETIME NULL,
  `created_by_admin_id` INT UNSIGNED NULL,
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_blog_posts_slug` (`slug`),
  KEY `idx_bp_status_published` (`status`, `published_at`),
  KEY `idx_bp_admin` (`created_by_admin_id`),
  FULLTEXT KEY `ft_blog_search` (`title`, `excerpt`),
  CONSTRAINT `fk_bp_admin`
    FOREIGN KEY (`created_by_admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19. HERO SLIDES
CREATE TABLE `hero_slides` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`         VARCHAR(190) NOT NULL,
  `subtitle`      VARCHAR(500) NULL,
  `image`         VARCHAR(255) NOT NULL,
  `button_text`   VARCHAR(80)  NULL,
  `button_link`   VARCHAR(255) NULL COMMENT 'Relative path or same-site URL only',
  `display_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `status`        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_hs_status_order` (`status`, `display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. OTP ATTEMPTS
CREATE TABLE `otp_attempts` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         INT UNSIGNED NULL COMMENT 'Required for change_phone and reauth',
  `challenge_id`    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `phone`           VARCHAR(16) NOT NULL COMMENT 'E.164',
  `ip_address`      VARCHAR(45) NULL,
  `otp_hash`        VARCHAR(255) NULL COMMENT 'NULL for a Firebase-verified reauth grant',
  `purpose`         ENUM('login','change_phone','reauth') NOT NULL DEFAULT 'login',
  `send_status`     ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  `verify_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `is_verified`     TINYINT(1) NOT NULL DEFAULT 0,
  `expires_at`      DATETIME NOT NULL,
  `verified_at`     DATETIME NULL,
  `consumed_at`     DATETIME NULL COMMENT 'Reauth grant used (single use)',
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_otp_challenge` (`challenge_id`),
  KEY `idx_otp_phone_created` (`phone`, `created_at`),
  KEY `idx_otp_ip_created` (`ip_address`, `created_at`),
  KEY `idx_otp_user` (`user_id`),
  KEY `idx_otp_expires` (`expires_at`),
  CONSTRAINT `fk_otp_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. IDEMPOTENCY KEYS
CREATE TABLE `idempotency_keys` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id`        INT UNSIGNED NOT NULL,
  `operation`       VARCHAR(80) NOT NULL,
  `idempotency_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 of the client key',
  `request_hash`    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status`          ENUM('processing','completed','failed') NOT NULL DEFAULT 'processing',
  `response_code`   SMALLINT UNSIGNED NULL,
  `response_body`   LONGTEXT NULL,
  `resource_type`   VARCHAR(80) NULL,
  `resource_id`     VARCHAR(100) NULL,
  `expires_at`      DATETIME NOT NULL,
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_idempotency_actor_operation_key` (`actor_id`, `operation`, `idempotency_key`),
  KEY `idx_idempotency_expiry` (`expires_at`),
  CONSTRAINT `fk_idempotency_actor`
    FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 22. ADMIN AUDIT LOGS
CREATE TABLE `admin_audit_logs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`      INT UNSIGNED NULL,
  `admin_name`    VARCHAR(150) NULL,
  `action`        VARCHAR(100) NOT NULL,
  `resource_type` VARCHAR(80) NOT NULL,
  `resource_id`   VARCHAR(100) NULL,
  `before_data`   LONGTEXT NULL COMMENT 'Redacted JSON',
  `after_data`    LONGTEXT NULL COMMENT 'Redacted JSON',
  `ip_address`    VARCHAR(45) NULL,
  `request_id`    CHAR(36) NULL,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_audit_admin_created` (`admin_id`, `created_at`),
  KEY `idx_admin_audit_resource` (`resource_type`, `resource_id`),
  KEY `idx_admin_audit_action_created` (`action`, `created_at`),
  CONSTRAINT `fk_admin_audit_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 23. EMAIL OUTBOX
CREATE TABLE `email_outbox` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `dedupe_key`   CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 of event + id',
  `to_email`     VARCHAR(190) NOT NULL,
  `to_name`      VARCHAR(150) NULL,
  `template`     VARCHAR(80) NOT NULL,
  `subject`      VARCHAR(255) NOT NULL,
  `body_html`    LONGTEXT NOT NULL,
  `body_text`    LONGTEXT NOT NULL,
  `related_type` VARCHAR(40) NULL,
  `related_id`   VARCHAR(100) NULL,
  `status`       ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
  `attempts`     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `last_error`   VARCHAR(500) NULL,
  `send_after`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sent_at`      DATETIME NULL,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_email_dedupe` (`dedupe_key`),
  KEY `idx_email_status_send_after` (`status`, `send_after`),
  KEY `idx_email_related` (`related_type`, `related_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- TRIGGERS: the wallet ledger is append-only
CREATE TRIGGER `trg_wallet_transactions_no_update`
BEFORE UPDATE ON `wallet_transactions`
FOR EACH ROW SIGNAL SQLSTATE '45000'
SET MESSAGE_TEXT = 'wallet_transactions is append-only';

CREATE TRIGGER `trg_wallet_transactions_no_delete`
BEFORE DELETE ON `wallet_transactions`
FOR EACH ROW SIGNAL SQLSTATE '45000'
SET MESSAGE_TEXT = 'wallet_transactions is append-only';
