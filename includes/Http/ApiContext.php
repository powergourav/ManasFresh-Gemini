<?php

declare(strict_types=1);

namespace ManasFresh\Http;

final class ApiContext
{
    /**
     * @param array<string, mixed>|null $user
     * @param array<string, mixed> $body
     */
    public function __construct(
        public readonly string $method,
        public readonly string $ip,
        public readonly ?array $user,
        public readonly array $body,
        public readonly ?string $idempotencyKey = null,
    ) {
    }

    public function userId(): int
    {
        return (int) ($this->user['id'] ?? 0);
    }

    public function requireUser(): array
    {
        if ($this->user === null) {
            throw new \ManasFresh\Core\ApiException(401, 'UNAUTHENTICATED', 'Please sign in to continue.');
        }
        return $this->user;
    }
}
