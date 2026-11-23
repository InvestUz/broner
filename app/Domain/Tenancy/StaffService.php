<?php

namespace App\Domain\Tenancy;

use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Who works in an organization and as what. The rules that keep a business
 * reachable live here: every employee belongs to a branch of this
 * organization, and there is always at least one active owner.
 */
class StaffService
{
    /**
     * Add someone to the organization. A person who has no account yet gets one
     * with a temporary password, returned once so the owner can pass it on;
     * someone who already has an account keeps their own password.
     *
     * @return array{membership: Membership, temporary_password: string|null}
     */
    public function add(Organization $org, string $name, string $email, Role $role, ?int $branchId, int $commissionBps = 0): array
    {
        $this->assertPlacement($org, $role, $branchId);

        return DB::transaction(function () use ($org, $name, $email, $role, $branchId, $commissionBps) {
            $email = Str::lower($email);
            $user = User::where('email', $email)->first();
            $temporaryPassword = null;

            if (! $user) {
                $temporaryPassword = Str::password(14, symbols: false);
                $user = User::create(['name' => $name, 'email' => $email, 'password' => $temporaryPassword]);
            }
            if (Membership::where('organization_id', $org->id)->where('user_id', $user->id)->exists()) {
                throw new DomainException('staff.already_member', 'This person is already on the staff list. Edit their entry instead.');
            }

            $membership = Membership::create([
                'organization_id' => $org->id,
                'user_id' => $user->id,
                'branch_id' => $branchId,
                'role' => $role,
                'commission_bps' => $commissionBps,
            ]);

            return ['membership' => $membership, 'temporary_password' => $temporaryPassword];
        });
    }

    /** Change someone's role, branch, commission, or whether they still work here. */
    public function update(Membership $membership, Role $role, ?int $branchId, int $commissionBps, bool $isActive): Membership
    {
        $this->assertPlacement($membership->organization, $role, $branchId);

        return DB::transaction(function () use ($membership, $role, $branchId, $commissionBps, $isActive) {
            $wasActiveOwner = $membership->role === Role::Owner && $membership->is_active;
            $staysActiveOwner = $role === Role::Owner && $isActive;

            if ($wasActiveOwner && ! $staysActiveOwner) {
                $otherOwners = Membership::where('organization_id', $membership->organization_id)->whereKeyNot($membership->id)
                    ->where('role', Role::Owner)->where('is_active', true)->lockForUpdate()->count();
                if ($otherOwners === 0) {
                    throw new DomainException('staff.last_owner', 'A business needs at least one active owner. Make someone else an owner first.');
                }
            }

            $membership->update(['role' => $role, 'branch_id' => $branchId, 'commission_bps' => $commissionBps, 'is_active' => $isActive]);

            return $membership;
        });
    }

    /**
     * Give someone a new temporary password because they forgot theirs. Signs
     * them out everywhere. An owner may do this only for people who work for
     * nobody else on the platform: otherwise one business could take over an
     * account another business relies on.
     */
    public function issueNewPassword(Membership $membership, bool $byPlatformOperator = false): string
    {
        $user = $membership->user;
        $worksElsewhere = Membership::where('user_id', $user->id)->where('organization_id', '!=', $membership->organization_id)->where('is_active', true)->exists();
        if ($user->is_platform_admin || (! $byPlatformOperator && $worksElsewhere)) {
            throw new DomainException('staff.password_not_resettable', 'This account is also used outside this business, so its password cannot be reset here. Contact Broner.');
        }

        $password = Str::password(14, symbols: false);
        $user->update(['password' => $password]);
        $user->tokens()->delete();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        return $password;
    }

    private function assertPlacement(Organization $org, Role $role, ?int $branchId): void
    {
        if ($branchId !== null && ! Branch::where('organization_id', $org->id)->whereKey($branchId)->exists()) {
            throw new DomainException('branch.not_found', 'Place not found.', 404);
        }
        if ($role === Role::Employee && $branchId === null) {
            throw new DomainException('staff.branch_required', 'An employee must work at a place, so customers can book them there.');
        }
    }
}
