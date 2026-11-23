<?php

namespace App\Domain\Workforce;

use App\Domain\Notifications\NotificationDispatcher;
use App\Domain\Notifications\NotificationEvent;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Role;
use App\Domain\Workforce\Models\Task;
use App\Domain\Workforce\Models\TaskReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class TaskService
{
    public function __construct(private readonly NotificationDispatcher $notifications) {}

    public function assign(Membership $actor, Membership $assignee, string $title, CarbonImmutable $dueAt, ?string $description = null): Task
    {
        // A branch manager assigns within their branch; an owner or organization-wide manager, anywhere in the organization.
        $allowed = $assignee->organization_id === $actor->organization_id && $assignee->is_active
            && ($assignee->branch_id === null ? $actor->canManageBranch(null) : $actor->canManageBranch($assignee->branch_id));
        if (! $allowed) {
            throw new DomainException('workforce.forbidden', 'You cannot assign tasks to this person.', 403);
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new DomainException('task.invalid_title', 'A task needs a title of up to 255 characters.');
        }

        $task = Task::create([
            'organization_id' => $actor->organization_id,
            'branch_id' => $assignee->branch_id,
            'assignee_membership_id' => $assignee->id,
            'created_by_membership_id' => $actor->id,
            'title' => $title,
            'description' => $description,
            'due_at' => $dueAt->utc(),
        ]);

        $this->notifications->notify($actor->organization, NotificationEvent::TaskAssigned, $assignee->user, ['task' => $title], "task:{$task->id}");

        return $task;
    }

    /**
     * Open tasks the viewer should see: their own for an employee, their branch for a manager, everything for an owner.
     *
     * @return Collection<int, Task>
     */
    public function openFor(Membership $viewer): Collection
    {
        return Task::with('assignee.user')->where('organization_id', $viewer->organization_id)
            ->whereIn('status', [TaskStatus::Assigned, TaskStatus::InProgress])
            ->when($viewer->role === Role::Employee, fn ($q) => $q->where('assignee_membership_id', $viewer->id))
            ->when($viewer->role === Role::Manager && $viewer->branch_id, fn ($q) => $q->where('branch_id', $viewer->branch_id))
            ->orderBy('due_at')->get();
    }

    /** The assignee moves their own task forward; whoever manages the branch may cancel it. */
    public function setStatus(Membership $actor, Task $task, TaskStatus $status): Task
    {
        $this->assertSameOrganization($actor, $task);
        $isAssignee = $task->assignee_membership_id === $actor->id;
        $isManager = $actor->canManageBranch($task->branch_id);

        $allowed = match ($status) {
            TaskStatus::InProgress, TaskStatus::Done => $isAssignee,
            TaskStatus::Cancelled => $isManager,
            TaskStatus::Assigned => false,
        };
        if (! $allowed) {
            throw new DomainException('workforce.forbidden', 'You cannot change this task.', 403);
        }
        if (! $task->status->isOpen()) {
            throw new DomainException('task.closed', 'This task is already closed.');
        }

        $task->update(['status' => $status, 'completed_at' => $status === TaskStatus::Done ? now() : null]);

        return $task;
    }

    public function report(Membership $actor, Task $task, Channel $channel, ?string $text = null, ?string $telegramFileId = null): TaskReport
    {
        $this->assertSameOrganization($actor, $task);
        if ($task->assignee_membership_id !== $actor->id) {
            throw new DomainException('workforce.forbidden', 'Only the assignee can report on this task.', 403);
        }
        $text = $text !== null ? trim($text) : null;
        if (($text === null || $text === '') && $telegramFileId === null) {
            throw new DomainException('task.empty_report', 'A report needs text or a photo.');
        }

        return TaskReport::create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->id,
            'membership_id' => $actor->id,
            'text' => $text ?: null,
            'telegram_file_id' => $telegramFileId,
            'channel' => $channel->value,
        ]);
    }

    /** Scheduled: one alert per task to the assignee and to whoever manages the branch. */
    public function flagOverdue(): int
    {
        $flagged = 0;
        Task::with(['assignee.user', 'assignee.organization'])
            ->whereIn('status', [TaskStatus::Assigned, TaskStatus::InProgress])
            ->where('due_at', '<', now())->whereNull('overdue_notified_at')
            ->each(function (Task $task) use (&$flagged) {
                $org = $task->assignee->organization;
                $recipients = Membership::managersOf($org->id, $task->branch_id)->push($task->assignee)->unique('user_id');
                foreach ($recipients as $membership) {
                    $this->notifications->notify($org, NotificationEvent::TaskOverdue, $membership->user, ['task' => $task->title], "task:{$task->id}");
                }
                $task->update(['overdue_notified_at' => now()]);
                $flagged++;
            });

        return $flagged;
    }

    private function assertSameOrganization(Membership $actor, Task $task): void
    {
        if ($task->organization_id !== $actor->organization_id) {
            throw new DomainException('task.not_found', 'Task not found.', 404);
        }
    }
}
