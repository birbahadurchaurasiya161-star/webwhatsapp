<?php

namespace App\Console\Commands;

use App\Enums\TaskStatus;
use App\Enums\TenantUserStatus;
use App\Models\Task;
use App\Notifications\TaskDueReminder;
use App\Services\Tasks\TaskService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan tasks:send-reminders — scheduler हर मिनट चलाता है (routes/console.php)।
 *
 * जिन open tasks का reminder_at आ गया और reminder अभी नहीं गया → assigned member (वरना बनाने वाले) को
 * TaskDueReminder — queue पर (email queue:work भेजता है)। हर task अपने tenant के context में (runAs)।
 * Recipient उस business का active member न रहा हो तो email नहीं जाता, पर reminder "sent" मान लिया जाता है।
 */
class SendTaskReminders extends Command
{
    protected $signature = 'tasks:send-reminders';

    protected $description = 'Queue reminder emails for tasks that are due';

    public function handle(CurrentTenant $current, TaskService $tasks): int
    {
        $queued = 0;
        $failed = 0;

        Task::withoutTenantScope()
            ->with(['tenant', 'assignedUser', 'creator', 'lead', 'contact'])
            ->whereNotNull('reminder_at')
            ->where('reminder_at', '<=', now())
            ->whereNull('reminder_sent_at')
            ->whereIn('status', TaskStatus::openValues())
            ->chunkById(100, function ($batch) use ($current, $tasks, &$queued, &$failed) {
                foreach ($batch as $task) {
                    $current->runAs($task->tenant, function () use ($task, $tasks, &$queued, &$failed) {
                        $to = $task->reminderRecipient();
                        $isMember = $to && $to->memberships()
                            ->where('tenant_id', $task->tenant_id)
                            ->where('status', TenantUserStatus::Active)
                            ->exists();

                        try {
                            if ($isMember) {
                                $to->notify(new TaskDueReminder($task, $task->tenant->name, $task->tenant->timezone ?: 'UTC'));
                                $queued++;
                            }
                            $tasks->reminderSent($task);
                        } catch (Throwable $e) {
                            $failed++; // अगली बार फिर कोशिश (reminder_sent_at नहीं लगा)
                            report($e);
                        }
                    });
                }
            });

        $this->info("Task reminders queued: {$queued}".($failed ? ", failed: {$failed}" : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
