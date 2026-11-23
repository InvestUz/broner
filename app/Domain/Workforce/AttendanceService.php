<?php

namespace App\Domain\Workforce;

use App\Domain\Notifications\NotificationDispatcher;
use App\Domain\Notifications\NotificationEvent;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Role;
use App\Domain\Workforce\Models\AttendanceRecord;
use App\Domain\Workforce\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Work schedule and attendance. Used by the staff API and the Telegram bot alike. */
class AttendanceService
{
    /** A shift can be checked into from this long before it starts. */
    private const EARLY_CHECK_IN_MINUTES = 120;

    /** A check-in with no shift is closed automatically after this long. */
    private const MAX_UNSCHEDULED_HOURS = 12;

    public function __construct(private readonly NotificationDispatcher $notifications) {}

    public function scheduleShift(Membership $actor, Membership $employee, int $branchId, CarbonImmutable $startsAt, CarbonImmutable $endsAt): Shift
    {
        $sameOrganization = $employee->organization_id === $actor->organization_id
            && $employee->organization->branches()->whereKey($branchId)->exists();
        if (! $sameOrganization || ! $actor->canManageBranch($branchId)) {
            throw new DomainException('workforce.forbidden', 'You cannot schedule shifts for this employee or branch.', 403);
        }
        if ($endsAt <= $startsAt) {
            throw new DomainException('shift.invalid_period', 'A shift must end after it starts.');
        }
        $overlaps = Shift::where('membership_id', $employee->id)->where('starts_at', '<', $endsAt->utc())->where('ends_at', '>', $startsAt->utc())->exists();
        if ($overlaps) {
            throw new DomainException('shift.overlap', 'This employee already has a shift in that period.');
        }

        return Shift::create([
            'organization_id' => $employee->organization_id,
            'branch_id' => $branchId,
            'membership_id' => $employee->id,
            'starts_at' => $startsAt->utc(),
            'ends_at' => $endsAt->utc(),
        ]);
    }

    /** @return Collection<int, Shift> */
    public function upcomingShifts(Membership $employee, int $days = 7): Collection
    {
        return Shift::where('membership_id', $employee->id)
            ->where('ends_at', '>', now())->where('starts_at', '<', now()->addDays($days))
            ->orderBy('starts_at')->get();
    }

    public function checkIn(Membership $employee, Channel $channel): AttendanceRecord
    {
        return DB::transaction(function () use ($employee, $channel) {
            Membership::whereKey($employee->id)->lockForUpdate()->first();
            $this->closeForgotten($employee);
            if ($this->openRecord($employee)) {
                throw new DomainException('attendance.already_checked_in', 'You are already checked in.');
            }

            $now = CarbonImmutable::now();
            $shift = Shift::where('membership_id', $employee->id)
                ->where('starts_at', '<=', $now->addMinutes(self::EARLY_CHECK_IN_MINUTES))->where('ends_at', '>', $now)
                ->whereNotIn('id', AttendanceRecord::where('membership_id', $employee->id)->whereNotNull('shift_id')->select('shift_id'))
                ->orderBy('starts_at')->first();

            return AttendanceRecord::create([
                'organization_id' => $employee->organization_id,
                'branch_id' => $shift?->branch_id ?? $employee->branch_id,
                'membership_id' => $employee->id,
                'shift_id' => $shift?->id,
                'checked_in_at' => $now,
                'late_minutes' => $shift && $now > $shift->starts_at ? (int) $shift->starts_at->diffInMinutes($now) : 0,
                'channel' => $channel->value,
            ]);
        });
    }

    public function checkOut(Membership $employee): AttendanceRecord
    {
        $record = $this->openRecord($employee) ?? throw new DomainException('attendance.not_checked_in', 'You are not checked in.');
        $record->update(['checked_out_at' => now()]);

        return $record;
    }

