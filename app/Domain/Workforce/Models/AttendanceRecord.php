<?php

namespace App\Domain\Workforce\Models;

use App\Domain\Tenancy\Models\Membership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceRecord extends Model
{
    protected $guarded = [];

    protected $attributes = ['auto_checked_out' => false];

    protected $casts = ['checked_in_at' => 'datetime', 'checked_out_at' => 'datetime', 'late_minutes' => 'integer', 'auto_checked_out' => 'boolean'];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
