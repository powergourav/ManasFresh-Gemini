<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Validator;

/**
 * Exact integer-grams shipping engine (Section 9). Zero floating point.
 */
final class Shipping
{
    /** Strictness order: none < advance_only < full */
    private const COD_ORDER = [
        'none' => 0,
        'advance_only' => 1,
        'full' => 2,
    ];

    public static function stricterCodPolicy(string $a, string $b): string
    {
        $rankA = self::COD_ORDER[$a] ?? 0;
        $rankB = self::COD_ORDER[$b] ?? 0;
        return $rankA <= $rankB ? (isset(self::COD_ORDER[$a]) ? $a : 'none') : (isset(self::COD_ORDER[$b]) ? $b : 'none');
    }

    /**
     * Pure calculation of actual, volumetric, and rounded chargeable weight in integer grams.
     *
     * @param list<array{weight_kg: string, length_cm: string, width_cm: string, height_cm: string, quantity: int}> $items
     * @return array{actual_g: int, volumetric_g: int, raw_chargeable_g: int, chargeable_g: int}
     */
    public static function calculateWeights(array $items, int $volumetricDivisor = 5000, string $roundingMode = 'next_0_5kg'): array
    {
        $divisor = max(1, $volumetricDivisor);
        $actualG = 0;
        $volumetricG = 0;

        foreach ($items as $item) {
            $qty = max(1, (int) $item['quantity']);
            $itemWeightG = Validator::kgToGrams((string) $item['weight_kg']);
            $actualG += $itemWeightG * $qty;

            $l100 = Money::toPaise((string) $item['length_cm']);
            $w100 = Money::toPaise((string) $item['width_cm']);
            $h100 = Money::toPaise((string) $item['height_cm']);

            if ($l100 > 0 && $w100 > 0 && $h100 > 0) {
                // ceil(L100 * W100 * H100 * 1000 / (volumetric_divisor * 1_000_000))
                // Simplify factor of 1000: numerator = L100 * W100 * H100, denom = divisor * 1000
                // Use integer math directly (max 1000cm => 100000^3 = 1e15, fits easily in 64-bit signed int <= 9.22e18!)
                $volGPerUnit = Money::divCeil($l100 * $w100 * $h100, $divisor * 1000);
                $volumetricG += $volGPerUnit * $qty;
            }
        }

        $rawChargeableG = max($actualG, $volumetricG);
        $step = match ($roundingMode) {
            'next_1kg' => 1000,
            'next_0_1kg' => 100,
            default => 500, // next_0_5kg
        };

        $chargeableG = $rawChargeableG > 0 ? Money::divCeil($rawChargeableG, $step) * $step : $step;

        return [
            'actual_g' => $actualG,
            'volumetric_g' => $volumetricG,
            'raw_chargeable_g' => $rawChargeableG,
            'chargeable_g' => $chargeableG,
        ];
    }

    /**
     * Formats integer grams as kg DECIMAL(10,3) string (e.g. 1250 => "1.250").
     */
    public static function gramsToKgString(int $grams): string
    {
        $g = max(0, $grams);
        return intdiv($g, 1000) . '.' . str_pad((string) ($g % 1000), 3, '0', STR_PAD_LEFT);
    }

    /**
     * Pure slab cost calculation for a given rate list and chargeable weight in grams.
     *
     * @param list<array<string, mixed>> $slabs
     * @return array<string, mixed>
     */
    public static function calculateCostFromSlabs(array $slabs, int $chargeableG, string $rateType): array
    {
        $activeSlabs = array_values(array_filter(
            $slabs,
            static fn(array $s): bool => ($s['status'] ?? 'active') === 'active'
        ));
        if ($activeSlabs === []) {
            throw new ApiException(422, 'NOT_SERVICEABLE', 'Shipping rates are not configured for this zone.');
        }

        usort($activeSlabs, static function (array $a, array $b): int {
            return Validator::kgToGrams((string) $a['slab_kg']) <=> Validator::kgToGrams((string) $b['slab_kg']);
        });

        $selected = null;
        $extraKg = 0;
        foreach ($activeSlabs as $slab) {
            if (Validator::kgToGrams((string) $slab['slab_kg']) >= $chargeableG) {
                $selected = $slab;
                break;
            }
        }

        if ($selected === null) {
            $selected = $activeSlabs[count($activeSlabs) - 1];
            $largestG = Validator::kgToGrams((string) $selected['slab_kg']);
            $diffG = max(0, $chargeableG - $largestG);
            $extraKg = Money::divCeil($diffG, 1000);
        }

        $isCod = ($rateType === 'cod');
        $baseRatePaise = Money::toPaise((string) ($isCod ? $selected['cod_rate'] : $selected['prepaid_rate']));
        $extraPerKgPaise = Money::toPaise((string) ($isCod ? $selected['cod_extra_per_kg'] : $selected['prepaid_extra_per_kg']));
        $extraChargePaise = $extraKg * $extraPerKgPaise;
        $codHandlingFeePaise = $isCod ? Money::toPaise((string) ($selected['cod_handling_fee'] ?? '0.00')) : 0;
        $minChargePaise = Money::toPaise((string) ($selected['minimum_shipping_charge'] ?? '0.00'));

        $rawTotalPaise = $baseRatePaise + $extraChargePaise + $codHandlingFeePaise;
        $finalPaise = max($rawTotalPaise, $minChargePaise);
        $minApplied = $finalPaise > $rawTotalPaise;

        return [
            'rate_type' => $rateType,
            'slab_id' => isset($selected['id']) ? (int) $selected['id'] : null,
            'slab_kg' => number_format((float) $selected['slab_kg'], 2, '.', ''),
            'base_rate_paise' => $baseRatePaise,
            'extra_kg' => $extraKg,
            'extra_per_kg_paise' => $extraPerKgPaise,
            'extra_kg_charge_paise' => $extraChargePaise,
            'cod_handling_fee_paise' => $codHandlingFeePaise,
            'minimum_shipping_charge_paise' => $minChargePaise,
            'minimum_applied' => $minApplied,
            'shipping_cost_paise' => $finalPaise,
        ];
    }

