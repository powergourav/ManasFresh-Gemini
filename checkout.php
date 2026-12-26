<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\IndianStates;
use ManasFresh\Http\Page;

Page::boot(false, true);
Page::render('store/checkout', [
    'pageTitle' => 'Checkout',
    'states' => IndianStates::list(),
]);
