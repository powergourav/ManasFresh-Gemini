<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Money;

/**
 * Partial Advance calculation engine (Section 11.3 & 11.4).
 * Pure integer-paise arithmetic; advance is always rounded UP to whole rupees.
 */
final class PartialAdvance
{
    /**
     * Computes advance and balance amounts in paise.
     * Returns null if advance >= total (partial advance not applicable).
     *
     * @return array{advance_paise: int, balance_paise: int}|null
     */
    public static function calculateSplit(
        int $finalAmountPaise,
        string $type,
        int|string $value,
        int $minAdvancePaise,
        int $minOrderValuePaise
    ): ?array {
        if ($finalAmountPaise <= 0 || $finalAmountPaise < $minOrderValuePaise) {
            return null;
        }

        if ($type === 'percent') {
            $pct = (int) $value;
            if ($pct < 1 || $pct > 90) {
                return null;
            }
            $advancePaise = Money::percentCeilRupee($finalAmountPaise, $pct, false);
        } elseif ($type === 'fixed') {
            $advancePaise = is_int($value) ? $value * 100 : Money::toPaise((string) $value);
            if ($advancePaise <= 0) {
                return null;
            }
        } else {
            return null;
        }

        $advancePaise = max($advancePaise, max(0, $minAdvancePaise));
        if ($advancePaise >= $finalAmountPaise) {
            return null;
        }

        return [
            'advance_paise' => $advancePaise,
            'balance_paise' => $finalAmountPaise - $advancePaise,
        ];
    }

    /**
     * Determines allowed RTO deduction cap in paise (Section 11.8).
     */
    public static function rtoDeductionCapPaise(
        string $paymentPlan,
        string $rtoDeductionSetting,
        int $amountPaidPaise,
        int $shippingCostPaise
    ): int {
        if ($paymentPlan === 'partial_advance' && $rtoDeductionSetting === 'shipping_cost') {
            return max(0, min($amountPaidPaise, $shippingCostPaise));
        }
        return 0;
    }

