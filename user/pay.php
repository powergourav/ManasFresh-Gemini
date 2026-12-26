<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Http\Page;

Page::boot(false, true);
Page::render('user/pay', [
    'pageTitle' => 'Pay & Upload Proof',
    'activeTab' => 'orders',
    'orderId' => (int) ($_GET['order_id'] ?? 0),
    'purpose' => (string) ($_GET['purpose'] ?? ''),
]);
