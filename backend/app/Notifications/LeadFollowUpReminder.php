<?php

namespace App\Notifications;

use App\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Follow-up reminder email — assigned member (या बनाने वाले) को।
 * Link React app (FRONTEND_URL) पर lead खोलता है; email में सिर्फ़ ज़रूरी जानकारी।
 */
class LeadFollowUpReminder extends Notification
{
    use Queueable;

    public function __construct(
        private readonly Lead $lead,
        private readonly string $businessName,
        private readonly string $timezone,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lead = $this->lead;
        $when = $lead->follow_up_at
            ? CarbonImmutable::instance($lead->follow_up_at)->setTimezone($this->timezone)->format('d M Y, h:i A')
            : 'now';

        $mail = (new MailMessage)
            ->subject("Follow-up reminder: {$lead->name}")
            ->greeting("Hi {$notifiable->name},")
            ->line("You have a follow-up with **{$lead->name}** ({$this->businessName}) at **{$when}**.")
            ->line('Mobile: '.($lead->phone ?? '—'));

        if ($lead->requirement) {
            $mail->line('Requirement: '.mb_strimwidth($lead->requirement, 0, 300, '…'));
        }

        return $mail
            ->action('Open lead', config('saas.frontend_url').'/leads/'.$lead->ulid)
            ->line('You are receiving this because the lead is assigned to you.');
    }
}
