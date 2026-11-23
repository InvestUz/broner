<?php

namespace App\Domain\Workforce;

use App\Domain\Booking\BookingStatus;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Role;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class KpiService
{
    /**
     * One employee's figures for a period. Money is integer minor units; the
     * average rating is returned ×100 (455 = 4.55) so no float is involved.
     *
     * @return array{bookings_completed: int, revenue_minor: int, commission_minor: int, shifts: int, days_present: int, late_arrivals: int, tasks_done: int, tasks_overdue: int, rating_count: int, rating_avg_x100: int|null}
     */
    public function forEmployee(Membership $employee, CarbonInterface $from, CarbonInterface $to): array
    {
        $bookings = DB::table('bookings')->where('employee_membership_id', $employee->id);
        $payments = DB::table('payments')->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->where('bookings.employee_membership_id', $employee->id)->whereBetween('payments.succeeded_at', [$from, $to]);
        $attendance = DB::table('attendance_records')->where('membership_id', $employee->id)->whereBetween('checked_in_at', [$from, $to]);
        $tasks = DB::table('tasks')->where('assignee_membership_id', $employee->id);
        $ratings = DB::table('feedback')->where('employee_membership_id', $employee->id)->whereBetween('created_at', [$from, $to]);
        $ratingCount = (clone $ratings)->count();
        $grace = (int) config('workforce.late_grace_minutes');

        return [
            'bookings_completed' => (clone $bookings)->where('status', BookingStatus::Completed->value)->whereBetween('completed_at', [$from, $to])->count(),
            'revenue_minor' => (int) (clone $payments)->sum('payments.amount_minor') - (int) (clone $payments)->sum('payments.refunded_minor'),
            'commission_minor' => (int) DB::table('commissions')->where('membership_id', $employee->id)->whereBetween('created_at', [$from, $to])->sum('amount_minor'),
            'shifts' => DB::table('shifts')->where('membership_id', $employee->id)->whereBetween('starts_at', [$from, $to])->count(),
            'days_present' => (clone $attendance)->count(),
            'late_arrivals' => (clone $attendance)->where('late_minutes', '>', $grace)->count(),
            'tasks_done' => (clone $tasks)->where('status', TaskStatus::Done->value)->whereBetween('completed_at', [$from, $to])->count(),
            'tasks_overdue' => (clone $tasks)->whereBetween('due_at', [$from, $to])->where('due_at', '<', now())
                ->where(fn ($q) => $q->whereIn('status', [TaskStatus::Assigned->value, TaskStatus::InProgress->value])->orWhereColumn('completed_at', '>', 'due_at'))->count(),
            'rating_count' => $ratingCount,
            'rating_avg_x100' => $ratingCount ? intdiv((int) (clone $ratings)->sum('rating') * 100, $ratingCount) : null,
        ];
    }

    /**
     * Every employee the viewer is responsible for, with their figures.
     *
     * @return list<array<string, mixed>>
     */
    public function team(Membership $viewer, CarbonInterface $from, CarbonInterface $to): array
    {
        return Membership::with('user')->where('organization_id', $viewer->organization_id)
            ->where('role', Role::Employee)->where('is_active', true)
            ->when($viewer->role !== Role::Owner && $viewer->branch_id, fn ($q) => $q->where('branch_id', $viewer->branch_id))
            ->get()
            ->map(fn (Membership $m) => ['membership_id' => $m->id, 'name' => $m->user->name, 'branch_id' => $m->branch_id] + $this->forEmployee($m, $from, $to))
            ->all();
    }
}
