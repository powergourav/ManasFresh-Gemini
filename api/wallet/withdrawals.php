<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Idempotency;
use ManasFresh\Services\Wallet;

Api::run([
    'methods' => ['POST'],
    'auth' => true,
    'csrf' => true,
    'idempotency' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    Validator::assertAllowedFields($ctx->body, [
        'amount', 'payout_method', 'upi_id', 'bank_account_name', 'bank_account_number', 'bank_ifsc',
    ]);

    $amountRaw = trim((string) ($ctx->body['amount'] ?? ''));
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $amountRaw)) {
        throw new ApiException(422, 'INVALID_AMOUNT', 'Enter a valid withdrawal amount.');
    }
    $amountPaise = Money::toPaise($amountRaw);
    $method = (string) ($ctx->body['payout_method'] ?? '');

    $details = [];
    if ($method === 'upi') {
        $upiId = trim((string) ($ctx->body['upi_id'] ?? ''));
        if (!Validator::isValidUpiId($upiId)) {
            throw new ApiException(422, 'INVALID_UPI_ID', 'Enter a valid UPI ID (e.g. name@upi).', ['upi_id' => 'Invalid UPI ID format.']);
        }
        $details = ['upi_id' => $upiId];
    } elseif ($method === 'bank_transfer') {
        $acctName = Validator::cleanSingleLine((string) ($ctx->body['bank_account_name'] ?? ''), 150);
        $acctNo = trim((string) ($ctx->body['bank_account_number'] ?? ''));
        $ifsc = strtoupper(trim((string) ($ctx->body['bank_ifsc'] ?? '')));
        $errors = [];
        if ($acctName === '') {
            $errors['bank_account_name'] = 'Account holder name is required.';
        }
        if (!Validator::isValidBankAccount($acctNo)) {
            $errors['bank_account_number'] = 'Bank account number must be 9–18 digits.';
        }
        if (!Validator::isValidIfsc($ifsc)) {
            $errors['bank_ifsc'] = 'Enter a valid 11-character IFSC code.';
        }
        if ($errors !== []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Invalid bank payout details.', $errors);
        }
        $details = [
            'bank_account_name' => $acctName,
            'bank_account_number' => $acctNo,
            'bank_ifsc' => $ifsc,
        ];
    } else {
        throw new ApiException(422, 'INVALID_PAYOUT_METHOD', 'Payout method must be upi or bank_transfer.');
    }

    $res = Database::transaction(static function () use ($ctx, $amountRaw, $amountPaise, $method, $details): array {
        $reqHash = Idempotency::hashJson(['amount' => $amountRaw, 'payout_method' => $method, 'details' => $details]);
        $idem = Idempotency::begin($ctx->userId(), 'wallet_withdrawal', (string) $ctx->idempotencyKey, $reqHash);
        if ($idem['replayed']) {
            return ['replayed' => true, 'data' => $idem['body'] ?? []];
        }
        $created = Wallet::createWithdrawalRequest($ctx->userId(), $amountPaise, $method, $details, (string) $ctx->idempotencyKey);
        Idempotency::complete((int) $idem['id'], 201, $created, 'wallet_request', (string) $created['id']);
        return ['replayed' => false, 'data' => $created];
    });

    return ['status' => $res['replayed'] ? 200 : 201, 'replayed' => $res['replayed'], 'message' => 'Withdrawal request created.', 'data' => $res['data']];
});
