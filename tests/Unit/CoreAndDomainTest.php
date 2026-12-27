<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use ManasFresh\Core\Crypto;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Money;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;
use ManasFresh\Install\SqlSplitter;
use ManasFresh\Services\DocumentNumber;
use ManasFresh\Services\Gst;
use ManasFresh\Services\HtmlSanitizer;
use ManasFresh\Services\PartialAdvance;
use ManasFresh\Services\Payment;
use ManasFresh\Services\Shipping;
use ManasFresh\Services\Upi;
use PHPUnit\Framework\TestCase;

final class CoreAndDomainTest extends TestCase
{
    public function testMoneyExactPaise(): void
    {
        self::assertSame(112000, Money::toPaise('1120.00'));
        self::assertSame(112051, Money::toPaise('1120.505')); // half-up
        self::assertSame('1120.00', Money::toDecimal(112000));
        self::assertSame('₹1,12,000.00', Money::formatInr(11200000));
        self::assertSame(22400, Money::ceilToRupee(22301));
        self::assertSame(22400, Money::ceilToRupee(22400));
        self::assertSame(22400, Money::percentCeilRupee(112000, 20));
    }

    public function testGstSection10ExactExample(): void
    {
        // Seller and customer both Maharashtra (27), item ₹1000 GST 5%, COD-type shipping ₹120
        $validGstin = '27AAPFU0939F1Z' . Validator::gstinCheckChar('27AAPFU0939F1Z');
        $res = Gst::calculate(
            [['product_id' => 1, 'quantity' => 1, 'unit_price_paise' => 100000, 'gst_percent' => '5.00', 'hsn_code' => '0910']],
            12000,
            '27',
            '27',
            true,
            $validGstin,
            'principal_rate'
        );

        self::assertSame('tax_invoice', $res['invoice_type']);
        self::assertTrue($res['intra_state']);
        self::assertSame(95238, $res['items'][0]['taxable_paise']);
        self::assertSame(4762, $res['items'][0]['tax_paise']);
        self::assertSame(2381, $res['items'][0]['cgst_paise']);
        self::assertSame(2381, $res['items'][0]['sgst_paise']);

        self::assertSame(11429, $res['shipping_taxable_paise']);
        self::assertSame(571, $res['shipping_tax_paise']);
        self::assertSame(285, $res['shipping_cgst_paise']);
        self::assertSame(286, $res['shipping_sgst_paise']);

        self::assertSame(106667, $res['taxable_amount_paise']);
        self::assertSame(5333, $res['tax_amount_paise']);
        self::assertSame(2666, $res['cgst_amount_paise']);
        self::assertSame(2667, $res['sgst_amount_paise']);
        self::assertSame(112000, $res['final_amount_paise']);
    }

    public function testGstBillOfSupplyAndSalesBill(): void
    {
        $validGstin = '27AAPFU0939F1Z' . Validator::gstinCheckChar('27AAPFU0939F1Z');
        $bos = Gst::calculate(
            [['product_id' => 1, 'quantity' => 1, 'unit_price_paise' => 50000, 'gst_percent' => '0.00']],
            6000,
            '27',
            '27',
            true,
            $validGstin
        );
        self::assertSame('bill_of_supply', $bos['invoice_type']);
        self::assertSame(0, $bos['tax_amount_paise']);

        $salesBill = Gst::calculate(
            [['product_id' => 1, 'quantity' => 1, 'unit_price_paise' => 50000, 'gst_percent' => '18.00']],
            6000,
            '27',
            '27',
            false,
            ''
        );
        self::assertSame('sales_bill', $salesBill['invoice_type']);
        self::assertSame(0, $salesBill['tax_amount_paise']);
    }

