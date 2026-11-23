<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Booking\Models\Service;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentService;
use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Role;
use App\Domain\Workforce\AttendanceService;
use App\Domain\Workforce\Models\Task;
use App\Domain\Workforce\TaskService;
use App\Domain\Workforce\TaskStatus;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

class WorkforceTest extends IntegrationTestCase
{
    private const API = '/api/v1/organizations/alpha';

    // The test clock is 2026-11-20 05:00 UTC; this shift started an hour earlier.
    private const SHIFT = ['starts_at' => '2026-11-20T04:00:00Z', 'ends_at' => '2026-11-20T13:00:00Z'];

    public function test_shift_scheduling_and_attendance_through_the_api(): void
    {
        $t = $this->tenant('alpha');
        $shift = ['membership_id' => $t->employee->id, 'branch_id' => $t->branch->id] + self::SHIFT;

        Sanctum::actingAs($t->employee->user);
        $this->postJson(self::API.'/shifts', $shift)->assertForbidden(); // employees do not schedule shifts

        Sanctum::actingAs($t->manager->user);
        $this->postJson(self::API.'/shifts', $shift)->assertCreated();
        $this->postJson(self::API.'/shifts', $shift)->assertStatus(422)->assertJsonPath('error.code', 'shift.overlap');

        Sanctum::actingAs($t->employee->user);
        $this->getJson(self::API.'/me/shifts')->assertOk()->assertJsonCount(1, 'shifts');
        $this->postJson(self::API.'/attendance/check-in')->assertCreated()
            ->assertJsonPath('attendance.late_minutes', 60)
            ->assertJsonPath('attendance.shift_id', $this->getJson(self::API.'/me/shifts')->json('shifts.0.id'));
        $this->postJson(self::API.'/attendance/check-in')->assertStatus(422)->assertJsonPath('error.code', 'attendance.already_checked_in');
        $this->postJson(self::API.'/attendance/check-out')->assertOk();
        $this->postJson(self::API.'/attendance/check-out')->assertStatus(422)->assertJsonPath('error.code', 'attendance.not_checked_in');

        Sanctum::actingAs($t->manager->user);
        $this->getJson(self::API.'/attendance/today')->assertOk()->assertJsonPath('rows.0.state', 'late')->assertJsonPath('rows.0.late_minutes', 60);
    }

