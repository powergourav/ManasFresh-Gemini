<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\IndianStates;
use ManasFresh\Http\Page;

Page::boot(false, true);
Page::render('user/addresses', ['pageTitle' => 'Saved Addresses', 'activeTab' => 'addresses', 'states' => IndianStates::list()]);
