<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Money;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Request;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Core\Validator;

/**
 * Admin creation of WhatsApp / Phone / external repeat-buyer orders.
 * Reuses Gst, Shipping, PartialAdvance, DocumentNumber, Payment::reconcileOrder, and Audit
 * so stock, receipts (MFP/...), GST invoices (MFI/...), and payment ledgers stay consistent.
 */
final class ManualOrder
{
    /** @var string[] */
    public const SOURCES = ['WhatsApp', 'Phone', 'Instagram', 'Walk-in', 'Other'];

    /**
     * @param array<string, mixed> $input
     * @return array{order_id: int, order_number: string, user_id: int, final_amount: string, amount_paid: string, payment_status: string, order_status: string, receipt_number: string|null}
     */
    public static function create(array $input, int $adminId, string $adminName): array
    {
        $rawSource = (string) ($input['source'] ?? 'WhatsApp');
        $source = in_array($rawSource, self::SOURCES, true) ? $rawSource : 'WhatsApp';
        $customerMode = (string) ($input['customer_mode'] ?? 'existing');
        if (!in_array($customerMode, ['existing', 'new'], true)) {
            throw new ApiException(422, 'INVALID_CUSTOMER_MODE', 'Choose Existing Buyer or New Buyer.');
        }

        $plan = (string) ($input['payment_plan'] ?? 'full');
        $method = (string) ($input['payment_method'] ?? 'upi');
        $balanceMode = $plan === 'partial_advance' ? (string) ($input['balance_mode'] ?? 'cod') : null;
        if (!in_array($plan, ['full', 'partial_advance'], true)) {
            throw new ApiException(422, 'INVALID_PLAN', 'Payment plan must be full or partial_advance.');
        }
        if (!in_array($method, ['upi', 'bank_transfer', 'cod'], true)) {
            throw new ApiException(422, 'INVALID_METHOD', 'Payment method must be UPI, Bank Transfer, or COD.');
        }
        if ($plan === 'partial_advance') {
            if ($method === 'cod') {
                throw new ApiException(422, 'INVALID_ADVANCE_METHOD', 'Advance payment cannot use COD. Choose UPI or Bank Transfer.');
            }
            if (!in_array($balanceMode, ['cod', 'online'], true)) {
                throw new ApiException(422, 'INVALID_BALANCE_MODE', 'Balance mode must be COD or Online.');
            }
        }

        $markPaid = !empty($input['mark_paid']) && in_array($method, ['upi', 'bank_transfer'], true);
        $paymentRef = Validator::cleanSingleLine((string) ($input['payment_reference'] ?? ''), 120);
        $notesRaw = Validator::cleanText((string) ($input['notes'] ?? ''), 450);
        $fullNotes = '[' . $source . ' Order]' . ($notesRaw !== '' ? ' ' . $notesRaw : '');

        $shippingOverrideRaw = trim((string) ($input['custom_shipping'] ?? ''));
        $shippingOverridePaise = null;
        if ($shippingOverrideRaw !== '') {
            $shippingOverridePaise = Money::toPaise($shippingOverrideRaw);
            if ($shippingOverridePaise < 0) {
                throw new ApiException(422, 'INVALID_SHIPPING', 'Custom shipping charge cannot be negative.');
            }
        }

        $advanceOverrideRaw = trim((string) ($input['custom_advance'] ?? ''));
        $advanceOverridePaise = null;
        if ($plan === 'partial_advance' && $advanceOverrideRaw !== '') {
            $advanceOverridePaise = Money::toPaise($advanceOverrideRaw);
            if ($advanceOverridePaise <= 0) {
                throw new ApiException(422, 'INVALID_ADVANCE', 'Custom advance amount must be greater than zero.');
            }
        }

        // Normalize product line items (merge duplicates by product_id)
        $rawItems = is_array($input['items'] ?? null) ? $input['items'] : [];
        $mergedItems = [];
        foreach ($rawItems as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pid = (int) ($row['product_id'] ?? 0);
            $qty = (int) ($row['quantity'] ?? 0);
            if ($pid <= 0 || $qty <= 0) {
                continue;
            }
            if ($qty > 500) {
                throw new ApiException(422, 'INVALID_QTY', 'Quantity per item cannot exceed 500.');
            }
            $priceRaw = trim((string) ($row['unit_price'] ?? ''));
            $customPricePaise = null;
            if ($priceRaw !== '') {
                $customPricePaise = Money::toPaise($priceRaw);
                if ($customPricePaise <= 0) {
                    throw new ApiException(422, 'INVALID_PRICE', 'Custom unit price must be greater than zero.');
                }
            }
            if (!isset($mergedItems[$pid])) {
                $mergedItems[$pid] = ['product_id' => $pid, 'quantity' => $qty, 'custom_price_paise' => $customPricePaise];
            } else {
                $mergedItems[$pid]['quantity'] += $qty;
                if ($customPricePaise !== null) {
                    $mergedItems[$pid]['custom_price_paise'] = $customPricePaise;
                }
            }
        }
        if ($mergedItems === []) {
            throw new ApiException(422, 'NO_ITEMS', 'Please add at least one product with quantity >= 1.');
        }
        ksort($mergedItems); // Lock products in ascending id order

        return Database::transaction(static function () use (
            $input, $adminId, $adminName, $source, $customerMode, $plan, $method, $balanceMode,
            $markPaid, $paymentRef, $fullNotes, $shippingOverridePaise, $advanceOverridePaise, $mergedItems
        ): array {
            $pdo = Database::connection();
            $now = Time::nowUtcSql();

            // 1. Resolve or create buyer
            if ($customerMode === 'existing') {
                $userId = (int) ($input['user_id'] ?? 0);
                if ($userId <= 0) {
                    throw new ApiException(422, 'USER_REQUIRED', 'Please select an existing buyer.');
                }
                $uStmt = $pdo->prepare('SELECT id, name, email, phone, status, is_admin, anonymized_at FROM users WHERE id = ? FOR UPDATE');
                $uStmt->execute([$userId]);
                $user = $uStmt->fetch();
                if (!is_array($user) || (int) $user['is_admin'] === 1 || $user['anonymized_at'] !== null) {
                    throw new ApiException(404, 'USER_NOT_FOUND', 'Selected buyer account was not found.');
                }
                if ($user['status'] !== 'active') {
                    throw new ApiException(422, 'USER_INACTIVE', 'Selected buyer account is not active.');
                }
            } else {
                $newName = Validator::cleanSingleLine((string) ($input['new_name'] ?? ''), 120);
                $newPhone = Phone::normalize((string) ($input['new_phone'] ?? ''));
                $newEmailRaw = trim((string) ($input['new_email'] ?? ''));
                if ($newName === '') {
                    throw new ApiException(422, 'NAME_REQUIRED', 'Buyer full name is required.');
                }
                if ($newPhone === null) {
                    throw new ApiException(422, 'INVALID_PHONE', 'Enter a valid +91 10-digit Indian mobile number for the new buyer.');
                }
                if ($newEmailRaw !== '' && !filter_var($newEmailRaw, FILTER_VALIDATE_EMAIL)) {
                    throw new ApiException(422, 'INVALID_EMAIL', 'Enter a valid email address or leave it blank.');
                }
                $existingUser = Database::fetchOne('SELECT id, name FROM users WHERE phone = ? LIMIT 1', [$newPhone]);
                if ($existingUser !== null) {
                    throw new ApiException(
                        422,
                        'PHONE_EXISTS',
                        'This mobile number already belongs to existing buyer "' . ($existingUser['name'] ?: 'ID #' . $existingUser['id']) . '". Please switch to Existing Buyer.'
                    );
                }
                Database::execute(
                    "INSERT INTO users (name, email, phone, is_admin, wallet_balance, status, session_version)
                     VALUES (?, ?, ?, 0, '0.00', 'active', 1)",
                    [$newName, $newEmailRaw !== '' ? $newEmailRaw : null, $newPhone]
                );
                $userId = Database::lastInsertId();
                $user = [
                    'id' => $userId,
                    'name' => $newName,
                    'email' => $newEmailRaw !== '' ? $newEmailRaw : null,
                    'phone' => $newPhone,
                ];
            }

            // 2. Resolve delivery address (saved or inline)
            $savedAddressId = ($customerMode === 'existing') ? (int) ($input['address_id'] ?? 0) : 0;
            $addrSnapshot = null;
            if ($savedAddressId > 0) {
                $addr = Database::fetchOne(
                    'SELECT * FROM addresses WHERE id = ? AND user_id = ? LIMIT 1',
                    [$savedAddressId, $userId]
                );
                if ($addr === null) {
                    throw new ApiException(404, 'ADDRESS_NOT_FOUND', 'Selected saved address does not belong to this buyer.');
                }
                $addrSnapshot = [
                    'name' => (string) $addr['name'],
                    'phone' => (string) $addr['phone'],
                    'address_line1' => (string) $addr['address_line1'],
                    'address_line2' => $addr['address_line2'],
                    'landmark' => $addr['landmark'],
                    'city' => (string) $addr['city'],
                    'state' => (string) $addr['state'],
                    'state_code' => (string) $addr['state_code'],
                    'pincode' => (string) $addr['pincode'],
                    'country' => (string) ($addr['country'] ?: 'India'),
                    'address_type' => (string) ($addr['address_type'] ?: 'home'),
                    'company_name' => $addr['company_name'],
                    'gstin' => $addr['gstin'],
                ];
            } else {
                $aName = Validator::cleanSingleLine((string) ($input['addr_name'] ?? ''), 120);
                if ($aName === '') {
                    $aName = (string) ($user['name'] ?? '');
                }
                $aPhoneRaw = trim((string) ($input['addr_phone'] ?? ''));
                $aPhone = $aPhoneRaw !== '' ? Phone::normalize($aPhoneRaw) : (string) ($user['phone'] ?? '');
                $aLine1 = Validator::cleanSingleLine((string) ($input['addr_line1'] ?? ''), 255);
                $aLine2 = Validator::cleanSingleLine((string) ($input['addr_line2'] ?? ''), 255) ?: null;
                $aLandmark = Validator::cleanSingleLine((string) ($input['addr_landmark'] ?? ''), 190) ?: null;
                $aCity = Validator::cleanSingleLine((string) ($input['addr_city'] ?? ''), 120);
                $aStateCode = trim((string) ($input['addr_state_code'] ?? ''));
                $aPincode = trim((string) ($input['addr_pincode'] ?? ''));
                $aCompany = Validator::cleanSingleLine((string) ($input['addr_company'] ?? ''), 190) ?: null;
                $aGstin = strtoupper(trim((string) ($input['addr_gstin'] ?? '')));

                if ($aName === '' || $aPhone === null || $aLine1 === '' || $aCity === '') {
                    throw new ApiException(422, 'ADDRESS_INCOMPLETE', 'Delivery name, valid +91 phone, address line 1, and city are required.');
                }
                if (!IndianStates::isValidCode($aStateCode)) {
                    throw new ApiException(422, 'INVALID_STATE', 'Please select a valid Indian delivery state.');
                }
                if (!Validator::isValidPincode($aPincode)) {
                    throw new ApiException(422, 'INVALID_PINCODE', 'Please enter a valid 6-digit Indian pincode.');
                }
                if ($aGstin !== '' && !Validator::isValidGstin($aGstin, $aStateCode)) {
                    throw new ApiException(422, 'INVALID_BUYER_GSTIN', 'Buyer GSTIN is invalid or does not match the selected state code.');
                }
                $aState = IndianStates::name($aStateCode) ?? '';

                $addrSnapshot = [
                    'name' => $aName,
                    'phone' => $aPhone,
                    'address_line1' => $aLine1,
                    'address_line2' => $aLine2,
                    'landmark' => $aLandmark,
                    'city' => $aCity,
                    'state' => $aState,
                    'state_code' => $aStateCode,
                    'pincode' => $aPincode,
                    'country' => 'India',
                    'address_type' => 'home',
                    'company_name' => $aCompany,
                    'gstin' => $aGstin !== '' ? $aGstin : null,
                ];

                if (!empty($input['save_address']) || $customerMode === 'new') {
                    $hasDefault = Database::fetchValue('SELECT id FROM addresses WHERE user_id = ? AND is_default = 1 LIMIT 1', [$userId]);
                    Database::execute(
                        'INSERT INTO addresses (user_id, name, phone, address_line1, address_line2, landmark, city, state, state_code, pincode, country, address_type, company_name, gstin, is_default)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $userId, $aName, $aPhone, $aLine1, $aLine2, $aLandmark,
                            $aCity, $aState, $aStateCode, $aPincode, 'India', 'home',
                            $aCompany, $aGstin !== '' ? $aGstin : null, $hasDefault === null ? 1 : 0,
                        ]
                    );
                }
            }

            // 3. Inter-state guard (same rule as storefront)
            $sellerStateCode = Settings::get('seller_state_code', '');
            $hasValidSellerGstin = Settings::hasValidSellerGstin();
            $allowInterstateNoGstin = Settings::getBool('allow_interstate_without_gstin', false);
            if (!$hasValidSellerGstin && !$allowInterstateNoGstin && $sellerStateCode !== '' && $addrSnapshot['state_code'] !== $sellerStateCode) {
                throw new ApiException(
                    422,
                    'INTERSTATE_NOT_ALLOWED',
                    'Seller GSTIN is not configured for inter-state orders outside ' . (IndianStates::name($sellerStateCode) ?? 'seller state') . '.'
                );
            }

            // 4. Lock products in ascending id order & verify stock
            $productIds = array_keys($mergedItems);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $pStmt = $pdo->prepare("SELECT * FROM products WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE");
            $pStmt->execute($productIds);
            $productsById = [];
            foreach ($pStmt->fetchAll() as $p) {
                $productsById[(int) $p['id']] = $p;
            }

            $weightItems = [];
            $gstItems = [];
            foreach ($mergedItems as $pid => $mi) {
                if (!isset($productsById[$pid])) {
                    throw new ApiException(422, 'PRODUCT_NOT_FOUND', 'Product ID #' . $pid . ' was not found.');
                }
                $prod = $productsById[$pid];
                $qty = $mi['quantity'];
                if ((int) $prod['stock'] < $qty) {
                    throw new ApiException(422, 'OUT_OF_STOCK', 'Insufficient stock for ' . $prod['name'] . ' (available: ' . (int) $prod['stock'] . ').');
                }
                $listPaise = Money::toPaise((string) $prod['price']);
                $salePaise = ($prod['sale_price'] !== null && (string) $prod['sale_price'] !== '')
                    ? Money::toPaise((string) $prod['sale_price'])
                    : null;
                $defaultPaise = ($salePaise !== null && $salePaise > 0 && $salePaise < $listPaise) ? $salePaise : $listPaise;
                $unitPaise = $mi['custom_price_paise'] ?? $defaultPaise;

                $weightItems[] = [
                    'weight_kg' => (string) $prod['weight'],
                    'length_cm' => (string) $prod['length'],
                    'width_cm' => (string) $prod['width'],
                    'height_cm' => (string) $prod['height'],
                    'quantity' => $qty,
                ];
                $gstItems[] = [
                    'product_id' => $pid,
                    'quantity' => $qty,
                    'unit_price_paise' => $unitPaise,
                    'gst_percent' => (string) $prod['gst_percent'],
                    'hsn_code' => $prod['hsn_code'] ?? null,
                    'name' => (string) $prod['name'],
                    'sku' => (string) $prod['sku'],
                    'unit_label' => $prod['unit_label'] ?? null,
                    'weight' => (string) $prod['weight'],
                    'length' => (string) $prod['length'],
                    'width' => (string) $prod['width'],
                    'height' => (string) $prod['height'],
                ];
            }

            // 5. Shipping calculation (auto by pincode/zone, or explicit manual override)
            $isCodRate = ($plan === 'full' && $method === 'cod') || ($plan === 'partial_advance' && $balanceMode === 'cod');
            $rateType = $isCodRate ? 'cod' : 'prepaid';
            $weights = Shipping::calculateWeights(
                $weightItems,
                Settings::getInt('volumetric_divisor', 5000),
                Settings::get('weight_rounding_mode', 'next_0_5kg')
            );
            $resolved = Shipping::resolvePincode($addrSnapshot['pincode']);

            $zoneId = null;
            $zoneName = 'Manual / Custom';
            $shipSnapshot = [];
            if ($shippingOverridePaise !== null) {
                $shippingCostPaise = $shippingOverridePaise;
                if ($resolved['zone'] !== null) {
                    $zoneId = (int) $resolved['zone']['id'];
                    $zoneName = (string) $resolved['zone']['zone_name'];
                }
                $shipSnapshot = [
                    'zone_id' => $zoneId,
                    'zone_name' => $zoneName,
                    'actual_weight_kg' => Shipping::gramsToKgString($weights['actual_g']),
                    'volumetric_weight_kg' => Shipping::gramsToKgString($weights['volumetric_g']),
                    'chargeable_weight_kg' => Shipping::gramsToKgString($weights['chargeable_g']),
                    'rate_type' => $rateType,
                    'cost' => Money::toDecimal($shippingCostPaise),
                    'manual_override' => true,
                    'source' => $source,
                ];
            } else {
                if (!$resolved['serviceable'] || $resolved['zone'] === null) {
                    throw new ApiException(
                        422,
                        'NOT_SERVICEABLE',
                        ($resolved['reason'] ?? 'Pincode not serviceable.') . ' Enter a Custom Shipping ₹ amount to override.'
                    );
                }
                $zoneId = (int) $resolved['zone']['id'];
                $zoneName = (string) $resolved['zone']['zone_name'];
                $calcShip = Shipping::calculateForZone($zoneId, $weights, $rateType);
                $shippingCostPaise = $calcShip['shipping_cost_paise'];
                $shipSnapshot = [
                    'zone_id' => $zoneId,
                    'zone_name' => $zoneName,
                    'courier_name' => $resolved['zone']['courier_name'],
                    'estimated_delivery_days' => $resolved['zone']['estimated_delivery_days'],
                    'is_fallback' => $resolved['is_fallback'],
                    'actual_weight_kg' => Shipping::gramsToKgString($calcShip['actual_g']),
                    'volumetric_weight_kg' => Shipping::gramsToKgString($calcShip['volumetric_g']),
                    'chargeable_weight_kg' => Shipping::gramsToKgString($calcShip['chargeable_g']),
                    'rate_type' => $calcShip['rate_type'],
                    'slab_kg' => $calcShip['slab_kg'],
                    'base_rate' => Money::toDecimal($calcShip['base_rate_paise']),
                    'extra_kg' => $calcShip['extra_kg'],
                    'extra_per_kg' => Money::toDecimal($calcShip['extra_per_kg_paise']),
                    'extra_kg_charge' => Money::toDecimal($calcShip['extra_kg_charge_paise']),
                    'cod_handling_fee' => Money::toDecimal($calcShip['cod_handling_fee_paise']),
                    'minimum_shipping_charge' => Money::toDecimal($calcShip['minimum_shipping_charge_paise']),
                    'minimum_applied' => $calcShip['minimum_applied'],
                    'cost' => Money::toDecimal($shippingCostPaise),
                    'manual_override' => false,
                    'source' => $source,
                ];
            }

            // 6. GST calculation (exact store GST rules)
            $gst = Gst::calculate(
                $gstItems,
                $shippingCostPaise,
                $sellerStateCode,
                $addrSnapshot['state_code'],
                Settings::getBool('gst_enabled', false),
                Settings::get('seller_gstin', ''),
                Settings::get('shipping_gst_mode', 'principal_rate')
            );
            $finalPaise = $gst['final_amount_paise'];
            $shipSnapshot['gst_percent'] = $gst['shipping_gst_percent'];
            $shipSnapshot['hsn_code'] = $gst['shipping_hsn_code'];

            // 7. Partial Advance split (custom override or store formula)
            $advancePaise = 0;
            $balancePaise = 0;
            if ($plan === 'partial_advance') {
                if ($advanceOverridePaise !== null) {
                    if ($advanceOverridePaise >= $finalPaise) {
                        throw new ApiException(422, 'INVALID_ADVANCE', 'Custom advance must be less than order total (' . Money::formatInr($finalPaise) . ').');
                    }
                    $advancePaise = $advanceOverridePaise;
                    $balancePaise = $finalPaise - $advancePaise;
                } else {
                    $split = PartialAdvance::calculateSplit(
                        $finalPaise,
                        Settings::get('partial_advance_type', 'percent'),
                        Settings::get('partial_advance_value', '20'),
                        Settings::getMoneyPaise('partial_advance_min_amount', 10000),
                        0 // Admin manual order allows partial advance regardless of min order value
                    );
                    if ($split === null) {
                        throw new ApiException(422, 'PARTIAL_NOT_APPLICABLE', 'Order total is too small for automatic partial advance. Enter a Custom Advance ₹ amount or select Full.');
                    }
                    $advancePaise = $split['advance_paise'];
                    $balancePaise = $split['balance_paise'];
                }
            }

            // 8. Unique order number
            $orderNumber = '';
            for ($try = 0; $try < 5; $try++) {
                $candidate = Order::generateOrderNumber();
                if (Database::fetchValue('SELECT 1 FROM orders WHERE order_number = ? LIMIT 1', [$candidate]) === null) {
                    $orderNumber = $candidate;
                    break;
                }
            }
            if ($orderNumber === '') {
                throw new ApiException(500, 'ORDER_NUMBER_ERROR', 'Unable to generate order number. Please retry.');
            }

            $expiryHours = max(1, Settings::getInt('unpaid_order_expiry_hours', 24));
            $dueDays = max(1, Settings::getInt('partial_balance_due_days', 7));
            $paymentExpiresAt = (!$markPaid && in_array($method, ['upi', 'bank_transfer'], true))
                ? Time::addHoursSql($expiryHours)
                : null;
            $isConfirmedNow = ($plan === 'full' && $method === 'cod') || $markPaid;
            $initialOrderStatus = $isConfirmedNow ? 'confirmed' : 'pending';
            $confirmedAt = $isConfirmedNow ? $now : null;
            $paidAt = ($markPaid && $plan === 'full') ? $now : null;
            $advancePaidAt = ($markPaid && $plan === 'partial_advance') ? $now : null;
            $balanceDueBy = ($markPaid && $plan === 'partial_advance' && $balanceMode === 'online')
                ? Time::addDaysSql($dueDays)
                : null;
            $sellerStateName = Settings::get('seller_state', IndianStates::name($sellerStateCode) ?? '');
            $idempotencyHash = hash('sha256', 'manual:' . $adminId . ':' . bin2hex(random_bytes(16)));

            Database::execute(
                'INSERT INTO orders (
                    order_number, user_id, idempotency_key, row_version,
                    subtotal, shipping_cost, shipping_gst_percent, shipping_taxable_amount,
                    shipping_tax_amount, shipping_cgst_amount, shipping_sgst_amount, shipping_igst_amount,
                    shipping_hsn_code, taxable_amount, tax_amount, cgst_amount, sgst_amount, igst_amount, final_amount,
                    payment_plan, payment_method, balance_mode, advance_amount, amount_paid, payment_status, order_status,
                    payment_expires_at, balance_due_by,
                    total_weight_kg, volumetric_weight_kg, chargeable_weight_kg, shipping_rate_type,
                    shipping_breakdown, shipping_address, shipping_pincode, shipping_state_code,
                    shipping_zone_id, shipping_zone_name,
                    advance_paid_at, paid_at, confirmed_at, notes,
                    seller_legal_name, seller_gstin, seller_state, seller_state_code, seller_address,
                    place_of_supply, buyer_gstin
                ) VALUES (
                    ?, ?, ?, 1,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, 0.00, \'pending\', ?,
                    ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?
                )',
                [
                    $orderNumber, $userId, $idempotencyHash,
                    Money::toDecimal($gst['subtotal_paise']), Money::toDecimal($shippingCostPaise),
                    $gst['shipping_gst_percent'], Money::toDecimal($gst['shipping_taxable_paise']),
                    Money::toDecimal($gst['shipping_tax_paise']), Money::toDecimal($gst['shipping_cgst_paise']),
                    Money::toDecimal($gst['shipping_sgst_paise']), Money::toDecimal($gst['shipping_igst_paise']),
                    $gst['shipping_hsn_code'], Money::toDecimal($gst['taxable_amount_paise']),
                    Money::toDecimal($gst['tax_amount_paise']), Money::toDecimal($gst['cgst_amount_paise']),
                    Money::toDecimal($gst['sgst_amount_paise']), Money::toDecimal($gst['igst_amount_paise']),
                    Money::toDecimal($finalPaise),
                    $plan, $method, $balanceMode, Money::toDecimal($advancePaise), $initialOrderStatus,
                    $paymentExpiresAt, $balanceDueBy,
                    $shipSnapshot['actual_weight_kg'], $shipSnapshot['volumetric_weight_kg'],
                    $shipSnapshot['chargeable_weight_kg'], $rateType,
                    json_encode($shipSnapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    json_encode($addrSnapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $addrSnapshot['pincode'], $addrSnapshot['state_code'],
                    $zoneId, $zoneName,
                    $advancePaidAt, $paidAt, $confirmedAt, $fullNotes,
                    Settings::get('seller_legal_name', Settings::get('site_name', 'ManasFresh')),
                    Settings::get('seller_gstin', '') ?: null,
                    $sellerStateName !== '' ? $sellerStateName : null,
                    $sellerStateCode !== '' ? $sellerStateCode : null,
                    Settings::get('seller_address', '') ?: null,
                    $addrSnapshot['state'] . ' (' . $addrSnapshot['state_code'] . ')',
                    $addrSnapshot['gstin'] ?? null,
                ]
            );
            $orderId = Database::lastInsertId();

            // 9. Insert order_items snapshot and decrement stock atomically
            $metaById = [];
            foreach ($gstItems as $gi) {
                $metaById[$gi['product_id']] = $gi;
            }
            foreach ($gst['items'] as $line) {
                $meta = $metaById[$line['product_id']];
                Database::execute(
                    'INSERT INTO order_items (
                        order_id, product_id, product_name, product_sku, product_unit, product_hsn_code,
                        product_weight, product_length, product_width, product_height,
                        quantity, unit_price, gst_percent, taxable_amount, tax_amount,
                        cgst_amount, sgst_amount, igst_amount, total
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $orderId, $line['product_id'], $meta['name'], $meta['sku'], $meta['unit_label'], $line['hsn_code'],
                        $meta['weight'], $meta['length'], $meta['width'], $meta['height'],
                        $line['quantity'], Money::toDecimal($line['unit_price_paise']), $line['gst_percent'],
                        Money::toDecimal($line['taxable_paise']), Money::toDecimal($line['tax_paise']),
                        Money::toDecimal($line['cgst_paise']), Money::toDecimal($line['sgst_paise']),
                        Money::toDecimal($line['igst_paise']), Money::toDecimal($line['gross_paise']),
                    ]
                );
                $upd = Database::execute(
                    'UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?',
                    [$line['quantity'], $line['product_id'], $line['quantity']]
                );
                if ($upd !== 1) {
                    throw new ApiException(409, 'OUT_OF_STOCK', 'Stock changed while saving order for ' . $meta['name'] . '. Please retry.');
                }
            }

            // 10. Create order_payments rows summing exactly to final_amount
            $receiptNumber = null;
            if ($plan === 'full') {
                if ($method === 'cod') {
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status)
                         VALUES (?, ?, 'full', 'cod_cash', ?, 'awaiting_payment')",
                        [$orderId, $userId, Money::toDecimal($finalPaise)]
                    );
                } elseif ($markPaid) {
                    $receiptNumber = DocumentNumber::allocate('payment_receipt');
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status, bank_reference, verified_at, verified_by_admin_id, is_manual_override, receipt_number, receipt_date)
                         VALUES (?, ?, 'full', ?, ?, 'verified', ?, ?, ?, 1, ?, ?)",
                        [
                            $orderId, $userId, $method, Money::toDecimal($finalPaise),
                            $paymentRef !== '' ? $paymentRef : ($source . ' payment verified'),
                            $now, $adminId, $receiptNumber, $now,
                        ]
                    );
                } else {
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status, bank_reference)
                         VALUES (?, ?, 'full', ?, ?, 'awaiting_payment', ?)",
                        [$orderId, $userId, $method, Money::toDecimal($finalPaise), $paymentRef !== '' ? $paymentRef : null]
                    );
                }
            } else {
                if ($markPaid) {
                    $receiptNumber = DocumentNumber::allocate('payment_receipt');
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status, bank_reference, verified_at, verified_by_admin_id, is_manual_override, receipt_number, receipt_date)
                         VALUES (?, ?, 'advance', ?, ?, 'verified', ?, ?, ?, 1, ?, ?)",
                        [
                            $orderId, $userId, $method, Money::toDecimal($advancePaise),
                            $paymentRef !== '' ? $paymentRef : ($source . ' advance verified'),
                            $now, $adminId, $receiptNumber, $now,
                        ]
                    );
                } else {
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status, bank_reference)
                         VALUES (?, ?, 'advance', ?, ?, 'awaiting_payment', ?)",
                        [$orderId, $userId, $method, Money::toDecimal($advancePaise), $paymentRef !== '' ? $paymentRef : null]
                    );
                }
                $balMethod = $balanceMode === 'cod' ? 'cod_cash' : null;
                Database::execute(
                    "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status)
                     VALUES (?, ?, 'balance', ?, ?, 'awaiting_payment')",
                    [$orderId, $userId, $balMethod, Money::toDecimal($balancePaise)]
                );
            }

            $reconciled = Payment::reconcileOrder($orderId);
            $finalOrder = Database::fetchOne('SELECT order_status, payment_status, amount_paid FROM orders WHERE id = ?', [$orderId]);

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, is_manual_override, ip_address)
                 VALUES (?, ?, ?, 'admin', 'order_status', NULL, ?, ?, ?, ?)",
                [
                    $orderId, $adminId, $adminName,
                    (string) ($finalOrder['order_status'] ?? 'pending'),
                    $source . ' / Manual order created by admin' . ($markPaid ? ' (payment verified immediately)' : ''),
                    $markPaid ? 1 : 0,
                    Request::clientIp(),
                ]
            );

            Audit::log(
                $adminId,
                $adminName,
                'order.manual_created',
                'order',
                (string) $orderId,
                null,
                [
                    'source' => $source,
                    'order_number' => $orderNumber,
                    'user_id' => $userId,
                    'final_amount' => Money::toDecimal($finalPaise),
                    'payment_plan' => $plan,
                    'payment_method' => $method,
                    'mark_paid' => $markPaid,
                    'receipt_number' => $receiptNumber,
                    'shipping_override' => $shippingOverridePaise !== null ? Money::toDecimal($shippingOverridePaise) : null,
                ]
            );

            // Optional buyer email notification
            if (!empty($user['email'])) {
                $orderUrl = Url::absolute('user/order.php?id=' . $orderId);
                Email::queue(
                    'manual_order_placed:' . $orderId,
                    (string) $user['email'],
                    (string) ($user['name'] ?? 'Customer'),
                    'order_placed',
                    'Order Recorded — ' . $orderNumber,
                    Email::wrapHtml(
                        'Your ' . htmlspecialchars($source, ENT_QUOTES, 'UTF-8') . ' order has been recorded!',
                        '<p>Order <strong>' . htmlspecialchars($orderNumber, ENT_QUOTES, 'UTF-8') . '</strong> has been created for your account.</p>'
                        . '<p>Total Amount: <strong>' . Money::formatInr($finalPaise) . '</strong></p>'
                        . '<p><a href="' . htmlspecialchars($orderUrl, ENT_QUOTES, 'UTF-8') . '">View Order &amp; Invoice</a></p>'
                    ),
                    'Order ' . $orderNumber . ' recorded. Total: ' . Money::formatInr($finalPaise) . '. View: ' . $orderUrl,
                    'order',
                    (string) $orderId
                );
            }

            return [
                'order_id' => $orderId,
                'order_number' => $orderNumber,
                'user_id' => $userId,
                'final_amount' => Money::toDecimal($finalPaise),
                'amount_paid' => Money::toDecimal($reconciled['amount_paid_paise']),
                'payment_status' => $reconciled['payment_status'],
                'order_status' => (string) ($finalOrder['order_status'] ?? 'pending'),
                'receipt_number' => $receiptNumber,
            ];
        });
    }
}
