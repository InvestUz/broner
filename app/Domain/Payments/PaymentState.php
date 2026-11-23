<?php

namespace App\Domain\Payments;

/** Internal, provider-independent payment state. The provider's own state is kept verbatim alongside it. */
enum PaymentState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Expired = 'expired';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Disputed = 'disputed';
    case ChargedBack = 'charged_back';

    /**
     * Legal moves. Two properties matter: money that was captured can never go
     * back to an "unpaid" state, and a late success is accepted from failed /
     * canceled / expired because the provider can settle a bill after it lapsed.
     */
    public function canTransitionTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Pending => [self::Processing, self::Succeeded, self::Failed, self::Canceled, self::Expired],
            self::Processing => [self::Succeeded, self::Failed, self::Canceled, self::Expired],
            self::Failed => [self::Processing, self::Succeeded],
            self::Canceled, self::Expired => [self::Succeeded],
            self::Succeeded => [self::PartiallyRefunded, self::Refunded, self::Disputed, self::ChargedBack],
            self::PartiallyRefunded => [self::Refunded, self::Disputed, self::ChargedBack],
            self::Disputed => [self::Succeeded, self::PartiallyRefunded, self::Refunded, self::ChargedBack],
            self::Refunded, self::ChargedBack => [],
        }, true);
    }

    /** True once the provider has confirmed that money moved (even if later refunded). */
    public function hasCaptured(): bool
    {
        return in_array($this, [self::Succeeded, self::PartiallyRefunded, self::Refunded, self::Disputed, self::ChargedBack], true);
    }

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Processing;
    }
}
