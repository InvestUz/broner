<?php

namespace App\Domain\Payments\Gateways\Data;

final readonly class WebhookEvent
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $eventId,
        public ?string $deliveryId,
        public string $type,
        public PaymentSnapshot $snapshot,
        public array $payload,
    ) {}
}
