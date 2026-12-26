<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use RuntimeException;

final class ApiException extends RuntimeException
{
    /** @var array<string, string> */
    private array $errors;

    private int $statusCode;

    private string $errorCode;

    /**
     * @param array<string, string> $errors
     */
    public function __construct(int $statusCode, string $errorCode, string $message, array $errors = [])
    {
        parent::__construct($message, $statusCode);
        $this->statusCode = $statusCode;
        $this->errorCode = $errorCode;
        $this->errors = $errors;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