    public function testShippingSection9ExactExample(): void
    {
        // 1.2 kg packet, box 30x20x15 cm -> volumetric 1.8 kg -> chargeable 2.0 kg
        $w = Shipping::calculateWeights([
            ['weight_kg' => '1.200', 'length_cm' => '30', 'width_cm' => '20', 'height_cm' => '15', 'quantity' => 1],
        ], 5000, 'next_0_5kg');
        self::assertSame(1200, $w['actual_g']);
        self::assertSame(1800, $w['volumetric_g']);
        self::assertSame(2000, $w['chargeable_g']);

        $slabs = [
            ['id' => 1, 'slab_kg' => '2.00', 'prepaid_rate' => '60.00', 'cod_rate' => '90.00', 'prepaid_extra_per_kg' => '25.00', 'cod_extra_per_kg' => '35.00', 'cod_handling_fee' => '30.00', 'minimum_shipping_charge' => '60.00', 'status' => 'active'],
        ];
        self::assertSame(6000, Shipping::calculateCostFromSlabs($slabs, 2000, 'prepaid')['shipping_cost_paise']);
        self::assertSame(12000, Shipping::calculateCostFromSlabs($slabs, 2000, 'cod')['shipping_cost_paise']);

        // Boundary precision: 0.3 kg and 1.5 kg must NOT jump to an extra slab
        $w03 = Shipping::calculateWeights([['weight_kg' => '0.300', 'length_cm' => '1', 'width_cm' => '1', 'height_cm' => '1', 'quantity' => 1]], 5000, 'next_0_1kg');
        self::assertSame(300, $w03['chargeable_g']);
        $w15 = Shipping::calculateWeights([['weight_kg' => '1.500', 'length_cm' => '1', 'width_cm' => '1', 'height_cm' => '1', 'quantity' => 1]], 5000, 'next_0_5kg');
        self::assertSame(1500, $w15['chargeable_g']);

        self::assertSame('none', Shipping::stricterCodPolicy('none', 'full'));
        self::assertSame('advance_only', Shipping::stricterCodPolicy('advance_only', 'full'));
    }

    public function testPartialAdvanceSection11Examples(): void
    {
        $s1 = PartialAdvance::calculateSplit(112000, 'percent', 20, 10000, 50000);
        self::assertSame(['advance_paise' => 22400, 'balance_paise' => 89600], $s1);

        $s2 = PartialAdvance::calculateSplit(45550, 'percent', 20, 10000, 50000);
        self::assertNull($s2);

        $s3 = PartialAdvance::calculateSplit(28000, 'fixed', 300, 10000, 10000);
        self::assertNull($s3);

        // Paise in balance when percent yields whole-rupee ceil advance
        $s4 = PartialAdvance::calculateSplit(112050, 'percent', 20, 10000, 50000);
        self::assertSame(22500, $s4['advance_paise']);
        self::assertSame(89550, $s4['balance_paise']);

        // RTO deduction cap
        self::assertSame(12000, PartialAdvance::rtoDeductionCapPaise('partial_advance', 'shipping_cost', 22400, 12000));
        self::assertSame(0, PartialAdvance::rtoDeductionCapPaise('full', 'shipping_cost', 112000, 12000));
    }

    public function testDocumentNumberAndFiscalYearBoundary(): void
    {
        // 31 March 2027 23:59:59 IST = 2027-03-31 18:29:59 UTC => FY 2627
        $mar31 = new DateTimeImmutable('2027-03-31 18:29:59', new DateTimeZone('UTC'));
        self::assertSame('2627', Time::fiscalYear($mar31, 'Asia/Kolkata'));

        // 1 April 2027 00:00:00 IST = 2027-03-31 18:30:00 UTC => FY 2728
        $apr01 = new DateTimeImmutable('2027-03-31 18:30:00', new DateTimeZone('UTC'));
        self::assertSame('2728', Time::fiscalYear($apr01, 'Asia/Kolkata'));

        $num = DocumentNumber::format('MF', 'tax_invoice', '2627', 1);
        self::assertSame('MFI/2627/000001', $num);
        self::assertLessThanOrEqual(16, strlen($num));
        $num3 = DocumentNumber::format('MFO', 'credit_note', '2627', 999999);
        self::assertSame('MFOC/2627/999999', $num3);
        self::assertSame(16, strlen($num3));
    }

