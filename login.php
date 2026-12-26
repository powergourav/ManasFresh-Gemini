<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;

Page::boot();

$next = Url::safeNextPath(isset($_GET['next']) ? (string) $_GET['next'] : null, Url::to('user/orders.php'));
if (Auth::customer() !== null) {
    header('Location: ' . $next);
    exit;
}

Page::render('store/login', [
    'pageTitle' => 'Sign In',
    'next' => $next,
]);
