<?php

declare(strict_types=1);

namespace ManasFresh\Core;

final class Request
{
    public static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        $remoteIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remoteIp !== '' && self::ipInCidrs($remoteIp, Config::trustedProxies())) {
            $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
            if ($proto === 'https') {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns trusted client IP. Reads X-Forwarded-For right-to-left ONLY if REMOTE_ADDR is in trusted_proxies.
     */
    public static function clientIp(): string
    {
        $remoteIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $trusted = Config::trustedProxies();
        if ($trusted === [] || !self::ipInCidrs($remoteIp, $trusted)) {
            return $remoteIp;
        }

        $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff === '') {
            return $remoteIp;
        }

        $parts = array_reverse(array_map('trim', explode(',', $xff)));
        foreach ($parts as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if (!self::ipInCidrs($ip, $trusted)) {
                return $ip;
            }
        }
        return $remoteIp;
    }

    public static function ipInCidrs(string $ip, array $cidrs): bool
    {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        foreach ($cidrs as $cidr) {
            $cidr = trim($cidr);
            if ($cidr === '') {
                continue;
            }
            if (!str_contains($cidr, '/')) {
                $subnetBin = @inet_pton($cidr);
                if ($subnetBin !== false && $subnetBin === $ipBin) {
                    return true;
                }
                continue;
            }
            [$subnet, $bitsStr] = explode('/', $cidr, 2);
            $subnetBin = @inet_pton($subnet);
            if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin)) {
                continue;
            }
            $bits = (int) $bitsStr;
            $maxBits = strlen($ipBin) * 8;
            if ($bits < 0 || $bits > $maxBits) {
                continue;
            }
            $fullBytes = intdiv($bits, 8);
            $remBits = $bits % 8;
            if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
                continue;
            }
            if ($remBits > 0) {
                $mask = (0xFF << (8 - $remBits)) & 0xFF;
                if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                    continue;
                }
            }
            return true;
        }

        return false;
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$key])) {
            return trim((string) $_SERVER[$key]);
        }
        if (strtolower($name) === 'content-type' && isset($_SERVER['CONTENT_TYPE'])) {
            return trim((string) $_SERVER['CONTENT_TYPE']);
        }
        return null;
    }

    /**
     * Parses JSON request body strictly. Returns empty array on empty body.
     *
     * @return array<string, mixed>
     */
    public static function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new ApiException(400, 'INVALID_JSON', 'Request body must be valid JSON.');
        }
        return $decoded;
    }

    public static function idempotencyKey(bool $required = false): ?string
    {
        $key = self::header('Idempotency-Key');
        if ($key === null || $key === '') {
            if ($required) {
                throw new ApiException(422, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key header is required (8–128 characters).');
            }
            return null;
        }
        if (!Validator::isValidIdempotencyKey($key)) {
            throw new ApiException(422, 'INVALID_IDEMPOTENCY_KEY', 'Idempotency-Key must be 8–128 characters (letters, digits, ., _, -, :).');
        }
        return $key;
    }

    public static function isBot(): bool
    {
        $ua = strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            return true;
        }
        foreach (['bot', 'crawl', 'spider', 'slurp', 'bingpreview', 'facebookexternalhit', 'lighthouse', 'curl/', 'wget/', 'python-requests'] as $needle) {
            if (str_contains($ua, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validates GET query params against allowlist; throws 422 on unknown query param.
     *
     * @param string[] $allowed
     */
    public static function assertAllowedQueryParams(array $allowed): void
    {
        $errors = [];
        foreach (array_keys($_GET) as $key) {
            $k = (string) $key;
            if (!in_array($k, $allowed, true)) {
                $errors[$k] = 'Unknown query parameter.';
            }
        }
        if ($errors !== []) {
            throw new ApiException(422, 'UNKNOWN_QUERY_PARAM', 'One or more query parameters are not supported.', $errors);
        }
    }
}
