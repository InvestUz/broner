<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Booking\Models\Feedback;
use App\Domain\Booking\Models\Service;
use App\Domain\Shared\Channel;
use App\Domain\Telegram\AnalyticsAssistant;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Workforce\AttendanceService;
use App\Domain\Workforce\Models\Task;
use App\Domain\Workforce\Models\TaskReport;
use App\Domain\Workforce\TaskStatus;
use Carbon\CarbonImmutable;

/** Staff-side bot flows: the same services as the web API, reached through Telegram. */
class TelegramStaffTest extends IntegrationTestCase
{
    private const OWNER = 810001;

    private const MANAGER = 810002;

    private const EMPLOYEE = 810003;

    private const CUSTOMER = 810004;

    private const NOT_STAFF = 'This command is available to linked staff accounts only.';

    public function test_employee_sees_their_schedule_and_checks_in_and_out(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $this->linkStaff($bot, $t->employee, self::EMPLOYEE);

        $this->assertSame('No shifts scheduled for the next 7 days.', $this->say($bot, self::EMPLOYEE, '/schedule'));

        app(AttendanceService::class)->scheduleShift($t->manager, $t->employee, $t->branch->id, CarbonImmutable::parse('2026-11-20T04:00:00Z'), CarbonImmutable::parse('2026-11-20T13:00:00Z'));
        $this->assertStringContainsString('20.11 (Fri) 09:00–18:00', $this->say($bot, self::EMPLOYEE, '/schedule'));

        $this->assertSame('Checked in, 60 min late.', $this->say($bot, self::EMPLOYEE, '/checkin'));
        $this->assertSame('You are already checked in.', $this->say($bot, self::EMPLOYEE, '/checkin'));
        $this->assertDatabaseHas('attendance_records', ['membership_id' => $t->employee->id, 'channel' => 'telegram_bot', 'late_minutes' => 60]);
        $this->assertSame('Checked out.', $this->say($bot, self::EMPLOYEE, '/checkout'));

        // An unlinked account gets nowhere with the same commands.
        $this->assertSame(self::NOT_STAFF, $this->say($bot, self::CUSTOMER, '/checkin'));
        $this->assertDatabaseCount('attendance_records', 1);
    }

    public function test_manager_assigns_a_task_and_the_employee_works_and_reports_on_it(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $this->linkStaff($bot, $t->manager, self::MANAGER);
        $this->linkStaff($bot, $t->employee, self::EMPLOYEE);

        $this->assertSame(self::NOT_STAFF, $this->say($bot, self::EMPLOYEE, '/assign')); // employees do not assign

        $this->say($bot, self::MANAGER, '/assign');
        $this->assertSame(["as:{$t->employee->id}"], $this->telegram->lastButtons(self::MANAGER));
        $this->tgTap($bot, self::MANAGER, "as:{$t->employee->id}");
        $this->assertStringContainsString('Assigned to', $this->say($bot, self::MANAGER, 'Clean the windows'));

        $task = Task::sole();
        $this->assertSame(['Clean the windows', $t->employee->id, $t->manager->id], [$task->title, $task->assignee_membership_id, $task->created_by_membership_id]);
        $this->assertSame('2026-11-21 18:59:59', $task->due_at->utc()->toDateTimeString()); // end of tomorrow, Tashkent
        $this->assertSame('You have a new task: Clean the windows.', $this->telegram->last(self::EMPLOYEE)['text']);

        $this->say($bot, self::EMPLOYEE, '/tasks');
        $this->assertSame(["tk:{$task->id}:s", "tk:{$task->id}:d", "rep:{$task->id}"], $this->telegram->lastButtons(self::EMPLOYEE));
        $this->tgTap($bot, self::EMPLOYEE, "tk:{$task->id}:s");
        $this->assertSame(TaskStatus::InProgress, $task->refresh()->status);

        // Photo report: the caption is the text, the largest photo size is kept.
        $this->tgTap($bot, self::EMPLOYEE, "rep:{$task->id}");
        $this->tgPhoto($bot, self::EMPLOYEE, 'AgACphoto', 'Before and after');
        $report = TaskReport::sole();
        $this->assertSame(['Before and after', 'AgACphoto', 'telegram_bot'], [$report->text, $report->telegram_file_id, $report->channel]);
        $this->assertSame('Report saved.', $this->telegram->last(self::EMPLOYEE)['text']);

        // The manager can see it but cannot complete it for the employee.
        $this->tgTap($bot, self::MANAGER, "tk:{$task->id}:d");
        $this->assertSame('You are not allowed to do that.', $this->telegram->last(self::MANAGER)['text']);
        $this->tgTap($bot, self::EMPLOYEE, "tk:{$task->id}:d");
        $this->assertSame(TaskStatus::Done, $task->refresh()->status);
        $this->assertSame('No open tasks.', $this->say($bot, self::MANAGER, '/tasks'));
    }