    /**
     * Resolves pincode serviceability, zone, effective prepaid, and effective COD policy (Section 9.4).
     *
     * @return array{
     *   serviceable: bool,
     *   reason: string|null,
     *   zone: array<string, mixed>|null,
     *   is_fallback: bool,
     *   pincode_row: array<string, mixed>|null,
     *   effective_prepaid: bool,
     *   effective_cod_policy: string,
     *   estimated_delivery_days: string|null
     * }
     */
    public static function resolvePincode(string $pincode): array
    {
        if (!Validator::isValidPincode($pincode)) {
            throw new ApiException(422, 'INVALID_PINCODE', 'Please enter a valid 6-digit Indian pincode.');
        }

        $unmappedPrepaid = Settings::getBool('unmapped_pincode_prepaid', true);
        $unmappedCod = Settings::get('unmapped_pincode_cod_policy', 'none');
        if (!isset(self::COD_ORDER[$unmappedCod])) {
            $unmappedCod = 'none';
        }

        $row = Database::fetchOne(
            'SELECT p.*, z.zone_name, z.courier_name, z.estimated_delivery_days, z.is_fallback AS zone_is_fallback, z.status AS zone_status
             FROM pincodes p
             LEFT JOIN shipping_zones z ON z.id = p.zone_id
             WHERE p.pincode = ? LIMIT 1',
            [$pincode]
        );

        // Explicitly inactive pincode => NOT serviceable
        if ($row !== null && $row['status'] !== 'active') {
            return [
                'serviceable' => false,
                'reason' => 'Delivery is currently unavailable for this pincode.',
                'zone' => null,
                'is_fallback' => false,
                'pincode_row' => $row,
                'effective_prepaid' => false,
                'effective_cod_policy' => 'none',
                'estimated_delivery_days' => null,
            ];
        }

        $hasActiveMappedZone = $row !== null && $row['zone_id'] !== null && $row['zone_status'] === 'active';

        if ($hasActiveMappedZone) {
            $zone = [
                'id' => (int) $row['zone_id'],
                'zone_name' => (string) $row['zone_name'],
                'courier_name' => $row['courier_name'] !== null ? (string) $row['courier_name'] : null,
                'estimated_delivery_days' => $row['estimated_delivery_days'] !== null ? (string) $row['estimated_delivery_days'] : null,
                'is_fallback' => (bool) $row['zone_is_fallback'],
            ];
            return [
                'serviceable' => true,
                'reason' => null,
                'zone' => $zone,
                'is_fallback' => false,
                'pincode_row' => $row,
                'effective_prepaid' => true,
                'effective_cod_policy' => (string) $row['cod_policy'],
                'estimated_delivery_days' => $zone['estimated_delivery_days'],
            ];
        }

        // Unmapped pincode OR active pincode with NULL/inactive zone => fallback zone
        $effectivePrepaid = $unmappedPrepaid;
        $effectiveCod = $row !== null
            ? self::stricterCodPolicy((string) $row['cod_policy'], $unmappedCod)
            : $unmappedCod;

        if (!$effectivePrepaid && $effectiveCod === 'none') {
            return [
                'serviceable' => false,
                'reason' => 'Delivery is currently not available for this pincode.',
                'zone' => null,
                'is_fallback' => true,
                'pincode_row' => $row,
                'effective_prepaid' => false,
                'effective_cod_policy' => 'none',
                'estimated_delivery_days' => null,
            ];
        }

        $fallback = Database::fetchOne(
            "SELECT id, zone_name, courier_name, estimated_delivery_days, is_fallback
             FROM shipping_zones
             WHERE is_fallback = 1 AND status = 'active'
             LIMIT 1"
        );

        if ($fallback === null) {
            return [
                'serviceable' => false,
                'reason' => 'No active fallback shipping zone is configured.',
                'zone' => null,
                'is_fallback' => true,
                'pincode_row' => $row,
                'effective_prepaid' => false,
                'effective_cod_policy' => 'none',
                'estimated_delivery_days' => null,
            ];
        }

        $zone = [
            'id' => (int) $fallback['id'],
            'zone_name' => (string) $fallback['zone_name'],
            'courier_name' => $fallback['courier_name'] !== null ? (string) $fallback['courier_name'] : null,
            'estimated_delivery_days' => $fallback['estimated_delivery_days'] !== null ? (string) $fallback['estimated_delivery_days'] : null,
            'is_fallback' => true,
        ];

        return [
            'serviceable' => true,
            'reason' => null,
            'zone' => $zone,
            'is_fallback' => true,
            'pincode_row' => $row,
            'effective_prepaid' => $effectivePrepaid,
            'effective_cod_policy' => $effectiveCod,
            'estimated_delivery_days' => $zone['estimated_delivery_days'],
        ];
    }

