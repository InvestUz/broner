<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Membership extends Model
{
    protected $guarded = [];

    protected $attributes = ['is_active' => true, 'commission_bps' => 0];

    protected $casts = ['role' => Role::class, 'is_active' => 'boolean'];

    /** Owners manage everything; a manager manages their branch, or every branch if not bound to one. */
    public function canManageBranch(?int $branchId): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return $this->role === Role::Owner
            || ($this->role === Role::Manager && ($this->branch_id === null || $this->branch_id === $branchId));
    }

    /**
     * Active owners and the managers responsible for a branch.
     *
     * @return Collection<int, self>
     */
    public static function managersOf(int $organizationId, ?int $branchId): Collection
    {
        return self::with('user')->where('organization_id', $organizationId)->where('is_active', true)
            ->whereIn('role', [Role::Owner, Role::Manager])
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->get();
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