    public function test_manager_approves_a_booking_from_the_notification_buttons(): void
    {
        $alpha = $this->tenant('alpha', ['require_booking_approval' => true]);
        $beta = $this->tenant('beta');
        $shared = $this->bot(null);
        $this->linkStaff($shared, $alpha->manager, self::MANAGER);
        $this->linkStaff($shared, $alpha->employee, self::EMPLOYEE);
        $this->linkStaff($shared, $beta->manager, self::OWNER);

        $booking = $this->freeBooking($alpha);
        $this->assertStringContainsString('Approval needed: Consultation', $this->telegram->last(self::MANAGER)['text']);
        $this->assertSame(["ap:{$booking->id}", "rj:{$booking->id}"], $this->telegram->lastButtons(self::MANAGER));

        // Not for employees, and not for another tenant's manager who guesses the id.
        $this->tgTap($shared, self::EMPLOYEE, "ap:{$booking->id}");
        $this->assertSame(self::NOT_STAFF, $this->telegram->last(self::EMPLOYEE)['text']);
        $this->tgTap($shared, self::OWNER, "ap:{$booking->id}");
        $this->assertSame('Booking not found.', $this->telegram->last(self::OWNER)['text']);
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->status);

        $this->tgTap($shared, self::MANAGER, "ap:{$booking->id}");
        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);
        $this->assertSame('Booking approved.', $this->telegram->last(self::MANAGER)['text']);
    }

    public function test_employee_completes_a_visit_and_the_customer_rates_it_in_chat(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $this->linkStaff($bot, $t->employee, self::EMPLOYEE);
        $this->tgText($bot, self::CUSTOMER, '/start');
        $customer = Customer::where('telegram_user_id', self::CUSTOMER)->sole();
        $booking = $this->freeBooking($t, $customer, hoursFromNow: 2); // today, 12:00 Tashkent

        $this->assertStringContainsString('12:00 Consultation', $this->say($bot, self::EMPLOYEE, '/today'));
        $this->assertSame(["done:{$booking->id}"], $this->telegram->lastButtons(self::EMPLOYEE));
        $this->tgTap($bot, self::EMPLOYEE, "done:{$booking->id}");
        $this->assertSame(BookingStatus::Completed, $booking->refresh()->status);

        // The customer is asked for a rating with 1–5 buttons.
        $this->assertStringContainsString('How would you rate Consultation?', $this->telegram->last(self::CUSTOMER)['text']);
        $this->assertContains("fb:{$booking->id}:4", $this->telegram->lastButtons(self::CUSTOMER));

        // Someone else cannot rate this visit.
        $this->tgText($bot, self::OWNER, '/start');
        $this->tgTap($bot, self::OWNER, "fb:{$booking->id}:1");
        $this->assertSame('Booking not found.', $this->telegram->last(self::OWNER)['text']);
        $this->assertDatabaseCount('feedback', 0);

        $this->tgTap($bot, self::CUSTOMER, "fb:{$booking->id}:4");
        $this->say($bot, self::CUSTOMER, 'Very careful work');
        $feedback = Feedback::sole();
        $this->assertSame([4, 'Very careful work', Channel::TelegramBot, $t->employee->id], [$feedback->rating, $feedback->comment, $feedback->channel, $feedback->employee_membership_id]);

        $this->assertStringContainsString("Completed visits: 1\n", $this->say($bot, self::EMPLOYEE, '/kpi'));
        $this->assertStringContainsString('Rating: 4.00 (1)', $this->telegram->last(self::EMPLOYEE)['text']);
    }

    public function test_management_views_are_scoped_by_role_and_tenant(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $shared = $this->bot(null);
        $this->linkStaff($shared, $alpha->manager, self::MANAGER);
        $this->linkStaff($shared, $alpha->employee, self::EMPLOYEE);
        app(AttendanceService::class)->scheduleShift($alpha->manager, $alpha->employee, $alpha->branch->id, CarbonImmutable::parse('2026-11-20T04:00:00Z'), CarbonImmutable::parse('2026-11-20T13:00:00Z'));
        // Activity in another tenant that must never show up.
        app(AttendanceService::class)->scheduleShift($beta->manager, $beta->employee, $beta->branch->id, CarbonImmutable::parse('2026-11-20T04:00:00Z'), CarbonImmutable::parse('2026-11-20T13:00:00Z'));
        $this->booking($beta, hoursFromNow: 3);
        $this->booking($alpha, hoursFromNow: 3);

        foreach (['/summary', '/attendance', '/team', '/branches'] as $command) {
            $this->assertSame(self::NOT_STAFF, $this->say($shared, self::EMPLOYEE, $command), "$command was open to an employee");
        }

        $this->assertStringContainsString("09:00 {$alpha->employee->user->name} — absent", $attendance = $this->say($shared, self::MANAGER, '/attendance'));
        $this->assertStringNotContainsString($beta->employee->user->name, $attendance);

        $summary = $this->say($shared, self::MANAGER, '/summary');
        $this->assertStringContainsString('Appointments: 1 (completed: 0, awaiting approval: 0)', $summary);
        $this->assertStringContainsString('Staff present: 0 (late: 0, absent: 1)', $summary);

        $team = $this->say($shared, self::MANAGER, '/team');
        $this->assertStringContainsString($alpha->employee->user->name, $team);
        $this->assertStringNotContainsString($beta->employee->user->name, $team);
    }

    public function test_only_the_owner_can_ask_and_the_assistant_sees_only_their_organization(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $shared = $this->bot(null);
        $this->linkStaff($shared, $alpha->owner, self::OWNER);
        $this->linkStaff($shared, $alpha->manager, self::MANAGER);
        $this->booking($beta);

        $this->assertSame(self::NOT_STAFF, $this->say($shared, self::MANAGER, '/ask How are we doing?'));
        $this->assertStringContainsString('Send your question after the command', $this->say($shared, self::OWNER, '/ask'));
        // No model provider is configured yet: the owner is told so plainly.
        $this->assertSame('AI analytics is not set up yet.', $this->say($shared, self::OWNER, '/ask How are we doing?'));

        $assistant = new class implements AnalyticsAssistant
        {
            public array $seen = [];

            public function answer(string $question, array $authorizedData, string $locale): string
            {
                $this->seen = compact('question', 'authorizedData', 'locale');

                return 'Web is your strongest channel.';
            }
        };
        $this->app->instance(AnalyticsAssistant::class, $assistant);

        $this->assertSame('Web is your strongest channel.', $this->say($shared, self::OWNER, '/ask Which channel is best?'));
        $this->assertSame('Which channel is best?', $assistant->seen['question']);
        $this->assertSame('Alpha', $assistant->seen['authorizedData']['organization']);
        $this->assertSame(0, $assistant->seen['authorizedData']['channels']['web']['bookings']); // Beta's booking is not in Alpha's figures
        $this->assertStringNotContainsString($beta->employee->user->name, json_encode($assistant->seen['authorizedData']));
    }

    /** Send a text message and return the bot's latest reply to that user. */
    private function say($bot, int $userId, string $text): string
    {
        $this->tgText($bot, $userId, $text)->assertOk();

        return $this->telegram->last($userId)['text'];
    }

    private function freeBooking(object $t, ?Customer $customer = null, int $hoursFromNow = 24): Booking
    {
        $service = Service::firstOrCreate(['organization_id' => $t->org->id, 'name' => 'Consultation'], ['duration_minutes' => 30, 'price_minor' => 2_000_000]);
        $customer ??= Customer::create(['organization_id' => $t->org->id, 'name' => 'Customer']);

        return app(BookingService::class)->create($t->org, $customer, $t->branch->id, $service->id, $t->employee->id, CarbonImmutable::now()->addHours($hoursFromNow), Channel::Web);
    }
}
