<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** YouTube (Google) access रद्द / expire — connect करने वाले को एक email (queued) */
class YouTubeReconnectRequired extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public string $channel, public string $reason)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Action needed: reconnect YouTube channel {$this->channel}")
            ->line($this->reason)
            ->line('Your tracking links keep working and leads keep arriving. Only YouTube analytics need the reconnection.')
            ->action('Reconnect YouTube', rtrim((string) config('saas.frontend_url'), '/').'/youtube');
    }
}