    /**
     * Public pincode check response applying store-level payment settings (Section 20.2).
     *
     * @return array{serviceable: bool, estimated_delivery_days: string|null, prepaid_available: bool, cod_policy: string, reason: string|null}
     */
    public static function checkPincodeForStorefront(string $pincode): array
    {
        $resolved = self::resolvePincode($pincode);
        if (!$resolved['serviceable'] || $resolved['zone'] === null) {
            return [
                'serviceable' => false,
                'estimated_delivery_days' => null,
                'prepaid_available' => false,
                'cod_policy' => 'none',
                'reason' => $resolved['reason'] ?? 'Delivery is currently unavailable for this pincode.',
            ];
        }

        // Verify zone actually has at least one active slab
        $hasSlab = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM shipping_rates WHERE zone_id = ? AND status = 'active'",
            [$resolved['zone']['id']]
        ) > 0;
        if (!$hasSlab) {
            return [
                'serviceable' => false,
                'estimated_delivery_days' => null,
                'prepaid_available' => false,
                'cod_policy' => 'none',
                'reason' => 'Shipping rates are not configured for this pincode.',
            ];
        }

        $anyPrepaidEnabled = Settings::getBool('wallet_enabled', true)
            || Settings::getBool('upi_enabled', false)
            || Settings::getBool('bank_enabled', false);

        $prepaidAvailable = $resolved['effective_prepaid'] && $anyPrepaidEnabled;

        $codPolicy = $resolved['effective_cod_policy'];
        $codEnabled = Settings::getBool('cod_enabled', false);
        $partialEnabled = Settings::getBool('partial_advance_enabled', false);
        $partialRequiredForCod = Settings::getBool('partial_advance_required_for_cod', false);
        $partialModes = Settings::get('partial_advance_balance_modes', 'cod');
        $partialAllowsCod = $partialEnabled && $anyPrepaidEnabled && in_array($partialModes, ['cod', 'both'], true);

        if (!$codEnabled) {
            $codPolicy = 'none';
        } elseif ($codPolicy === 'full' && $partialRequiredForCod) {
            $codPolicy = $partialAllowsCod ? 'advance_only' : 'none';
        } elseif ($codPolicy === 'advance_only' && !$partialAllowsCod) {
            $codPolicy = 'none';
        }

        if (!$prepaidAvailable && $codPolicy === 'none') {
            return [
                'serviceable' => false,
                'estimated_delivery_days' => null,
                'prepaid_available' => false,
                'cod_policy' => 'none',
                'reason' => 'No payment method is currently available for this pincode.',
            ];
        }

        return [
            'serviceable' => true,
            'estimated_delivery_days' => $resolved['estimated_delivery_days'],
            'prepaid_available' => $prepaidAvailable,
            'cod_policy' => $codPolicy,
            'reason' => null,
        ];
    }

    /**
     * Fetches active slabs for a zone and computes exact shipping breakdown.
     *
     * @param array{actual_g: int, volumetric_g: int, raw_chargeable_g: int, chargeable_g: int} $weights
     * @return array<string, mixed>
     */
    public static function calculateForZone(int $zoneId, array $weights, string $rateType): array
    {
        $slabs = Database::fetchAll(
            "SELECT * FROM shipping_rates WHERE zone_id = ? AND status = 'active' ORDER BY slab_kg ASC",
            [$zoneId]
        );
        $cost = self::calculateCostFromSlabs($slabs, $weights['chargeable_g'], $rateType);
        return array_merge($weights, $cost);
    }
}
