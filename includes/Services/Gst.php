<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Money;
use ManasFresh\Core\Validator;

/**
 * GST calculation engine (Section 10). All math in integer paise, zero floats.
 *
 * Rules:
 * - Prices are GST-inclusive.
 * - If gst_enabled = false or seller GSTIN is missing/invalid => tax = 0, document = sales_bill.
 * - Otherwise if all items are 0% => bill_of_supply; else => tax_invoice.
 * - shipping_gst_mode = 'principal_rate' uses the rate & HSN of highest-gross item
 *   (tie-break: higher GST rate, then smaller product_id).
 * - Odd paisa splits alternating: 1st odd line => extra paisa to SGST, 2nd => CGST, etc.
 */
final class Gst
{
    public static function determineDocumentType(bool $hasValidSellerGstin, array $itemLines): string
    {
        if (!$hasValidSellerGstin) {
            return 'sales_bill';
        }
        foreach ($itemLines as $line) {
            $bp = (int) ($line['gst_rate_bp'] ?? Money::percentToBasisPoints((string) ($line['gst_percent'] ?? '0')));
            if ($bp > 0) {
                return 'tax_invoice';
            }
        }
        return 'bill_of_supply';
    }

    /**
     * Computes exact GST breakdown for order items and shipping.
     *
     * @param list<array{
     *   product_id: int,
     *   quantity: int,
     *   unit_price_paise: int,
     *   gst_percent: string,
     *   hsn_code?: string|null
     * }> $items
     * @return array{
     *   tax_active: bool,
     *   intra_state: bool,
     *   invoice_type: string,
     *   items: list<array<string, mixed>>,
     *   subtotal_paise: int,
     *   shipping_cost_paise: int,
     *   shipping_gst_percent: string,
     *   shipping_gst_rate_bp: int,
     *   shipping_hsn_code: string|null,
     *   shipping_taxable_paise: int,
     *   shipping_tax_paise: int,
     *   shipping_cgst_paise: int,
     *   shipping_sgst_paise: int,
     *   shipping_igst_paise: int,
     *   taxable_amount_paise: int,
     *   tax_amount_paise: int,
     *   cgst_amount_paise: int,
     *   sgst_amount_paise: int,
     *   igst_amount_paise: int,
     *   final_amount_paise: int
     * }
     */
    public static function calculate(
        array $items,
        int $shippingCostPaise,
        string $sellerStateCode,
        string $buyerStateCode,
        bool $gstEnabled,
        string $sellerGstin,
        string $shippingGstMode = 'principal_rate'
    ): array {
        $hasValidGstin = $gstEnabled
            && $sellerGstin !== ''
            && $sellerStateCode !== ''
            && Validator::isValidGstin($sellerGstin, $sellerStateCode);

        $intraState = ($sellerStateCode !== '' && $buyerStateCode !== '' && trim($sellerStateCode) === trim($buyerStateCode));

        // Sort items by product_id ASC for deterministic odd-paisa alternation
        usort($items, static fn(array $a, array $b): int => ((int) $a['product_id']) <=> ((int) $b['product_id']));

        $subtotalPaise = 0;
        $preparedItems = [];
        $principal = null;

        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $qty = (int) $item['quantity'];
            $unitPaise = (int) $item['unit_price_paise'];
            $grossPaise = $unitPaise * $qty;
            $gstPercentStr = number_format((float) $item['gst_percent'], 2, '.', '');
            $rateBp = $hasValidGstin ? Money::percentToBasisPoints($gstPercentStr) : 0;
            $hsn = isset($item['hsn_code']) && $item['hsn_code'] !== '' ? (string) $item['hsn_code'] : null;

            $subtotalPaise += $grossPaise;

            $line = [
                'product_id' => $productId,
                'quantity' => $qty,
                'unit_price_paise' => $unitPaise,
                'gross_paise' => $grossPaise,
                'gst_percent' => $hasValidGstin ? $gstPercentStr : '0.00',
                'gst_rate_bp' => $rateBp,
                'hsn_code' => $hsn,
            ];
            $preparedItems[] = $line;

            // Principal item selection: highest gross, then higher rate, then smaller product_id
            if (
                $principal === null
                || $grossPaise > $principal['gross_paise']
                || ($grossPaise === $principal['gross_paise'] && $rateBp > $principal['gst_rate_bp'])
                || ($grossPaise === $principal['gross_paise'] && $rateBp === $principal['gst_rate_bp'] && $productId < $principal['product_id'])
            ) {
                $principal = $line;
            }
        }

