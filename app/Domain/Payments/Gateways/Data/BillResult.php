<?php

namespace App\Domain\Payments\Gateways\Data;

use Carbon\CarbonImmutable;

final readonly class BillResult
{
    public function __construct(
        public string $providerBillId,
        public ?string $paymentUrl,
        public ?CarbonImmutable $expiresAt,
        public ?string $providerState,
    ) {}
}
