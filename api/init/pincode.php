<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Services\Shipping;

Api::run([
    'methods' => ['GET'],
    'rate_limit' => ['endpoint' => 'pincode_check', 'max' => 120, 'window' => 3600],
    'query' => ['pincode'],
], static function (ApiContext $ctx): array {
    $pincode = trim((string) ($_GET['pincode'] ?? ''));
    return ['data' => Shipping::checkPincodeForStorefront($pincode)];
});