        $oddIndex = 0;
        $totalTaxable = 0;
        $totalTax = 0;
        $totalCgst = 0;
        $totalSgst = 0;
        $totalIgst = 0;

        $computedItems = [];
        foreach ($preparedItems as $line) {
            $split = self::splitTax($line['gross_paise'], $line['gst_rate_bp'], $intraState, $oddIndex);
            $lineOut = array_merge($line, $split);
            $computedItems[] = $lineOut;

            $totalTaxable += $split['taxable_paise'];
            $totalTax += $split['tax_paise'];
            $totalCgst += $split['cgst_paise'];
            $totalSgst += $split['sgst_paise'];
            $totalIgst += $split['igst_paise'];
        }

        // Shipping GST
        $shipRateBp = 0;
        $shipGstStr = '0.00';
        $shipHsn = null;
        if ($hasValidGstin && $shippingGstMode === 'principal_rate' && $principal !== null) {
            $shipRateBp = $principal['gst_rate_bp'];
            $shipGstStr = $principal['gst_percent'];
            $shipHsn = $principal['hsn_code'];
        }

        $shipSplit = self::splitTax($shippingCostPaise, $shipRateBp, $intraState, $oddIndex);

        $totalTaxable += $shipSplit['taxable_paise'];
        $totalTax += $shipSplit['tax_paise'];
        $totalCgst += $shipSplit['cgst_paise'];
        $totalSgst += $shipSplit['sgst_paise'];
        $totalIgst += $shipSplit['igst_paise'];

        $invoiceType = self::determineDocumentType($hasValidGstin, $computedItems);

