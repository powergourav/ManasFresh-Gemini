<?php

declare(strict_types=1);

namespace ManasFresh\Install;

use ManasFresh\Core\Config;
use ManasFresh\Core\Crypto;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;
use PDO;
use RuntimeException;

/**
 * Shared setup logic for both the 6-step web installer and bin/install-cli.php.
 */
final class Installer
{
    /**
     * Checks PHP version, required extensions, GD WebP, and writable directories.
     *
     * @return array{ok: bool, checks: list<array{label: string, status: string, detail: string, blocking: bool}>}
     */
    public static function checkRequirements(): array
    {
        $checks = [];
        $ok = true;

        $phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
        $checks[] = ['label' => 'PHP >= 8.1', 'status' => $phpOk ? 'ok' : 'fail', 'detail' => 'Running ' . PHP_VERSION, 'blocking' => true];
        if (!$phpOk) {
            $ok = false;
        }

        foreach (['pdo_mysql', 'json', 'mbstring', 'openssl', 'fileinfo', 'curl', 'gd'] as $ext) {
            $loaded = extension_loaded($ext);
            $checks[] = ['label' => 'Extension: ' . $ext, 'status' => $loaded ? 'ok' : 'fail', 'detail' => $loaded ? 'Loaded' : 'Missing', 'blocking' => true];
            if (!$loaded) {
                $ok = false;
            }
        }

        if (function_exists('gd_info')) {
            $gd = gd_info();
            $webpOk = !empty($gd['WebP Support']);
            $jpegOk = !empty($gd['JPEG Support']);
            $pngOk = !empty($gd['PNG Support']);
            $gdAll = $webpOk && $jpegOk && $pngOk;
            $checks[] = ['label' => 'GD JPEG/PNG/WebP', 'status' => $gdAll ? 'ok' : 'fail', 'detail' => sprintf('JPEG:%s PNG:%s WebP:%s', $jpegOk ? 'Y' : 'N', $pngOk ? 'Y' : 'N', $webpOk ? 'Y' : 'N'), 'blocking' => true];
            if (!$gdAll) {
                $ok = false;
            }
        }

        foreach (['storage/logs', 'storage/cache', 'storage/temp', 'uploads/images/products', 'uploads/images/categories', 'uploads/images/blog', 'uploads/images/slides'] as $rel) {
            $abs = MANASFRESH_ROOT . '/' . $rel;
            if (!is_dir($abs)) {
                @mkdir($abs, 0755, true);
            }
            $writable = is_dir($abs) && is_writable($abs);
            $checks[] = ['label' => 'Writable: ' . $rel, 'status' => $writable ? 'ok' : 'fail', 'detail' => $writable ? 'Writable' : 'Not writable', 'blocking' => true];
            if (!$writable) {
                $ok = false;
            }
        }

        $privateDir = Config::privateDir();
        if (!is_dir($privateDir)) {
            @mkdir($privateDir, 0750, true);
        }
        $privWritable = is_dir($privateDir) && is_writable($privateDir);
        $checks[] = ['label' => 'Private directory', 'status' => $privWritable ? 'ok' : 'fail', 'detail' => $privWritable ? 'Writable (' . basename($privateDir) . ')' : 'Not writable', 'blocking' => true];
        if (!$privWritable) {
            $ok = false;
        }

        $vendorOk = is_file(MANASFRESH_ROOT . '/vendor/autoload.php');
        $checks[] = ['label' => 'Composer dependencies', 'status' => $vendorOk ? 'ok' : 'fail', 'detail' => $vendorOk ? 'Installed' : 'Run composer install', 'blocking' => true];
        if (!$vendorOk) {
            $ok = false;
        }

        return ['ok' => $ok, 'checks' => $checks];
    }

    /**
     * Verifies the setup token from MANASFRESH_SETUP_TOKEN env or <private_dir>/setup-token.txt.
     */
    public static function verifySetupToken(string $provided): bool
    {
        $provided = trim($provided);
        if ($provided === '') {
            return false;
        }

        $envToken = getenv('MANASFRESH_SETUP_TOKEN');
        if (is_string($envToken) && trim($envToken) !== '') {
            return hash_equals(trim($envToken), $provided);
        }

        $tokenPath = Config::setupTokenPath();
        if (is_file($tokenPath)) {
            $stored = trim((string) file_get_contents($tokenPath));
            if ($stored !== '') {
                return hash_equals($stored, $provided);
            }
        }

        return false;
    }

