<?php

namespace App\Domain\Payments\Gateways;

use RuntimeException;

class GatewayException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $providerCode = null,
        /** Safe to repeat the same call (with the same idempotency key). */
        public readonly bool $retryable = false,
        /** The request may or may not have reached the provider (timeout, dropped connection). */
        public readonly bool $outcomeUnknown = false,
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($message);
    }
}
