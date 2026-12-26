<?php

declare(strict_types=1);

namespace ManasFresh\Core;

final class SecurityHeaders
{
    private static ?string $nonce = null;

    public static function nonce(): string
    {
        if (self::$nonce === null) {
            self::$nonce = base64_encode(random_bytes(16));
        }
        return self::$nonce;
    }

    public static function send(?string $firebaseAuthDomain = null, bool $isFirebaseMode = false): void
    {
        if (headers_sent()) {
            return;
        }

        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

        $scriptSrc = ["'self'", "'nonce-" . self::nonce() . "'"];
        $connectSrc = ["'self'"];
        $frameSrc = ["'self'"];
        $imgSrc = ["'self'", 'data:', 'blob:'];
        $styleSrc = ["'self'", "'unsafe-inline'"]; // Needed for minimal dynamic inline styles / print views
        $fontSrc = ["'self'", 'data:'];

        if ($isFirebaseMode) {
            $scriptSrc[] = 'https://www.gstatic.com';
            $scriptSrc[] = 'https://www.google.com';
            $scriptSrc[] = 'https://apis.google.com';

            $connectSrc[] = 'https://identitytoolkit.googleapis.com';
            $connectSrc[] = 'https://securetoken.googleapis.com';
            $connectSrc[] = 'https://www.googleapis.com';

            $frameSrc[] = 'https://www.google.com';
            if ($firebaseAuthDomain !== null && preg_match('/^[a-zA-Z0-9.-]+$/', $firebaseAuthDomain)) {
                $frameSrc[] = 'https://' . $firebaseAuthDomain;
            }
        }

        $csp = implode('; ', [
            "default-src 'self'",
            'script-src ' . implode(' ', $scriptSrc),
            'style-src ' . implode(' ', $styleSrc),
            'img-src ' . implode(' ', $imgSrc),
            'font-src ' . implode(' ', $fontSrc),
            'connect-src ' . implode(' ', $connectSrc),
            'frame-src ' . implode(' ', $frameSrc),
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
        ]);

        header('Content-Security-Policy: ' . $csp);

        if (Request::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
}