    /**
     * Creates or validates the initial setup-token.txt if none exists (CLI helper).
     */
    public static function ensureSetupTokenFile(): string
    {
        $envToken = getenv('MANASFRESH_SETUP_TOKEN');
        if (is_string($envToken) && trim($envToken) !== '') {
            return trim($envToken);
        }
        $path = Config::setupTokenPath();
        if (is_file($path)) {
            $existing = trim((string) file_get_contents($path));
            if ($existing !== '') {
                return $existing;
            }
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $token = Crypto::generateSecretKeyBase64Url(24);
        file_put_contents($path, $token . "\n", LOCK_EX);
        @chmod($path, 0600);
        return $token;
    }

    /**
     * Validates canonical base URL according to Section 21 step 2.
     */
    public static function validateBaseUrl(string $url, string $env): string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('Enter a valid canonical base URL (e.g. https://manasfresh.in).');
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Base URL must not contain credentials, query string, or fragment.');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($env === 'production' && $scheme !== 'https') {
            throw new RuntimeException('Production base URL must use https://.');
        }
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Base URL scheme must be http or https.');
        }
        return $url;
    }

    /**
     * Creates the first administrator account.
     *
     * @param array{name: string, email: string, phone: string, password: string} $data
     */
    public static function createAdmin(PDO $pdo, array $data): int
    {
        $name = Validator::cleanSingleLine($data['name'], 150);
        $email = strtolower(trim($data['email']));
        $phone = Phone::normalize($data['phone']);
        $password = $data['password'];

        if ($name === '') {
            throw new RuntimeException('Admin name is required.');
        }
        if (!Validator::isValidEmail($email)) {
            throw new RuntimeException('Enter a valid admin email address.');
        }
        if ($phone === null) {
            throw new RuntimeException('Enter a valid +91 mobile number for the admin.');
        }
        if (!Validator::isValidAdminPassword($password)) {
            throw new RuntimeException('Admin password must be at least 12 characters and include letters and digits.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            "INSERT INTO users (name, email, phone, password, is_admin, status, session_version)
             VALUES (?, ?, ?, ?, 1, 'active', 1)
             ON DUPLICATE KEY UPDATE name = VALUES(name), phone = VALUES(phone), password = VALUES(password), is_admin = 1, status = 'active'"
        );
        $stmt->execute([$name, $email, $phone, $hash]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Applies Step 5 store settings and generates app_secret_key (32 random bytes base64url).
     *
     * @param array<string, mixed> $input
     */
    public static function applyStoreSettings(PDO $pdo, array $input, string $env, string $baseUrl): string
    {
        $otpMode = (string) ($input['otp_mode'] ?? 'disabled');
        if ($otpMode === 'dummy' && $env === 'production') {
            throw new RuntimeException('Dummy OTP mode cannot be used in production.');
        }
        if (!in_array($otpMode, ['disabled', 'dummy', 'sms_webhook', 'firebase'], true)) {
            $otpMode = 'disabled';
        }

        $prefix = strtoupper(trim((string) ($input['invoice_prefix'] ?? 'MF')));
        if (!Validator::isValidInvoicePrefix($prefix)) {
            throw new RuntimeException('Invoice prefix must be 1–3 uppercase letters A–Z.');
        }

        $stateCode = trim((string) ($input['seller_state_code'] ?? '27'));
        if (!IndianStates::isValidCode($stateCode)) {
            throw new RuntimeException('Select a valid seller state.');
        }
        $stateName = IndianStates::name($stateCode) ?? '';

        $gstin = strtoupper(trim((string) ($input['seller_gstin'] ?? '')));
        if ($gstin !== '' && !Validator::isValidGstin($gstin, $stateCode)) {
            throw new RuntimeException('Seller GSTIN is invalid or does not match the selected state code.');
        }

        $secretKey = Crypto::generateSecretKeyBase64Url(32);

        $map = [
            'app_env' => $env,
            'base_url' => $baseUrl,
            'app_secret_key' => $secretKey,
            'timezone' => (string) ($input['timezone'] ?? 'Asia/Kolkata'),
            'site_name' => Validator::cleanSingleLine((string) ($input['site_name'] ?? 'ManasFresh'), 150) ?: 'ManasFresh',
            'seller_legal_name' => Validator::cleanSingleLine((string) ($input['seller_legal_name'] ?? 'ManasFresh'), 190),
            'seller_state_code' => $stateCode,
            'seller_state' => $stateName,
            'seller_gstin' => $gstin,
            'seller_address' => Validator::cleanSingleLine((string) ($input['seller_address'] ?? ''), 500),
            'invoice_prefix' => $prefix,
            'otp_mode' => $otpMode,
            'dummy_otp' => ($otpMode === 'dummy' && Validator::isValidDummyOtp((string) ($input['dummy_otp'] ?? '')))
                ? (string) $input['dummy_otp']
                : '',
            'unmapped_pincode_prepaid' => !empty($input['unmapped_pincode_prepaid']) ? '1' : '0',
            'unmapped_pincode_cod_policy' => in_array((string) ($input['unmapped_pincode_cod_policy'] ?? 'none'), ['none', 'full', 'advance_only'], true)
                ? (string) $input['unmapped_pincode_cod_policy']
                : 'none',
            'wallet_enabled' => !empty($input['wallet_enabled']) ? '1' : '0',
            'upi_enabled' => (!empty($input['upi_enabled']) && Validator::isValidUpiId((string) ($input['upi_id'] ?? ''))) ? '1' : '0',
            'upi_id' => trim((string) ($input['upi_id'] ?? '')),
            'upi_payee_name' => Validator::cleanSingleLine((string) ($input['upi_payee_name'] ?? ''), 150),
            'bank_enabled' => !empty($input['bank_enabled']) ? '1' : '0',
            'bank_name' => Validator::cleanSingleLine((string) ($input['bank_name'] ?? ''), 150),
            'bank_account_name' => Validator::cleanSingleLine((string) ($input['bank_account_name'] ?? ''), 150),
            'bank_account_number' => trim((string) ($input['bank_account_number'] ?? '')),
            'bank_ifsc' => strtoupper(trim((string) ($input['bank_ifsc'] ?? ''))),
            'bank_branch' => Validator::cleanSingleLine((string) ($input['bank_branch'] ?? ''), 150),
            'cod_enabled' => !empty($input['cod_enabled']) ? '1' : '0',
            'partial_advance_enabled' => !empty($input['partial_advance_enabled']) ? '1' : '0',
        ];

        $stmt = $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?');
        foreach ($map as $k => $v) {
            $stmt->execute([$v, $k]);
        }

        return $secretKey;
    }

    /**
     * Atomically writes config.php and install.lock (mode 0600, exclusive creation prevents concurrent double finish).
     *
     * @param array<string, mixed> $config
     */
    public static function finalizeInstallLock(array $config): void
    {
        Config::write($config);
        $lockPath = Config::installLockPath();
        $fh = @fopen($lockPath, 'x');
        if ($fh === false) {
            throw new RuntimeException('Installation has already been finalized by another session.');
        }
        fwrite($fh, 'installed_at=' . Time::nowUtc()->format('Y-m-d\TH:i:s\Z') . "\n");
        fclose($fh);
        @chmod($lockPath, 0600);
    }

    /**
     * Verifies all installation invariants before writing install.lock.
     *
     * @return array{ok: bool, items: list<array{label: string, ok: bool, detail: string}>}
     */
    public static function verifyInstallation(PDO $pdo, string $dbName): array
    {
        $items = [];
        $allOk = true;

        $tables = Migrator::listTables($pdo, $dbName);
        $tOk = count($tables) >= Migrator::EXPECTED_TABLES;
        $items[] = ['label' => 'Database tables', 'ok' => $tOk, 'detail' => count($tables) . ' / ' . Migrator::EXPECTED_TABLES];
        $allOk = $allOk && $tOk;

        $triggers = Migrator::listTriggers($pdo, $dbName);
        $trgOk = count($triggers) >= Migrator::EXPECTED_TRIGGERS;
        $items[] = ['label' => 'Append-only triggers', 'ok' => $trgOk, 'detail' => count($triggers) . ' / ' . Migrator::EXPECTED_TRIGGERS];
        $allOk = $allOk && $trgOk;

        $admins = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE is_admin = 1 AND status = \'active\'')->fetchColumn();
        $aOk = $admins >= 1;
        $items[] = ['label' => 'Active admin account', 'ok' => $aOk, 'detail' => $admins . ' found'];
        $allOk = $allOk && $aOk;

        $secret = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'app_secret_key'")->fetchColumn();
        $sOk = strlen($secret) >= 32;
        $items[] = ['label' => 'App secret key', 'ok' => $sOk, 'detail' => $sOk ? 'Configured' : 'Missing'];
        $allOk = $allOk && $sOk;

        $fallback = (int) $pdo->query("SELECT COUNT(*) FROM shipping_zones WHERE is_fallback = 1 AND status = 'active'")->fetchColumn();
        $fOk = $fallback === 1;
        $items[] = ['label' => 'Active fallback shipping zone', 'ok' => $fOk, 'detail' => $fallback . ' active'];
        $allOk = $allOk && $fOk;

        return ['ok' => $allOk, 'items' => $items];
    }
}
