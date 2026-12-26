<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Database;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;

Api::run([
    'methods' => ['GET', 'PATCH'],
    'auth' => true,
    'query' => [],
], static function (ApiContext $ctx): array {
    $user = $ctx->requireUser();

    if ($ctx->method === 'GET') {
        return ['data' => Auth::formatCustomer($user)];
    }

    Validator::assertAllowedFields($ctx->body, ['name', 'email']);
    $errors = [];
    $name = array_key_exists('name', $ctx->body) ? Validator::cleanSingleLine((string) $ctx->body['name'], 150) : (string) ($user['name'] ?? '');
    if ($name === '') {
        $errors['name'] = 'Name cannot be empty.';
    }

    $email = array_key_exists('email', $ctx->body) ? strtolower(trim((string) $ctx->body['email'])) : (string) ($user['email'] ?? '');
    if ($email !== '' && !Validator::isValidEmail($email)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if ($errors !== []) {
        throw new ApiException(422, 'VALIDATION_ERROR', 'Please check your profile details.', $errors);
    }

    if ($email !== '') {
        $dup = Database::fetchOne('SELECT id FROM users WHERE LOWER(email) = ? AND id != ? LIMIT 1', [$email, $ctx->userId()]);
        if ($dup !== null) {
            throw new ApiException(409, 'EMAIL_IN_USE', 'This email address is already registered.');
        }
    }

    Database::execute('UPDATE users SET name = ?, email = ? WHERE id = ?', [$name, $email !== '' ? $email : null, $ctx->userId()]);
    $fresh = Database::fetchOne('SELECT * FROM users WHERE id = ?', [$ctx->userId()]) ?? $user;
    return ['message' => 'Profile updated.', 'data' => Auth::formatCustomer($fresh)];
});
