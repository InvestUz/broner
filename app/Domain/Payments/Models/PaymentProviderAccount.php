<?php

namespace App\Domain\Payments\Models;

use App\Domain\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A tenant's credentials with one payment provider, optionally scoped to a
 * branch (a branch-level cash desk). Credentials are encrypted at rest and
 * hidden from every serialized form.
 */
class PaymentProviderAccount extends Model
{
    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected $casts = [
        'credentials' => 'encrypted:array',
        'sign_requests' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $a) => $a->public_id ??= (string) Str::uuid());
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function credential(string $key): ?string
    {
        return $this->credentials[$key] ?? null;
    }

    /** Branch-level account if one exists, otherwise the organization-wide one. */
    public static function resolveFor(int $organizationId, int $branchId, ?string $provider = null): ?self
    {
        return self::where('organization_id', $organizationId)
            ->where('is_active', true)
            ->when($provider, fn ($q) => $q->where('provider', $provider))
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->orderByRaw('branch_id is null') // branch-specific first
            ->first();
    }
}
