<?php

namespace App\Domain\Telegram\Models;

use App\Domain\Tenancy\Models\Membership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramStaffLink extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['linked_at' => 'datetime', 'revoked_at' => 'datetime', 'telegram_user_id' => 'integer'];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
