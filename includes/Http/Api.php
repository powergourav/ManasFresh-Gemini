<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Logger;
use ManasFresh\Core\RateLimiter;
use ManasFresh\Core\Request;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Core\Settings;
use Throwable;

/**
 * Unified runner for every JSON API endpoint.
 * Always emits the envelope: {"success": bool, "message": string, "data": mixed, "error_code": string|null}
 * Never emits HTTP 204.
 */
final class Api
{
    /**
     * @param array{
     *   methods: string[],
     *   auth?: bool,
     *   csrf?: bool,
     *   maintenance_exempt?: bool,
     *   idempotency?: bool,
     *   multipart?: bool,
     *   rate_limit?: array{endpoint: string, max: int, window?: int}|null,
     *   query?: string[]|null,
     *   check_customer_panel?: bool
     * } $options
     * @param callable(ApiContext): array{message?: string, data?: mixed, status?: int, replayed?: bool} $handler
     */
    public static function run(array $options, callable $handler): never
    {
        $isFirebase = false;
        $authDomain = null;
        if (Config::isInstalled()) {
            try {
                $isFirebase = Settings::isFirebaseMode();
                $authDomain = Settings::get('firebase_auth_domain', '') ?: null;
            } catch (Throwable) {
                $isFirebase = false;
            }
        }
        SecurityHeaders::send($authDomain, $isFirebase);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, private');

        try {
            if (!Config::isInstalled()) {
                throw new ApiException(503, 'NOT_INSTALLED', 'ManasFresh is not installed yet.');
            }

            $method = Request::method();
            $allowedMethods = array_map('strtoupper', $options['methods']);
            if (!in_array($method, $allowedMethods, true)) {
                header('Allow: ' . implode(', ', $allowedMethods));
                throw new ApiException(405, 'METHOD_NOT_ALLOWED', 'HTTP method not allowed for this endpoint.');
            }

            $ip = Request::clientIp();

            // Check maintenance mode unless exempt
            $exempt = (bool) ($options['maintenance_exempt'] ?? false);
            if (!$exempt && Settings::isMaintenanceMode()) {
                if (!Auth::hasActiveAdminInParallelSession()) {
                    throw new ApiException(
                        503,
                        'MAINTENANCE_MODE',
                        Settings::get('maintenance_message', 'Store is under maintenance. Please check back soon.')
                    );
                }
            }

            // Optional rate limiting
            if (!empty($options['rate_limit'])) {
                $rl = $options['rate_limit'];
                RateLimiter::hit($rl['endpoint'], $ip, (int) $rl['max'], (int) ($rl['window'] ?? 3600));
            }

            // Strict query parameter allowlist check
            if (array_key_exists('query', $options) && is_array($options['query'])) {
                Request::assertAllowedQueryParams($options['query']);
            }

            // Customer session
            Session::start(Session::CUSTOMER);
            $user = Auth::customer();

            // Auth requirement
            $requireAuth = (bool) ($options['auth'] ?? false);
            if ($requireAuth && $user === null) {
                throw new ApiException(401, 'UNAUTHENTICATED', 'Please sign in to continue.');
            }

            // Check customer_panel_enabled on authenticated mutations if configured
            if (($options['check_customer_panel'] ?? false) && !Settings::getBool('customer_panel_enabled', true)) {
                throw new ApiException(503, 'CUSTOMER_PANEL_DISABLED', 'Customer accounts are temporarily disabled.');
            }

            // CSRF on all mutations by default (POST/PATCH/PUT/DELETE)
            $isMutation = in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true);
            $requireCsrf = $options['csrf'] ?? $isMutation;
            if ($requireCsrf && $isMutation) {
                Csrf::assertValidFromApi();
            }

            // Body parsing
            $body = [];
            $isMultipart = (bool) ($options['multipart'] ?? false);
            if ($isMutation && !$isMultipart) {
                $body = Request::jsonBody();
            } elseif ($isMultipart) {
                $body = $_POST;
            }

            // Idempotency key extraction
            $idempotencyKey = Request::idempotencyKey((bool) ($options['idempotency'] ?? false));

            $ctx = new ApiContext($method, $ip, $user, $body, $idempotencyKey);
            $result = $handler($ctx);

            $status = (int) ($result['status'] ?? 200);
            if ($status === 204) {
                $status = 200; // Never return 204
            }
            if (!empty($result['replayed'])) {
                header('Idempotent-Replayed: true');
            }

            self::respond(
                $status,
                true,
                (string) ($result['message'] ?? 'OK'),
                $result['data'] ?? new \stdClass(),
                null
            );
        } catch (ApiException $e) {
            self::respond(
                $e->statusCode(),
                false,
                $e->getMessage(),
                null,
                $e->errorCode(),
                $e->errors()
            );
        } catch (Throwable $e) {
            Logger::error('API exception: ' . $e->getMessage(), [
                'uri' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
                'type' => get_class($e),
                'file' => basename($e->getFile()),
                'line' => $e->getLine(),
            ]);
            $msg = Config::env() === 'development' ? $e->getMessage() : 'Internal server error.';
            self::respond(500, false, $msg, null, 'INTERNAL_ERROR');
        }
    }

    /**
     * @param array<string, string> $errors
     */
    public static function respond(
        int $status,
        bool $success,
        string $message,
        mixed $data,
        ?string $errorCode,
        array $errors = []
    ): never {
        http_response_code($status);
        $payload = [
            'success' => $success,
            'message' => $message,
            'data' => $data,
            'error_code' => $errorCode,
        ];
        if (!$success && $errors !== []) {
            $payload['errors'] = $errors;
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    public static function paginated(array $items, int $page, int $pageSize, int $total): array
    {
        return [
            'items' => $items,
            'page' => $page,
            'page_size' => $pageSize,
            'total' => $total,
            'total_pages' => $pageSize > 0 ? max(1, (int) ceil($total / $pageSize)) : 1,
        ];
    }
}
