<?php

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Organization extends Model
{
    protected $guarded = [];

    /** Mirrors the column defaults so a freshly created instance is complete without a reload. */
    protected $attributes = ['require_booking_approval' => false, 'timezone' => 'Asia/Tashkent', 'default_locale' => 'uz', 'currency' => 'UZS', 'platform_fee_bps' => 0, 'billing_plan' => 'free', 'billing_price_minor' => 0];

    protected $casts = ['require_booking_approval' => 'boolean', 'platform_fee_bps' => 'integer', 'billing_price_minor' => 'integer', 'paid_until' => 'date'];

    protected static function booted(): void
    {
        static::creating(fn (self $o) => $o->public_id ??= (string) Str::uuid());
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }
}
