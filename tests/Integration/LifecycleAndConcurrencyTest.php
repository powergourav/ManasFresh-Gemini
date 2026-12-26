<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Integration;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;
use ManasFresh\Install\Migrator;
use ManasFresh\Services\Address;
use ManasFresh\Services\Cart;
use ManasFresh\Services\Cron;
use ManasFresh\Services\DocumentNumber;
use ManasFresh\Services\Order;
use ManasFresh\Services\Otp;
use ManasFresh\Services\Payment;
use ManasFresh\Services\User;
use ManasFresh\Services\Wallet;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Full real MySQL/MariaDB integration tests covering Section 11.10 & Section 23.
 */
final class LifecycleAndConcurrencyTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static string $dbName = '';
    private static string $tmpPrivate = '';

    public static function setUpBeforeClass(): void
    {
        self::$dbName = (string) (getenv('MF_TEST_DB_NAME') ?: '');
        if (self::$dbName === '') {
            return;
        }
        self::$pdo = Database::createConnection(
            (string) (getenv('MF_TEST_DB_HOST') ?: '127.0.0.1'),
            (int) (getenv('MF_TEST_DB_PORT') ?: 3306),
            self::$dbName,
            (string) (getenv('MF_TEST_DB_USER') ?: 'root'),
            (string) (getenv('MF_TEST_DB_PASS') ?: '')
        );
        Database::setConnectionForTests(self::$pdo);

        self::$tmpPrivate = sys_get_temp_dir() . '/mf_int_priv_' . bin2hex(random_bytes(4));
        mkdir(self::$tmpPrivate . '/proofs', 0750, true);
        Config::setPrivateDirForTests(self::$tmpPrivate);
        Config::setForTests([
            'app' => [
                'env' => 'development',
                'base_url' => 'http://127.0.0.1:8080',
                'base_path' => '',
                'timezone' => 'Asia/Kolkata',
                'secret_key' => 'test-secret-key-32-bytes-minimum-1234567890',
                'trusted_proxies' => [],
            ],
        ]);
    }

    protected function setUp(): void
    {
        if (self::$pdo === null) {
            self::markTestSkipped('Set MF_TEST_DB_NAME to run real MySQL/MariaDB integration tests.');
        }
        Migrator::resetDatabase(self::$pdo);
        Migrator::installFreshSchemaAndSeed(self::$pdo, self::$dbName);
        Settings::resetCache();

        $validGstin = '27AAPFU0939F1Z' . Validator::gstinCheckChar('27AAPFU0939F1Z');
        Settings::set('app_env', 'development');
        Settings::set('app_secret_key', 'test-secret-key-32-bytes-minimum-1234567890');
        Settings::set('gst_enabled', '1');
        Settings::set('seller_legal_name', 'ManasFresh Test Org');
        Settings::set('seller_state_code', '27');
        Settings::set('seller_state', 'Maharashtra');
        Settings::set('seller_gstin', $validGstin);
        Settings::set('seller_address', 'Pune, MH');
        Settings::set('invoice_prefix', 'MF');
        Settings::set('wallet_enabled', '1');
        Settings::set('upi_enabled', '1');
        Settings::set('upi_id', 'teststore@upi');
        Settings::set('upi_payee_name', 'ManasFresh Test');
        Settings::set('bank_enabled', '1');
        Settings::set('cod_enabled', '1');
        Settings::set('cod_max_order_amount', '5000');
        Settings::set('partial_advance_enabled', '1');
        Settings::set('partial_advance_type', 'percent');
        Settings::set('partial_advance_value', '20');
        Settings::set('partial_advance_min_amount', '100');
        Settings::set('partial_advance_min_order_value', '500');
        Settings::set('partial_advance_balance_modes', 'both');
        Settings::set('partial_advance_rto_deduction', 'shipping_cost');
        Settings::set('otp_mode', 'dummy');
        Settings::set('dummy_otp', '123456');
        Settings::resetCache();

        // Seed 1 product: ₹1000, GST 5%, 1.2kg, 30x20x15cm (chargeable 2.0kg -> prepaid ₹60, COD ₹120)
        Database::execute(
            "INSERT INTO products (category_id, sku, name, slug, unit_label, price, stock, weight, length, width, height, hsn_code, gst_percent, status, is_featured)
             VALUES (1, 'TEST-001', 'Organic Honey', 'organic-honey', '500 g', 1000.00, 10, 1.200, 30.00, 20.00, 15.00, '0409', 5.00, 'active', 1)"
        );
        // Seed local zone pincodes: full & advance_only & none (with zone) & none (without zone)
        Database::execute("INSERT INTO pincodes (pincode, zone_id, city, state, state_code, cod_policy, status) VALUES ('400001', 1, 'Mumbai', 'Maharashtra', '27', 'full', 'active')");
        Database::execute("INSERT INTO pincodes (pincode, zone_id, city, state, state_code, cod_policy, status) VALUES ('400002', 1, 'Mumbai', 'Maharashtra', '27', 'advance_only', 'active')");
        Database::execute("INSERT INTO pincodes (pincode, zone_id, city, state, state_code, cod_policy, status) VALUES ('400003', NULL, 'Pune', 'Maharashtra', '27', 'none', 'active')");
    }

    public function testWalletAppendOnlyTriggersBlockUpdateAndDelete(): void
    {
        $user = User::findOrCreateByPhone('+919876543210', '127.0.0.1');
        Database::transaction(static fn() => Wallet::applyTransaction((int) $user['id'], 'seed:1', 50000, 'credit', 'Initial credit', 'manual_adjustment'));

        $this->expectException(\PDOException::class);
        Database::execute('UPDATE wallet_transactions SET amount = 999.00');
    }

    public function testWalletAppendOnlyTriggerBlocksDelete(): void
    {
        $user = User::findOrCreateByPhone('+919876543211', '127.0.0.1');
        Database::transaction(static fn() => Wallet::applyTransaction((int) $user['id'], 'seed:2', 50000, 'credit', 'Initial credit', 'manual_adjustment'));

        $this->expectException(\PDOException::class);
        Database::execute('DELETE FROM wallet_transactions');
    }

    public function testPartialAdvanceCodFullLifecycleAndRtoCap(): void
    {
        $user = User::findOrCreateByPhone('+919811111111', '127.0.0.1');
        $uid = (int) $user['id'];
        Database::transaction(static fn() => Wallet::applyTransaction($uid, 'topup:init', 100000, 'credit', 'Test balance', 'wallet_topup'));

        $addr = Address::create($uid, [
            'name' => 'Asha Test', 'phone' => '9811111111',
            'address_line1' => '12 MG Road', 'city' => 'Mumbai',
            'state_code' => '27', 'pincode' => '400001', 'is_default' => true,
        ]);
        $pid = (int) Database::fetchValue("SELECT id FROM products WHERE sku = 'TEST-001'");
        Cart::add($uid, $pid, 1);

        // Place Partial Advance + COD paid with Wallet (exact Section 10 & 11.3 numbers!)
        $placed = Order::placeOrder($uid, [
            'address_id' => $addr['id'],
            'payment_plan' => 'partial_advance',
            'payment_method' => 'wallet',
            'balance_mode' => 'cod',
            'accept_advance_policy' => true,
        ], 'idem-pa-cod-0001');
        $ord = $placed['data'];

        self::assertSame('1120.00', $ord['final_amount']);
        self::assertSame('224.00', $ord['advance_amount']);
        self::assertSame('224.00', $ord['amount_paid']);
        self::assertSame('26.66', $ord['cgst_amount']);
        self::assertSame('26.67', $ord['sgst_amount']);
        self::assertSame('confirmed', $ord['order_status']);
        self::assertSame('partially_paid', $ord['payment_status']);

        // Idempotency replay returns identical order with NO double debit
        $replay = Order::placeOrder($uid, [
            'address_id' => $addr['id'],
            'payment_plan' => 'partial_advance',
            'payment_method' => 'wallet',
            'balance_mode' => 'cod',
            'accept_advance_policy' => true,
        ], 'idem-pa-cod-0001');
        self::assertTrue($replay['replayed']);
        self::assertSame($ord['id'], $replay['data']['id']);
        self::assertSame('776.00', (string) Database::fetchValue('SELECT wallet_balance FROM users WHERE id = ?', [$uid]));

        // Transition processing -> shipped (allocates Tax Invoice)
        $adminId = $this->createAdmin();
        Order::adminTransition($ord['id'], 'processing', 1, $adminId, 'Admin');
        $ship = Order::adminTransition($ord['id'], 'shipped', 2, $adminId, 'Admin', ['courier_name' => 'Delhivery', 'tracking_number' => 'DLV123']);
        self::assertStringStartsWith('MFI/', (string) $ship['invoice_number']);

        // RTO deduction exceeding shipping_cost (₹120) must be rejected
        try {
            Order::adminReturnRto($ord['id'], 3, $adminId, 'Admin', true, 15000, 'Customer refused');
            self::fail('Expected deduction cap exception.');
        } catch (ApiException $e) {
            self::assertSame('DEDUCTION_EXCEEDS_CAP', $e->errorCode());
        }

        // Valid RTO with ₹120 retained -> ₹104 refunded to wallet + Credit Note generated
        $cn = Order::adminReturnRto($ord['id'], 3, $adminId, 'Admin', true, 12000, 'Customer refused');
        self::assertStringStartsWith('MFC/', $cn);
        self::assertSame('880.00', (string) Database::fetchValue('SELECT wallet_balance FROM users WHERE id = ?', [$uid])); // 776 + (224 - 120)
        self::assertSame(10, (int) Database::fetchValue('SELECT stock FROM products WHERE id = ?', [$pid])); // restocked
        self::assertSame([], Wallet::reconciliationMismatches());
    }

    public function testOnlineBalanceBlocksShipUntilPaidAndStaleVerifyReturns409(): void
    {
        $user = User::findOrCreateByPhone('+919822222222', '127.0.0.1');
        $uid = (int) $user['id'];
        Database::transaction(static fn() => Wallet::applyTransaction($uid, 'topup:baltest', 200000, 'credit', 'Init', 'wallet_topup'));
        $addr = Address::create($uid, [
            'name' => 'Ravi', 'phone' => '9822222222',
            'address_line1' => '5 Main St', 'city' => 'Mumbai',
            'state_code' => '27', 'pincode' => '400001',
        ]);
        $pid = (int) Database::fetchValue("SELECT id FROM products WHERE sku = 'TEST-001'");
        Cart::add($uid, $pid, 1);

        $ord = Order::placeOrder($uid, [
            'address_id' => $addr['id'],
            'payment_plan' => 'partial_advance',
            'payment_method' => 'wallet',
            'balance_mode' => 'online',
            'accept_advance_policy' => true,
        ], 'idem-pa-online-01')['data'];

        // Prepaid shipping ₹60 -> final ₹1060, advance 20% = ₹212, balance = ₹848
        self::assertSame('1060.00', $ord['final_amount']);
        self::assertSame('212.00', $ord['advance_amount']);
        $adminId = $this->createAdmin();
        Order::adminTransition($ord['id'], 'processing', 1, $adminId, 'Admin');

        // Shipping before online balance paid must throw 409 BALANCE_UNPAID
        try {
            Order::adminTransition($ord['id'], 'shipped', 2, $adminId, 'Admin', ['courier_name' => 'BlueDart', 'tracking_number' => 'BD999']);
            self::fail('Expected BALANCE_UNPAID.');
        } catch (ApiException $e) {
            self::assertSame(409, $e->statusCode());
            self::assertSame('BALANCE_UNPAID', $e->errorCode());
        }

        // Pay balance via wallet -> now shipping succeeds
        Order::payBalance($uid, $ord['id'], 'wallet');
        $ship = Order::adminTransition($ord['id'], 'shipped', 3, $adminId, 'Admin', ['courier_name' => 'BlueDart', 'tracking_number' => 'BD999']);
        self::assertStringStartsWith('MFI/', (string) $ship['invoice_number']);

        // Stale row_version rejected with 409 STALE_ORDER
        try {
            Order::adminTransition($ord['id'], 'delivered', 3, $adminId, 'Admin');
            self::fail('Expected STALE_ORDER.');
        } catch (ApiException $e) {
            self::assertSame(409, $e->statusCode());
            self::assertSame('STALE_ORDER', $e->errorCode());
        }
        self::assertSame([], Wallet::reconciliationMismatches());
    }

    public function testUnmappedPincodePolicyAndZoneRemovalDoesNotOpenCod(): void
    {
        Settings::set('unmapped_pincode_prepaid', '1');
        Settings::set('unmapped_pincode_cod_policy', 'full');
        Settings::resetCache();

        // Listed pincode 400003 has cod_policy='none' & zone_id=NULL -> COD must STAY 'none' even though unmapped is 'full'!
        $chk = \ManasFresh\Services\Shipping::checkPincodeForStorefront('400003');
        self::assertTrue($chk['serviceable']);
        self::assertSame('none', $chk['cod_policy']);

        // Truly unmapped pincode 999999 with both prepaid=0 and cod=none -> NOT serviceable
        Settings::set('unmapped_pincode_prepaid', '0');
        Settings::set('unmapped_pincode_cod_policy', 'none');
        Settings::resetCache();
        $chk2 = \ManasFresh\Services\Shipping::checkPincodeForStorefront('400999');
        self::assertFalse($chk2['serviceable']);
    }

    public function testAutoExpirySkipsProofUploadedOrder(): void
    {
        $user = User::findOrCreateByPhone('+919833333333', '127.0.0.1');
        $uid = (int) $user['id'];
        $addr = Address::create($uid, [
            'name' => 'Meera', 'phone' => '9833333333',
            'address_line1' => '8 Park Rd', 'city' => 'Mumbai',
            'state_code' => '27', 'pincode' => '400001',
        ]);
        $pid = (int) Database::fetchValue("SELECT id FROM products WHERE sku = 'TEST-001'");
        Cart::add($uid, $pid, 1);
        $ord1 = Order::placeOrder($uid, ['address_id' => $addr['id'], 'payment_plan' => 'full', 'payment_method' => 'upi'], 'idem-exp-1')['data'];

        // Set expired timestamp in past
        Database::execute('UPDATE orders SET payment_expires_at = ? WHERE id = ?', [Time::addHoursSql(-2), $ord1['id']]);
        // Simulate proof uploaded
        Database::execute("UPDATE order_payments SET status = 'proof_uploaded' WHERE order_id = ?", [$ord1['id']]);

        self::assertSame(0, Cron::expireUnpaidOrders());
        self::assertSame('pending', Database::fetchValue('SELECT order_status FROM orders WHERE id = ?', [$ord1['id']]));

        // Reset back to awaiting_payment -> now cron cancels it & restores stock!
        Database::execute("UPDATE order_payments SET status = 'awaiting_payment' WHERE order_id = ?", [$ord1['id']]);
        self::assertSame(1, Cron::expireUnpaidOrders());
        self::assertSame('cancelled', Database::fetchValue('SELECT order_status FROM orders WHERE id = ?', [$ord1['id']]));
        self::assertSame(10, (int) Database::fetchValue('SELECT stock FROM products WHERE id = ?', [$pid]));
    }

    public function testAntiEnumerationPhoneChangeAndAccountDeleteGuards(): void
    {
        $adminId = $this->createAdmin();
        $adminPhone = '+919900000001';

        // Admin phone OTP request returns valid-looking challenge_id with NO DB row
        $beforeCount = (int) Database::fetchValue('SELECT COUNT(*) FROM otp_attempts');
        $res = Otp::requestOtp($adminPhone, 'login', '127.0.0.1');
        self::assertSame(64, strlen($res['challenge_id']));
        self::assertSame($beforeCount, (int) Database::fetchValue('SELECT COUNT(*) FROM otp_attempts'));

        // Customer phone change & reauth preservation on PHONE_IN_USE
        $u1 = User::findOrCreateByPhone('+919844444441', '127.0.0.1');
        User::findOrCreateByPhone('+919844444442', '127.0.0.1');

        $r1 = Otp::requestOtp('+919844444441', 'reauth', '127.0.0.1', $u1);
        $grant = Otp::verifyChallenge($r1['challenge_id'], '+919844444441', '123456', 'reauth', (int) $u1['id'], true);

        $c1 = Otp::requestOtp('+919844444442', 'change_phone', '127.0.0.1', $u1);
        try {
            User::changePhone((int) $u1['id'], (string) $grant['challenge_id'], $c1['challenge_id'], '+919844444442', '123456', null, '127.0.0.1');
            self::fail('Expected PHONE_IN_USE.');
        } catch (ApiException $e) {
            self::assertSame(409, $e->statusCode());
            self::assertSame('PHONE_IN_USE', $e->errorCode());
        }
        // Grant MUST still be unconsumed!
        self::assertNull(Database::fetchValue('SELECT consumed_at FROM otp_attempts WHERE challenge_id = ?', [$grant['challenge_id']]));

        // Now change to a free phone using the SAME reauth grant!
        $c2 = Otp::requestOtp('+919844444499', 'change_phone', '127.0.0.1', $u1);
        $updated = User::changePhone((int) $u1['id'], (string) $grant['challenge_id'], $c2['challenge_id'], '+919844444499', '123456', null, '127.0.0.1');
        self::assertSame('+919844444499', $updated['phone']);

        // Simulate cooldown elapsed before requesting reauth OTP for account deletion
        Database::execute('UPDATE otp_attempts SET created_at = ? WHERE phone = ?', [Time::addSecondsSql(-120), '+919844444499']);
        // Account delete succeeds when no open orders & zero balance
        $rDel = Otp::requestOtp('+919844444499', 'reauth', '127.0.0.1', $updated);
        $delGrant = Otp::verifyChallenge($rDel['challenge_id'], '+919844444499', '123456', 'reauth', (int) $u1['id'], true);
        User::anonymizeAccount((int) $u1['id'], (string) $delGrant['challenge_id']);
        self::assertSame('Deleted user', Database::fetchValue('SELECT name FROM users WHERE id = ?', [(int) $u1['id']]));
        self::assertNull(Database::fetchValue('SELECT phone FROM users WHERE id = ?', [(int) $u1['id']]));
    }

    public function testWalletCancellationAndAdminRejectShareReversalKey(): void
    {
        $u = User::findOrCreateByPhone('+919855555555', '127.0.0.1');
        $uid = (int) $u['id'];
        Database::transaction(static fn() => Wallet::applyTransaction($uid, 'seed:wd', 100000, 'credit', 'Init', 'wallet_topup'));

        $wr = Wallet::createWithdrawalRequest($uid, 40000, 'upi', ['upi_id' => 'asha@upi'], 'idem-wd-0001');
        self::assertSame('600.00', (string) Database::fetchValue('SELECT wallet_balance FROM users WHERE id = ?', [$uid]));

        Wallet::customerCancelRequest($uid, (int) $wr['id']);
        self::assertSame('1000.00', (string) Database::fetchValue('SELECT wallet_balance FROM users WHERE id = ?', [$uid]));
        self::assertNull(Database::fetchValue('SELECT payout_details FROM wallet_requests WHERE id = ?', [(int) $wr['id']]));

        // Admin trying to reject already-cancelled request gets 409
        $adminId = $this->createAdmin();
        try {
            Wallet::adminReject((int) $wr['id'], $adminId, 'Admin', 'Already cancelled');
            self::fail('Expected 409.');
        } catch (ApiException $e) {
            self::assertSame(409, $e->statusCode());
        }
        self::assertSame([], Wallet::reconciliationMismatches());
    }

    public function testInterstateWithoutGstinRejected422(): void
    {
        Settings::set('gst_enabled', '0');
        Settings::set('seller_gstin', '');
        Settings::set('allow_interstate_without_gstin', '0');
        Settings::resetCache();

        $u = User::findOrCreateByPhone('+919866666666', '127.0.0.1');
        $uid = (int) $u['id'];
        $pid = (int) Database::fetchValue("SELECT id FROM products WHERE sku = 'TEST-001'");
        Cart::add($uid, $pid, 1);

        try {
            Order::buildQuote($uid, '110001', '07'); // Delhi buyer, Maharashtra seller
            self::fail('Expected INTERSTATE_NOT_ALLOWED.');
        } catch (ApiException $e) {
            self::assertSame(422, $e->statusCode());
            self::assertSame('INTERSTATE_NOT_ALLOWED', $e->errorCode());
        }
    }

    private function createAdmin(): int
    {
        $existing = Database::fetchValue("SELECT id FROM users WHERE is_admin = 1 LIMIT 1");
        if ($existing !== null) {
            return (int) $existing;
        }
        Database::execute(
            "INSERT INTO users (name, email, phone, password, is_admin, status, session_version)
             VALUES ('Admin', 'admin@test.local', '+919900000001', ?, 1, 'active', 1)",
            [password_hash('StrongPass1234', PASSWORD_DEFAULT)]
        );
        return Database::lastInsertId();
    }
}
