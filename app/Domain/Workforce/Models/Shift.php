<?php

namespace App\Domain\Workforce\Models;

use App\Domain\Tenancy\Models\Membership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Shift extends Model
{
    protected $guarded = [];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'late_notified_at' => 'datetime'];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
