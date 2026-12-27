<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Fixed list of 36 Indian States and Union Territories with official GST state codes.
 */
final class IndianStates
{
    /** @var array<string, string> */
    private const STATES = [
        '01' => 'Jammu and Kashmir',
        '02' => 'Himachal Pradesh',
        '03' => 'Punjab',
        '04' => 'Chandigarh',
        '05' => 'Uttarakhand',
        '06' => 'Haryana',
        '07' => 'Delhi',
        '08' => 'Rajasthan',
        '09' => 'Uttar Pradesh',
        '10' => 'Bihar',
        '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh',
        '13' => 'Nagaland',
        '14' => 'Manipur',
        '15' => 'Mizoram',
        '16' => 'Tripura',
        '17' => 'Meghalaya',
        '18' => 'Assam',
        '19' => 'West Bengal',
        '20' => 'Jharkhand',
        '21' => 'Odisha',
        '22' => 'Chhattisgarh',
        '23' => 'Madhya Pradesh',
        '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu',
        '27' => 'Maharashtra',
        '29' => 'Karnataka',
        '30' => 'Goa',
        '31' => 'Lakshadweep',
        '32' => 'Kerala',
        '33' => 'Tamil Nadu',
        '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands',
        '36' => 'Telangana',
        '37' => 'Andhra Pradesh',
        '38' => 'Ladakh',
    ];

    /**
     * @return array<string, string>
     */
    public static function map(): array
    {
        return self::STATES;
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    public static function list(): array
    {
        $out = [];
        foreach (self::STATES as $code => $name) {
            $out[] = ['code' => (string) $code, 'name' => $name];
        }
        return $out;
    }

    public static function isValidCode(string $code): bool
    {
        return array_key_exists(trim($code), self::STATES);
    }

    public static function name(string $code): ?string
    {
        return self::STATES[trim($code)] ?? null;
    }

    public static function codeByName(string $name): ?string
    {
        $needle = strtolower(trim($name));
        foreach (self::STATES as $code => $stateName) {
            if (strtolower($stateName) === $needle) {
                return (string) $code;
            }
        }
        return null;
    }
}
