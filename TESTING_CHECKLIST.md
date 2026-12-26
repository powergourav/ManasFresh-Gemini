# ManasFresh Manual Acceptance & Testing Checklist

## Installer & Security
- [ ] All 6 web installer steps pass on a fresh DB (23 tables, 2 triggers).
- [ ] `/install/` returns HTTP 404 after `install.lock` is written.
- [ ] Direct HTTP requests to `/includes/`, `/database/`, `/storage/`, `/bin/`, `/config/`, `/vendor/` return 403/404.
- [ ] `uploads/` rejects PHP execution and `.svg` files.
- [ ] `api/init/settings.php` returns NO secrets (`app_secret_key`, `dummy_otp`, `smtp_password`, `sms_webhook_token`, `unmapped_pincode_*`).
- [ ] Maintenance mode returns 503 on storefront while `page.php?slug=privacy`, `page.php?slug=account-deletion`, `api/init/settings.php`, `api/auth/session.php`, `robots.php`, and `/admin/` remain accessible.

## Auth & Account
- [ ] Customer OTP login auto-creates user; admin phone returns identical response with NO SMS sent.
- [ ] Reauth grant works once within 10 minutes for logout-all, phone change, and account deletion.
- [ ] Phone change returns `409 PHONE_IN_USE` without consuming reauth grant.
- [ ] Account delete rejects users with open orders or wallet balance > 0 (`409`).

## Catalog, Shipping, GST
- [ ] Product page pincode check reflects `unmapped_pincode_prepaid` & `unmapped_pincode_cod_policy`.
- [ ] Section 9 example (1.2 kg, 30×20×15 cm) calculates 2.0 kg chargeable weight, prepaid ₹60, COD ₹120.
- [ ] Section 10 example (Maharashtra, ₹1000 @ 5% + ₹120 COD shipping) produces CGST ₹26.66, SGST ₹26.67, total ₹1,120.00.

## Orders & Partial Advance
- [ ] Full Wallet order immediately confirmed & paid; double-submit with same `Idempotency-Key` replays one order.
- [ ] Full UPI/Bank order generates exact-amount `upi://pay?...` link & QR; proof upload accepts JPEG/PNG/WebP/PDF ≤ 5 MB and rejects animated WebP & images > 4000×4000 px.
- [ ] Partial Advance + COD switches quote shipping to COD rate; `advance_only` pincode hides Full COD.
- [ ] Partial Advance + Online blocks `shipped` until balance is verified (`409 BALANCE_UNPAID`).
- [ ] Admin concurrent verify race: second admin gets `409 STALE_ORDER`.
- [ ] Cron auto-expiry cancels unpaid `pending` orders but NEVER cancels `proof_uploaded` orders.
- [ ] Cancel refunds `amount_paid` to wallet exactly once and restores stock once.
- [ ] RTO caps deduction at `min(amount_paid, shipping_cost)` for Partial Advance and generates Credit Note showing "RTO charge retained".
- [ ] Wallet reconciliation report shows zero mismatches across all users.
