<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;

Page::boot();
Page::render('store/cart', ['pageTitle' => 'Shopping Cart']);