    /**
     * Builds the `payment_options` payload matching Section 20.2 verbatim.
     *
     * @param array<string, mixed> $cfg Settings snapshot
     * @return array{full: list<array<string, mixed>>, partial_advance: array<string, mixed>, has_any_available: bool, unavailable_reason: string|null}
     */
    public static function buildPaymentOptions(
        int $subtotalPaise,
        int $prepaidShippingPaise,
        int $codShippingPaise,
        int $walletBalancePaise,
        bool $effectivePrepaid,
        string $effectiveCodPolicy,
        array $cfg
    ): array {
        $walletEnabled = (bool) ($cfg['wallet_enabled'] ?? true);
        $upiEnabled = (bool) ($cfg['upi_enabled'] ?? false);
        $bankEnabled = (bool) ($cfg['bank_enabled'] ?? false);
        $codEnabled = (bool) ($cfg['cod_enabled'] ?? false);
        $codMaxPaise = (int) ($cfg['cod_max_order_amount_paise'] ?? 0);

        $partialEnabled = (bool) ($cfg['partial_advance_enabled'] ?? false);
        $partialType = (string) ($cfg['partial_advance_type'] ?? 'percent');
        $partialValue = (string) ($cfg['partial_advance_value'] ?? '20');
        $partialMinAdvancePaise = (int) ($cfg['partial_advance_min_amount_paise'] ?? 10000);
        $partialMinOrderPaise = (int) ($cfg['partial_advance_min_order_value_paise'] ?? 50000);
        $partialBalanceModes = (string) ($cfg['partial_advance_balance_modes'] ?? 'cod');
        $partialRequiredForCod = (bool) ($cfg['partial_advance_required_for_cod'] ?? false);
        $partialPolicyText = (string) ($cfg['partial_advance_policy_text'] ?? '');

        $prepaidFinalPaise = $subtotalPaise + $prepaidShippingPaise;
        $codFinalPaise = $subtotalPaise + $codShippingPaise;

        $anyAvailable = false;
        $reasons = [];

        // FULL PAYMENT OPTIONS
        $fullOptions = [];
        foreach (['wallet' => $walletEnabled, 'upi' => $upiEnabled, 'bank_transfer' => $bankEnabled] as $method => $enabled) {
            if (!$enabled) {
                continue;
            }
            $avail = true;
            $reason = null;
            if (!$effectivePrepaid) {
                $avail = false;
                $reason = 'Full prepaid payment is not available for this pincode.';
            } elseif ($method === 'wallet' && $walletBalancePaise < $prepaidFinalPaise) {
                $avail = false;
                $reason = 'Insufficient wallet balance.';
            }
            if ($avail) {
                $anyAvailable = true;
            } else {
                $reasons[] = $reason;
            }
            $fullOptions[] = [
                'method' => $method,
                'available' => $avail,
                'reason' => $reason,
                'shipping_cost' => Money::toDecimal($prepaidShippingPaise),
                'final_amount' => Money::toDecimal($prepaidFinalPaise),
            ];
        }

        // FULL COD
        if ($codEnabled) {
            $avail = true;
            $reason = null;
            if ($effectiveCodPolicy === 'none') {
                $avail = false;
                $reason = 'Cash on delivery is not available for this pincode.';
            } elseif ($effectiveCodPolicy === 'advance_only') {
                $avail = false;
                $reason = 'Cash on delivery is available only with a partial advance for this pincode.';
            } elseif ($partialRequiredForCod) {
                $avail = false;
                $reason = 'Cash on delivery requires a partial advance for all orders.';
            } elseif ($codMaxPaise > 0 && $codFinalPaise > $codMaxPaise) {
                $avail = false;
                $reason = 'Order exceeds the maximum COD limit of ' . Money::formatInr($codMaxPaise) . '.';
            }
            if ($avail) {
                $anyAvailable = true;
            } else {
                $reasons[] = $reason;
            }
            $fullOptions[] = [
                'method' => 'cod',
                'available' => $avail,
                'reason' => $reason,
                'shipping_cost' => Money::toDecimal($codShippingPaise),
                'final_amount' => Money::toDecimal($codFinalPaise),
            ];
        }

        // PARTIAL ADVANCE OPTIONS
        $modes = [];
        $partialReason = null;
        $hasPrepaidMethod = $walletEnabled || $upiEnabled || $bankEnabled;

        $referenceAdvanceForMethods = 0;

        if (!$partialEnabled) {
            $partialReason = 'Partial advance is not enabled.';
        } elseif (!$hasPrepaidMethod) {
            $partialReason = 'No prepaid method is available for the advance payment.';
        } else {
            // Balance mode: COD
            if (in_array($partialBalanceModes, ['cod', 'both'], true)) {
                $split = self::calculateSplit($codFinalPaise, $partialType, $partialValue, $partialMinAdvancePaise, $partialMinOrderPaise);
                $mAvail = true;
                $mReason = null;
                if (!$codEnabled) {
                    $mAvail = false;
                    $mReason = 'COD is currently disabled.';
                } elseif (!in_array($effectiveCodPolicy, ['full', 'advance_only'], true)) {
                    $mAvail = false;
                    $mReason = 'COD is not available for this pincode.';
                } elseif ($codFinalPaise < $partialMinOrderPaise) {
                    $mAvail = false;
                    $mReason = 'Partial advance requires a minimum order value of ' . Money::formatInr($partialMinOrderPaise) . '.';
                } elseif ($split === null) {
                    $mAvail = false;
                    $mReason = 'Partial advance amount must be less than the order total.';
                } elseif ($codMaxPaise > 0 && $split['balance_paise'] > $codMaxPaise) {
                    $mAvail = false;
                    $mReason = 'COD balance exceeds the maximum COD limit of ' . Money::formatInr($codMaxPaise) . '.';
                } else {
                    // Ensure at least one advance method can pay this advance
                    $canPayAdv = ($upiEnabled || $bankEnabled || ($walletEnabled && $walletBalancePaise >= $split['advance_paise']));
                    if (!$canPayAdv) {
                        $mAvail = false;
                        $mReason = 'Insufficient wallet balance for the advance payment.';
                    }
                }
                if ($mAvail && $split !== null) {
                    $referenceAdvanceForMethods = $referenceAdvanceForMethods === 0
                        ? $split['advance_paise']
                        : min($referenceAdvanceForMethods, $split['advance_paise']);
                }
                $modes[] = [
                    'balance_mode' => 'cod',
                    'available' => $mAvail,
                    'reason' => $mReason,
                    'shipping_cost' => Money::toDecimal($codShippingPaise),
                    'final_amount' => Money::toDecimal($codFinalPaise),
                    'advance_amount' => $split !== null ? Money::toDecimal($split['advance_paise']) : null,
                    'balance_amount' => $split !== null ? Money::toDecimal($split['balance_paise']) : null,
                    'balance_due' => 'on_delivery',
                ];
            }

            // Balance mode: online
            if (in_array($partialBalanceModes, ['online', 'both'], true)) {
                $split = self::calculateSplit($prepaidFinalPaise, $partialType, $partialValue, $partialMinAdvancePaise, $partialMinOrderPaise);
                $mAvail = true;
                $mReason = null;
                if (!$effectivePrepaid) {
                    $mAvail = false;
                    $mReason = 'Prepaid payment is not available for this pincode.';
                } elseif ($prepaidFinalPaise < $partialMinOrderPaise) {
                    $mAvail = false;
                    $mReason = 'Partial advance requires a minimum order value of ' . Money::formatInr($partialMinOrderPaise) . '.';
                } elseif ($split === null) {
                    $mAvail = false;
                    $mReason = 'Partial advance amount must be less than the order total.';
                } else {
                    $canPayAdv = ($upiEnabled || $bankEnabled || ($walletEnabled && $walletBalancePaise >= $split['advance_paise']));
                    if (!$canPayAdv) {
                        $mAvail = false;
                        $mReason = 'Insufficient wallet balance for the advance payment.';
                    }
                }
                if ($mAvail && $split !== null) {
                    $referenceAdvanceForMethods = $referenceAdvanceForMethods === 0
                        ? $split['advance_paise']
                        : min($referenceAdvanceForMethods, $split['advance_paise']);
                }
                $modes[] = [
                    'balance_mode' => 'online',
                    'available' => $mAvail,
                    'reason' => $mReason,
                    'shipping_cost' => Money::toDecimal($prepaidShippingPaise),
                    'final_amount' => Money::toDecimal($prepaidFinalPaise),
                    'advance_amount' => $split !== null ? Money::toDecimal($split['advance_paise']) : null,
                    'balance_amount' => $split !== null ? Money::toDecimal($split['balance_paise']) : null,
                    'balance_due' => 'before_dispatch',
                ];
            }
        }

        $anyModeAvailable = false;
        foreach ($modes as $m) {
            if ($m['available']) {
                $anyModeAvailable = true;
                $anyAvailable = true;
            } elseif ($m['reason'] !== null) {
                $reasons[] = (string) $m['reason'];
            }
        }
        if ($partialEnabled && !$anyModeAvailable && $partialReason === null) {
            $partialReason = $modes[0]['reason'] ?? 'Partial advance is not available for this order.';
        }

        $advanceMethods = [];
        foreach (['wallet' => $walletEnabled, 'upi' => $upiEnabled, 'bank_transfer' => $bankEnabled] as $method => $enabled) {
            if (!$enabled) {
                continue;
            }
            $mAvail = true;
            $mReason = null;
            if ($method === 'wallet' && $referenceAdvanceForMethods > 0 && $walletBalancePaise < $referenceAdvanceForMethods) {
                $mAvail = false;
                $mReason = 'Insufficient wallet balance.';
            }
            $advanceMethods[] = [
                'method' => $method,
                'available' => $mAvail,
                'reason' => $mReason,
            ];
        }

        return [
            'full' => $fullOptions,
            'partial_advance' => [
                'available' => $anyModeAvailable,
                'reason' => $anyModeAvailable ? null : $partialReason,
                'modes' => $modes,
                'advance_methods' => $advanceMethods,
                'policy_text' => $partialPolicyText,
            ],
            'has_any_available' => $anyAvailable,
            'unavailable_reason' => $anyAvailable ? null : ($reasons[0] ?? 'No payment method is available for this order.'),
        ];
    }
}
