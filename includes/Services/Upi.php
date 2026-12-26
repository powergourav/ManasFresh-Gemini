<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;

/**
 * Generates exact-amount UPI payment URIs and payment instruction bundles (Section 14).
 */
final class Upi
{
    public static function buildLink(string $upiId, string $payeeName, int $amountPaise, string $note): string
    {
        $params = [
            'pa' => trim($upiId),
            'pn' => trim($payeeName),
            'am' => Money::toDecimal($amountPaise),
            'cu' => 'INR',
            'tn' => trim($note),
        ];

        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        return 'upi://pay?' . implode('&', $parts);
    }

    /**
     * Returns payment instructions for the signed-in customer on unpaid orders or wallet top-ups.
     *
     * @return array<string, mixed>
     */
    public static function instructionsFor(string $method, int $amountPaise, string $referenceNote): array
    {
        if ($method === 'upi') {
            $upiId = Settings::get('upi_id', '');
            $payeeName = Settings::get('upi_payee_name', Settings::get('site_name', 'ManasFresh'));
            $upiNumber = Settings::get('upi_number', '');
            return [
                'method' => 'upi',
                'amount' => Money::toDecimal($amountPaise),
                'upi_id' => $upiId,
                'upi_payee_name' => $payeeName,
                'upi_number' => $upiNumber,
                'note' => $referenceNote,
                'upi_link' => $upiId !== '' ? self::buildLink($upiId, $payeeName, $amountPaise, $referenceNote) : null,
            ];
        }

        if ($method === 'bank_transfer') {
            return [
                'method' => 'bank_transfer',
                'amount' => Money::toDecimal($amountPaise),
                'bank_name' => Settings::get('bank_name', ''),
                'bank_account_name' => Settings::get('bank_account_name', ''),
                'bank_account_number' => Settings::get('bank_account_number', ''),
                'bank_ifsc' => Settings::get('bank_ifsc', ''),
                'bank_branch' => Settings::get('bank_branch', ''),
                'note' => $referenceNote,
            ];
        }

        return [
            'method' => $method,
            'amount' => Money::toDecimal($amountPaise),
        ];
    }
}
