<?php

namespace App\Services\Tasks;

use App\Enums\LeadActivityType;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskAssigned;
use App\Services\Leads\LeadService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Tasks के सारे बदलाव यहीं से (current tenant में — Task BelongsToTenant)।
 *
 *  - Lead से जुड़ा task बना / पूरा हुआ → lead timeline में दर्ज
 *  - किसी और को assign हुआ → TaskAssigned email (queue पर, DB commit के बाद)
 */
class TaskService
{
    public function __construct(
        private readonly LeadService $leads,
        private readonly CurrentTenant $tenant,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $by): Task
    {
        return DB::transaction(function () use ($data, $by): Task {
            $task = Task::create([
                'status' => TaskStatus::Pending,
                'priority' => TaskPriority::Medium,
                ...$data,
                'created_by' => $by->getKey(),
            ]);
            if ($task->status === TaskStatus::Completed) {
                $task->forceFill(['completed_by' => $by->getKey()])->save();
            }

            if ($task->lead) {
                $this->leads->log($task->lead, $by, LeadActivityType::TaskAdded, "Task added: {$task->title}");
            }
            $this->notifyAssignee($task, $by);

            return $task;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Task $task, array $data, User $by): Task
    {
        return DB::transaction(function () use ($task, $data, $by): Task {
            $task->fill($data);
            $assigneeChanged = $task->isDirty('assigned_user_id');
            $completedNow = $task->isDirty('status') && $task->status === TaskStatus::Completed;
            if ($completedNow) {
                $task->completed_by = $by->getKey();
            }
            $task->save();

            if ($completedNow && $task->lead) {
                $this->leads->log($task->lead, $by, LeadActivityType::TaskCompleted, "Task completed: {$task->title}");
            }
            if ($assigneeChanged) {
                $this->notifyAssignee($task->load('assignedUser'), $by);
            }

            return $task;
        });
    }

    public function delete(Task $task): void
    {
        $task->delete();
    }

    /** Reminder गया — दोबारा न जाए (reminder_at बदलने पर Task::saving इसे reset करता है) */
    public function reminderSent(Task $task): void
    {
        $task->forceFill(['reminder_sent_at' => now()])->saveQuietly();
    }

    /** खुद को assign करने पर email नहीं; बंद task पर भी नहीं */
    private function notifyAssignee(Task $task, User $by): void
    {
        $to = $task->assignedUser;
        if (! $to || $to->is($by) || ! $task->status->isOpen()) {
            return;
        }

        $tenant = $this->tenant->get();
        $to->notify(new TaskAssigned($task, (string) $tenant?->name, $tenant?->timezone ?: 'UTC', $by->name));
    }
}
