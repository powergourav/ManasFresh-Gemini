<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Http\Page;

Page::boot(false, true);
Page::render('user/wallet', ['pageTitle' => 'My Wallet', 'activeTab' => 'wallet']);
