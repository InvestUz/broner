<?php

namespace App\Domain\Telegram\Models;

use App\Domain\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramChat extends Model
{
    protected $guarded = [];

    protected $casts = ['state' => 'array', 'telegram_user_id' => 'integer'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'current_organization_id');
    }

    public function remember(array $values): void
    {
        $this->update(['state' => array_merge($this->state ?? [], $values)]);
    }

    public function recall(string $key): mixed
    {
        return $this->state[$key] ?? null;
    }
}
