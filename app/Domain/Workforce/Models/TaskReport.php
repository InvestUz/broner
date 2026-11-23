<?php

namespace App\Domain\Workforce\Models;

use App\Domain\Tenancy\Models\Membership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskReport extends Model
{
    protected $guarded = [];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