    /**
     * Today's shifts for the branches the viewer manages, each with its attendance state.
     *
     * @return list<array{employee: string, branch_id: int, starts_at: CarbonImmutable, state: string, late_minutes: int}>
     */
    public function today(Membership $viewer): array
    {
        $org = $viewer->organization;
        $day = CarbonImmutable::now($org->timezone);
        $shifts = Shift::with('membership.user')->where('organization_id', $org->id)
            ->whereBetween('starts_at', [$day->startOfDay()->utc(), $day->endOfDay()->utc()])
            ->when($viewer->role !== Role::Owner && $viewer->branch_id, fn ($q) => $q->where('branch_id', $viewer->branch_id))
            ->orderBy('starts_at')->get();
        $records = AttendanceRecord::whereIn('shift_id', $shifts->modelKeys())->get()->keyBy('shift_id');
        $grace = (int) config('workforce.late_grace_minutes');

        return $shifts->map(function (Shift $shift) use ($records, $grace) {
            $record = $records->get($shift->id);
            $state = match (true) {
                $record && $record->late_minutes > $grace => 'late',
                (bool) $record => 'present',
                $shift->starts_at->copy()->addMinutes($grace)->isPast() => 'absent',
                default => 'expected',
            };

            return [
                'employee' => $shift->membership->user->name,
                'branch_id' => $shift->branch_id,
                'starts_at' => $shift->starts_at->toImmutable(),
                'state' => $state,
                'late_minutes' => $record->late_minutes ?? 0,
            ];
        })->all();
    }

    /** Scheduled: tell managers about employees who have not checked in once the grace period has passed. */
    public function flagLateArrivals(): int
    {
        $grace = (int) config('workforce.late_grace_minutes');
        $flagged = 0;

        Shift::with(['membership.user', 'membership.organization'])
            ->whereNull('late_notified_at')
            ->where('starts_at', '<=', now()->subMinutes($grace))->where('ends_at', '>', now())
            ->whereNotIn('id', AttendanceRecord::whereNotNull('shift_id')->select('shift_id'))
            ->each(function (Shift $shift) use (&$flagged) {
                $org = $shift->membership->organization;
                $data = [
                    'employee' => $shift->membership->user->name,
                    'branch' => $org->branches()->whereKey($shift->branch_id)->value('name') ?? '',
                    'time' => $shift->starts_at->setTimezone($org->timezone)->format('H:i'),
                ];
                foreach (Membership::managersOf($org->id, $shift->branch_id) as $manager) {
                    $this->notifications->notify($org, NotificationEvent::EmployeeLateArrival, $manager->user, $data, "shift:{$shift->id}");
                }
                $shift->update(['late_notified_at' => now()]);
                $flagged++;
            });

        return $flagged;
    }

    /**
     * Check out the people who forgot to. A record tied to a shift is closed at
     * the shift's end once the grace period has passed (at once when the same
     * person is checking in again); a record without a shift after twelve
     * hours. Marked as automatic so it can be told from a real check-out.
     *
     * @return int number of records closed
     */
    public function closeForgotten(?Membership $only = null): int
    {
        $now = CarbonImmutable::now();
        $grace = $only ? 0 : (int) config('workforce.auto_checkout_after_minutes');
        $closed = 0;

        AttendanceRecord::with('shift')->whereNull('checked_out_at')
            ->when($only, fn ($q) => $q->where('membership_id', $only->id))
            ->each(function (AttendanceRecord $record) use ($now, $grace, &$closed) {
                $end = $record->shift?->ends_at ?? $record->checked_in_at->copy()->addHours(self::MAX_UNSCHEDULED_HOURS);
                $end = $end->lt($record->checked_in_at) ? $record->checked_in_at : $end;
                if ($now->gte($end->copy()->addMinutes($grace))) {
                    $record->update(['checked_out_at' => $end, 'auto_checked_out' => true]);
                    $closed++;
                }
            });

        return $closed;
    }

    private function openRecord(Membership $employee): ?AttendanceRecord
    {
        return AttendanceRecord::where('membership_id', $employee->id)->whereNull('checked_out_at')->latest('checked_in_at')->first();
    }
}
