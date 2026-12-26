<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Money;
use ManasFresh\Core\Request;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Core\Validator;

/**
 * Full order lifecycle: quote, placement, pay balance, transitions, cancel, RTO, shipping override (Sections 9-12).
 */
final class Order
{
    private const ORDER_NO_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** @var array<string, string[]> */
    private const ALLOWED_TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered', 'returned'],
        'delivered' => [],
        'returned' => [],
        'cancelled' => [],
    ];

    public static function generateOrderNumber(): string
    {
        $date = Time::orderDateCode();
        $alpha = self::ORDER_NO_ALPHABET;
        $max = strlen($alpha) - 1;
        $rand = '';
        for ($i = 0; $i < 6; $i++) {
            $rand .= $alpha[random_int(0, $max)];
        }
        return 'MF' . $date . $rand;
    }

    /**
     * Generates a full checkout quote with GST, shipping breakdown, and payment_options.
     *
     * @return array<string, mixed>
     */
    public static function buildQuote(
        int $userId,
        string $pincode,
        string $buyerStateCode,
        ?string $paymentPlan = null,
        ?string $paymentMethod = null,
        ?string $balanceMode = null,
        ?array $lockedCartItems = null,
        ?int $lockedWalletBalancePaise = null
    ): array {
        if (!Validator::isValidPincode($pincode)) {
            throw new ApiException(422, 'INVALID_PINCODE', 'Please enter a valid 6-digit Indian pincode.');
        }
        if (!IndianStates::isValidCode($buyerStateCode)) {
            throw new ApiException(422, 'INVALID_STATE', 'Please select a valid Indian state.');
        }

        $hasValidSellerGstin = Settings::hasValidSellerGstin();
        $sellerStateCode = Settings::get('seller_state_code', '');
        $allowInterstateNoGstin = Settings::getBool('allow_interstate_without_gstin', false);

        if (!$hasValidSellerGstin && !$allowInterstateNoGstin && $sellerStateCode !== '' && $buyerStateCode !== $sellerStateCode) {
            throw new ApiException(
                422,
                'INTERSTATE_NOT_ALLOWED',
                'Deliveries outside ' . (IndianStates::name($sellerStateCode) ?? 'seller state') . ' are currently unavailable.'
            );
        }

        $resolved = Shipping::resolvePincode($pincode);
        if (!$resolved['serviceable'] || $resolved['zone'] === null) {
            throw new ApiException(422, 'NOT_SERVICEABLE', $resolved['reason'] ?? 'Delivery is not available for this pincode.');
        }

        $cartItems = $lockedCartItems ?? Cart::getRawItems($userId);
        if ($cartItems === []) {
            throw new ApiException(422, 'EMPTY_CART', 'Your cart is empty.');
        }

        // Verify all cart items are active & in stock
        $subtotalPaise = 0;
        $weightItems = [];
        $gstItems = [];
        foreach ($cartItems as $item) {
            if (($item['status'] ?? '') !== 'active') {
                throw new ApiException(422, 'ITEM_UNAVAILABLE', 'Remove unavailable product: ' . $item['name']);
            }
            $qty = (int) $item['quantity'];
            $stock = (int) $item['stock'];
            if ($stock < $qty) {
                throw new ApiException(422, 'OUT_OF_STOCK', 'Insufficient stock for ' . $item['name'] . ' (available: ' . $stock . ').');
            }
            if ((float) $item['weight'] <= 0 || (float) $item['length'] <= 0 || (float) $item['width'] <= 0 || (float) $item['height'] <= 0) {
                throw new ApiException(422, 'INVALID_PRODUCT_DIMENSIONS', 'Product dimensions missing for ' . $item['name'] . '.');
            }

            $listPaise = Money::toPaise((string) $item['price']);
            $salePaise = ($item['sale_price'] !== null && (string) $item['sale_price'] !== '')
                ? Money::toPaise((string) $item['sale_price'])
                : null;
            $unitPaise = ($salePaise !== null && $salePaise > 0 && $salePaise < $listPaise) ? $salePaise : $listPaise;

            $subtotalPaise += $unitPaise * $qty;
            $weightItems[] = [
                'weight_kg' => (string) $item['weight'],
                'length_cm' => (string) $item['length'],
                'width_cm' => (string) $item['width'],
                'height_cm' => (string) $item['height'],
                'quantity' => $qty,
            ];
            $gstItems[] = [
                'product_id' => (int) $item['product_id'],
                'quantity' => $qty,
                'unit_price_paise' => $unitPaise,
                'gst_percent' => (string) $item['gst_percent'],
                'hsn_code' => $item['hsn_code'] ?? null,
                'name' => (string) $item['name'],
                'sku' => (string) $item['sku'],
                'unit_label' => $item['unit_label'] ?? null,
                'weight' => (string) $item['weight'],
                'length' => (string) $item['length'],
                'width' => (string) $item['width'],
                'height' => (string) $item['height'],
            ];
        }

        $weights = Shipping::calculateWeights(
            $weightItems,
            Settings::getInt('volumetric_divisor', 5000),
            Settings::get('weight_rounding_mode', 'next_0_5kg')
        );

        $zoneId = (int) $resolved['zone']['id'];
        $prepaidShip = Shipping::calculateForZone($zoneId, $weights, 'prepaid');
        $codShip = Shipping::calculateForZone($zoneId, $weights, 'cod');

        $walletBalancePaise = $lockedWalletBalancePaise ?? Money::toPaise((string) (Database::fetchValue('SELECT wallet_balance FROM users WHERE id = ?', [$userId]) ?? '0.00'));

        $cfg = [
            'wallet_enabled' => Settings::getBool('wallet_enabled', true),
            'upi_enabled' => Settings::getBool('upi_enabled', false),
            'bank_enabled' => Settings::getBool('bank_enabled', false),
            'cod_enabled' => Settings::getBool('cod_enabled', false),
            'cod_max_order_amount_paise' => Settings::getMoneyPaise('cod_max_order_amount', 0),
            'partial_advance_enabled' => Settings::getBool('partial_advance_enabled', false),
            'partial_advance_type' => Settings::get('partial_advance_type', 'percent'),
            'partial_advance_value' => Settings::get('partial_advance_value', '20'),
            'partial_advance_min_amount_paise' => Settings::getMoneyPaise('partial_advance_min_amount', 10000),
            'partial_advance_min_order_value_paise' => Settings::getMoneyPaise('partial_advance_min_order_value', 50000),
            'partial_advance_balance_modes' => Settings::get('partial_advance_balance_modes', 'cod'),
            'partial_advance_required_for_cod' => Settings::getBool('partial_advance_required_for_cod', false),
            'partial_advance_policy_text' => Settings::get('partial_advance_policy_text', ''),
        ];

        $paymentOptions = PartialAdvance::buildPaymentOptions(
            $subtotalPaise,
            $prepaidShip['shipping_cost_paise'],
            $codShip['shipping_cost_paise'],
            $walletBalancePaise,
            $resolved['effective_prepaid'],
            $resolved['effective_cod_policy'],
            $cfg
        );

        if (!$paymentOptions['has_any_available']) {
            throw new ApiException(422, 'NO_PAYMENT_METHOD', $paymentOptions['unavailable_reason'] ?? 'No payment method is available for this order.');
        }

        // Determine active shipping rate type for selected plan/method/balance_mode
        $selectedPlan = $paymentPlan ?? 'full';
        $selectedBalanceMode = $balanceMode;
        if ($selectedPlan === 'partial_advance' && $selectedBalanceMode === null) {
            foreach ($paymentOptions['partial_advance']['modes'] as $m) {
                if ($m['available']) {
                    $selectedBalanceMode = (string) $m['balance_mode'];
                    break;
                }
            }
            $selectedBalanceMode ??= (string) ($paymentOptions['partial_advance']['modes'][0]['balance_mode'] ?? 'cod');
        }

        $isCodRate = ($selectedPlan === 'full' && $paymentMethod === 'cod')
            || ($selectedPlan === 'partial_advance' && $selectedBalanceMode === 'cod');

        $activeShip = $isCodRate ? $codShip : $prepaidShip;
        $gst = Gst::calculate(
            $gstItems,
            $activeShip['shipping_cost_paise'],
            $sellerStateCode,
            $buyerStateCode,
            Settings::getBool('gst_enabled', false),
            Settings::get('seller_gstin', ''),
            Settings::get('shipping_gst_mode', 'principal_rate')
        );

        $itemMetaById = [];
        foreach ($gstItems as $gi) {
            $itemMetaById[$gi['product_id']] = $gi;
        }

        $itemsOut = [];
        foreach ($gst['items'] as $line) {
            $meta = $itemMetaById[$line['product_id']];
            $itemsOut[] = [
                'product_id' => $line['product_id'],
                'name' => $meta['name'],
                'sku' => $meta['sku'],
                'unit_label' => $meta['unit_label'],
                'hsn_code' => $line['hsn_code'],
                'quantity' => $line['quantity'],
                'unit_price' => Money::toDecimal($line['unit_price_paise']),
                'gst_percent' => $line['gst_percent'],
                'taxable_amount' => Money::toDecimal($line['taxable_paise']),
                'tax_amount' => Money::toDecimal($line['tax_paise']),
                'cgst_amount' => Money::toDecimal($line['cgst_paise']),
                'sgst_amount' => Money::toDecimal($line['sgst_paise']),
                'igst_amount' => Money::toDecimal($line['igst_paise']),
                'total' => Money::toDecimal($line['gross_paise']),
                'weight' => $meta['weight'],
                'length' => $meta['length'],
                'width' => $meta['width'],
                'height' => $meta['height'],
            ];
        }

        $advancePaise = 0;
        $balancePaise = 0;
        if ($selectedPlan === 'partial_advance') {
            $split = PartialAdvance::calculateSplit(
                $gst['final_amount_paise'],
                $cfg['partial_advance_type'],
                $cfg['partial_advance_value'],
                $cfg['partial_advance_min_amount_paise'],
                $cfg['partial_advance_min_order_value_paise']
            );
            if ($split !== null) {
                $advancePaise = $split['advance_paise'];
                $balancePaise = $split['balance_paise'];
            }
        }

        return [
            'items' => $itemsOut,
            'subtotal' => Money::toDecimal($gst['subtotal_paise']),
            'shipping' => [
                'zone_id' => $zoneId,
                'zone_name' => $resolved['zone']['zone_name'],
                'courier_name' => $resolved['zone']['courier_name'],
                'estimated_delivery_days' => $resolved['zone']['estimated_delivery_days'],
                'is_fallback' => $resolved['is_fallback'],
                'actual_weight_kg' => Shipping::gramsToKgString($activeShip['actual_g']),
                'volumetric_weight_kg' => Shipping::gramsToKgString($activeShip['volumetric_g']),
                'chargeable_weight_kg' => Shipping::gramsToKgString($activeShip['chargeable_g']),
                'rate_type' => $activeShip['rate_type'],
                'slab_kg' => $activeShip['slab_kg'],
                'base_rate' => Money::toDecimal($activeShip['base_rate_paise']),
                'extra_kg' => $activeShip['extra_kg'],
                'extra_per_kg' => Money::toDecimal($activeShip['extra_per_kg_paise']),
                'extra_kg_charge' => Money::toDecimal($activeShip['extra_kg_charge_paise']),
                'cod_handling_fee' => Money::toDecimal($activeShip['cod_handling_fee_paise']),
                'minimum_shipping_charge' => Money::toDecimal($activeShip['minimum_shipping_charge_paise']),
                'minimum_applied' => $activeShip['minimum_applied'],
                'cost' => Money::toDecimal($activeShip['shipping_cost_paise']),
                'gst_percent' => $gst['shipping_gst_percent'],
                'hsn_code' => $gst['shipping_hsn_code'],
                'taxable_amount' => Money::toDecimal($gst['shipping_taxable_paise']),
                'tax_amount' => Money::toDecimal($gst['shipping_tax_paise']),
                'cgst_amount' => Money::toDecimal($gst['shipping_cgst_paise']),
                'sgst_amount' => Money::toDecimal($gst['shipping_sgst_paise']),
                'igst_amount' => Money::toDecimal($gst['shipping_igst_paise']),
            ],
            'taxable_amount' => Money::toDecimal($gst['taxable_amount_paise']),
            'tax_amount' => Money::toDecimal($gst['tax_amount_paise']),
            'cgst_amount' => Money::toDecimal($gst['cgst_amount_paise']),
            'sgst_amount' => Money::toDecimal($gst['sgst_amount_paise']),
            'igst_amount' => Money::toDecimal($gst['igst_amount_paise']),
            'intra_state' => $gst['intra_state'],
            'invoice_type' => $gst['invoice_type'],
            'final_amount' => Money::toDecimal($gst['final_amount_paise']),
            'selected_plan' => $selectedPlan,
            'selected_balance_mode' => $selectedPlan === 'partial_advance' ? $selectedBalanceMode : null,
            'advance_amount' => Money::toDecimal($advancePaise),
            'balance_amount' => Money::toDecimal($balancePaise),
            'wallet_balance' => Money::toDecimal($walletBalancePaise),
            'payment_options' => [
                'full' => $paymentOptions['full'],
                'partial_advance' => $paymentOptions['partial_advance'],
            ],
            '_raw_gst' => $gst,
            '_raw_ship' => $activeShip,
            '_raw_options' => $paymentOptions,
        ];
    }

    /**
     * Places an order atomically with strict lock order: user -> cart -> products (ascending id).
     *
     * @param array<string, mixed> $payload
     * @return array{replayed: bool, data: array<string, mixed>}
     */
    public static function placeOrder(int $userId, array $payload, string $idempotencyKey): array
    {
        $addressId = (int) ($payload['address_id'] ?? 0);
        $plan = (string) ($payload['payment_plan'] ?? '');
        $method = (string) ($payload['payment_method'] ?? '');
        $balanceMode = isset($payload['balance_mode']) && $payload['balance_mode'] !== '' ? (string) $payload['balance_mode'] : null;
        $acceptPolicy = (bool) ($payload['accept_advance_policy'] ?? false);
        $notes = Validator::cleanText((string) ($payload['notes'] ?? ''), 500);

        if ($addressId <= 0) {
            throw new ApiException(422, 'ADDRESS_REQUIRED', 'Please select a delivery address.');
        }
        if (!in_array($plan, ['full', 'partial_advance'], true)) {
            throw new ApiException(422, 'INVALID_PAYMENT_PLAN', 'Payment plan must be full or partial_advance.');
        }
        if (!in_array($method, ['wallet', 'upi', 'bank_transfer', 'cod'], true)) {
            throw new ApiException(422, 'INVALID_PAYMENT_METHOD', 'Invalid payment method.');
        }
        if ($plan === 'partial_advance') {
            if ($method === 'cod') {
                throw new ApiException(422, 'INVALID_ADVANCE_METHOD', 'Advance cannot be paid using COD.');
            }
            if (!in_array($balanceMode, ['cod', 'online'], true)) {
                throw new ApiException(422, 'INVALID_BALANCE_MODE', 'Balance mode must be cod or online.');
            }
            if (!$acceptPolicy) {
                throw new ApiException(422, 'POLICY_REQUIRED', 'Please accept the partial advance policy to continue.');
            }
        } else {
            $balanceMode = null;
        }

        $requestHash = Idempotency::hashJson([
            'address_id' => $addressId,
            'payment_plan' => $plan,
            'payment_method' => $method,
            'balance_mode' => $balanceMode,
            'accept_advance_policy' => $acceptPolicy,
            'notes' => $notes,
        ]);

        return Database::transaction(static function () use ($userId, $addressId, $plan, $method, $balanceMode, $notes, $idempotencyKey, $requestHash): array {
            $idem = Idempotency::begin($userId, 'place_order', $idempotencyKey, $requestHash);
            if ($idem['replayed']) {
                return ['replayed' => true, 'data' => $idem['body'] ?? []];
            }

            $pdo = Database::connection();

            // 1. Lock user row
            $uSel = $pdo->prepare('SELECT id, name, email, phone, wallet_balance, status, anonymized_at FROM users WHERE id = ? FOR UPDATE');
            $uSel->execute([$userId]);
            $user = $uSel->fetch();
            if (!is_array($user) || $user['status'] !== 'active' || $user['anonymized_at'] !== null) {
                throw new ApiException(403, 'USER_INACTIVE', 'Account is not active.');
            }

            $address = Database::fetchOne(
                'SELECT * FROM addresses WHERE id = ? AND user_id = ? LIMIT 1',
                [$addressId, $userId]
            );
            if ($address === null) {
                throw new ApiException(404, 'ADDRESS_NOT_FOUND', 'Selected delivery address was not found.');
            }

            // 2. Lock cart rows
            $cSel = $pdo->prepare('SELECT product_id, quantity FROM cart WHERE user_id = ? ORDER BY product_id ASC FOR UPDATE');
            $cSel->execute([$userId]);
            $cartRows = $cSel->fetchAll();
            if ($cartRows === []) {
                throw new ApiException(422, 'EMPTY_CART', 'Your cart is empty.');
            }

            // 3. Lock product rows in ascending product_id order (prevents deadlocks)
            $productIds = array_map(static fn(array $r): int => (int) $r['product_id'], $cartRows);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $pSel = $pdo->prepare("SELECT * FROM products WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE");
            $pSel->execute($productIds);
            $productsById = [];
            foreach ($pSel->fetchAll() as $prod) {
                $productsById[(int) $prod['id']] = $prod;
            }

            $lockedItems = [];
            foreach ($cartRows as $cr) {
                $pid = (int) $cr['product_id'];
                if (!isset($productsById[$pid])) {
                    throw new ApiException(422, 'ITEM_UNAVAILABLE', 'One of the items in your cart no longer exists.');
                }
                $lockedItems[] = array_merge($productsById[$pid], [
                    'product_id' => $pid,
                    'quantity' => (int) $cr['quantity'],
                ]);
            }

            $walletBalancePaise = Money::toPaise((string) $user['wallet_balance']);
            $quote = self::buildQuote(
                $userId,
                (string) $address['pincode'],
                (string) $address['state_code'],
                $plan,
                $method,
                $balanceMode,
                $lockedItems,
                $walletBalancePaise
            );

            // Validate selected payment option is actually available
            $opts = $quote['_raw_options'];
            if ($plan === 'full') {
                $matched = null;
                foreach ($opts['full'] as $fo) {
                    if ($fo['method'] === $method) {
                        $matched = $fo;
                        break;
                    }
                }
                if ($matched === null) {
                    throw new ApiException(422, 'PAYMENT_METHOD_UNAVAILABLE', 'Selected payment method is not enabled.');
                }
                if (!$matched['available']) {
                    throw new ApiException(422, 'PAYMENT_METHOD_UNAVAILABLE', (string) ($matched['reason'] ?? 'Selected payment method is unavailable.'));
                }
            } else {
                $matchedMode = null;
                foreach ($opts['partial_advance']['modes'] as $mo) {
                    if ($mo['balance_mode'] === $balanceMode) {
                        $matchedMode = $mo;
                        break;
                    }
                }
                if ($matchedMode === null || !$matchedMode['available']) {
                    throw new ApiException(422, 'PARTIAL_ADVANCE_UNAVAILABLE', (string) ($matchedMode['reason'] ?? 'Partial advance is unavailable for this order.'));
                }
                $advMethodEnabled = match ($method) {
                    'wallet' => Settings::getBool('wallet_enabled', true),
                    'upi' => Settings::getBool('upi_enabled', false),
                    'bank_transfer' => Settings::getBool('bank_enabled', false),
                    default => false,
                };
                if (!$advMethodEnabled) {
                    throw new ApiException(422, 'INVALID_ADVANCE_METHOD', 'Selected advance payment method is disabled.');
                }
            }

            $gst = $quote['_raw_gst'];
            $ship = $quote['_raw_ship'];
            $finalPaise = $gst['final_amount_paise'];
            $advancePaise = $plan === 'partial_advance' ? Money::toPaise($quote['advance_amount']) : 0;
            $balancePaise = $plan === 'partial_advance' ? ($finalPaise - $advancePaise) : 0;

            if ($plan === 'partial_advance' && $method === 'wallet' && $walletBalancePaise < $advancePaise) {
                throw new ApiException(422, 'INSUFFICIENT_WALLET', 'Insufficient wallet balance for the advance payment.');
            }

            // Generate unique order number (up to 5 tries)
            $orderNumber = '';
            for ($try = 0; $try < 5; $try++) {
                $candidate = self::generateOrderNumber();
                $exists = Database::fetchValue('SELECT 1 FROM orders WHERE order_number = ? LIMIT 1', [$candidate]);
                if ($exists === null) {
                    $orderNumber = $candidate;
                    break;
                }
            }
            if ($orderNumber === '') {
                throw new ApiException(500, 'ORDER_NUMBER_ERROR', 'Unable to generate order number. Please retry.');
            }

            $now = Time::nowUtcSql();
            $expiryHours = max(1, Settings::getInt('unpaid_order_expiry_hours', 24));
            $dueDays = max(1, Settings::getInt('partial_balance_due_days', 7));

            // Initial timestamps depend on whether first required payment is settled immediately (Section 11.7)
            $orderStatus = 'pending';
            $confirmedAt = null;
            $advancePaidAt = null;
            $paidAt = null;
            $paymentExpiresAt = null;
            $balanceDueBy = null;
            $amountPaidPaise = 0;
            $initialPaymentStatus = 'pending';

            if ($plan === 'full' && $method === 'wallet') {
                $orderStatus = 'confirmed';
                $confirmedAt = $now;
                $paidAt = $now;
                $amountPaidPaise = $finalPaise;
                $initialPaymentStatus = 'paid';
            } elseif ($plan === 'full' && $method === 'cod') {
                $orderStatus = 'confirmed';
                $confirmedAt = $now;
            } elseif ($plan === 'full' && in_array($method, ['upi', 'bank_transfer'], true)) {
                $paymentExpiresAt = Time::addHoursSql($expiryHours);
            } elseif ($plan === 'partial_advance' && $method === 'wallet') {
                $orderStatus = 'confirmed';
                $confirmedAt = $now;
                $advancePaidAt = $now;
                $amountPaidPaise = $advancePaise;
                $initialPaymentStatus = 'partially_paid';
                if ($balanceMode === 'online') {
                    $balanceDueBy = Time::addDaysSql($dueDays);
                }
            } else {
                // partial_advance with UPI or bank_transfer
                $paymentExpiresAt = Time::addHoursSql($expiryHours);
            }

            $addrSnapshot = [
                'name' => $address['name'],
                'phone' => $address['phone'],
                'address_line1' => $address['address_line1'],
                'address_line2' => $address['address_line2'],
                'landmark' => $address['landmark'],
                'city' => $address['city'],
                'state' => $address['state'],
                'state_code' => $address['state_code'],
                'pincode' => $address['pincode'],
                'country' => $address['country'],
                'address_type' => $address['address_type'],
                'company_name' => $address['company_name'],
                'gstin' => $address['gstin'],
            ];

            $shipSnapshot = $quote['shipping'];
            $sellerStateCode = Settings::get('seller_state_code', '');
            $sellerStateName = Settings::get('seller_state', IndianStates::name($sellerStateCode) ?? '');
            $buyerStateName = (string) $address['state'];

            $orderId = 0;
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
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?
                )',
                [
                    $orderNumber, $userId, $idem['key_hash'],
                    $quote['subtotal'], $shipSnapshot['cost'], $gst['shipping_gst_percent'], Money::toDecimal($gst['shipping_taxable_paise']),
                    Money::toDecimal($gst['shipping_tax_paise']), Money::toDecimal($gst['shipping_cgst_paise']), Money::toDecimal($gst['shipping_sgst_paise']), Money::toDecimal($gst['shipping_igst_paise']),
                    $gst['shipping_hsn_code'], $quote['taxable_amount'], $quote['tax_amount'], $quote['cgst_amount'], $quote['sgst_amount'], $quote['igst_amount'], $quote['final_amount'],
                    $plan, $method, $balanceMode, Money::toDecimal($advancePaise), Money::toDecimal($amountPaidPaise), $initialPaymentStatus, $orderStatus,
                    $paymentExpiresAt, $balanceDueBy,
                    $shipSnapshot['actual_weight_kg'], $shipSnapshot['volumetric_weight_kg'], $shipSnapshot['chargeable_weight_kg'], $shipSnapshot['rate_type'],
                    json_encode($shipSnapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    json_encode($addrSnapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    (string) $address['pincode'], (string) $address['state_code'],
                    (int) $shipSnapshot['zone_id'], (string) $shipSnapshot['zone_name'],
                    $advancePaidAt, $paidAt, $confirmedAt, $notes !== '' ? $notes : null,
                    Settings::get('seller_legal_name', Settings::get('site_name', 'ManasFresh')),
                    Settings::get('seller_gstin', '') ?: null,
                    $sellerStateName !== '' ? $sellerStateName : null,
                    $sellerStateCode !== '' ? $sellerStateCode : null,
                    Settings::get('seller_address', '') ?: null,
                    $buyerStateName . ' (' . $address['state_code'] . ')',
                    !empty($address['gstin']) ? (string) $address['gstin'] : null,
                ]
            );
            $orderId = Database::lastInsertId();

            // Insert order_items snapshot and decrement stock
            foreach ($quote['items'] as $item) {
                Database::execute(
                    'INSERT INTO order_items (
                        order_id, product_id, product_name, product_sku, product_unit, product_hsn_code,
                        product_weight, product_length, product_width, product_height,
                        quantity, unit_price, gst_percent, taxable_amount, tax_amount,
                        cgst_amount, sgst_amount, igst_amount, total
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $orderId, $item['product_id'], $item['name'], $item['sku'], $item['unit_label'], $item['hsn_code'],
                        $item['weight'], $item['length'], $item['width'], $item['height'],
                        $item['quantity'], $item['unit_price'], $item['gst_percent'], $item['taxable_amount'], $item['tax_amount'],
                        $item['cgst_amount'], $item['sgst_amount'], $item['igst_amount'], $item['total'],
                    ]
                );
                $upd = Database::execute(
                    'UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?',
                    [(int) $item['quantity'], (int) $item['product_id'], (int) $item['quantity']]
                );
                if ($upd !== 1) {
                    throw new ApiException(409, 'OUT_OF_STOCK', 'Stock changed while placing order for ' . $item['name'] . '. Please retry.');
                }
            }

            // Create order_payments rows summing exactly to final_amount (Section 11.5)
            if ($plan === 'full') {
                if ($method === 'wallet') {
                    $txId = Wallet::applyTransaction(
                        $userId,
                        'order_payment:' . $orderId . ':full',
                        $finalPaise,
                        'debit',
                        'Payment for order ' . $orderNumber,
                        'order_payment',
                        $orderId,
                        null,
                        $orderNumber
                    );
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status, verified_at, wallet_transaction_id)
                         VALUES (?, ?, 'full', 'wallet', ?, 'verified', ?, ?)",
                        [$orderId, $userId, Money::toDecimal($finalPaise), $now, $txId]
                    );
                } elseif ($method === 'cod') {
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status)
                         VALUES (?, ?, 'full', 'cod_cash', ?, 'awaiting_payment')",
                        [$orderId, $userId, Money::toDecimal($finalPaise)]
                    );
                } else {
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status)
                         VALUES (?, ?, 'full', ?, ?, 'awaiting_payment')",
                        [$orderId, $userId, $method, Money::toDecimal($finalPaise)]
                    );
                }
            } else {
                // partial_advance
                if ($method === 'wallet') {
                    $txId = Wallet::applyTransaction(
                        $userId,
                        'order_payment:' . $orderId . ':advance',
                        $advancePaise,
                        'debit',
                        'Advance payment for order ' . $orderNumber,
                        'order_payment',
                        $orderId,
                        null,
                        $orderNumber
                    );
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status, verified_at, wallet_transaction_id)
                         VALUES (?, ?, 'advance', 'wallet', ?, 'verified', ?, ?)",
                        [$orderId, $userId, Money::toDecimal($advancePaise), $now, $txId]
                    );
                } else {
                    Database::execute(
                        "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status)
                         VALUES (?, ?, 'advance', ?, ?, 'awaiting_payment')",
                        [$orderId, $userId, $method, Money::toDecimal($advancePaise)]
                    );
                }

                $balMethod = $balanceMode === 'cod' ? 'cod_cash' : null;
                Database::execute(
                    "INSERT INTO order_payments (order_id, user_id, purpose, method, amount, status)
                     VALUES (?, ?, 'balance', ?, ?, 'awaiting_payment')",
                    [$orderId, $userId, $balMethod, Money::toDecimal($balancePaise)]
                );
            }

            Payment::reconcileOrder($orderId);

            // Clear customer cart
            Database::execute('DELETE FROM cart WHERE user_id = ?', [$userId]);

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, actor, status_type, old_status, new_status, reason, ip_address)
                 VALUES (?, 'customer', 'order_status', NULL, ?, 'Order placed', ?)",
                [$orderId, $orderStatus, Request::clientIp()]
            );

            // Queue emails
            if (!empty($user['email'])) {
                $orderUrl = Url::absolute('user/order.php?id=' . $orderId);
                Email::queue(
                    'order_placed:' . $orderId,
                    (string) $user['email'],
                    (string) ($user['name'] ?? 'Customer'),
                    'order_placed',
                    'Order Placed — ' . $orderNumber,
                    Email::wrapHtml(
                        'Thank you for your order!',
                        '<p>Your order <strong>' . htmlspecialchars($orderNumber, ENT_QUOTES, 'UTF-8') . '</strong> has been placed.</p>'
                        . '<p>Total Amount: <strong>' . Money::formatInr($finalPaise) . '</strong></p>'
                        . '<p><a href="' . htmlspecialchars($orderUrl, ENT_QUOTES, 'UTF-8') . '">View Order Details</a></p>'
                    ),
                    'Order ' . $orderNumber . ' placed. Total: ' . Money::formatInr($finalPaise) . '. View: ' . $orderUrl,
                    'order',
                    (string) $orderId
                );
            }

            Email::queueAdminAlert(
                'new_order:' . $orderId,
                'New Order Placed — ' . $orderNumber,
                '<p>Order <strong>' . htmlspecialchars($orderNumber, ENT_QUOTES, 'UTF-8') . '</strong> placed for <strong>' . Money::formatInr($finalPaise) . '</strong> (' . htmlspecialchars($plan, ENT_QUOTES, 'UTF-8') . ' / ' . htmlspecialchars($method, ENT_QUOTES, 'UTF-8') . ').</p>',
                'New order ' . $orderNumber . ' for ' . Money::formatInr($finalPaise),
                'order',
                (string) $orderId
            );

            $detail = self::getOrderDetailForCustomer($userId, $orderId);
            Idempotency::complete($idem['id'], 201, $detail, 'order', (string) $orderId);

            return ['replayed' => false, 'data' => $detail];
        });
    }

    /**
     * Customer selects/changes method (or pays instantly via wallet) for an online balance row.
     *
     * @return array<string, mixed>
     */
    public static function payBalance(int $userId, int $orderId, string $method): array
    {
        if (!in_array($method, ['wallet', 'upi', 'bank_transfer'], true)) {
            throw new ApiException(422, 'INVALID_METHOD', 'Balance payment method must be wallet, upi, or bank_transfer.');
        }

        $enabled = match ($method) {
            'wallet' => Settings::getBool('wallet_enabled', true),
            'upi' => Settings::getBool('upi_enabled', false),
            'bank_transfer' => Settings::getBool('bank_enabled', false),
        };
        if (!$enabled) {
            throw new ApiException(422, 'METHOD_DISABLED', 'Selected payment method is currently disabled.');
        }

        return Database::transaction(static function () use ($userId, $orderId, $method): array {
            $order = Database::fetchOne('SELECT * FROM orders WHERE id = ? AND user_id = ? FOR UPDATE', [$orderId, $userId]);
            if ($order === null) {
                throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
            }
            if ($order['payment_plan'] !== 'partial_advance' || $order['balance_mode'] !== 'online') {
                throw new ApiException(409, 'NOT_ONLINE_BALANCE', 'This order does not have an online balance due.');
            }
            if (in_array($order['order_status'], ['cancelled', 'returned', 'shipped', 'delivered'], true)) {
                throw new ApiException(409, 'ORDER_CLOSED', 'Balance cannot be changed in the current order state.');
            }

            $user = Database::fetchOne('SELECT id, wallet_balance FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $balRow = Database::fetchOne("SELECT * FROM order_payments WHERE order_id = ? AND purpose = 'balance' FOR UPDATE", [$orderId]);
            if ($balRow === null) {
                throw new ApiException(404, 'PAYMENT_ROW_NOT_FOUND', 'Balance payment row not found.');
            }
            if (!in_array($balRow['status'], ['awaiting_payment', 'rejected'], true)) {
                throw new ApiException(409, 'PAYMENT_LOCKED', 'Balance payment cannot be changed after proof is uploaded or verified.');
            }

            $balPaise = Money::toPaise((string) $balRow['amount']);
            $now = Time::nowUtcSql();

            if ($method === 'wallet') {
                $txId = Wallet::applyTransaction(
                    $userId,
                    'order_payment:' . $orderId . ':balance',
                    $balPaise,
                    'debit',
                    'Balance payment for order ' . $order['order_number'],
                    'order_payment',
                    $orderId,
                    null,
                    (string) $order['order_number']
                );
                Database::execute(
                    "UPDATE order_payments
                     SET method = 'wallet', status = 'verified', verified_at = ?, wallet_transaction_id = ?, reject_reason = NULL
                     WHERE id = ?",
                    [$now, $txId, (int) $balRow['id']]
                );
                Database::execute(
                    'UPDATE orders SET paid_at = ?, row_version = row_version + 1 WHERE id = ?',
                    [$now, $orderId]
                );
                Database::execute(
                    "INSERT INTO order_status_logs
                     (order_id, actor, status_type, old_status, new_status, reason, ip_address)
                     VALUES (?, 'customer', 'payment', ?, 'verified', 'Online balance paid via wallet', ?)",
                    [$orderId, (string) $balRow['status'], Request::clientIp()]
                );
            } else {
                Database::execute(
                    "UPDATE order_payments SET method = ?, status = 'awaiting_payment' WHERE id = ?",
                    [$method, (int) $balRow['id']]
                );
            }

            Payment::reconcileOrder($orderId);
            return self::getOrderDetailForCustomer($userId, $orderId);
        });
    }

    /**
     * Cancels an order (customer: pending/confirmed; admin: pending/confirmed/processing; system: pending expired).
     * Refunds full amount_paid to wallet exactly once and restores stock once.
     */
    public static function cancelOrder(
        int $orderId,
        string $actor,
        string $reason = '',
        ?int $userIdScope = null,
        ?int $adminId = null,
        ?string $adminName = null,
        ?int $expectedRowVersion = null
    ): void {
        $cleanReason = Validator::cleanText($reason, 1000);
        if ($actor === 'admin' && mb_strlen($cleanReason) < 3) {
            throw new ApiException(422, 'REASON_REQUIRED', 'Please enter a cancellation reason.');
        }

        Database::transaction(static function () use ($orderId, $actor, $cleanReason, $userIdScope, $adminId, $adminName, $expectedRowVersion): void {
            $sql = 'SELECT * FROM orders WHERE id = ?' . ($userIdScope !== null ? ' AND user_id = ?' : '') . ' FOR UPDATE';
            $order = Database::fetchOne($sql, $userIdScope !== null ? [$orderId, $userIdScope] : [$orderId]);
            if ($order === null) {
                throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
            }
            if ($expectedRowVersion !== null && (int) $order['row_version'] !== $expectedRowVersion) {
                throw new ApiException(409, 'STALE_ORDER', 'This order was updated by someone else. Please reload and try again.');
            }

            $currentStatus = (string) $order['order_status'];
            $allowed = match ($actor) {
                'customer' => ['pending', 'confirmed'],
                'admin' => ['pending', 'confirmed', 'processing'],
                'system' => ['pending'],
                default => [],
            };
            if (!in_array($currentStatus, $allowed, true)) {
                throw new ApiException(409, 'INVALID_TRANSITION', 'Order cannot be cancelled in its current status (' . $currentStatus . ').');
            }

            $userId = (int) $order['user_id'];
            $user = Database::fetchOne('SELECT id, name, email FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $payRows = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC FOR UPDATE', [$orderId]);

            // Cancel unpaid rows
            Database::execute(
                "UPDATE order_payments SET status = 'cancelled' WHERE order_id = ? AND status != 'verified'",
                [$orderId]
            );

            // Calculate paid amount directly from verified rows
            $paidPaise = 0;
            foreach ($payRows as $pr) {
                if ($pr['status'] === 'verified') {
                    $paidPaise += Money::toPaise((string) $pr['amount']);
                }
            }

            $refundedPaise = Money::toPaise((string) $order['amount_refunded']);
            if ($paidPaise > 0 && $refundedPaise < $paidPaise) {
                $refundDue = $paidPaise - $refundedPaise;
                Wallet::applyTransaction(
                    $userId,
                    'order_refund:' . $orderId,
                    $refundDue,
                    'credit',
                    'Refund for cancelled order ' . $order['order_number'],
                    'order_refund',
                    $orderId,
                    null,
                    (string) $order['order_number'],
                    $adminId
                );
                $refundedPaise = $paidPaise;
            }

            // Restore stock once
            if ((int) $order['stock_restored'] === 0) {
                $items = Database::fetchAll('SELECT product_id, quantity FROM order_items WHERE order_id = ? ORDER BY product_id ASC', [$orderId]);
                foreach ($items as $it) {
                    if ($it['product_id'] !== null) {
                        Database::execute(
                            'UPDATE products SET stock = stock + ? WHERE id = ?',
                            [(int) $it['quantity'], (int) $it['product_id']]
                        );
                    }
                }
            }

            $now = Time::nowUtcSql();
            Database::execute(
                "UPDATE orders
                 SET order_status = 'cancelled', cancelled_at = ?, cancelled_by = ?, cancel_reason = ?,
                     amount_refunded = ?, stock_restored = 1, payment_expires_at = NULL, row_version = row_version + 1
                 WHERE id = ?",
                [$now, $actor, $cleanReason !== '' ? $cleanReason : null, Money::toDecimal($refundedPaise), $orderId]
            );

            Payment::reconcileOrder($orderId);

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, ip_address)
                 VALUES (?, ?, ?, ?, 'order_status', ?, 'cancelled', ?, ?)",
                [$orderId, $adminId, $adminName, $actor, $currentStatus, $cleanReason !== '' ? $cleanReason : 'Order cancelled', Request::clientIp()]
            );

            if ($actor === 'admin') {
                Audit::log($adminId, $adminName, 'order.cancelled', 'order', (string) $orderId, ['order_status' => $currentStatus], ['order_status' => 'cancelled', 'refunded' => Money::toDecimal($refundedPaise), 'reason' => $cleanReason]);
            }

            if (is_array($user) && !empty($user['email'])) {
                Email::queue(
                    'order_cancelled:' . $orderId,
                    (string) $user['email'],
                    (string) ($user['name'] ?? 'Customer'),
                    'order_cancelled',
                    'Order Cancelled — ' . (string) $order['order_number'],
                    Email::wrapHtml(
                        'Order Cancelled',
                        '<p>Order <strong>' . htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> has been cancelled.</p>'
                        . ($refundedPaise > 0 ? '<p><strong>' . Money::formatInr($refundedPaise) . '</strong> has been refunded to your ManasFresh wallet.</p>' : '')
                        . ($cleanReason !== '' ? '<p><strong>Reason:</strong> ' . htmlspecialchars($cleanReason, ENT_QUOTES, 'UTF-8') . '</p>' : '')
                    ),
                    'Order ' . $order['order_number'] . ' cancelled.' . ($refundedPaise > 0 ? ' Refunded ' . Money::formatInr($refundedPaise) . ' to wallet.' : ''),
                    'order',
                    (string) $orderId
                );
            }
        });
    }

    /**
     * Admin transitions order: confirmed -> processing, processing -> shipped (allocates invoice), shipped -> delivered (verifies COD).
     *
     * @return array{invoice_number?: string|null, eway_warning?: bool}
     */
    public static function adminTransition(
        int $orderId,
        string $targetStatus,
        int $expectedRowVersion,
        int $adminId,
        string $adminName,
        array $opts = []
    ): array {
        return Database::transaction(static function () use ($orderId, $targetStatus, $expectedRowVersion, $adminId, $adminName, $opts): array {
            $order = Database::fetchOne('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($order === null) {
                throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
            }
            if ((int) $order['row_version'] !== $expectedRowVersion) {
                throw new ApiException(409, 'STALE_ORDER', 'This order was updated by someone else. Please reload and try again.');
            }

            $currentStatus = (string) $order['order_status'];
            $allowed = self::ALLOWED_TRANSITIONS[$currentStatus] ?? [];
            if (!in_array($targetStatus, $allowed, true)) {
                throw new ApiException(409, 'INVALID_TRANSITION', "Cannot transition order from '{$currentStatus}' to '{$targetStatus}'.");
            }

            $user = Database::fetchOne('SELECT id, name, email FROM users WHERE id = ? FOR UPDATE', [(int) $order['user_id']]);
            $payRows = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC FOR UPDATE', [$orderId]);
            $now = Time::nowUtcSql();
            $out = [];

            if ($targetStatus === 'processing') {
                Database::execute(
                    "UPDATE orders SET order_status = 'processing', processing_at = ?, row_version = row_version + 1 WHERE id = ?",
                    [$now, $orderId]
                );
            } elseif ($targetStatus === 'shipped') {
                $courier = Validator::cleanSingleLine((string) ($opts['courier_name'] ?? ''), 150);
                $tracking = Validator::cleanSingleLine((string) ($opts['tracking_number'] ?? ''), 150);
                if ($courier === '' || $tracking === '') {
                    throw new ApiException(422, 'SHIPPING_DETAILS_REQUIRED', 'Courier name and tracking number are required before shipping.');
                }

                // Verify full prepaid = paid; partial online = balance verified
                $finalPaise = Money::toPaise((string) $order['final_amount']);
                $paidPaise = Money::toPaise((string) $order['amount_paid']);
                if ($order['payment_plan'] === 'full' && $order['payment_method'] !== 'cod' && $paidPaise < $finalPaise) {
                    throw new ApiException(409, 'PAYMENT_UNPAID', 'Full prepaid order must be paid before shipping.');
                }
                if ($order['payment_plan'] === 'partial_advance') {
                    $advPaid = false;
                    $balPaid = false;
                    foreach ($payRows as $pr) {
                        if ($pr['purpose'] === 'advance' && $pr['status'] === 'verified') {
                            $advPaid = true;
                        }
                        if ($pr['purpose'] === 'balance' && $pr['status'] === 'verified') {
                            $balPaid = true;
                        }
                    }
                    if (!$advPaid) {
                        throw new ApiException(409, 'ADVANCE_UNPAID', 'Advance payment must be verified before shipping.');
                    }
                    if ($order['balance_mode'] === 'online' && !$balPaid) {
                        throw new ApiException(409, 'BALANCE_UNPAID', 'Online balance must be verified before shipping.');
                    }
                }

                // Allocate document number using placement snapshot (Section 11.7 & 12.3)
                $snapshotGstin = (string) ($order['seller_gstin'] ?? '');
                $snapshotState = (string) ($order['seller_state_code'] ?? '');
                $hasValidSnapshotGstin = $snapshotGstin !== '' && $snapshotState !== '' && Validator::isValidGstin($snapshotGstin, $snapshotState);
                $items = Database::fetchAll('SELECT gst_percent FROM order_items WHERE order_id = ?', [$orderId]);
                $docType = Gst::determineDocumentType($hasValidSnapshotGstin, $items);

                $invoiceNumber = $order['invoice_number'] ?: DocumentNumber::allocate($docType);
                $invoiceDate = $order['invoice_date'] ?: $now;

                Database::execute(
                    "UPDATE orders
                     SET order_status = 'shipped', shipped_at = ?, courier_name = ?, tracking_number = ?,
                         invoice_type = ?, invoice_number = ?, invoice_date = ?, row_version = row_version + 1
                     WHERE id = ?",
                    [$now, $courier, $tracking, $docType, $invoiceNumber, $invoiceDate, $orderId]
                );
                $out['invoice_number'] = $invoiceNumber;
                $ewayThresholdPaise = Settings::getMoneyPaise('eway_bill_threshold', 5000000);
                $out['eway_warning'] = $ewayThresholdPaise > 0 && $finalPaise >= $ewayThresholdPaise;

                if (is_array($user) && !empty($user['email'])) {
                    $invUrl = Url::absolute('user/invoice.php?order_id=' . $orderId);
                    Email::queue(
                        'order_shipped:' . $orderId,
                        (string) $user['email'],
                        (string) ($user['name'] ?? 'Customer'),
                        'order_shipped',
                        'Order Shipped — ' . (string) $order['order_number'],
                        Email::wrapHtml(
                            'Your order is on its way!',
                            '<p>Order <strong>' . htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> has been dispatched.</p>'
                            . '<p>Courier: <strong>' . htmlspecialchars($courier, ENT_QUOTES, 'UTF-8') . '</strong><br>'
                            . 'Tracking Number: <strong>' . htmlspecialchars($tracking, ENT_QUOTES, 'UTF-8') . '</strong><br>'
                            . 'Invoice Number: <strong>' . htmlspecialchars($invoiceNumber, ENT_QUOTES, 'UTF-8') . '</strong></p>'
                            . '<p><a href="' . htmlspecialchars($invUrl, ENT_QUOTES, 'UTF-8') . '">View Invoice</a></p>'
                        ),
                        'Order ' . $order['order_number'] . ' shipped via ' . $courier . ' (' . $tracking . '). Invoice: ' . $invoiceNumber,
                        'order',
                        (string) $orderId
                    );
                }
            } elseif ($targetStatus === 'delivered') {
                // Auto-verify cod_cash row if present
                foreach ($payRows as $pr) {
                    if ($pr['method'] === 'cod_cash' && $pr['status'] !== 'verified') {
                        Database::execute(
                            "UPDATE order_payments SET status = 'verified', verified_at = ?, verified_by_admin_id = ? WHERE id = ?",
                            [$now, $adminId, (int) $pr['id']]
                        );
                    }
                }

                // Increment sold_count for delivered items
                $items = Database::fetchAll('SELECT product_id, quantity FROM order_items WHERE order_id = ? ORDER BY product_id ASC', [$orderId]);
                foreach ($items as $it) {
                    if ($it['product_id'] !== null) {
                        Database::execute(
                            'UPDATE products SET sold_count = sold_count + ? WHERE id = ?',
                            [(int) $it['quantity'], (int) $it['product_id']]
                        );
                    }
                }

                Database::execute(
                    "UPDATE orders SET order_status = 'delivered', delivered_at = ?, paid_at = COALESCE(paid_at, ?), row_version = row_version + 1 WHERE id = ?",
                    [$now, $now, $orderId]
                );
                Payment::reconcileOrder($orderId);

                if (is_array($user) && !empty($user['email'])) {
                    Email::queue(
                        'order_delivered:' . $orderId,
                        (string) $user['email'],
                        (string) ($user['name'] ?? 'Customer'),
                        'order_delivered',
                        'Order Delivered — ' . (string) $order['order_number'],
                        Email::wrapHtml(
                            'Order Delivered',
                            '<p>Your order <strong>' . htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> has been delivered. Thank you for shopping with ManasFresh!</p>'
                        ),
                        'Order ' . $order['order_number'] . ' has been delivered.',
                        'order',
                        (string) $orderId
                    );
                }
            } else {
                throw new ApiException(409, 'INVALID_TRANSITION', 'Use the dedicated cancel or RTO form for this transition.');
            }

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, ip_address)
                 VALUES (?, ?, ?, 'admin', 'order_status', ?, ?, ?, ?)",
                [$orderId, $adminId, $adminName, $currentStatus, $targetStatus, Validator::cleanText((string) ($opts['reason'] ?? ''), 500) ?: ('Changed to ' . $targetStatus), Request::clientIp()]
            );

            Audit::log($adminId, $adminName, 'order.status_' . $targetStatus, 'order', (string) $orderId, ['order_status' => $currentStatus], ['order_status' => $targetStatus]);
            return $out;
        });
    }

    /**
     * Admin marks a shipped order as returned (RTO), optional restock, capped deduction, wallet refund, Credit Note (Section 11.8).
     */
    public static function adminReturnRto(
        int $orderId,
        int $expectedRowVersion,
        int $adminId,
        string $adminName,
        bool $restock,
        int $deductionPaise,
        string $reason
    ): string {
        $cleanReason = Validator::cleanText($reason, 1000);
        if (mb_strlen($cleanReason) < 3) {
            throw new ApiException(422, 'REASON_REQUIRED', 'Please enter an RTO reason.');
        }
        if ($deductionPaise < 0) {
            throw new ApiException(422, 'INVALID_DEDUCTION', 'Deduction cannot be negative.');
        }

        return Database::transaction(static function () use ($orderId, $expectedRowVersion, $adminId, $adminName, $restock, $deductionPaise, $cleanReason): string {
            $order = Database::fetchOne('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($order === null) {
                throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
            }
            if ((int) $order['row_version'] !== $expectedRowVersion) {
                throw new ApiException(409, 'STALE_ORDER', 'This order was updated by someone else. Please reload and try again.');
            }
            if ($order['order_status'] !== 'shipped') {
                throw new ApiException(409, 'INVALID_TRANSITION', 'Only shipped orders can be marked as returned (RTO).');
            }

            $userId = (int) $order['user_id'];
            $user = Database::fetchOne('SELECT id, name, email FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $payRows = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC FOR UPDATE', [$orderId]);

            $paidPaise = 0;
            foreach ($payRows as $pr) {
                if ($pr['status'] === 'verified') {
                    $paidPaise += Money::toPaise((string) $pr['amount']);
                }
            }
            $shippingPaise = Money::toPaise((string) $order['shipping_cost']);
            $capPaise = PartialAdvance::rtoDeductionCapPaise(
                (string) $order['payment_plan'],
                Settings::get('partial_advance_rto_deduction', 'shipping_cost'),
                $paidPaise,
                $shippingPaise
            );

            if ($deductionPaise > $capPaise) {
                throw new ApiException(
                    422,
                    'DEDUCTION_EXCEEDS_CAP',
                    'Maximum allowed RTO deduction for this order is ' . Money::formatInr($capPaise) . '.'
                );
            }

            // Cancel unpaid rows (e.g. cod_cash balance)
            Database::execute(
                "UPDATE order_payments SET status = 'cancelled' WHERE order_id = ? AND status != 'verified'",
                [$orderId]
            );

            $refundPaise = max(0, $paidPaise - $deductionPaise);
            if ($refundPaise > 0) {
                Wallet::applyTransaction(
                    $userId,
                    'order_refund:' . $orderId,
                    $refundPaise,
                    'credit',
                    'RTO refund for order ' . $order['order_number'] . ($deductionPaise > 0 ? ' (after RTO deduction)' : ''),
                    'order_refund',
                    $orderId,
                    null,
                    (string) $order['order_number'],
                    $adminId
                );
            }

            if ($restock && (int) $order['stock_restored'] === 0) {
                $items = Database::fetchAll('SELECT product_id, quantity FROM order_items WHERE order_id = ? ORDER BY product_id ASC', [$orderId]);
                foreach ($items as $it) {
                    if ($it['product_id'] !== null) {
                        Database::execute(
                            'UPDATE products SET stock = stock + ? WHERE id = ?',
                            [(int) $it['quantity'], (int) $it['product_id']]
                        );
                    }
                }
            }

            $now = Time::nowUtcSql();
            $creditNoteNumber = !empty($order['invoice_number'])
                ? ($order['credit_note_number'] ?: DocumentNumber::allocate('credit_note'))
                : null;

            Database::execute(
                "UPDATE orders
                 SET order_status = 'returned', returned_at = ?, amount_refunded = ?, rto_deduction_amount = ?,
                     stock_restored = ?, credit_note_number = ?, credit_note_date = ?, row_version = row_version + 1
                 WHERE id = ?",
                [
                    $now,
                    Money::toDecimal($refundPaise),
                    Money::toDecimal($deductionPaise),
                    $restock ? 1 : (int) $order['stock_restored'],
                    $creditNoteNumber,
                    $creditNoteNumber !== null ? $now : null,
                    $orderId,
                ]
            );

            Payment::reconcileOrder($orderId);

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, ip_address)
                 VALUES (?, ?, ?, 'admin', 'order_status', 'shipped', 'returned', ?, ?)",
                [$orderId, $adminId, $adminName, $cleanReason . ' (restock=' . ($restock ? 'yes' : 'no') . ', deduction=' . Money::toDecimal($deductionPaise) . ')', Request::clientIp()]
            );

            Audit::log($adminId, $adminName, 'order.rto_returned', 'order', (string) $orderId, ['order_status' => 'shipped'], [
                'order_status' => 'returned',
                'restock' => $restock,
                'deduction' => Money::toDecimal($deductionPaise),
                'refund' => Money::toDecimal($refundPaise),
                'credit_note' => $creditNoteNumber,
            ]);

            if (is_array($user) && !empty($user['email'])) {
                Email::queue(
                    'order_returned:' . $orderId,
                    (string) $user['email'],
                    (string) ($user['name'] ?? 'Customer'),
                    'order_cancelled',
                    'Order Returned (RTO) — ' . (string) $order['order_number'],
                    Email::wrapHtml(
                        'Order Returned',
                        '<p>Order <strong>' . htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') . '</strong> was returned (RTO).</p>'
                        . '<p>Refund to wallet: <strong>' . Money::formatInr($refundPaise) . '</strong>'
                        . ($deductionPaise > 0 ? '<br>RTO charge retained: <strong>' . Money::formatInr($deductionPaise) . '</strong>' : '')
                        . '</p>'
                    ),
                    'Order ' . $order['order_number'] . ' returned. Wallet refund: ' . Money::formatInr($refundPaise),
                    'order',
                    (string) $orderId
                );
            }

            return (string) ($creditNoteNumber ?? '');
        });
    }

    /**
     * Admin overrides shipping cost before any payment is verified (Section 12.4).
     */
    public static function adminOverrideShipping(
        int $orderId,
        int $expectedRowVersion,
        int $newShippingPaise,
        string $reason,
        int $adminId,
        string $adminName
    ): void {
        $cleanReason = Validator::cleanText($reason, 1000);
        if ($newShippingPaise < 0) {
            throw new ApiException(422, 'INVALID_AMOUNT', 'Shipping charge cannot be negative.');
        }
        if (mb_strlen($cleanReason) < 5) {
            throw new ApiException(422, 'REASON_REQUIRED', 'Shipping override requires a reason of at least 5 characters.');
        }

        Database::transaction(static function () use ($orderId, $expectedRowVersion, $newShippingPaise, $cleanReason, $adminId, $adminName): void {
            $order = Database::fetchOne('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($order === null) {
                throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
            }
            if ((int) $order['row_version'] !== $expectedRowVersion) {
                throw new ApiException(409, 'STALE_ORDER', 'This order was updated by someone else. Please reload and try again.');
            }
            if (in_array($order['order_status'], ['shipped', 'delivered', 'returned', 'cancelled'], true)) {
                throw new ApiException(409, 'ORDER_CLOSED', 'Cannot override shipping after dispatch or closure.');
            }

            $payRows = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC FOR UPDATE', [$orderId]);
            foreach ($payRows as $pr) {
                if ($pr['status'] === 'verified') {
                    throw new ApiException(409, 'PAYMENT_ALREADY_VERIFIED', 'Shipping cannot be overridden after a payment has been verified.');
                }
            }

            $oldShippingPaise = Money::toPaise((string) $order['shipping_cost']);
            $subtotalPaise = Money::toPaise((string) $order['subtotal']);
            $newFinalPaise = $subtotalPaise + $newShippingPaise;
            $advancePaise = Money::toPaise((string) $order['advance_amount']);

            if ($order['payment_plan'] === 'partial_advance' && $newFinalPaise <= $advancePaise) {
                throw new ApiException(422, 'FINAL_BELOW_ADVANCE', 'New order total must remain strictly greater than the advance amount.');
            }

            if ($order['payment_plan'] === 'partial_advance' && $order['balance_mode'] === 'cod') {
                $codMaxPaise = Settings::getMoneyPaise('cod_max_order_amount', 0);
                if ($codMaxPaise > 0 && ($newFinalPaise - $advancePaise) > $codMaxPaise) {
                    throw new ApiException(422, 'COD_LIMIT_EXCEEDED', 'New COD balance exceeds maximum COD limit of ' . Money::formatInr($codMaxPaise) . '.');
                }
            }

            $items = Database::fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY product_id ASC', [$orderId]);
            $gstItems = [];
            foreach ($items as $it) {
                $gstItems[] = [
                    'product_id' => (int) ($it['product_id'] ?? $it['id']),
                    'quantity' => (int) $it['quantity'],
                    'unit_price_paise' => Money::toPaise((string) $it['unit_price']),
                    'gst_percent' => (string) $it['gst_percent'],
                    'hsn_code' => $it['product_hsn_code'],
                ];
            }

            $gst = Gst::calculate(
                $gstItems,
                $newShippingPaise,
                (string) ($order['seller_state_code'] ?? ''),
                (string) $order['shipping_state_code'],
                !empty($order['seller_gstin']),
                (string) ($order['seller_gstin'] ?? ''),
                Settings::get('shipping_gst_mode', 'principal_rate')
            );

            // Adjust the last unpaid row (balance for partial, full for full)
            $targetRow = $payRows[count($payRows) - 1];
            $newRowPaise = $order['payment_plan'] === 'partial_advance' ? ($newFinalPaise - $advancePaise) : $newFinalPaise;
            Database::execute(
                'UPDATE order_payments SET amount = ? WHERE id = ?',
                [Money::toDecimal($newRowPaise), (int) $targetRow['id']]
            );

            Database::execute(
                'UPDATE orders
                 SET shipping_cost = ?, shipping_gst_percent = ?, shipping_taxable_amount = ?, shipping_tax_amount = ?,
                     shipping_cgst_amount = ?, shipping_sgst_amount = ?, shipping_igst_amount = ?, shipping_hsn_code = ?,
                     taxable_amount = ?, tax_amount = ?, cgst_amount = ?, sgst_amount = ?, igst_amount = ?,
                     final_amount = ?, is_shipping_overridden = 1, manual_override_used = 1, row_version = row_version + 1
                 WHERE id = ?',
                [
                    Money::toDecimal($newShippingPaise),
                    $gst['shipping_gst_percent'],
                    Money::toDecimal($gst['shipping_taxable_paise']),
                    Money::toDecimal($gst['shipping_tax_paise']),
                    Money::toDecimal($gst['shipping_cgst_paise']),
                    Money::toDecimal($gst['shipping_sgst_paise']),
                    Money::toDecimal($gst['shipping_igst_paise']),
                    $gst['shipping_hsn_code'],
                    Money::toDecimal($gst['taxable_amount_paise']),
                    Money::toDecimal($gst['tax_amount_paise']),
                    Money::toDecimal($gst['cgst_amount_paise']),
                    Money::toDecimal($gst['sgst_amount_paise']),
                    Money::toDecimal($gst['igst_amount_paise']),
                    Money::toDecimal($newFinalPaise),
                    $orderId,
                ]
            );

            Payment::reconcileOrder($orderId);

            Database::execute(
                "INSERT INTO order_status_logs
                 (order_id, admin_id, admin_name, actor, status_type, old_status, new_status, reason, is_manual_override, ip_address)
                 VALUES (?, ?, ?, 'admin', 'shipping', ?, ?, ?, 1, ?)",
                [$orderId, $adminId, $adminName, Money::toDecimal($oldShippingPaise), Money::toDecimal($newShippingPaise), $cleanReason, Request::clientIp()]
            );

            Audit::log($adminId, $adminName, 'order.shipping_override', 'order', (string) $orderId, ['shipping_cost' => Money::toDecimal($oldShippingPaise)], ['shipping_cost' => Money::toDecimal($newShippingPaise), 'reason' => $cleanReason]);
        });
    }

    /**
     * Loads full customer-visible order detail including payment instructions for unpaid UPI/bank rows.
     *
     * @return array<string, mixed>
     */
    public static function getOrderDetailForCustomer(int $userId, int $orderId): array
    {
        $order = Database::fetchOne('SELECT * FROM orders WHERE id = ? AND user_id = ? LIMIT 1', [$orderId, $userId]);
        if ($order === null) {
            throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
        }

        $items = Database::fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC', [$orderId]);
        $payments = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC', [$orderId]);

        $paymentList = [];
        $activeDueRow = null;
        foreach ($payments as $p) {
            $formatted = Payment::formatPaymentRow($p);
            if (
                in_array($p['status'], ['awaiting_payment', 'rejected'], true)
                && in_array($p['method'], ['upi', 'bank_transfer'], true)
                && !in_array($order['order_status'], ['cancelled', 'returned'], true)
            ) {
                $formatted['payment_instructions'] = Upi::instructionsFor(
                    (string) $p['method'],
                    Money::toPaise((string) $p['amount']),
                    (string) $order['order_number']
                );
                $activeDueRow ??= $formatted;
            }
            $paymentList[] = $formatted;
        }

        $address = json_decode((string) $order['shipping_address'], true) ?: [];
        $shipBreakdown = json_decode((string) ($order['shipping_breakdown'] ?? '{}'), true) ?: [];

        return [
            'id' => (int) $order['id'],
            'order_number' => (string) $order['order_number'],
            'order_status' => (string) $order['order_status'],
            'payment_status' => (string) $order['payment_status'],
            'payment_plan' => (string) $order['payment_plan'],
            'payment_method' => (string) $order['payment_method'],
            'balance_mode' => $order['balance_mode'],
            'subtotal' => Money::toDecimal(Money::toPaise((string) $order['subtotal'])),
            'shipping_cost' => Money::toDecimal(Money::toPaise((string) $order['shipping_cost'])),
            'taxable_amount' => Money::toDecimal(Money::toPaise((string) $order['taxable_amount'])),
            'tax_amount' => Money::toDecimal(Money::toPaise((string) $order['tax_amount'])),
            'cgst_amount' => Money::toDecimal(Money::toPaise((string) $order['cgst_amount'])),
            'sgst_amount' => Money::toDecimal(Money::toPaise((string) $order['sgst_amount'])),
            'igst_amount' => Money::toDecimal(Money::toPaise((string) $order['igst_amount'])),
            'final_amount' => Money::toDecimal(Money::toPaise((string) $order['final_amount'])),
            'advance_amount' => Money::toDecimal(Money::toPaise((string) $order['advance_amount'])),
            'amount_paid' => Money::toDecimal(Money::toPaise((string) $order['amount_paid'])),
            'amount_refunded' => Money::toDecimal(Money::toPaise((string) $order['amount_refunded'])),
            'rto_deduction_amount' => Money::toDecimal(Money::toPaise((string) $order['rto_deduction_amount'])),
            'shipping_address' => $address,
            'shipping_breakdown' => $shipBreakdown,
            'courier_name' => $order['courier_name'],
            'tracking_number' => $order['tracking_number'],
            'notes' => $order['notes'],
            'cancel_reason' => $order['cancel_reason'],
            'invoice_type' => $order['invoice_type'],
            'invoice_number' => $order['invoice_number'],
            'invoice_url' => !empty($order['invoice_number']) ? Url::to('user/invoice.php?order_id=' . $orderId) : null,
            'credit_note_number' => $order['credit_note_number'],
            'credit_note_url' => !empty($order['credit_note_number']) ? Url::to('user/credit-note.php?order_id=' . $orderId) : null,
            'can_cancel' => in_array($order['order_status'], ['pending', 'confirmed'], true),
            'payment_expires_at' => Time::toApiTimestamp(isset($order['payment_expires_at']) ? (string) $order['payment_expires_at'] : null),
            'balance_due_by' => Time::toApiTimestamp(isset($order['balance_due_by']) ? (string) $order['balance_due_by'] : null),
            'created_at' => Time::toApiTimestamp((string) $order['created_at']),
            'confirmed_at' => Time::toApiTimestamp(isset($order['confirmed_at']) ? (string) $order['confirmed_at'] : null),
            'shipped_at' => Time::toApiTimestamp(isset($order['shipped_at']) ? (string) $order['shipped_at'] : null),
            'delivered_at' => Time::toApiTimestamp(isset($order['delivered_at']) ? (string) $order['delivered_at'] : null),
            'returned_at' => Time::toApiTimestamp(isset($order['returned_at']) ? (string) $order['returned_at'] : null),
            'cancelled_at' => Time::toApiTimestamp(isset($order['cancelled_at']) ? (string) $order['cancelled_at'] : null),
            'items' => array_map(static fn(array $it): array => [
                'product_id' => $it['product_id'] !== null ? (int) $it['product_id'] : null,
                'product_name' => (string) $it['product_name'],
                'product_sku' => (string) $it['product_sku'],
                'product_unit' => $it['product_unit'],
                'hsn_code' => $it['product_hsn_code'],
                'quantity' => (int) $it['quantity'],
                'unit_price' => Money::toDecimal(Money::toPaise((string) $it['unit_price'])),
                'gst_percent' => (string) $it['gst_percent'],
                'total' => Money::toDecimal(Money::toPaise((string) $it['total'])),
            ], $items),
            'payments' => $paymentList,
            'payment_instructions' => $activeDueRow['payment_instructions'] ?? null,
        ];
    }
}
