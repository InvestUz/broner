<?php

namespace App\Domain\Telegram;

use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Shared\Money;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Role;
use App\Domain\Workforce\Models\Task;
use App\Domain\Workforce\TaskStatus;
use Carbon\CarbonImmutable;

/**
 * Staff-side conversation flows of BotUpdateHandler: schedule, attendance,
 * tasks and reports, approvals, KPI and management summaries.
 *
 * As with the customer flows, nothing here decides anything. Each method
 * resolves the caller's membership from their link, loads records inside that
 * membership's organization, and hands over to a domain service that enforces
 * the actual permission.
 */
trait StaffBotFlows
{
    private function staffHelp(): void
    {
        $membership = $this->links->staffMembership($this->bot, $this->userId, $this->chat->current_organization_id);
        $this->reply($this->t(match ($membership?->role) {
            Role::Owner, Role::Manager => 'help_manager',
            Role::Employee => 'help_employee',
            null => 'help_customer',
        }));
    }

    // ---- employee ------------------------------------------------------

    private function staffToday(): void
    {
        $membership = $this->requireStaff();
        $org = $membership->organization;
        $bookings = $this->bookings->appointmentsFor($membership, CarbonImmutable::now($org->timezone));

        if ($bookings->isEmpty()) {
            $this->reply($this->t('today_empty'));

            return;
        }

        $time = fn (Booking $b) => $b->starts_at->setTimezone($org->timezone)->format('H:i');
        $lines = $bookings->map(fn (Booking $b) => "{$time($b)} {$b->service->name} — {$b->customer->name} ({$b->status->value}, {$b->payment_status->value})");
        // One "completed" button per visit that can be closed out.
        $buttons = $bookings->where('status', BookingStatus::Confirmed)
            ->map(fn (Booking $b) => [['text' => $this->t('btn_complete', ['time' => $time($b)]), 'callback_data' => "done:{$b->id}"]])->values()->all();

        $this->reply($this->t('today_header')."\n".$lines->implode("\n"), $buttons);
    }

    private function staffSchedule(): void
    {
        $membership = $this->requireStaff();
        $timezone = $membership->organization->timezone;
        $lines = $this->attendance->upcomingShifts($membership)->map(
            fn ($shift) => $shift->starts_at->setTimezone($timezone)->format('d.m (D) H:i').'–'.$shift->ends_at->setTimezone($timezone)->format('H:i'),
        );
        $this->reply($lines->isEmpty() ? $this->t('schedule_empty') : $this->t('schedule_header')."\n".$lines->implode("\n"));
    }

    private function staffCheckIn(): void
    {
        $record = $this->attendance->checkIn($this->requireStaff(), Channel::TelegramBot);
        $late = $record->late_minutes > (int) config('workforce.late_grace_minutes');
        $this->reply($this->t($late ? 'checked_in_late' : 'checked_in', ['minutes' => (string) $record->late_minutes]));
    }

    private function staffCheckOut(): void
    {
        $this->attendance->checkOut($this->requireStaff());
        $this->reply($this->t('checked_out'));
    }

    private function staffTasks(): void
    {
        $membership = $this->requireStaff();
        $tasks = $this->tasks->openFor($membership)->take(10);
        if ($tasks->isEmpty()) {
            $this->reply($this->t('tasks_empty'));

            return;
        }

        $timezone = $membership->organization->timezone;
        foreach ($tasks as $task) {
            $mine = $task->assignee_membership_id === $membership->id;
            $buttons = [];
            if ($mine) {
                $buttons[] = array_values(array_filter([
                    $task->status === TaskStatus::Assigned ? ['text' => $this->t('btn_start'), 'callback_data' => "tk:{$task->id}:s"] : null,
                    ['text' => $this->t('btn_done'), 'callback_data' => "tk:{$task->id}:d"],
                    ['text' => $this->t('btn_report'), 'callback_data' => "rep:{$task->id}"],
                ]));
            } elseif ($membership->canManageBranch($task->branch_id)) {
                $buttons[] = [['text' => $this->t('btn_cancel_task'), 'callback_data' => "tk:{$task->id}:c"]];
            }

            $this->reply($this->t('task_line', [
                'title' => $task->title,
                'assignee' => $task->assignee->user->name,
                'due' => $task->due_at->setTimezone($timezone)->format('d.m H:i'),
                'status' => $task->isOverdue() ? 'overdue' : $task->status->value,
            ]), $buttons);
        }
    }

    private function taskAction(int $taskId, string $code): void
    {
        $status = ['s' => TaskStatus::InProgress, 'd' => TaskStatus::Done, 'c' => TaskStatus::Cancelled][$code];
        $task = $this->tasks->setStatus($membership = $this->requireStaff(), $this->staffTask($membership, $taskId), $status);
        $this->reply($this->t('task_updated', ['title' => $task->title, 'status' => $task->status->value]));
    }

