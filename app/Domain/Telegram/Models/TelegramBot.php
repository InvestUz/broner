<?php

namespace App\Domain\Telegram\Models;

use App\Domain\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A bot the platform operates. organization_id null = the shared platform bot
 * (tenants are entered by deep link); set = a bot dedicated to one tenant.
 */
class TelegramBot extends Model
{
    protected $guarded = [];

    protected $hidden = ['token', 'webhook_secret'];

    protected $casts = ['token' => 'encrypted', 'webhook_secret' => 'encrypted', 'is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(fn (self $b) => $b->public_id ??= (string) Str::uuid());
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** The bot that speaks for a tenant: its own if it has one, otherwise the shared bot. */
    public static function forOrganization(int $organizationId): ?self
    {
        return self::where('is_active', true)
            ->where(fn ($q) => $q->where('organization_id', $organizationId)->orWhereNull('organization_id'))
            ->orderByRaw('organization_id is null')
            ->first();
    }
}
