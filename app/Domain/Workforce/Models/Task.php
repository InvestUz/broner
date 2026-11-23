<?php

namespace App\Domain\Workforce\Models;

use App\Domain\Tenancy\Models\Membership;
use App\Domain\Workforce\TaskStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Task extends Model
{
    protected $guarded = [];

    protected $attributes = ['status' => 'assigned'];

    protected $casts = [
        'status' => TaskStatus::class,
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
        'overdue_notified_at' => 'datetime',
    ];

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'assignee_membership_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(TaskReport::class);
    }

    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->due_at->isPast();
    }
}
