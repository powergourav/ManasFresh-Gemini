<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;

/**
 * Loads immutable stored snapshots for Tax Invoice / Bill of Supply / Sales Bill,
 * Credit Note, and Payment Receipt. Never recomputes tax from live settings.
 */
final class Invoice
{
    public static function typeLabel(?string $invoiceType): string
    {
        return match ($invoiceType) {
            'tax_invoice' => 'Tax Invoice',
            'bill_of_supply' => 'Bill of Supply',
            'sales_bill' => 'Sales Bill',
            default => 'Order Summary / Packing Slip',
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadForOrder(int $orderId, ?int $userIdScope = null): array
    {
        $sql = 'SELECT * FROM orders WHERE id = ?' . ($userIdScope !== null ? ' AND user_id = ?' : '') . ' LIMIT 1';
        $order = Database::fetchOne($sql, $userIdScope !== null ? [$orderId, $userIdScope] : [$orderId]);
        if ($order === null) {
            throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
        }

        $items = Database::fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC', [$orderId]);
        $payments = Database::fetchAll('SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC', [$orderId]);
        $address = json_decode((string) $order['shipping_address'], true) ?: [];
        $hsnSummary = Gst::buildHsnSummary($order, $items);

        return [
            'order' => $order,
            'items' => $items,
            'payments' => $payments,
            'address' => $address,
            'hsn_summary' => $hsnSummary,
            'title' => self::typeLabel(isset($order['invoice_type']) ? (string) $order['invoice_type'] : null),
            'is_intra_state' => ($order['seller_state_code'] !== null && $order['seller_state_code'] === $order['shipping_state_code']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadReceiptForOrderPayment(int $paymentId, ?int $userIdScope = null): array
    {
        $sql = 'SELECT op.*, o.order_number, o.seller_legal_name, o.seller_gstin, o.seller_state, o.seller_state_code,
                       o.seller_address, o.shipping_address, o.place_of_supply, o.buyer_gstin
                FROM order_payments op
                INNER JOIN orders o ON o.id = op.order_id
                WHERE op.id = ? AND op.receipt_number IS NOT NULL'
            . ($userIdScope !== null ? ' AND op.user_id = ?' : '')
            . ' LIMIT 1';
        $row = Database::fetchOne($sql, $userIdScope !== null ? [$paymentId, $userIdScope] : [$paymentId]);
        if ($row === null) {
            throw new ApiException(404, 'RECEIPT_NOT_FOUND', 'Payment receipt not found.');
        }

        return [
            'receipt_number' => (string) $row['receipt_number'],
            'receipt_date' => (string) ($row['receipt_date'] ?? $row['verified_at'] ?? ''),
            'amount_paise' => Money::toPaise((string) $row['amount']),
            'method' => (string) $row['method'],
            'purpose' => ucfirst((string) $row['purpose']) . ' payment for Order ' . $row['order_number'],
            'bank_reference' => $row['bank_reference'] ?? null,
            'seller_legal_name' => (string) ($row['seller_legal_name'] ?? 'ManasFresh'),
            'seller_gstin' => $row['seller_gstin'] ?? null,
            'seller_state' => $row['seller_state'] ?? null,
            'seller_state_code' => $row['seller_state_code'] ?? null,
            'seller_address' => $row['seller_address'] ?? null,
            'customer_address' => json_decode((string) ($row['shipping_address'] ?? '{}'), true) ?: [],
            'place_of_supply' => $row['place_of_supply'] ?? null,
            'buyer_gstin' => $row['buyer_gstin'] ?? null,
            'reference_label' => (string) $row['order_number'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadReceiptForWalletRequest(int $walletRequestId, ?int $userIdScope = null): array
    {
        $sql = 'SELECT wr.*, u.name AS user_name, u.phone AS user_phone, u.email AS user_email
                FROM wallet_requests wr
                INNER JOIN users u ON u.id = wr.user_id
                WHERE wr.id = ? AND wr.receipt_number IS NOT NULL'
            . ($userIdScope !== null ? ' AND wr.user_id = ?' : '')
            . ' LIMIT 1';
        $row = Database::fetchOne($sql, $userIdScope !== null ? [$walletRequestId, $userIdScope] : [$walletRequestId]);
        if ($row === null) {
            throw new ApiException(404, 'RECEIPT_NOT_FOUND', 'Wallet receipt not found.');
        }

        return [
            'receipt_number' => (string) $row['receipt_number'],
            'receipt_date' => (string) ($row['receipt_date'] ?? $row['approved_at'] ?? ''),
            'amount_paise' => Money::toPaise((string) $row['amount']),
            'method' => 'upi',
            'purpose' => 'Wallet Top-Up (WR-' . $walletRequestId . ')',
            'bank_reference' => $row['reference_note'] ?? null,
            'seller_legal_name' => \ManasFresh\Core\Settings::get('seller_legal_name', \ManasFresh\Core\Settings::get('site_name', 'ManasFresh')),
            'seller_gstin' => \ManasFresh\Core\Settings::get('seller_gstin', '') ?: null,
            'seller_state' => \ManasFresh\Core\Settings::get('seller_state', '') ?: null,
            'seller_state_code' => \ManasFresh\Core\Settings::get('seller_state_code', '') ?: null,
            'seller_address' => \ManasFresh\Core\Settings::get('seller_address', '') ?: null,
            'customer_address' => [
                'name' => $row['user_name'] ?? 'Customer',
                'phone' => $row['user_phone'] ?? '',
            ],
            'place_of_supply' => null,
            'buyer_gstin' => null,
            'reference_label' => 'WR-' . $walletRequestId,
        ];
    }
}
