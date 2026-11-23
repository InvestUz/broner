<?php

namespace App\Domain\Shared;

use RuntimeException;

/**
 * A business-rule violation with a stable machine code. Every interface renders
 * it its own way (HTTP 422 JSON, a Telegram message), from the same source.
 */
class DomainException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
