<?php

namespace App\Shared\Exceptions;

use RuntimeException;

/**
 * A business rule was broken (out of stock, seller not approved, ...).
 * Services throw it; the API renders it as {"error": {code, message}}.
 */
class DomainException extends RuntimeException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }
}
