<?php

namespace App\Domain\Payments\Models;

use App\Domain\Booking\Models\Booking;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentState;
use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Payment extends Model
{
    protected $guarded = [];

    protected $hidden = ['payment_url', 'idempotency_key'];

    /** Mirrors the column defaults so a freshly created instance is complete without a reload. */
    protected $attributes = ['refunded_minor' => 0, 'platform_fee_minor' => 0, 'requires_review' => false, 'bill_attempts' => 0];

    protected $casts = [
        'channel' => Channel::class,
        'state' => PaymentState::class,
        'method' => PaymentMethod::class,
        'purpose' => PaymentPurpose::class,
        'payment_url' => 'encrypted',
        'amount_minor' => 'integer',
        'provider_fee_minor' => 'integer',
        'provider_net_minor' => 'integer',
        'platform_fee_minor' => 'integer',
        'refunded_minor' => 'integer',
        'last_provider_sequence' => 'integer',
        'livemode' => 'boolean',
        'requires_review' => 'boolean',
        'expires_at' => 'datetime',
        'succeeded_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $p) {
            $p->reference ??= (string) Str::uuid();
            $p->idempotency_key ??= 'pay-'.Str::uuid();
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentProviderAccount::class, 'provider_account_id');
    }

    /** What the customer-facing interfaces are allowed to see. */
    public function toPublicArray(): array
    {
        return [
            'reference' => $this->reference,
            'state' => $this->state->value,
            'purpose' => $this->purpose->value,
            'amount_minor' => $this->amount_minor,
            'refunded_minor' => $this->refunded_minor,
            'currency' => $this->currency,
            'payment_url' => $this->state->isOpen() ? $this->payment_url : null,
            'expires_at' => $this->expires_at?->toIso8601String(),
        ];
    }
}
