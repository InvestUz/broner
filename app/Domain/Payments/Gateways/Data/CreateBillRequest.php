<?php

namespace App\Domain\Payments\Gateways\Data;

final readonly class CreateBillRequest
{
    public function __construct(
        public int $amountMinor,
        public string $currency,
        public string $title,
        public string $externalReference,
        public string $idempotencyKey,
        public ?string $description = null,
        public ?string $returnUrl = null,
    ) {}
}
