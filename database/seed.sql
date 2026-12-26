-- ManasFresh v3 default non-sensitive data (website only). Run once on a fresh install, never on upgrade.
-- No administrator is seeded: the installer creates it with user-entered values.
-- The installer replaces the empty app_secret_key with 32 random bytes (base64url).

INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_type`, `autoload`) VALUES
-- general
('site_name',                       'ManasFresh',               'text',     1),
('site_tagline',                    'Pure Organic, Pure Life',  'text',     1),
('site_email',                      '',                         'text',     1),
('site_phone',                      '',                         'text',     1),
('site_address',                    'India',                    'text',     1),
('about_us_content',                '<p>Welcome to ManasFresh.</p>', 'html', 1),
('currency',                        'INR',                      'text',     1),
('currency_symbol',                 '₹',                        'text',     1),
('base_url',                        '',                         'text',     1),
('timezone',                        'Asia/Kolkata',             'text',     1),
('app_env',                         'production',               'text',     0),
('app_secret_key',                  '',                         'password', 0),
('schema_version',                  '3',                        'number',   0),
('customer_panel_enabled',          '1',                        'boolean',  1),
('maintenance_mode',                '0',                        'boolean',  1),
('maintenance_message',             'We are updating the store. Please check back soon.', 'text', 1),
-- seller and GST
('gst_enabled',                     '1',                        'boolean',  1),
('seller_legal_name',               '',                         'text',     1),
('seller_gstin',                    '',                         'text',     1),
('seller_state',                    '',                         'text',     1),
('seller_state_code',               '',                         'text',     1),
('seller_address',                  '',                         'text',     1),
('invoice_prefix',                  'MF',                       'text',     0),
('shipping_gst_mode',               'principal_rate',           'text',     1),
('allow_interstate_without_gstin',  '0',                        'boolean',  1),
('unmapped_pincode_prepaid',        '1',                        'boolean',  1),
('unmapped_pincode_cod_policy',     'none',                     'text',     1),
('eway_bill_threshold',             '50000',                    'number',   0),
-- legal (Consumer Protection (E-Commerce) Rules 2020)
('grievance_officer_name',          '',                         'text',     1),
('grievance_officer_email',         '',                         'text',     1),
('grievance_officer_phone',         '',                         'text',     1),
('privacy_policy_content',          '<p>We collect your name, phone, email and delivery address only to process your orders. You can delete your account from your profile. Order, invoice and payment records are kept for the period required by tax law.</p>', 'html', 1),
('account_deletion_content',        '<p>Sign in, open Profile and choose Delete account. You must have no open orders and a zero wallet balance (request a withdrawal first). Your name, phone, email and addresses are removed. Orders, invoices and payment records are kept for the period required by tax law.</p>', 'html', 1),
('terms_content',                   '<p>Prices include GST. Orders are confirmed after payment verification.</p>', 'html', 1),
('refund_policy_content',           '<p>Cancelled orders are refunded to your ManasFresh wallet. You can request a wallet withdrawal to your bank or UPI.</p>', 'html', 1),
('shipping_policy_content',         '<p>Delivery times depend on your pincode and are shown at checkout.</p>', 'html', 1),
-- payments
('wallet_enabled',                  '1',                        'boolean',  1),
('upi_enabled',                     '0',                        'boolean',  1),
('bank_enabled',                    '0',                        'boolean',  1),
('cod_enabled',                     '0',                        'boolean',  1),
('upi_id',                          '',                         'text',     0),
('upi_payee_name',                  '',                         'text',     0),
('upi_number',                      '',                         'text',     0),
('bank_name',                       '',                         'text',     0),
('bank_account_name',               '',                         'text',     0),
('bank_account_number',             '',                         'text',     0),
('bank_ifsc',                       '',                         'text',     0),
('bank_branch',                     '',                         'text',     0),
('cod_max_order_amount',            '0',                        'number',   1),
('unpaid_order_expiry_hours',       '24',                       'number',   1),
-- partial advance
('partial_advance_enabled',         '0',                        'boolean',  1),
('partial_advance_type',            'percent',                  'text',     1),
('partial_advance_value',           '20',                       'number',   1),
('partial_advance_min_amount',      '100',                      'number',   1),
('partial_advance_min_order_value', '500',                      'number',   1),
('partial_advance_balance_modes',   'cod',                      'text',     1),
('partial_advance_required_for_cod','0',                        'boolean',  1),
('partial_advance_rto_deduction',   'shipping_cost',            'text',     1),
('partial_balance_due_days',        '7',                        'number',   1),
('partial_advance_policy_text',     '<p>Pay a part of the order amount now and the rest later. If you cancel before dispatch, the full amount paid is refunded to your wallet. If a cash-on-delivery order is refused at delivery, the shipping charge may be deducted from the advance and the rest is refunded to your wallet.</p>', 'html', 1),
-- wallet
('wallet_min_addition',             '100',                      'number',   1),
('wallet_max_addition',             '100000',                   'number',   1),
('wallet_withdrawal_enabled',       '1',                        'boolean',  1),
('wallet_min_withdrawal',           '100',                      'number',   1),
-- shipping
('volumetric_divisor',              '5000',                     'number',   1),
('weight_rounding_mode',            'next_0_5kg',               'text',     1),
('low_stock_threshold',             '5',                        'number',   1),
-- OTP
('otp_mode',                        'disabled',                 'text',     1),
('dummy_otp',                       '',                         'password', 0),
('otp_expiry_minutes',              '5',                        'number',   1),
('otp_resend_cooldown_seconds',     '60',                       'number',   1),
('otp_max_per_phone_per_hour',      '5',                        'number',   1),
('otp_max_per_ip_per_hour',         '20',                       'number',   1),
('otp_max_verify_attempts',         '5',                        'number',   1),
('sms_webhook_url',                 '',                         'text',     0),
('sms_webhook_token',               '',                         'password', 0),
('sms_sender_id',                   '',                         'text',     0),
('firebase_web_api_key',            '',                         'text',     1),
('firebase_auth_domain',            '',                         'text',     1),
('firebase_project_id',             '',                         'text',     1),
('firebase_app_id',                 '',                         'text',     1),
-- email
('smtp_enabled',                    '0',                        'boolean',  0),
('smtp_host',                       '',                         'text',     0),
('smtp_port',                       '587',                      'number',   0),
('smtp_username',                   '',                         'text',     0),
('smtp_password',                   '',                         'password', 0),
('smtp_encryption',                 'tls',                      'text',     0),
('smtp_from_email',                 '',                         'text',     0),
('smtp_from_name',                  'ManasFresh',               'text',     0),
('admin_notification_email',        '',                         'text',     0),
-- retention
('retention_otp_days',              '30',                       'number',   0),
('retention_temp_upload_hours',     '24',                       'number',   0),
('retention_proof_days',            '2190',                     'number',   0),
('retention_payout_details_days',   '180',                      'number',   0),
('retention_email_days',            '90',                       'number',   0),
('retention_audit_days',            '365',                      'number',   0);

INSERT INTO `categories` (`id`, `name`, `slug`, `description`, `status`, `display_order`) VALUES
(1, 'Organic Products', 'organic-products', 'Default organic products category.', 'active', 1);

INSERT INTO `shipping_zones`
(`id`, `zone_name`, `courier_name`, `estimated_delivery_days`, `is_fallback`, `status`) VALUES
(1, 'Local Zone',    'Default Courier', '1-3 days', 0, 'active'),
(2, 'Regional Zone', 'Default Courier', '3-5 days', 0, 'active'),
(3, 'Fallback Zone', 'Default Courier', '5-8 days', 1, 'active');

INSERT INTO `shipping_rates`
(`zone_id`, `slab_kg`, `prepaid_rate`, `cod_rate`, `prepaid_extra_per_kg`, `cod_extra_per_kg`,
 `cod_handling_fee`, `minimum_shipping_charge`, `status`) VALUES
(1,  2.00,  60.00,   90.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(1,  5.00, 120.00,  160.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(1, 10.00, 220.00,  280.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(1, 20.00, 400.00,  500.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(2,  2.00,  90.00,  130.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(2,  5.00, 180.00,  240.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(2, 10.00, 340.00,  430.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(2, 20.00, 650.00,  820.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(3,  2.00, 120.00,  180.00, 45.00, 60.00, 50.00, 120.00, 'active'),
(3,  5.00, 240.00,  340.00, 45.00, 60.00, 50.00, 120.00, 'active'),
(3, 10.00, 460.00,  620.00, 45.00, 60.00, 50.00, 120.00, 'active'),
(3, 20.00, 900.00, 1200.00, 45.00, 60.00, 50.00, 120.00, 'active');
