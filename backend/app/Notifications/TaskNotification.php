<?php

namespace App\Notifications;

use App\Models\Task;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Task emails का base — Queue पर (ShouldQueue), DB commit के बाद (afterCommit)।
 *
 * Model serialize नहीं होता: constructor में tenant context के अंदर ही text snapshot बनता है।
 * इसलिए queue worker को किसी tenant का data दोबारा पढ़ना नहीं पड़ता — एक business का data दूसरे में
 * जाने का रास्ता ही नहीं।
 */
abstract class TaskNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Worker fail हो तो 3 कोशिशें, 1 मिनट के अंतर पर */
    public int $tries = 3;

    public int $backoff = 60;

    /** @var array{title: string, description: ?string, priority: string, due: ?string, related: ?string, url: string, business: string, by: ?string} */
    public array $task;

    public function __construct(Task $task, string $businessName, string $timezone, ?string $byName = null)
    {
        $this->afterCommit();
        $related = $task->lead
            ? 'Lead: '.($task->lead->name ?: $task->lead->phone)
            : ($task->contact ? ($task->contact->customer_since ? 'Customer: ' : 'Contact: ').($task->contact->name ?: $task->contact->phone) : null);

        $this->task = [
            'title' => $task->title,
            'description' => $task->description ? mb_strimwidth($task->description, 0, 300, '…') : null,
            'priority' => $task->priority?->label() ?? 'Medium',
            'due' => $task->due_at ? CarbonImmutable::instance($task->due_at)->setTimezone($timezone)->format('d M Y, h:i A') : null,
            'related' => $related,
            'url' => config('saas.frontend_url').'/tasks?task='.$task->ulid,
            'business' => $businessName,
            'by' => $byName,
        ];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
