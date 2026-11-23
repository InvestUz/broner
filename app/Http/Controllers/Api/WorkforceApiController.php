<?php

namespace App\Http\Controllers\Api;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\Models\Booking;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Domain\Workforce\AttendanceService;
use App\Domain\Workforce\KpiService;
use App\Domain\Workforce\Models\AttendanceRecord;
use App\Domain\Workforce\Models\Shift;
use App\Domain\Workforce\Models\Task;
use App\Domain\Workforce\TaskService;
use App\Domain\Workforce\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Employee workspace and manager dashboard operations for the web. Each action
 * resolves the caller's membership and passes it to the same services the
 * Telegram bot uses; who may do what is decided there.
 */
class WorkforceApiController
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly TaskService $tasks,
        private readonly KpiService $kpi,
        private readonly BookingService $bookings,
    ) {}

    public function scheduleShift(Request $request, string $orgSlug): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate([
            'membership_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
        ]);
        $shift = $this->attendance->scheduleShift($actor, $this->colleague($actor, $data['membership_id']), $data['branch_id'], CarbonImmutable::parse($data['starts_at']), CarbonImmutable::parse($data['ends_at']));

        return response()->json(['shift' => $this->presentShift($shift)], 201);
    }

    public function myShifts(Request $request, string $orgSlug): JsonResponse
    {
        $shifts = $this->attendance->upcomingShifts($this->membership($request, $orgSlug));

        return response()->json(['shifts' => $shifts->map(fn (Shift $s) => $this->presentShift($s))]);
    }

    public function checkIn(Request $request, string $orgSlug): JsonResponse
    {
        return response()->json(['attendance' => $this->presentAttendance($this->attendance->checkIn($this->membership($request, $orgSlug), Channel::Web))], 201);
    }

    public function checkOut(Request $request, string $orgSlug): JsonResponse
    {
        return response()->json(['attendance' => $this->presentAttendance($this->attendance->checkOut($this->membership($request, $orgSlug)))]);
    }

    public function attendanceToday(Request $request, string $orgSlug): JsonResponse
    {
        $rows = $this->attendance->today($this->membership($request, $orgSlug, [Role::Owner, Role::Manager]));

        return response()->json(['rows' => array_map(fn (array $row) => ['starts_at' => $row['starts_at']->toIso8601String()] + $row, $rows)]);
    }

    public function tasks(Request $request, string $orgSlug): JsonResponse
    {
        return response()->json(['tasks' => $this->tasks->openFor($this->membership($request, $orgSlug))->map(fn (Task $t) => $this->presentTask($t))]);
    }

    public function assignTask(Request $request, string $orgSlug): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate([
            'assignee_membership_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'due_at' => ['required', 'date', 'after:now'],
        ]);
        $task = $this->tasks->assign($actor, $this->colleague($actor, $data['assignee_membership_id']), $data['title'], CarbonImmutable::parse($data['due_at']), $data['description'] ?? null);

        return response()->json(['task' => $this->presentTask($task)], 201);
    }

    public function setTaskStatus(Request $request, string $orgSlug, int $taskId): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate(['status' => ['required', Rule::in(['in_progress', 'done', 'cancelled'])]]);

        return response()->json(['task' => $this->presentTask($this->tasks->setStatus($actor, $this->task($actor, $taskId), TaskStatus::from($data['status'])))]);
    }

    public function reportOnTask(Request $request, string $orgSlug, int $taskId): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate(['text' => ['required', 'string', 'max:5000']]);
        $report = $this->tasks->report($actor, $this->task($actor, $taskId), Channel::Web, $data['text']);

        return response()->json(['report' => $report->only(['id', 'task_id', 'text', 'created_at'])], 201);
    }

    /** The day's visits in the caller's scope, plus bookings waiting for their decision. */
    public function appointments(Request $request, string $orgSlug): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $timezone = $actor->organization->timezone;
        $day = isset($data['date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], $timezone) : CarbonImmutable::now($timezone);

        return response()->json([
            'date' => $day->format('Y-m-d'),
            'appointments' => $this->bookings->appointmentsFor($actor, $day)->map(fn (Booking $b) => $this->presentAppointment($b)),
            'awaiting_approval' => $this->bookings->awaitingApprovalFor($actor)->map(fn (Booking $b) => $this->presentAppointment($b)),
        ]);
    }

    /** Book for a customer who phoned or walked in. Recorded with the channel "at the desk". */
    public function storeBooking(Request $request, string $orgSlug): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'service_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9]{9,15}$/'],
        ]);
        $customer = Customer::firstOrCreate(['organization_id' => $actor->organization_id, 'phone' => $data['phone']], ['name' => $data['name']]);

        $booking = $this->bookings->createByStaff($actor, $customer, $data['branch_id'], $data['service_id'], $data['employee_id'], CarbonImmutable::parse($data['starts_at']));

        return response()->json(['booking' => $this->presentAppointment($booking->load(['service', 'customer', 'employee.user']))], 201);
    }

    public function cancelBooking(Request $request, string $orgSlug, string $bookingReference): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $booking = $this->bookings->cancelByStaff($this->booking($actor, $bookingReference), $actor);

        return response()->json(['booking' => ['reference' => $booking->reference, 'status' => $booking->status->value]]);
    }

    public function rescheduleBooking(Request $request, string $orgSlug, string $bookingReference): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate(['starts_at' => ['required', 'date']]);
        $booking = $this->bookings->rescheduleByStaff($this->booking($actor, $bookingReference), $actor, CarbonImmutable::parse($data['starts_at']));

        return response()->json(['booking' => $this->presentAppointment($booking->load(['service', 'customer', 'employee.user']))]);
    }

    public function decideBooking(Request $request, string $orgSlug, string $bookingReference): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])]]);
        $booking = $this->bookings->decide($this->booking($actor, $bookingReference), $actor, $data['decision'] === 'approve');

        return response()->json(['booking' => ['reference' => $booking->reference, 'status' => $booking->status->value]]);
    }

    public function completeBooking(Request $request, string $orgSlug, string $bookingReference): JsonResponse
    {
        $actor = $this->membership($request, $orgSlug);
        $booking = $this->bookings->complete($this->booking($actor, $bookingReference), $actor);

        return response()->json(['booking' => ['reference' => $booking->reference, 'status' => $booking->status->value]]);
    }

    public function myKpi(Request $request, string $orgSlug): JsonResponse
    {
        [$from, $to] = $this->period($request);

        return response()->json(['kpi' => $this->kpi->forEmployee($this->membership($request, $orgSlug), $from, $to)]);
    }

    public function teamKpi(Request $request, string $orgSlug): JsonResponse
    {
        [$from, $to] = $this->period($request);

        return response()->json(['team' => $this->kpi->team($this->membership($request, $orgSlug, [Role::Owner, Role::Manager]), $from, $to)]);
    }

    /** @param list<Role>|null $roles */
    private function membership(Request $request, string $orgSlug, ?array $roles = null): Membership
    {
        $org = Organization::where('slug', $orgSlug)->first();
        $membership = $org ? Membership::where('organization_id', $org->id)->where('user_id', $request->user()->id)->where('is_active', true)->first() : null;
        if (! $membership || ($roles !== null && ! in_array($membership->role, $roles, true))) {
            throw new DomainException('auth.forbidden', 'You do not have access to this organization.', 403);
        }

        return $membership;
    }

    private function colleague(Membership $actor, int $membershipId): Membership
    {
        return Membership::where('organization_id', $actor->organization_id)->find($membershipId)
            ?? throw new DomainException('membership.not_found', 'Staff member not found.', 404);
    }

    private function task(Membership $actor, int $taskId): Task
    {
        return Task::where('organization_id', $actor->organization_id)->find($taskId)
            ?? throw new DomainException('task.not_found', 'Task not found.', 404);
    }

    private function booking(Membership $actor, string $reference): Booking
    {
        return Booking::where('organization_id', $actor->organization_id)->where('reference', $reference)->first()
            ?? throw new DomainException('booking.not_found', 'Booking not found.', 404);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function period(Request $request): array
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);

        return [
            isset($data['from']) ? CarbonImmutable::parse($data['from']) : CarbonImmutable::now()->subDays(30),
            isset($data['to']) ? CarbonImmutable::parse($data['to']) : CarbonImmutable::now(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentAppointment(Booking $booking): array
    {
        return [
            'reference' => $booking->reference,
            'status' => $booking->status->value,
            'payment_status' => $booking->payment_status->value,
            'channel' => $booking->channel->value,
            'starts_at' => $booking->starts_at->toIso8601String(),
            'ends_at' => $booking->ends_at->toIso8601String(),
            'branch_id' => $booking->branch_id,
            'service_id' => $booking->service_id,
            'employee_id' => $booking->employee_membership_id,
            'service' => $booking->service->name,
            'employee' => $booking->employee?->user->name,
            'customer' => ['name' => $booking->customer->name, 'phone' => $booking->customer->phone],
            'total_minor' => $booking->total_minor,
            'outstanding_minor' => $booking->outstandingMinor(),
            'currency' => $booking->currency,
        ];
    }

    /** @return array<string, mixed> */
    private function presentShift(Shift $shift): array
    {
        return ['id' => $shift->id, 'membership_id' => $shift->membership_id, 'branch_id' => $shift->branch_id, 'starts_at' => $shift->starts_at->toIso8601String(), 'ends_at' => $shift->ends_at->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function presentAttendance(AttendanceRecord $record): array
    {
        return ['id' => $record->id, 'shift_id' => $record->shift_id, 'checked_in_at' => $record->checked_in_at->toIso8601String(), 'checked_out_at' => $record->checked_out_at?->toIso8601String(), 'late_minutes' => $record->late_minutes];
    }

    /** @return array<string, mixed> */
    private function presentTask(Task $task): array
    {
        return ['id' => $task->id, 'title' => $task->title, 'description' => $task->description, 'status' => $task->status->value, 'assignee_membership_id' => $task->assignee_membership_id, 'branch_id' => $task->branch_id, 'due_at' => $task->due_at->toIso8601String(), 'overdue' => $task->isOverdue()];
    }
}
