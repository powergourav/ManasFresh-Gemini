<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Validator;

final class SettingsService
{
    /** @var string[] */
    private const PASSWORD_KEYS = ['dummy_otp', 'sms_webhook_token', 'smtp_password'];

    /** @var string[] */
    private const HTML_KEYS = [
        'about_us_content', 'privacy_policy_content', 'account_deletion_content',
        'terms_content', 'refund_policy_content', 'shipping_policy_content',
        'partial_advance_policy_text',
    ];

    /**
     * Validates and persists a batch of settings (from Admin Settings tabs).
     * Password fields left empty keep their existing stored value.
     *
     * @param array<string, mixed> $input
     * @return string[] Warning messages
     */
    public static function saveBatch(array $input, int $adminId, string $adminName): array
    {
        $warnings = [];
        $current = Settings::allRaw();
        $before = [];
        $after = [];

        $merged = $current;
        foreach ($input as $key => $val) {
            $k = (string) $key;
            if (!array_key_exists($k, $current)) {
                continue;
            }
            if (in_array($k, self::PASSWORD_KEYS, true) && trim((string) $val) === '') {
                continue; // Empty password field => keep existing value
            }
            $merged[$k] = is_bool($val) ? ($val ? '1' : '0') : trim((string) $val);
        }

        // Validations
        if (isset($input['invoice_prefix'])) {
            $prefix = strtoupper(trim((string) $input['invoice_prefix']));
            if (!Validator::isValidInvoicePrefix($prefix)) {
                throw new ApiException(422, 'INVALID_PREFIX', 'Invoice prefix must be 1–3 uppercase letters (A–Z).');
            }
            $merged['invoice_prefix'] = $prefix;
        }

        if (isset($input['seller_state_code']) && $merged['seller_state_code'] !== '') {
            if (!IndianStates::isValidCode($merged['seller_state_code'])) {
                throw new ApiException(422, 'INVALID_STATE', 'Select a valid Indian seller state.');
            }
            $merged['seller_state'] = IndianStates::name($merged['seller_state_code']) ?? '';
        }

        if ($merged['seller_gstin'] !== '') {
            $merged['seller_gstin'] = strtoupper($merged['seller_gstin']);
            if (!Validator::isValidGstin($merged['seller_gstin'], $merged['seller_state_code'] ?: null)) {
                throw new ApiException(422, 'INVALID_GSTIN', 'Seller GSTIN is invalid or does not match seller state code.');
            }
        }

        if (isset($input['whatsapp_number']) && trim((string) $input['whatsapp_number']) !== '') {
            $waNorm = \ManasFresh\Core\Phone::normalize((string) $input['whatsapp_number']);
            if ($waNorm === null) {
                throw new ApiException(422, 'INVALID_WHATSAPP_NUMBER', 'Enter a valid +91 10-digit Indian WhatsApp mobile number (or leave blank to use Contact Phone).');
            }
            $merged['whatsapp_number'] = $waNorm;
        }

        if (($merged['otp_mode'] ?? 'disabled') === 'dummy' && Config::isProduction()) {
            throw new ApiException(422, 'DUMMY_OTP_FORBIDDEN', 'Dummy OTP mode cannot be enabled in production.');
        }

        if (($merged['otp_mode'] ?? '') === 'dummy' && $merged['dummy_otp'] !== '' && !Validator::isValidDummyOtp($merged['dummy_otp'])) {
            throw new ApiException(422, 'INVALID_DUMMY_OTP', 'Dummy OTP must be exactly 6 digits.');
        }

        if (($merged['upi_enabled'] ?? '0') === '1' && !Validator::isValidUpiId($merged['upi_id'] ?? '')) {
            throw new ApiException(422, 'INVALID_UPI_ID', 'Enter a valid UPI ID before enabling UPI payments.');
        }

        if (($merged['bank_enabled'] ?? '0') === '1') {
            if (trim($merged['bank_account_name'] ?? '') === '' || !Validator::isValidBankAccount($merged['bank_account_number'] ?? '') || !Validator::isValidIfsc($merged['bank_ifsc'] ?? '')) {
                throw new ApiException(422, 'INVALID_BANK_DETAILS', 'Enter valid bank account holder name, account number (9–18 digits), and IFSC before enabling bank transfers.');
            }
        }

        if (!in_array($merged['unmapped_pincode_cod_policy'] ?? 'none', ['none', 'full', 'advance_only'], true)) {
            throw new ApiException(422, 'INVALID_POLICY', 'Unmapped pincode COD policy must be none, full, or advance_only.');
        }

        if (($merged['partial_advance_enabled'] ?? '0') === '1') {
            $type = $merged['partial_advance_type'] ?? 'percent';
            $val = (float) ($merged['partial_advance_value'] ?? 0);
            if ($type === 'percent' && ($val < 1 || $val > 90)) {
                throw new ApiException(422, 'INVALID_PARTIAL_VALUE', 'Partial advance percent must be between 1 and 90.');
            }
            if ($type === 'fixed' && $val <= 0) {
                throw new ApiException(422, 'INVALID_PARTIAL_VALUE', 'Fixed partial advance must be greater than 0.');
            }
        }

        if (($merged['unmapped_pincode_cod_policy'] ?? 'none') !== 'none' && ($merged['cod_enabled'] ?? '0') !== '1') {
            $warnings[] = 'COD is currently disabled, so the unmapped pincode COD policy will not appear to customers until COD is enabled.';
        }
        if (($merged['unmapped_pincode_cod_policy'] ?? 'none') === 'advance_only' && ($merged['partial_advance_enabled'] ?? '0') !== '1') {
            $warnings[] = 'Partial Advance is currently disabled, so advance_only COD will not appear to customers.';
        }

        Database::transaction(static function () use ($input, $current, $merged, &$before, &$after): void {
            foreach ($input as $key => $_) {
                $k = (string) $key;
                if (!array_key_exists($k, $current)) {
                    continue;
                }
                if (in_array($k, ['app_secret_key', 'schema_version'], true)) {
                    continue; // Protected keys
                }
                $newVal = $merged[$k];
                if (in_array($k, self::HTML_KEYS, true)) {
                    $newVal = HtmlSanitizer::sanitize($newVal);
                }
                if (in_array($k, self::PASSWORD_KEYS, true) && trim((string) $_) === '') {
                    continue;
                }
                if ($current[$k] !== $newVal) {
                    $before[$k] = $current[$k];
                    $after[$k] = $newVal;
                    Database::execute('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [$newVal, $k]);
                }
            }
        });

        Settings::resetCache();
        if ($after !== []) {
            Audit::log($adminId, $adminName, 'settings.updated', 'settings', 'batch', $before, $after);
        }

        return $warnings;
    }
}