        return [
            'tax_active' => $hasValidGstin,
            'intra_state' => $intraState,
            'invoice_type' => $invoiceType,
            'items' => $computedItems,
            'subtotal_paise' => $subtotalPaise,
            'shipping_cost_paise' => $shippingCostPaise,
            'shipping_gst_percent' => $shipGstStr,
            'shipping_gst_rate_bp' => $shipRateBp,
            'shipping_hsn_code' => $shipHsn,
            'shipping_taxable_paise' => $shipSplit['taxable_paise'],
            'shipping_tax_paise' => $shipSplit['tax_paise'],
            'shipping_cgst_paise' => $shipSplit['cgst_paise'],
            'shipping_sgst_paise' => $shipSplit['sgst_paise'],
            'shipping_igst_paise' => $shipSplit['igst_paise'],
            'taxable_amount_paise' => $totalTaxable,
            'tax_amount_paise' => $totalTax,
            'cgst_amount_paise' => $totalCgst,
            'sgst_amount_paise' => $totalSgst,
            'igst_amount_paise' => $totalIgst,
            'final_amount_paise' => $subtotalPaise + $shippingCostPaise,
        ];
    }

    /**
     * Exact formula from Section 10:
     * taxable = floor((gross * 10000 * 2 + (10000 + rate_bp)) / (2 * (10000 + rate_bp)))
     * tax = gross - taxable
     * Odd paisa alternates: 1st odd => SGST gets +1, 2nd odd => CGST gets +1.
     *
     * @return array{taxable_paise: int, tax_paise: int, cgst_paise: int, sgst_paise: int, igst_paise: int}
     */
    private static function splitTax(int $grossPaise, int $rateBp, bool $intraState, int &$oddIndex): array
    {
        if ($grossPaise <= 0 || $rateBp <= 0) {
            return [
                'taxable_paise' => max(0, $grossPaise),
                'tax_paise' => 0,
                'cgst_paise' => 0,
                'sgst_paise' => 0,
                'igst_paise' => 0,
            ];
        }

        $denom = 10000 + $rateBp;
        $taxable = intdiv($grossPaise * 10000 * 2 + $denom, 2 * $denom);
        $tax = $grossPaise - $taxable;

        if (!$intraState) {
            return [
                'taxable_paise' => $taxable,
                'tax_paise' => $tax,
                'cgst_paise' => 0,
                'sgst_paise' => 0,
                'igst_paise' => $tax,
            ];
        }

        $half = intdiv($tax, 2);
        $remainder = $tax % 2;
        if ($remainder === 0) {
            return [
                'taxable_paise' => $taxable,
                'tax_paise' => $tax,
                'cgst_paise' => $half,
                'sgst_paise' => $half,
                'igst_paise' => 0,
            ];
        }

        // First odd line (index 0) => SGST gets extra paisa; second (index 1) => CGST; alternating.
        $oddIndex++;
        if (($oddIndex % 2) === 1) {
            $cgst = $half;
            $sgst = $half + 1;
        } else {
            $cgst = $half + 1;
            $sgst = $half;
        }

        return [
            'taxable_paise' => $taxable,
            'tax_paise' => $tax,
            'cgst_paise' => $cgst,
            'sgst_paise' => $sgst,
            'igst_paise' => 0,
        ];
    }

    /**
     * Builds HSN-wise summary from stored order snapshot rows (never recomputes tax).
     * Shipping tax merges into the principal item's HSN + GST rate row.
     *
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $orderItems
     * @return list<array<string, mixed>>
     */
    public static function buildHsnSummary(array $order, array $orderItems): array
    {
        $groups = [];
        foreach ($orderItems as $item) {
            $hsn = (string) ($item['product_hsn_code'] ?? '');
            $rate = number_format((float) ($item['gst_percent'] ?? 0), 2, '.', '');
            $key = $hsn . '|' . $rate;
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'hsn_code' => $hsn !== '' ? $hsn : '—',
                    'gst_percent' => $rate,
                    'taxable_paise' => 0,
                    'cgst_paise' => 0,
                    'sgst_paise' => 0,
                    'igst_paise' => 0,
                    'tax_paise' => 0,
                ];
            }
            $groups[$key]['taxable_paise'] += Money::toPaise((string) $item['taxable_amount']);
            $groups[$key]['cgst_paise'] += Money::toPaise((string) $item['cgst_amount']);
            $groups[$key]['sgst_paise'] += Money::toPaise((string) $item['sgst_amount']);
            $groups[$key]['igst_paise'] += Money::toPaise((string) $item['igst_amount']);
            $groups[$key]['tax_paise'] += Money::toPaise((string) $item['tax_amount']);
        }

        $shipCost = Money::toPaise((string) ($order['shipping_cost'] ?? '0.00'));
        if ($shipCost > 0) {
            $shipHsn = (string) ($order['shipping_hsn_code'] ?? '');
            $shipRate = number_format((float) ($order['shipping_gst_percent'] ?? 0), 2, '.', '');
            $key = $shipHsn . '|' . $shipRate;
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'hsn_code' => $shipHsn !== '' ? $shipHsn : '—',
                    'gst_percent' => $shipRate,
                    'taxable_paise' => 0,
                    'cgst_paise' => 0,
                    'sgst_paise' => 0,
                    'igst_paise' => 0,
                    'tax_paise' => 0,
                ];
            }
            $groups[$key]['taxable_paise'] += Money::toPaise((string) ($order['shipping_taxable_amount'] ?? '0.00'));
            $groups[$key]['cgst_paise'] += Money::toPaise((string) ($order['shipping_cgst_amount'] ?? '0.00'));
            $groups[$key]['sgst_paise'] += Money::toPaise((string) ($order['shipping_sgst_amount'] ?? '0.00'));
            $groups[$key]['igst_paise'] += Money::toPaise((string) ($order['shipping_igst_amount'] ?? '0.00'));
            $groups[$key]['tax_paise'] += Money::toPaise((string) ($order['shipping_tax_amount'] ?? '0.00'));
        }

        return array_values($groups);
    }
}
