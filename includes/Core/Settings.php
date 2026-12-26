<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Runtime settings store backed by the `settings` table.
 * Public exposure is governed strictly by PUBLIC_ALLOWLIST (never `autoload`).
 */
final class Settings
{
    /** @var string[] */
    public const PUBLIC_ALLOWLIST = [
        'site_name', 'site_tagline', 'site_email', 'site_phone', 'site_address',
        'currency', 'currency_symbol', 'timezone',
        'customer_panel_enabled', 'maintenance_mode', 'maintenance_message',
        'gst_enabled', 'shipping_gst_mode', 'allow_interstate_without_gstin',
        'seller_legal_name', 'seller_gstin', 'seller_state', 'seller_state_code', 'seller_address',
        'grievance_officer_name', 'grievance_officer_email', 'grievance_officer_phone',
        'wallet_enabled', 'upi_enabled', 'bank_enabled', 'cod_enabled',
        'cod_max_order_amount', 'unpaid_order_expiry_hours',
        'partial_advance_enabled', 'partial_advance_type', 'partial_advance_value',
        'partial_advance_min_amount', 'partial_advance_min_order_value',
        'partial_advance_balance_modes', 'partial_advance_required_for_cod',
        'partial_advance_policy_text',
        'wallet_min_addition', 'wallet_max_addition',
        'wallet_withdrawal_enabled', 'wallet_min_withdrawal',
        'otp_mode', 'otp_expiry_minutes', 'otp_resend_cooldown_seconds',
        'otp_max_per_phone_per_hour', 'otp_max_per_ip_per_hour', 'otp_max_verify_attempts',
        'firebase_web_api_key', 'firebase_auth_domain', 'firebase_project_id', 'firebase_app_id',
        'volumetric_divisor', 'weight_rounding_mode',
    ];

    /** @var array<string, array{value: ?string, type: string}>|null */
    private static ?array $cache = null;

    public static function resetCache(): void
    {
        self::$cache = null;
    }

    /**
     * @param array<string, string|int|float|bool|null> $values
     */
    public static function setForTests(array $values): void
    {
        self::$cache = [];
        foreach ($values as $k => $v) {
            $type = is_bool($v) ? 'boolean' : (is_numeric($v) ? 'number' : 'text');
            $str = is_bool($v) ? ($v ? '1' : '0') : ($v === null ? null : (string) $v);
            self::$cache[(string) $k] = ['value' => $str, 'type' => $type];
        }
    }

    public static function loadAll(): void
    {
        if (self::$cache !== null) {
            return;
        }
        $rows = Database::fetchAll('SELECT setting_key, setting_value, setting_type FROM settings');
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['setting_key']] = [
                'value' => $row['setting_value'] === null ? null : (string) $row['setting_value'],
                'type' => (string) $row['setting_type'],
            ];
        }
        self::$cache = $map;

        $tz = self::get('timezone', 'Asia/Kolkata');
        if ($tz !== '') {
            Time::setStoreTimezone($tz);
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        self::loadAll();
        $entry = self::$cache[$key] ?? null;
        if ($entry === null || $entry['value'] === null) {
            return $default;
        }
        return $entry['value'];
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        self::loadAll();
        if (!isset(self::$cache[$key])) {
            return $default;
        }
        $val = strtolower(trim((string) (self::$cache[$key]['value'] ?? '')));
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        self::loadAll();
        if (!isset(self::$cache[$key]) || self::$cache[$key]['value'] === null || self::$cache[$key]['value'] === '') {
            return $default;
        }
        return (int) self::$cache[$key]['value'];
    }

    public static function getMoneyPaise(string $key, int $defaultPaise = 0): int
    {
        $val = trim(self::get($key, ''));
        if ($val === '') {
            return $defaultPaise;
        }
        try {
            return Money::toPaise($val);
        } catch (\Throwable) {
            return $defaultPaise;
        }
    }

    /**
     * Returns raw associative map of all settings (admin/server use only — NEVER expose directly to API).
     *
     * @return array<string, string>
     */
    public static function allRaw(): array
    {
        self::loadAll();
        $out = [];
        foreach (self::$cache ?? [] as $k => $entry) {
            $out[$k] = (string) ($entry['value'] ?? '');
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function publicPayload(): array
    {
        self::loadAll();
        $out = [];
        foreach (self::PUBLIC_ALLOWLIST as $key) {
            $entry = self::$cache[$key] ?? null;
            if ($entry === null) {
                $out[$key] = null;
                continue;
            }
            $val = $entry['value'];
            $type = $entry['type'];
            if ($type === 'boolean') {
                $out[$key] = in_array(strtolower((string) $val), ['1', 'true', 'yes', 'on'], true);
            } elseif ($type === 'number') {
                $out[$key] = $val === '' || $val === null ? 0 : (str_contains($val, '.') ? $val : (int) $val);
            } elseif ($type === 'password') {
                // Defense in depth: never include password-type settings in public output
                continue;
            } else {
                $out[$key] = (string) ($val ?? '');
            }
        }
        $out['states'] = IndianStates::list();
        $out['base_url'] = Config::baseUrl();
        $out['base_path'] = Url::basePath();
        return $out;
    }

    public static function isMaintenanceMode(): bool
    {
        return self::getBool('maintenance_mode', false);
    }

    public static function isFirebaseMode(): bool
    {
        return self::get('otp_mode', 'disabled') === 'firebase';
    }

    /**
     * Updates a setting value inside the DB (invalidating cache).
     */
    public static function set(string $key, ?string $value, ?string $type = null): void
    {
        if ($type !== null) {
            Database::execute(
                'INSERT INTO settings (setting_key, setting_value, setting_type, autoload)
                 VALUES (?, ?, ?, 1)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_type = VALUES(setting_type)',
                [$key, $value, $type]
            );
        } else {
            Database::execute(
                'UPDATE settings SET setting_value = ? WHERE setting_key = ?',
                [$value, $key]
            );
        }
        self::resetCache();
    }

    public static function hasValidSellerGstin(): bool
    {
        $gstEnabled = self::getBool('gst_enabled', false);
        if (!$gstEnabled) {
            return false;
        }
        $gstin = self::get('seller_gstin', '');
        $stateCode = self::get('seller_state_code', '');
        if ($gstin === '' || $stateCode === '') {
            return false;
        }
        return Validator::isValidGstin($gstin, $stateCode);
    }
}
