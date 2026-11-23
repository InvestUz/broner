<?php

namespace App\Domain\Payments\Gateways\Data;

final readonly class TransactionPage
{
    /** @param list<PaymentSnapshot> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}
}
