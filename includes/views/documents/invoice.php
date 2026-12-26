<?php
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;

$o = $doc['order'];
$items = $doc['items'];
$payments = $doc['payments'];
$addr = $doc['address'];
$hsn = $doc['hsn_summary'];
$intra = $doc['is_intra_state'];
$isTaxInv = ($o['invoice_type'] === 'tax_invoice');
$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?= $e($doc['title']) ?> — <?= $e($o['invoice_number'] ?: $o['order_number']) ?></title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; color: #111; margin: 0; padding: 20px; background: #eee; font-size: 13px; }
        .doc { background: #fff; margin: 0 auto; padding: 28px; max-width: <?= $thermal ? '80mm' : '210mm' ?>; box-shadow: 0 4px 20px rgba(0,0,0,.08); }
        h1 { font-size: <?= $thermal ? '16px' : '22px' ?>; margin: 0 0 6px; color: #1f402c; }
        table { width: 100%; border-collapse: collapse; margin: 12px 0; font-size: <?= $thermal ? '11px' : '12px' ?>; }
        th, td { border: 1px solid #d7d7d7; padding: 6px 8px; text-align: left; }
        th { background: #f4f6f4; }
        .text-right { text-align: right; }
        .grid { display: flex; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin: 12px 0; }
        .no-print { text-align: center; margin-bottom: 14px; }
        @media print {
            body { background: #fff; padding: 0; }
            .doc { box-shadow: none; padding: <?= $thermal ? '4mm' : '10mm' ?>; max-width: none; }
            .no-print { display: none; }
            @page { size: <?= $thermal ? '80mm auto' : 'A4' ?>; margin: <?= $thermal ? '2mm' : '10mm' ?>; }
        }
    </style>
</head>
<body>
<div class="no-print">
    <button onclick="window.print()">Print Document</button>
    <a href="?order_id=<?= (int) $o['id'] ?>">A4 Format</a> |
    <a href="?order_id=<?= (int) $o['id'] ?>&format=80mm">80mm Thermal</a>
</div>
<div class="doc">
    <div class="grid" style="border-bottom:2px solid #1f402c;padding-bottom:10px">
        <div>
            <h1><?= $e($o['seller_legal_name'] ?: 'ManasFresh') ?></h1>
            <div><?= $e($o['seller_address']) ?></div>
            <div>State: <?= $e($o['seller_state']) ?> (<?= $e($o['seller_state_code']) ?>)</div>
            <?php if (!empty($o['seller_gstin'])): ?><div><strong>GSTIN:</strong> <?= $e($o['seller_gstin']) ?></div><?php endif; ?>
        </div>
        <div class="text-right">
            <h2 style="margin:0;font-size:18px"><?= $e($doc['title']) ?></h2>
            <?php if (!empty($o['invoice_number'])): ?><div><strong>No.:</strong> <?= $e($o['invoice_number']) ?></div><?php endif; ?>
            <?php if (!empty($o['invoice_date'])): ?><div><strong>Date:</strong> <?= $e(Time::formatStore($o['invoice_date'], 'd M Y')) ?></div><?php endif; ?>
            <div><strong>Order:</strong> <?= $e($o['order_number']) ?></div>
            <div><strong>Place of Supply:</strong> <?= $e($o['place_of_supply']) ?></div>
        </div>
    </div>

    <div class="grid">
        <div>
            <strong>Bill To / Ship To:</strong><br>
            <?php if (!empty($addr['company_name'])): ?><strong><?= $e($addr['company_name']) ?></strong><br><?php endif; ?>
            <?= $e($addr['name'] ?? '') ?> (<?= $e($addr['phone'] ?? '') ?>)<br>
            <?= $e($addr['address_line1'] ?? '') ?> <?= $e($addr['address_line2'] ?? '') ?><br>
            <?= $e($addr['city'] ?? '') ?>, <?= $e($addr['state'] ?? '') ?> - <?= $e($addr['pincode'] ?? '') ?><br>
            <?php if (!empty($o['buyer_gstin'])): ?><strong>Buyer GSTIN:</strong> <?= $e($o['buyer_gstin']) ?><?php endif; ?>
        </div>
        <div class="text-right">
            <strong>Payment Plan:</strong> <?= $e(ucwords(str_replace('_', ' ', (string) $o['payment_plan']))) ?><br>
            <?php if (!empty($o['balance_mode'])): ?><strong>Balance Mode:</strong> <?= $e(strtoupper((string) $o['balance_mode'])) ?><br><?php endif; ?>
            <strong>Status:</strong> <?= $e(strtoupper((string) $o['payment_status'])) ?>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Item</th>
                <th>HSN</th>
                <th class="text-right">Qty</th>
                <th class="text-right">Rate (incl.)</th>
                <?php if ($isTaxInv): ?>
                    <th class="text-right">Taxable</th>
                    <th class="text-right">GST%</th>
                <?php endif; ?>
                <th class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($items as $i => $it): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= $e($it['product_name']) ?> <?= $e($it['product_unit'] ? '(' . $it['product_unit'] . ')' : '') ?></td>
                <td><?= $e($it['product_hsn_code'] ?: '—') ?></td>
                <td class="text-right"><?= (int) $it['quantity'] ?></td>
                <td class="text-right"><?= $e($it['unit_price']) ?></td>
                <?php if ($isTaxInv): ?>
                    <td class="text-right"><?= $e($it['taxable_amount']) ?></td>
                    <td class="text-right"><?= $e($it['gst_percent']) ?>%</td>
                <?php endif; ?>
                <td class="text-right"><?= $e($it['total']) ?></td>
            </tr>
        <?php endforeach; ?>
            <tr>
                <td colspan="<?= $isTaxInv ? 5 : 5 ?>">Shipping Charges (<?= $e(strtoupper((string) $o['shipping_rate_type'])) ?>, <?= $e($o['chargeable_weight_kg']) ?> kg)</td>
                <?php if ($isTaxInv): ?>
                    <td class="text-right"><?= $e($o['shipping_taxable_amount']) ?></td>
                    <td class="text-right"><?= $e($o['shipping_gst_percent']) ?>%</td>
                <?php endif; ?>
                <td class="text-right"><?= $e($o['shipping_cost']) ?></td>
            </tr>
        </tbody>
    </table>

    <table style="width:<?= $thermal ? '100%' : '50%' ?>;margin-left:auto">
        <tr><td>Subtotal</td><td class="text-right">₹<?= $e($o['subtotal']) ?></td></tr>
        <tr><td>Shipping</td><td class="text-right">₹<?= $e($o['shipping_cost']) ?></td></tr>
        <?php if ($isTaxInv): ?>
            <tr><td>Taxable Value</td><td class="text-right">₹<?= $e($o['taxable_amount']) ?></td></tr>
            <?php if ($intra): ?>
                <tr><td>CGST</td><td class="text-right">₹<?= $e($o['cgst_amount']) ?></td></tr>
                <tr><td>SGST</td><td class="text-right">₹<?= $e($o['sgst_amount']) ?></td></tr>
            <?php else: ?>
                <tr><td>IGST</td><td class="text-right">₹<?= $e($o['igst_amount']) ?></td></tr>
            <?php endif; ?>
        <?php endif; ?>
        <tr><th>Grand Total</th><th class="text-right">₹<?= $e($o['final_amount']) ?></th></tr>
    </table>

    <?php if ($isTaxInv && $hsn !== []): ?>
        <strong>HSN-wise Tax Summary</strong>
        <table>
            <thead>
                <tr><th>HSN</th><th>Rate</th><th class="text-right">Taxable</th>
                <?php if ($intra): ?><th class="text-right">CGST</th><th class="text-right">SGST</th><?php else: ?><th class="text-right">IGST</th><?php endif; ?>
                <th class="text-right">Total Tax</th></tr>
            </thead>
            <tbody>
            <?php foreach ($hsn as $row): ?>
                <tr>
                    <td><?= $e($row['hsn_code']) ?></td>
                    <td><?= $e($row['gst_percent']) ?>%</td>
                    <td class="text-right"><?= $e(Money::toDecimal($row['taxable_paise'])) ?></td>
                    <?php if ($intra): ?>
                        <td class="text-right"><?= $e(Money::toDecimal($row['cgst_paise'])) ?></td>
                        <td class="text-right"><?= $e(Money::toDecimal($row['sgst_paise'])) ?></td>
                    <?php else: ?>
                        <td class="text-right"><?= $e(Money::toDecimal($row['igst_paise'])) ?></td>
                    <?php endif; ?>
                    <td class="text-right"><?= $e(Money::toDecimal($row['tax_paise'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <strong>Payment Summary</strong>
    <table>
        <thead><tr><th>Purpose</th><th>Method</th><th>Status</th><th>Receipt</th><th class="text-right">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($payments as $p): ?>
            <tr>
                <td><?= $e(ucfirst((string) $p['purpose'])) ?></td>
                <td><?= $e($p['method'] ?: 'Pending choice') ?></td>
                <td><?= $e($p['status']) ?><?= $p['method'] === 'cod_cash' && $p['status'] !== 'verified' ? ' (Due on delivery)' : '' ?></td>
                <td><?= $e($p['receipt_number'] ?: '—') ?></td>
                <td class="text-right">₹<?= $e($p['amount']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p style="font-size:11px;color:#555;margin-top:16px">Computer-generated document. All prices include applicable GST. No signature required.</p>
</div>
</body>
</html>
