<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use RuntimeException;

/**
 * Cryptographic helpers: HKDF-SHA256 + AES-256-GCM encryption for payout details,
 * and HMAC-SHA256 fingerprints for OTP hashes & admin login throttle.
 */
final class Crypto
{
    public const ENC_PREFIX = 'enc1:';

    public static function hmac(string $data, string $context = 'default', ?string $secretKey = null): string
    {
        $key = $secretKey ?? Config::secretKey();
        if ($key === '') {
            throw new RuntimeException('app_secret_key is not configured.');
        }
        $derived = hash_hkdf('sha256', $key, 32, $context);
        return hash_hmac('sha256', $data, $derived);
    }

    public static function encryptPayoutDetails(array $details, ?string $secretKey = null): string
    {
        $key = self::derivePayoutKey($secretKey);
        $plaintext = json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Failed to encrypt payout details.');
        }
        return self::ENC_PREFIX . base64_encode($nonce . $ciphertext . $tag);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decryptPayoutDetails(string $encoded, ?string $secretKey = null): array
    {
        if (!str_starts_with($encoded, self::ENC_PREFIX)) {
            throw new RuntimeException('Unsupported payout details ciphertext format.');
        }
        $raw = base64_decode(substr($encoded, strlen(self::ENC_PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Corrupted payout details ciphertext.');
        }
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, -16);
        $ciphertext = substr($raw, 12, -16);
        $key = self::derivePayoutKey($secretKey);

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plaintext === false) {
            throw new RuntimeException('Failed to decrypt payout details (invalid key or tampered data).');
        }

        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Decrypted payout details are invalid JSON.');
        }
        return $decoded;
    }

    public static function generateSecretKeyBase64Url(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function randomHex(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    private static function derivePayoutKey(?string $secretKey = null): string
    {
        $key = $secretKey ?? Config::secretKey();
        if ($key === '') {
            throw new RuntimeException('app_secret_key is not configured.');
        }
        return hash_hkdf('sha256', $key, 32, 'payout-details');
    }
}
