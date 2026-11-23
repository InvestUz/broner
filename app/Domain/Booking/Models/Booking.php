<?php

namespace App\Domain\Booking\Models;

use App\Domain\Booking\BookingPaymentStatus;
use App\Domain\Booking\BookingStatus;
use App\Domain\Payments\Models\Payment;
use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Booking extends Model
{
    protected $guarded = [];

    protected $attributes = ['payment_status' => 'unpaid', 'paid_minor' => 0, 'refunded_minor' => 0, 'discount_minor' => 0, 'requires_approval' => false];

    protected $casts = [
        'channel' => Channel::class,
        'status' => BookingStatus::class,
        'payment_status' => BookingPaymentStatus::class,
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'completed_at' => 'datetime',
        'requires_approval' => 'boolean',
        'price_minor' => 'integer',
        'discount_minor' => 'integer',
        'total_minor' => 'integer',
        'deposit_minor' => 'integer',
        'paid_minor' => 'integer',
        'refunded_minor' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $b) => $b->reference ??= (string) Str::uuid());
    }

    /** Amount still owed, net of refunds. Never negative. */
    public function outstandingMinor(): int
    {
        return max(0, $this->total_minor - ($this->paid_minor - $this->refunded_minor));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'employee_membership_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
