<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use RuntimeException;

/**
 * Reads and writes private configuration stored as JSON behind a PHP exit header.
 * Always reads via file_get_contents() so OPcache never serves stale configuration.
 */
final class Config
{
    public const PHP_GUARD_HEADER = "<?php /* ManasFresh private configuration (generated). Do not publish. */ exit; ?>\n";

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    private static ?string $resolvedPrivateDir = null;

    public static function privateDir(): string
    {
        if (self::$resolvedPrivateDir !== null) {
            return self::$resolvedPrivateDir;
        }

        // 1. Environment variable override
        $envDir = getenv('MANASFRESH_PRIVATE_DIR');
        if (is_string($envDir) && trim($envDir) !== '') {
            self::$resolvedPrivateDir = rtrim(trim($envDir), '/\\');
            return self::$resolvedPrivateDir;
        }

        // 2. Sibling directory outside web root (../manasfresh-private)
        $outsideDir = dirname(MANASFRESH_ROOT) . '/manasfresh-private';
        if (is_dir($outsideDir) && (is_file($outsideDir . '/config.php') || is_file($outsideDir . '/install.lock') || is_writable($outsideDir))) {
            self::$resolvedPrivateDir = $outsideDir;
            return self::$resolvedPrivateDir;
        }

        // If parent directory allows creating ../manasfresh-private and fallback has no config yet
        $fallbackDir = MANASFRESH_ROOT . '/storage/private';
        if (!is_file($fallbackDir . '/config.php') && !is_file($fallbackDir . '/install.lock')) {
            $parent = dirname(MANASFRESH_ROOT);
            if (is_dir($parent) && is_writable($parent)) {
                self::$resolvedPrivateDir = $outsideDir;
                return self::$resolvedPrivateDir;
            }
        }

        // 3. Fallback inside storage/private (protected by deny-all .htaccess)
        self::$resolvedPrivateDir = $fallbackDir;
        return self::$resolvedPrivateDir;
    }

    public static function setPrivateDirForTests(?string $dir): void
    {
        self::$resolvedPrivateDir = $dir !== null ? rtrim($dir, '/\\') : null;
        self::$cache = null;
    }

    public static function configPath(): string
    {
        return self::privateDir() . '/config.php';
    }

    public static function installLockPath(): string
    {
        return self::privateDir() . '/install.lock';
    }

    public static function setupTokenPath(): string
    {
        return self::privateDir() . '/setup-token.txt';
    }

    public static function isInstalled(): bool
    {
        return is_file(self::installLockPath()) && is_file(self::configPath());
    }

    public static function resetCache(): void
    {
        self::$cache = null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $path = self::configPath();
        if (!is_file($path)) {
            return [];
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read configuration file.');
        }

        $data = self::decodeGuardedJson($raw);
        self::$cache = $data;
        return self::$cache;
    }

    public static function get(string $dotKey, mixed $default = null): mixed
    {
        $segments = explode('.', $dotKey);
        $current = self::all();
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }
        return $current;
    }

    public static function setForTests(array $config): void
    {
        self::$cache = $config;
    }

    public static function env(): string
    {
        $env = (string) self::get('app.env', 'production');
        return in_array($env, ['production', 'staging', 'development'], true) ? $env : 'production';
    }

    public static function isProduction(): bool
    {
        return self::env() === 'production';
    }

    public static function baseUrl(): string
    {
        return rtrim((string) self::get('app.base_url', ''), '/');
    }

    public static function basePath(): string
    {
        $path = (string) self::get('app.base_path', '');
        if ($path === '' || $path === '/') {
            return '';
        }
        return '/' . trim($path, '/');
    }

    public static function secretKey(): string
    {
        return (string) self::get('app.secret_key', '');
    }

    /**
     * @return string[]
     */
    public static function trustedProxies(): array
    {
        $proxies = self::get('app.trusted_proxies', []);
        if (!is_array($proxies)) {
            return [];
        }
        return array_values(array_filter(array_map('strval', $proxies), static fn(string $v): bool => trim($v) !== ''));
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function write(array $config, ?string $targetPath = null): void
    {
        $path = $targetPath ?? self::configPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create private configuration directory.');
        }

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $content = self::PHP_GUARD_HEADER . $json . "\n";

        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write temporary configuration file.');
        }
        @chmod($tmp, 0600);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to commit configuration file.');
        }
        @chmod($path, 0600);

        if ($targetPath === null) {
            self::$cache = $config;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeGuardedJson(string $raw): array
    {
        $trimmed = ltrim($raw);
        if (str_starts_with($trimmed, '<?php')) {
            $closePos = strpos($trimmed, '?>');
            if ($closePos === false) {
                throw new RuntimeException('Malformed config file guard header.');
            }
            $trimmed = ltrim(substr($trimmed, $closePos + 2));
        }

        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Malformed JSON in configuration file.');
        }

        return $decoded;
    }

    public static function proofsDir(): string
    {
        $dir = self::privateDir() . '/proofs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }

    public static function extractBasePathFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || $path === '/') {
            return '';
        }
        return '/' . trim($path, '/');
    }
}
