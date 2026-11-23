<?php

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** One online attempt by a business to pay its subscription. */
class SubscriptionInvoice extends Model
{
    protected $guarded = [];

    protected $hidden = ['payment_url'];

    protected $attributes = ['state' => 'pending'];

    protected $casts = [
        'amount_minor' => 'integer',
        'months' => 'integer',
        'payment_url' => 'encrypted',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $invoice) => $invoice->reference ??= (string) Str::uuid());
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
