<?php
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;

$o = $doc['order'];
$addr = $doc['address'];
$finalPaise = Money::toPaise((string) $o['final_amount']);
$rtoPaise = Money::toPaise((string) $o['rto_deduction_amount']);
$refundPaise = Money::toPaise((string) $o['amount_refunded']);
$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Credit Note — <?= $e($o['credit_note_number']) ?></title>
    <style>
        body { font-family: system-ui, sans-serif; color: #111; background: #eee; padding: 20px; font-size: 13px; }
        .doc { background: #fff; margin: 0 auto; padding: 28px; max-width: <?= $thermal ? '80mm' : '210mm' ?>; }
        table { width: 100%; border-collapse: collapse; margin: 14px 0; }
        th, td { border: 1px solid #d7d7d7; padding: 8px; text-align: left; }
        .text-right { text-align: right; }
        .no-print { text-align: center; margin-bottom: 12px; }
        @media print { body { background: #fff; padding: 0; } .no-print { display: none; } }
    </style>
</head>
<body>
<div class="no-print"><button onclick="window.print()">Print Credit Note</button></div>
<div class="doc">
    <h1 style="margin:0;color:#1f402c">Credit Note</h1>
    <p><strong>Credit Note No.:</strong> <?= $e($o['credit_note_number']) ?><br>
       <strong>Date:</strong> <?= $e(Time::formatStore($o['credit_note_date'], 'd M Y')) ?><br>
       <strong>Against Invoice:</strong> <?= $e($o['invoice_number']) ?> (Order <?= $e($o['order_number']) ?>)</p>
    <p><strong>Seller:</strong> <?= $e($o['seller_legal_name']) ?> <?= $o['seller_gstin'] ? '(GSTIN: ' . $e($o['seller_gstin']) . ')' : '' ?><br>
       <strong>Buyer:</strong> <?= $e($addr['name'] ?? '') ?> <?= $o['buyer_gstin'] ? '(GSTIN: ' . $e($o['buyer_gstin']) . ')' : '' ?></p>
    <table>
        <thead><tr><th>Description</th><th class="text-right">Amount</th></tr></thead>
        <tbody>
            <tr><td>Full Invoice Value Reversed (RTO Return)</td><td class="text-right"><?= $e(Money::formatInr($finalPaise)) ?></td></tr>
            <?php if ($rtoPaise > 0): ?>
                <tr><td>RTO charge retained</td><td class="text-right">-<?= $e(Money::formatInr($rtoPaise)) ?></td></tr>
            <?php endif; ?>
            <tr><th>Net Refund Credited to Wallet</th><th class="text-right"><?= $e(Money::formatInr($refundPaise)) ?></th></tr>
        </tbody>
    </table>
    <p style="font-size:11px;color:#555">Computer-generated Credit Note.</p>
</div>
</body>
</html>
