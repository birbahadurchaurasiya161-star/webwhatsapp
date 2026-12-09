<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** WhatsApp token रद्द / expire / permission हटी — connect करने वाले को एक email (queued) */
class WhatsAppReconnectRequired extends Notification implements ShouldQueue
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
            ->subject("Action needed: reconnect WhatsApp ({$this->account})")
            ->line($this->reason)
            ->line('Until you reconnect, WhatsApp messages cannot be sent from this account.')
            ->action('Reconnect WhatsApp', rtrim((string) config('saas.frontend_url'), '/').'/integrations');
    }
}
