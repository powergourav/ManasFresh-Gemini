<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Http;

use PHPUnit\Framework\TestCase;

/**
 * Live HTTP/Apache contract & security tests run when MF_TEST_BASE_URL is reachable.
 */
final class SmokeTest extends TestCase
{
    private static string $baseUrl = '';

    public static function setUpBeforeClass(): void
    {
        self::$baseUrl = rtrim((string) (getenv('MF_TEST_BASE_URL') ?: ''), '/');
    }

    protected function setUp(): void
    {
        if (self::$baseUrl === '') {
            self::markTestSkipped('Set MF_TEST_BASE_URL (e.g. http://127.0.0.1:8080) to run HTTP tests.');
        }
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function request(string $method, string $path, ?string $jsonBody = null): array
    {
        $ch = curl_init(self::$baseUrl . $path);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $len = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);
        if ($jsonBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    public function testProtectedPathsAndInstallerAreBlocked(): void
    {
        foreach (['/includes/bootstrap.php', '/database/schema.sql', '/storage/private/', '/bin/cron.php', '/config/config.example.json', '/vendor/autoload.php', '/composer.json', '/install/'] as $path) {
            $res = $this->request('GET', $path);
            self::assertContains($res['status'], [403, 404], "Expected 403/404 for {$path}, got {$res['status']}");
        }
    }

    public function testSecurityHeadersAndCspNoncePresent(): void
    {
        $res = $this->request('GET', '/');
        self::assertSame(200, $res['status']);
        self::assertSame('nosniff', $res['headers']['x-content-type-options'] ?? '');
        self::assertSame('DENY', $res['headers']['x-frame-options'] ?? '');
        self::assertStringContainsString("default-src 'self'", $res['headers']['content-security-policy'] ?? '');
        self::assertStringContainsString("'nonce-", $res['headers']['content-security-policy'] ?? '');
        self::assertStringContainsString('favicon.svg', $res['body']);
    }

    public function testPublicSettingsExposeNoSecrets(): void
    {
        $res = $this->request('GET', '/api/init/settings.php');
        self::assertSame(200, $res['status']);
        $json = json_decode($res['body'], true);
        self::assertTrue($json['success'] ?? false);
        $data = $json['data'] ?? [];
        foreach (['app_secret_key', 'dummy_otp', 'sms_webhook_token', 'smtp_password', 'upi_id', 'bank_account_number', 'unmapped_pincode_prepaid', 'unmapped_pincode_cod_policy'] as $secret) {
            self::assertArrayNotHasKey($secret, $data);
        }
        self::assertCount(36, $data['states'] ?? []);
    }

    public function testApiContractUnknownQueryParamAndCsrf(): void
    {
        $badQuery = $this->request('GET', '/api/catalog/products.php?unknown_xyz=1');
        self::assertSame(422, $badQuery['status']);
        self::assertSame('UNKNOWN_QUERY_PARAM', json_decode($badQuery['body'], true)['error_code'] ?? '');

        $noCsrf = $this->request('POST', '/api/auth/request-otp.php', '{"phone":"9876543210","purpose":"login"}');
        self::assertSame(403, $noCsrf['status']);
        self::assertSame('CSRF_INVALID', json_decode($noCsrf['body'], true)['error_code'] ?? '');
    }

    public function testAdminLogoutEnforcesPostAndCsrf(): void
    {
        self::assertSame(405, $this->request('GET', '/admin/logout.php')['status']);
        self::assertSame(403, $this->request('POST', '/admin/logout.php')['status']);
    }
}
