<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use ManasFresh\Core\ApiException;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Settings;
use Throwable;

/**
 * Verifies Firebase Phone Auth ID tokens using Google public x509 certs (cached by Cache-Control max-age)
 * and firebase/php-jwt v7. Server never holds a Firebase private key.
 */
final class Firebase
{
    private const CERTS_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';
    private const CLOCK_LEEWAY_SECONDS = 60;
    private const REAUTH_MAX_AGE_SECONDS = 300; // 5 minutes

    /**
     * @return array{phone: string, sub: string, auth_time: int}
     */
    public static function verifyIdToken(string $idToken, bool $requireRecentAuth = false): array
    {
        $projectId = trim(Settings::get('firebase_project_id', ''));
        if ($projectId === '') {
            throw new ApiException(503, 'FIREBASE_NOT_CONFIGURED', 'Firebase project ID is not configured.');
        }

        $certs = self::fetchPublicCerts();
        $keys = [];
        foreach ($certs as $kid => $certPem) {
            if (is_string($kid) && is_string($certPem) && $certPem !== '') {
                $keys[$kid] = new Key($certPem, 'RS256');
            }
        }
        if ($keys === []) {
            throw new ApiException(503, 'FIREBASE_CERTS_UNAVAILABLE', 'Unable to load Firebase verification certificates.');
        }

        JWT::$leeway = self::CLOCK_LEEWAY_SECONDS;
        try {
            $decoded = JWT::decode(trim($idToken), $keys);
        } catch (Throwable) {
            throw new ApiException(401, 'INVALID_FIREBASE_TOKEN', 'Invalid or expired Firebase authentication token.');
        }

        $expectedIss = 'https://securetoken.google.com/' . $projectId;
        if (($decoded->aud ?? '') !== $projectId) {
            throw new ApiException(401, 'INVALID_FIREBASE_TOKEN', 'Token audience mismatch.');
        }
        if (($decoded->iss ?? '') !== $expectedIss) {
            throw new ApiException(401, 'INVALID_FIREBASE_TOKEN', 'Token issuer mismatch.');
        }
        $sub = (string) ($decoded->sub ?? '');
        if ($sub === '') {
            throw new ApiException(401, 'INVALID_FIREBASE_TOKEN', 'Token subject is missing.');
        }
        $rawPhone = (string) ($decoded->phone_number ?? '');
        $phone = Phone::normalize($rawPhone);
        if ($phone === null) {
            throw new ApiException(422, 'INVALID_PHONE', 'Only Indian mobile numbers (+91) are supported.');
        }

        $authTime = (int) ($decoded->auth_time ?? 0);
        if ($requireRecentAuth && ($authTime <= 0 || (time() - $authTime) > self::REAUTH_MAX_AGE_SECONDS)) {
            throw new ApiException(401, 'REAUTH_TOKEN_STALE', 'Please re-verify your mobile number (token must be less than 5 minutes old).');
        }

        return [
            'phone' => $phone,
            'sub' => $sub,
            'auth_time' => $authTime,
        ];
    }

    public static function cacheFile(): string
    {
        $dir = MANASFRESH_ROOT . '/storage/cache/firebase';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir . '/certs.json';
    }

    /**
     * @return array<string, string>
     */
    private static function fetchPublicCerts(): array
    {
        $cacheFile = self::cacheFile();
        if (is_file($cacheFile)) {
            $raw = @file_get_contents($cacheFile);
            $cached = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($cached) && (int) ($cached['expires_at'] ?? 0) > time() && is_array($cached['certs'] ?? null)) {
                return $cached['certs'];
            }
        }

        $responseHeaders = [];
        $ch = curl_init(self::CERTS_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$responseHeaders): int {
                $len = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);
        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body) || $httpCode !== 200) {
            throw new ApiException(503, 'FIREBASE_CERTS_UNAVAILABLE', 'Unable to fetch Firebase public certificates.');
        }

        $certs = json_decode($body, true);
        if (!is_array($certs)) {
            throw new ApiException(503, 'FIREBASE_CERTS_UNAVAILABLE', 'Malformed Firebase public certificates.');
        }

        $maxAge = 3600;
        if (isset($responseHeaders['cache-control']) && preg_match('/max-age=(\d+)/i', $responseHeaders['cache-control'], $m)) {
            $maxAge = max(60, min(86400, (int) $m[1]));
        }

        @file_put_contents($cacheFile, json_encode([
            'expires_at' => time() + $maxAge,
            'certs' => $certs,
        ]), LOCK_EX);

        return $certs;
    }
}