    private function startTaskReport(int $taskId): void
    {
        $task = $this->staffTask($this->requireStaff(), $taskId);
        $this->chat->update(['state' => ['awaiting' => 'task_report', 'task_id' => $task->id]]);
        $this->reply($this->t('report_prompt', ['title' => $task->title]));
    }

    private function staffKpi(): void
    {
        $membership = $this->requireStaff();
        $org = $membership->organization;
        $from = CarbonImmutable::now($org->timezone)->startOfMonth()->utc();
        $kpi = $this->kpi->forEmployee($membership, $from, now());

        $this->reply($this->t('kpi', [
            'bookings' => (string) $kpi['bookings_completed'],
            'revenue' => Money::format($kpi['revenue_minor'], $org->currency),
            'commission' => Money::format($kpi['commission_minor'], $org->currency),
            'present' => (string) $kpi['days_present'],
            'late' => (string) $kpi['late_arrivals'],
            'tasks_done' => (string) $kpi['tasks_done'],
            'tasks_overdue' => (string) $kpi['tasks_overdue'],
            'rating' => $this->formatRating($kpi['rating_avg_x100'], $kpi['rating_count']),
        ]));
    }

    // ---- manager / owner ----------------------------------------------

    private function staffAttendance(): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $timezone = $membership->organization->timezone;
        $lines = array_map(
            fn (array $row) => $row['starts_at']->setTimezone($timezone)->format('H:i')." {$row['employee']} — {$row['state']}".($row['late_minutes'] ? " (+{$row['late_minutes']} min)" : ''),
            $this->attendance->today($membership),
        );
        $this->reply($lines ? $this->t('attendance_header')."\n".implode("\n", $lines) : $this->t('attendance_empty'));
    }

    private function staffSummary(): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $org = $membership->organization;
        $branchId = $membership->role === Role::Owner ? null : $membership->branch_id;
        $day = CarbonImmutable::now($org->timezone);
        [$from, $to] = [$day->startOfDay()->utc(), $day->endOfDay()->utc()];

        $bookings = Booking::where('organization_id', $org->id)->whereBetween('starts_at', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get(['status']);
        $attendance = collect($this->attendance->today($membership))->countBy('state');
        $openTasks = $this->tasks->openFor($membership);
        $payments = collect($this->reports->branchPayments($org, $from, now(), $branchId));

        $this->reply($this->t('summary', [
            'bookings' => (string) $bookings->where('status', '!=', BookingStatus::Cancelled)->count(),
            'completed' => (string) $bookings->where('status', BookingStatus::Completed)->count(),
            'awaiting' => (string) Booking::where('organization_id', $org->id)->where('requires_approval', true)->where('status', BookingStatus::Pending)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->count(),
            'present' => (string) (($attendance['present'] ?? 0) + ($attendance['late'] ?? 0)),
            'late' => (string) ($attendance['late'] ?? 0),
            'absent' => (string) ($attendance['absent'] ?? 0),
            'tasks_open' => (string) $openTasks->count(),
            'tasks_overdue' => (string) $openTasks->filter->isOverdue()->count(),
            'gross' => Money::format((int) $payments->sum('gross_minor'), $org->currency),
            'net' => Money::format((int) $payments->sum('net_minor'), $org->currency),
        ]));
    }

    private function staffBranches(): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $org = $membership->organization;
        $from = CarbonImmutable::now($org->timezone)->startOfDay()->utc();
        $names = $org->branches()->pluck('name', 'id');

        $lines = collect($this->reports->branchPayments($org, $from, now(), $membership->role === Role::Owner ? null : $membership->branch_id))
            ->groupBy('branch_id')
            ->map(fn ($rows, $branchId) => ($names[$branchId] ?? "#$branchId").': '.Money::format((int) $rows->sum('gross_minor'), $org->currency).' / '.Money::format((int) $rows->sum('net_minor'), $org->currency));
        $this->reply($this->t('branches_header')."\n".($lines->isEmpty() ? $this->t('report_empty') : $lines->implode("\n")));
    }

    private function staffTeam(): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $org = $membership->organization;
        $from = CarbonImmutable::now($org->timezone)->startOfMonth()->utc();

        $lines = array_map(fn (array $row) => $this->t('team_line', [
            'name' => $row['name'],
            'bookings' => (string) $row['bookings_completed'],
            'revenue' => Money::format($row['revenue_minor'], $org->currency),
            'late' => (string) $row['late_arrivals'],
            'overdue' => (string) $row['tasks_overdue'],
            'rating' => $this->formatRating($row['rating_avg_x100'], $row['rating_count']),
        ]), $this->kpi->team($membership, $from, now()));
        $this->reply($this->t('team_header')."\n".($lines ? implode("\n", $lines) : $this->t('report_empty')));
    }

    private function staffAssign(): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $rows = Membership::with('user')->where('organization_id', $membership->organization_id)->where('is_active', true)->where('role', Role::Employee)
            ->when($membership->role === Role::Manager && $membership->branch_id, fn ($q) => $q->where('branch_id', $membership->branch_id))->get()
            ->map(fn (Membership $m) => [['text' => $m->user->name, 'callback_data' => "as:{$m->id}"]])->all();
        $this->reply($this->t($rows ? 'assign_choose' : 'nothing_available'), $rows);
    }

    private function chooseAssignee(int $membershipId): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $assignee = Membership::with('user')->where('organization_id', $membership->organization_id)
            ->findOr($membershipId, fn () => throw new DomainException('workforce.forbidden', 'You cannot assign tasks to this person.', 403));
        $this->chat->update(['state' => ['awaiting' => 'task_title', 'assignee_id' => $assignee->id]]);
        $this->reply($this->t('assign_prompt', ['name' => $assignee->user->name]));
    }

    private function decideBooking(int $bookingId, bool $approve): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $this->bookings->decide($this->staffBooking($membership, $bookingId), $membership, $approve);
        $this->reply($this->t($approve ? 'booking_approved' : 'booking_rejected'));
    }

    private function completeBooking(int $bookingId): void
    {
        $membership = $this->requireStaff();
        $this->bookings->complete($this->staffBooking($membership, $bookingId), $membership);
        $this->reply($this->t('booking_completed_staff'));
    }

    /** Owner only. The assistant sees nothing but the reports gathered here for the owner's own organization. */
    private function staffAsk(string $question): void
    {
        $membership = $this->requireStaff([Role::Owner]);
        if ($question === '') {
            $this->reply($this->t('ask_usage'));

            return;
        }
        $org = $membership->organization;
        $from = now()->subDays(30);

        $this->reply($this->assistant->answer($question, [
            'organization' => $org->name,
            'currency' => $org->currency,
            'period_days' => 30,
            'channels' => $this->reports->channels($org, $from, now()),
            'branch_payments' => $this->reports->branchPayments($org, $from, now()),
            'team' => $this->kpi->team($membership, $from, now()),
        ], $this->locale));
    }

    // ---- free-text and photo input a previous step asked for ------------

    /** @return bool whether the message was consumed as an answer to a pending prompt */
    private function consumePendingInput(string $text, ?string $photoFileId): bool
    {
        $awaiting = $this->chat->recall('awaiting');
        if ($awaiting === null) {
            return false;
        }
        $state = $this->chat->state;
        $this->chat->update(['state' => null]);

        if ($awaiting === 'task_report') {
            $membership = $this->requireStaff();
            $this->tasks->report($membership, $this->staffTask($membership, (int) $state['task_id']), Channel::TelegramBot, $text, $photoFileId);
            $this->reply($this->t('report_saved'));
        } elseif ($awaiting === 'task_title') {
            $membership = $this->requireStaff([Role::Owner, Role::Manager]);
            $assignee = Membership::with('user')->where('organization_id', $membership->organization_id)->findOrFail((int) $state['assignee_id']);
            $due = CarbonImmutable::now($membership->organization->timezone)->addDay()->endOfDay();
            $task = $this->tasks->assign($membership, $assignee, $text, $due);
            $this->reply($this->t('assigned', ['title' => $task->title, 'name' => $assignee->user->name]));
        } elseif ($awaiting === 'feedback_comment') {
            $booking = $this->ownBooking((int) $state['booking_id']);
            $this->bookings->leaveFeedback($booking, (int) $state['rating'], Channel::TelegramBot, $text);
            $this->reply($this->t('feedback_comment_saved'));
        } else {
            return false;
        }

        return true;
    }

    /** Customer side of the completion notification's rating buttons. */
    private function rateBooking(int $bookingId, int $rating): void
    {
        $this->bookings->leaveFeedback($this->ownBooking($bookingId), $rating, Channel::TelegramBot);
        $this->chat->update(['state' => ['awaiting' => 'feedback_comment', 'booking_id' => $bookingId, 'rating' => $rating]]);
        $this->reply($this->t('feedback_thanks'));
    }

    private function staffBooking(Membership $membership, int $bookingId): Booking
    {
        return Booking::where('organization_id', $membership->organization_id)
            ->findOr($bookingId, fn () => throw new DomainException('booking.not_found', 'Booking not found.', 404));
    }

    private function staffTask(Membership $membership, int $taskId): Task
    {
        return Task::where('organization_id', $membership->organization_id)
            ->findOr($taskId, fn () => throw new DomainException('task.not_found', 'Task not found.', 404));
    }

    private function formatRating(?int $averageTimes100, int $count): string
    {
        return $averageTimes100 === null ? '—' : sprintf('%d.%02d (%d)', intdiv($averageTimes100, 100), $averageTimes100 % 100, $count);
    }
}
