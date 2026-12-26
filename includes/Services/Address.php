<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Validator;

final class Address
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function listForUser(int $userId): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM addresses WHERE user_id = ? ORDER BY is_default DESC, id DESC',
            [$userId]
        );
        return array_map([self::class, 'format'], $rows);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function create(int $userId, array $input): array
    {
        $data = self::validate($input, false);

        $id = Database::transaction(static function () use ($userId, $data): int {
            $existingCount = (int) Database::fetchValue('SELECT COUNT(*) FROM addresses WHERE user_id = ?', [$userId]);
            $isDefault = $data['is_default'] || $existingCount === 0;
            if ($isDefault) {
                Database::execute('UPDATE addresses SET is_default = 0 WHERE user_id = ?', [$userId]);
            }

            Database::execute(
                'INSERT INTO addresses
                 (user_id, name, phone, address_line1, address_line2, landmark, city, state, state_code,
                  pincode, country, address_type, company_name, gstin, is_default)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'India\', ?, ?, ?, ?)',
                [
                    $userId,
                    $data['name'],
                    $data['phone'],
                    $data['address_line1'],
                    $data['address_line2'],
                    $data['landmark'],
                    $data['city'],
                    $data['state'],
                    $data['state_code'],
                    $data['pincode'],
                    $data['address_type'],
                    $data['company_name'],
                    $data['gstin'],
                    $isDefault ? 1 : 0,
                ]
            );
            return Database::lastInsertId();
        });

        $row = Database::fetchOne('SELECT * FROM addresses WHERE id = ? AND user_id = ?', [$id, $userId]);
        return self::format($row ?? []);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function update(int $userId, int $addressId, array $input): array
    {
        $existing = Database::fetchOne('SELECT * FROM addresses WHERE id = ? AND user_id = ?', [$addressId, $userId]);
        if ($existing === null) {
            throw new ApiException(404, 'ADDRESS_NOT_FOUND', 'Address not found.');
        }

        $merged = array_merge($existing, $input);
        $data = self::validate($merged, false);

        Database::transaction(static function () use ($userId, $addressId, $data): void {
            if ($data['is_default']) {
                Database::execute('UPDATE addresses SET is_default = 0 WHERE user_id = ?', [$userId]);
            }
            Database::execute(
                'UPDATE addresses
                 SET name = ?, phone = ?, address_line1 = ?, address_line2 = ?, landmark = ?,
                     city = ?, state = ?, state_code = ?, pincode = ?, address_type = ?,
                     company_name = ?, gstin = ?, is_default = ?
                 WHERE id = ? AND user_id = ?',
                [
                    $data['name'],
                    $data['phone'],
                    $data['address_line1'],
                    $data['address_line2'],
                    $data['landmark'],
                    $data['city'],
                    $data['state'],
                    $data['state_code'],
                    $data['pincode'],
                    $data['address_type'],
                    $data['company_name'],
                    $data['gstin'],
                    $data['is_default'] ? 1 : 0,
                    $addressId,
                    $userId,
                ]
            );
        });

        $row = Database::fetchOne('SELECT * FROM addresses WHERE id = ? AND user_id = ?', [$addressId, $userId]);
        return self::format($row ?? []);
    }

    public static function delete(int $userId, int $addressId): void
    {
        Database::transaction(static function () use ($userId, $addressId): void {
            $existing = Database::fetchOne('SELECT id, is_default FROM addresses WHERE id = ? AND user_id = ?', [$addressId, $userId]);
            if ($existing === null) {
                throw new ApiException(404, 'ADDRESS_NOT_FOUND', 'Address not found.');
            }
            Database::execute('DELETE FROM addresses WHERE id = ? AND user_id = ?', [$addressId, $userId]);
            if ((int) $existing['is_default'] === 1) {
                $next = Database::fetchOne('SELECT id FROM addresses WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId]);
                if ($next !== null) {
                    Database::execute('UPDATE addresses SET is_default = 1 WHERE id = ?', [(int) $next['id']]);
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function validate(array $input, bool $allowUnknown): array
    {
        $errors = [];
        $name = Validator::cleanSingleLine((string) ($input['name'] ?? ''), 150);
        if ($name === '') {
            $errors['name'] = 'Recipient name is required.';
        }

        $phone = Phone::normalize((string) ($input['phone'] ?? ''));
        if ($phone === null) {
            $errors['phone'] = 'Enter a valid 10-digit Indian mobile number.';
        }

        $line1 = Validator::cleanSingleLine((string) ($input['address_line1'] ?? ''), 255);
        if ($line1 === '') {
            $errors['address_line1'] = 'Address line 1 is required.';
        }

        $line2 = Validator::cleanSingleLine((string) ($input['address_line2'] ?? ''), 255);
        $landmark = Validator::cleanSingleLine((string) ($input['landmark'] ?? ''), 150);

        $city = Validator::cleanSingleLine((string) ($input['city'] ?? ''), 120);
        if ($city === '') {
            $errors['city'] = 'City is required.';
        }

        $stateCode = trim((string) ($input['state_code'] ?? ''));
        $stateName = IndianStates::name($stateCode);
        if ($stateName === null) {
            $errors['state_code'] = 'Please select a valid Indian state.';
        }

        $pincode = trim((string) ($input['pincode'] ?? ''));
        if (!Validator::isValidPincode($pincode)) {
            $errors['pincode'] = 'Enter a valid 6-digit Indian pincode.';
        }

        $type = (string) ($input['address_type'] ?? 'home');
        if (!in_array($type, ['home', 'office', 'other'], true)) {
            $errors['address_type'] = 'Address type must be home, office, or other.';
        }

        $companyName = Validator::cleanSingleLine((string) ($input['company_name'] ?? ''), 190);
        $gstin = strtoupper(trim((string) ($input['gstin'] ?? '')));
        if ($gstin !== '' && $stateName !== null && !Validator::isValidGstin($gstin, $stateCode)) {
            $errors['gstin'] = 'Invalid GSTIN or GSTIN state code does not match selected state.';
        }

        if ($errors !== []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Please check address fields.', $errors);
        }

        return [
            'name' => $name,
            'phone' => $phone,
            'address_line1' => $line1,
            'address_line2' => $line2 !== '' ? $line2 : null,
            'landmark' => $landmark !== '' ? $landmark : null,
            'city' => $city,
            'state' => $stateName,
            'state_code' => $stateCode,
            'pincode' => $pincode,
            'address_type' => $type,
            'company_name' => $companyName !== '' ? $companyName : null,
            'gstin' => $gstin !== '' ? $gstin : null,
            'is_default' => !empty($input['is_default']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'phone' => (string) $row['phone'],
            'address_line1' => (string) $row['address_line1'],
            'address_line2' => $row['address_line2'] ?? null,
            'landmark' => $row['landmark'] ?? null,
            'city' => (string) $row['city'],
            'state' => (string) $row['state'],
            'state_code' => (string) $row['state_code'],
            'pincode' => (string) $row['pincode'],
            'country' => (string) ($row['country'] ?? 'India'),
            'address_type' => (string) ($row['address_type'] ?? 'home'),
            'company_name' => $row['company_name'] ?? null,
            'gstin' => $row['gstin'] ?? null,
            'is_default' => (bool) ($row['is_default'] ?? false),
        ];
    }
}
