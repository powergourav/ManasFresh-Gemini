<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use DateTimeImmutable;
use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;
use PDO;

/**
 * Allocates consecutive, gap-free document numbers per type and Indian FY (Section 12.3).
 * Format: {prefix}{typeChar}/{FY}/{6 digits}, always <= 16 chars.
 */
final class DocumentNumber
{
    public const MAX_NUMBER = 999999;

    /** @var array<string, string> */
    private const TYPE_CHARS = [
        'tax_invoice' => 'I',
        'bill_of_supply' => 'S',
        'sales_bill' => 'B',
        'payment_receipt' => 'P',
        'credit_note' => 'C',
    ];

    public static function format(string $prefix, string $docType, string $fiscalYear, int $sequenceNumber): string
    {
        $prefix = strtoupper(trim($prefix));
        if (!Validator::isValidInvoicePrefix($prefix)) {
            throw new ApiException(422, 'INVALID_INVOICE_PREFIX', 'Invoice prefix must be 1–3 uppercase letters A–Z.');
        }
        $char = self::TYPE_CHARS[$docType] ?? null;
        if ($char === null) {
            throw new ApiException(422, 'INVALID_DOC_TYPE', 'Unknown document type.');
        }
        if ($sequenceNumber < 1 || $sequenceNumber > self::MAX_NUMBER) {
            throw new ApiException(409, 'SEQUENCE_EXHAUSTED', 'Document sequence reached 999999 for ' . $docType . ' in FY ' . $fiscalYear . '. Configure a new invoice prefix.');
        }
        return sprintf('%s%s/%s/%06d', $prefix, $char, $fiscalYear, $sequenceNumber);
    }

    /**
     * Must be called inside an active DB transaction.
     */
    public static function allocate(string $docType, ?DateTimeImmutable $utcMoment = null, ?string $prefixOverride = null): string
    {
        if (!isset(self::TYPE_CHARS[$docType])) {
            throw new ApiException(422, 'INVALID_DOC_TYPE', 'Unknown document type.');
        }

        $prefix = strtoupper(trim($prefixOverride ?? Settings::get('invoice_prefix', 'MF')));
        if (!Validator::isValidInvoicePrefix($prefix)) {
            $prefix = 'MF';
        }

        $fy = Time::fiscalYear($utcMoment);
        $pdo = Database::connection();

        // Ensure sequence row exists without overwriting existing last_number
        $ins = $pdo->prepare(
            'INSERT IGNORE INTO document_sequences (doc_type, fiscal_year, last_number) VALUES (?, ?, 0)'
        );
        $ins->execute([$docType, $fy]);

        // Lock sequence row for gap-free monotonic increment
        $sel = $pdo->prepare(
            'SELECT last_number FROM document_sequences WHERE doc_type = ? AND fiscal_year = ? FOR UPDATE'
        );
        $sel->execute([$docType, $fy]);
        $current = (int) $sel->fetchColumn();
        $next = $current + 1;

        if ($next > self::MAX_NUMBER) {
            throw new ApiException(
                409,
                'SEQUENCE_EXHAUSTED',
                'Document sequence reached 999999 for ' . $docType . ' in FY ' . $fy . '. Please update the invoice prefix in Settings.'
            );
        }

        $upd = $pdo->prepare(
            'UPDATE document_sequences SET last_number = ? WHERE doc_type = ? AND fiscal_year = ?'
        );
        $upd->execute([$next, $docType, $fy]);

        return self::format($prefix, $docType, $fy, $next);
    }
}
