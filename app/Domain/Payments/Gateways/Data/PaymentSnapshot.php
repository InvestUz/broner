<?php

namespace App\Domain\Payments\Gateways\Data;

use App\Domain\Payments\PaymentState;
use Carbon\CarbonImmutable;

/**
 * What a provider says about one payment at one moment, already normalized.
 * Null means "the provider did not say", never zero.
 */
final readonly class PaymentSnapshot
{
    public function __construct(
        public ?PaymentState $state,
        public ?string $providerState,
        public ?string $providerBillId = null,
        public ?string $providerPaymentId = null,
        public ?string $externalReference = null,
        public ?int $amountMinor = null,
        public ?int $feeMinor = null,
        public ?int $netMinor = null,
        public ?int $refundedMinor = null,
        public ?bool $livemode = null,
        public ?int $sequence = null,
        public ?CarbonImmutable $succeededAt = null,
        public ?string $failureReason = null,
        /** The provider itself does not know the outcome yet: neither release nor fulfil. */
        public bool $outcomeUnknown = false,
    ) {}
}