    public function test_a_manager_cannot_schedule_outside_their_branch_or_organization(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $north = Branch::create(['organization_id' => $alpha->org->id, 'name' => 'North']);
        $northEmployee = $this->staff($alpha->org, Role::Employee, $north);

        Sanctum::actingAs($alpha->manager->user); // bound to the central branch
        $this->postJson(self::API.'/shifts', ['membership_id' => $northEmployee->id, 'branch_id' => $north->id] + self::SHIFT)->assertForbidden();
        $this->postJson(self::API.'/shifts', ['membership_id' => $beta->employee->id, 'branch_id' => $alpha->branch->id] + self::SHIFT)->assertNotFound();

        Sanctum::actingAs($beta->owner->user);
        $this->postJson(self::API.'/shifts', ['membership_id' => $alpha->employee->id, 'branch_id' => $alpha->branch->id] + self::SHIFT)->assertForbidden();

        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_managers_are_alerted_once_when_an_employee_has_not_checked_in(): void
    {
        $t = $this->tenant('alpha');
        $punctual = $this->staff($t->org, Role::Employee, $t->branch);
        $attendance = app(AttendanceService::class);
        foreach ([$t->employee, $punctual] as $employee) {
            $attendance->scheduleShift($t->manager, $employee, $t->branch->id, CarbonImmutable::parse(self::SHIFT['starts_at']), CarbonImmutable::parse(self::SHIFT['ends_at']));
        }
        $attendance->checkIn($punctual, Channel::Web);

        $this->assertSame(1, $attendance->flagLateArrivals());
        $this->assertSame(0, $attendance->flagLateArrivals());

        $alerts = NotificationDelivery::where('event', 'employee_late_arrival')->where('channel', 'web')->get();
        $this->assertEqualsCanonicalizing([$t->owner->user_id, $t->manager->user_id], $alerts->pluck('recipient_id')->all());
        $this->assertStringContainsString($t->employee->user->name, $alerts->first()->body);
    }

    public function test_task_lifecycle_and_who_may_do_what(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $colleague = $this->staff($alpha->org, Role::Employee, $alpha->branch);
        $northManager = $this->staff($alpha->org, Role::Manager, Branch::create(['organization_id' => $alpha->org->id, 'name' => 'North']));
        $payload = ['assignee_membership_id' => $alpha->employee->id, 'title' => 'Restock towels', 'due_at' => '2026-11-20T12:00:00Z'];

        Sanctum::actingAs($alpha->employee->user);
        $this->postJson(self::API.'/tasks', $payload)->assertForbidden();
        Sanctum::actingAs($northManager->user);
        $this->postJson(self::API.'/tasks', $payload)->assertForbidden(); // not their branch

        Sanctum::actingAs($alpha->manager->user);
        $taskId = $this->postJson(self::API.'/tasks', $payload)->assertCreated()->assertJsonPath('task.status', 'assigned')->json('task.id');
        $this->assertSame(1, NotificationDelivery::where('event', 'task_assigned')->where('recipient_id', $alpha->employee->user_id)->where('channel', 'web')->count());
        $this->postJson(self::API."/tasks/$taskId/status", ['status' => 'done'])->assertForbidden(); // only the assignee completes it

        Sanctum::actingAs($colleague->user);
        $this->postJson(self::API."/tasks/$taskId/status", ['status' => 'done'])->assertForbidden();
        $this->postJson(self::API."/tasks/$taskId/reports", ['text' => 'Not mine'])->assertForbidden();
        $this->getJson(self::API.'/tasks')->assertOk()->assertJsonCount(0, 'tasks');

        Sanctum::actingAs($beta->manager->user);
        $this->postJson("/api/v1/organizations/beta/tasks/$taskId/status", ['status' => 'cancelled'])->assertNotFound();

        Sanctum::actingAs($alpha->employee->user);
        $this->getJson(self::API.'/tasks')->assertOk()->assertJsonCount(1, 'tasks');
        $this->postJson(self::API."/tasks/$taskId/status", ['status' => 'in_progress'])->assertOk()->assertJsonPath('task.status', 'in_progress');
        $this->postJson(self::API."/tasks/$taskId/reports", ['text' => 'Shelves refilled'])->assertCreated();
        $this->postJson(self::API."/tasks/$taskId/status", ['status' => 'done'])->assertOk();
        $this->postJson(self::API."/tasks/$taskId/status", ['status' => 'in_progress'])->assertStatus(422)->assertJsonPath('error.code', 'task.closed');

        $this->assertSame(TaskStatus::Done, Task::sole()->status);
        $this->assertDatabaseHas('task_reports', ['task_id' => $taskId, 'text' => 'Shelves refilled', 'channel' => 'web']);
    }

    public function test_overdue_tasks_alert_the_assignee_and_managers_once(): void
    {
        $t = $this->tenant('alpha');
        $tasks = app(TaskService::class);
        $tasks->assign($t->manager, $t->employee, 'Count the till', CarbonImmutable::now()->addHour());
        $finished = $tasks->assign($t->manager, $t->employee, 'Open the shop', CarbonImmutable::now()->addHour());
        $tasks->setStatus($t->employee, $finished, TaskStatus::Done);

        $this->assertSame(0, $tasks->flagOverdue());
        $this->travel(2)->hours();
        $this->assertSame(1, $tasks->flagOverdue());
        $this->assertSame(0, $tasks->flagOverdue());

        $recipients = NotificationDelivery::where('event', 'task_overdue')->where('channel', 'web')->pluck('recipient_id')->all();
        $this->assertEqualsCanonicalizing([$t->employee->user_id, $t->manager->user_id, $t->owner->user_id], $recipients);
    }

    public function test_bookings_wait_for_a_manager_when_the_tenant_requires_approval(): void
    {
        $t = $this->tenant('alpha', ['require_booking_approval' => true]);
        [$first, $second] = [$this->freeBooking($t, 24), $this->freeBooking($t, 26)];

        $this->assertSame(BookingStatus::Pending, $first->status);
        $this->assertTrue($first->requires_approval);
        $requests = NotificationDelivery::where('event', 'booking_approval_requested')->where('channel', 'web')->pluck('recipient_id')->unique()->all();
        $this->assertEqualsCanonicalizing([$t->owner->user_id, $t->manager->user_id], $requests);

        Sanctum::actingAs($t->employee->user);
        $this->postJson(self::API."/bookings/{$first->reference}/decision", ['decision' => 'approve'])->assertForbidden();

        Sanctum::actingAs($t->manager->user);
        $this->postJson(self::API."/bookings/{$first->reference}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('booking.status', 'confirmed');
        $this->postJson(self::API."/bookings/{$second->reference}/decision", ['decision' => 'reject'])->assertOk()->assertJsonPath('booking.status', 'cancelled');
        $this->postJson(self::API."/bookings/{$first->reference}/decision", ['decision' => 'reject'])->assertStatus(422)->assertJsonPath('error.code', 'booking.not_awaiting_approval');

        $this->assertSame($t->manager->id, $first->refresh()->decided_by_membership_id);
        $this->assertSame(1, NotificationDelivery::where('event', 'booking_confirmed')->where('recipient_type', 'customer')->count());
        $this->assertSame(1, NotificationDelivery::where('event', 'booking_cancelled')->where('recipient_type', 'customer')->count());
    }

    public function test_completion_feedback_and_kpi_add_up(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $colleague = $this->staff($alpha->org, Role::Employee, $alpha->branch);
        $booking = $this->booking($alpha);
        app(PaymentService::class)->recordOffline($booking, 15_000_000, PaymentMethod::Cash, $alpha->owner->user);

        $this->postJson("/api/v1/public/bookings/{$booking->reference}/feedback", ['rating' => 5])->assertStatus(422)->assertJsonPath('error.code', 'feedback.not_completed');

        Sanctum::actingAs($colleague->user);
        $this->postJson(self::API."/bookings/{$booking->reference}/complete")->assertForbidden(); // someone else's appointment
        Sanctum::actingAs($alpha->employee->user);
        $this->postJson(self::API."/bookings/{$booking->reference}/complete")->assertOk()->assertJsonPath('booking.status', 'completed');

        $this->postJson("/api/v1/public/bookings/{$booking->reference}/feedback", ['rating' => 4, 'comment' => 'Friendly and on time'])->assertCreated();
        $this->postJson("/api/v1/public/bookings/{$booking->reference}/feedback", ['rating' => 5])->assertCreated(); // replaces, keeps the comment
        $this->assertDatabaseCount('feedback', 1);
        $this->assertDatabaseHas('feedback', ['booking_id' => $booking->id, 'rating' => 5, 'comment' => 'Friendly and on time', 'employee_membership_id' => $alpha->employee->id]);
        $this->assertSame(1, NotificationDelivery::where('event', 'booking_completed')->where('recipient_type', 'customer')->count());

        $this->getJson(self::API.'/me/kpi')->assertOk()->assertJson(['kpi' => [
            'bookings_completed' => 1, 'revenue_minor' => 15_000_000, 'commission_minor' => 1_500_000, 'rating_count' => 1, 'rating_avg_x100' => 500,
        ]]);
        $this->getJson(self::API.'/reports/team')->assertForbidden();

        Sanctum::actingAs($alpha->manager->user);
        $team = $this->getJson(self::API.'/reports/team')->assertOk()->json('team');
        $this->assertEqualsCanonicalizing([$alpha->employee->id, $colleague->id], array_column($team, 'membership_id'));
        $this->assertSame(15_000_000, collect($team)->firstWhere('membership_id', $alpha->employee->id)['revenue_minor']);

        Sanctum::actingAs($beta->owner->user);
        $this->getJson(self::API.'/reports/team')->assertForbidden();
    }

    private function freeBooking(object $t, int $hoursFromNow): Booking
    {
        $service = Service::firstOrCreate(['organization_id' => $t->org->id, 'name' => 'Consultation'], ['duration_minutes' => 30, 'price_minor' => 2_000_000]);
        $customer = Customer::create(['organization_id' => $t->org->id, 'name' => 'Customer', 'email' => "c$hoursFromNow@example.test"]);

        return app(BookingService::class)->create($t->org, $customer, $t->branch->id, $service->id, $t->employee->id, CarbonImmutable::now()->addHours($hoursFromNow), Channel::Web);
    }
}
