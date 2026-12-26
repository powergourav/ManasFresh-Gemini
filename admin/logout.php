<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Csrf;
use ManasFresh\Http\AdminPage;

AdminPage::boot(false);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo 'Method Not Allowed. Logout requires POST + CSRF.';
    exit;
}
Csrf::assertValidFromForm();
Auth::logoutAdmin();
AdminPage::redirect('login.php');
