<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Instagram token expire / रद्द — connect करने वाले admin को एक email (queued) */
class InstagramReconnectRequired extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public string $account, public string $reason)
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
            ->subject("Action needed: reconnect Instagram {$this->account}")
            ->line($this->reason)
            ->line('Until you reconnect, new Instagram messages will not reach your CRM and replies cannot be sent.')
            ->action('Reconnect Instagram', rtrim((string) config('saas.frontend_url'), '/').'/integrations');
    }
}
