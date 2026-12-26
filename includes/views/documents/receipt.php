<?php
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;

$addr = $rcpt['customer_address'] ?? [];
$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Payment Receipt — <?= $e($rcpt['receipt_number']) ?></title>
    <style>
        body { font-family: system-ui, sans-serif; color: #111; background: #eee; padding: 20px; font-size: 13px; }
        .doc { background: #fff; margin: 0 auto; padding: 28px; max-width: <?= $thermal ? '80mm' : '180mm' ?>; }
        table { width: 100%; border-collapse: collapse; margin: 14px 0; }
        th, td { border: 1px solid #d7d7d7; padding: 8px; text-align: left; }
        .no-print { text-align: center; margin-bottom: 12px; }
        @media print { body { background: #fff; padding: 0; } .no-print { display: none; } }
    </style>
</head>
<body>
<div class="no-print"><button onclick="window.print()">Print Receipt</button></div>
<div class="doc">
    <h1 style="margin:0;color:#1f402c">Payment Receipt</h1>
    <p><strong>Receipt No.:</strong> <?= $e($rcpt['receipt_number']) ?><br>
       <strong>Date:</strong> <?= $e(Time::formatStore($rcpt['receipt_date'], 'd M Y, h:i A')) ?><br>
       <strong>Received By:</strong> <?= $e($rcpt['seller_legal_name']) ?> <?= $rcpt['seller_gstin'] ? '(GSTIN: ' . $e($rcpt['seller_gstin']) . ')' : '' ?></p>
    <table>
        <tbody>
            <tr><th>Received From</th><td><?= $e($addr['name'] ?? 'Customer') ?> <?= !empty($addr['phone']) ? '(' . $e($addr['phone']) . ')' : '' ?></td></tr>
            <tr><th>Purpose</th><td><?= $e($rcpt['purpose']) ?></td></tr>
            <tr><th>Payment Method</th><td><?= $e(strtoupper((string) $rcpt['method'])) ?></td></tr>
            <?php if (!empty($rcpt['bank_reference'])): ?><tr><th>UTR / Reference</th><td><?= $e($rcpt['bank_reference']) ?></td></tr><?php endif; ?>
            <tr><th>Amount Received</th><td><strong style="font-size:16px"><?= $e(Money::formatInr((int) $rcpt['amount_paise'])) ?></strong></td></tr>
        </tbody>
    </table>
    <p style="font-size:11px;color:#555">Receipt voucher acknowledging verified payment received. Computer-generated document.</p>
</div>
</body>
</html>
