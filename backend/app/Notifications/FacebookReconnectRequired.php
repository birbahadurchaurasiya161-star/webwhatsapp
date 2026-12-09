<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Facebook token रद्द / जल्द expire — connect करने वाले admin को एक email (queued) */
class FacebookReconnectRequired extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public string $reason, public string $business)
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
            ->subject('Action needed: reconnect Facebook Lead Ads'.($this->business ? " for {$this->business}" : ''))
            ->line($this->reason)
            ->line('Until you reconnect, new Facebook leads may not reach your CRM. Leads you already have are safe.')
            ->action('Reconnect Facebook', rtrim((string) config('saas.frontend_url'), '/').'/integrations');
    }
}