    public function testPhoneGstinStatesAndValidators(): void
    {
        self::assertCount(35 + 1, IndianStates::list());
        foreach (IndianStates::list() as $st) {
            self::assertIsString($st['code']);
        }
        self::assertSame('10', IndianStates::codeByName('Bihar'));
        self::assertSame('Maharashtra', IndianStates::name('27'));
        self::assertSame('+919876543210', Phone::normalize('0 98765-43210'));
        self::assertSame('+919876543210', Phone::normalize('919876543210'));
        self::assertNull(Phone::normalize('+14155550100'));
        self::assertNull(Phone::normalize('5123456789'));

        $gstin = '27AAPFU0939F1Z' . Validator::gstinCheckChar('27AAPFU0939F1Z');
        self::assertTrue(Validator::isValidGstin($gstin, '27'));
        self::assertFalse(Validator::isValidGstin($gstin, '09'));
        self::assertTrue(Validator::isValidIfsc('HDFC0001234'));
        self::assertTrue(Validator::isValidUpiId('manas.fresh@upi'));
        self::assertTrue(Validator::isValidPincode('400001'));
        self::assertFalse(Validator::isValidPincode('012345'));
    }

    public function testCryptoUpiSanitizerAndSqlSplitter(): void
    {
        $secret = Crypto::generateSecretKeyBase64Url(32);
        $payload = ['upi_id' => 'user@upi', 'note' => 'test'];
        $enc = Crypto::encryptPayoutDetails($payload, $secret);
        self::assertStringStartsWith('enc1:', $enc);
        self::assertSame($payload, Crypto::decryptPayoutDetails($enc, $secret));

        $link = Upi::buildLink('store@upi', 'Manas Fresh', 22400, 'MF260412K7Q2XD');
        self::assertSame('upi://pay?pa=store%40upi&pn=Manas%20Fresh&am=224.00&cu=INR&tn=MF260412K7Q2XD', $link);

        $clean = HtmlSanitizer::sanitize('<p onclick="alert(1)" style="color:red">Hello <script>evil()</script><a href="https://example.com">link</a><img src="https://evil.com/x.png"><img src="/uploads/images/blog/abc.jpg" alt="ok"></p>');
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('script', $clean);
        self::assertStringNotContainsString('evil.com', $clean);
        self::assertStringContainsString('rel="noopener nofollow"', $clean);
        self::assertStringContainsString('/uploads/images/blog/abc.jpg', $clean);

        $stmts = SqlSplitter::split("INSERT INTO t (a) VALUES ('x;y -- not comment');\n# line comment\n/* block; */ CREATE TABLE b (`id;1` INT);");
        self::assertCount(2, $stmts);
    }

    public function testPaymentStatusComputation(): void
    {
        self::assertSame('void', Payment::computeOrderPaymentStatus('cancelled', 1000, 0, 0, []));
        self::assertSame('refunded', Payment::computeOrderPaymentStatus('cancelled', 1000, 500, 500, []));
        self::assertSame('partially_refunded', Payment::computeOrderPaymentStatus('returned', 1000, 500, 380, []));
        self::assertSame('retained', Payment::computeOrderPaymentStatus('returned', 1000, 120, 0, []));
        self::assertSame('paid', Payment::computeOrderPaymentStatus('confirmed', 1000, 1000, 0, []));
        self::assertSame('partially_paid', Payment::computeOrderPaymentStatus('confirmed', 1000, 200, 0, []));
        self::assertSame('proof_uploaded', Payment::computeOrderPaymentStatus('pending', 1000, 0, 0, [['purpose' => 'full', 'status' => 'proof_uploaded']]));
        self::assertSame('failed', Payment::computeOrderPaymentStatus('pending', 1000, 0, 0, [['purpose' => 'advance', 'status' => 'rejected']]));
    }
}
