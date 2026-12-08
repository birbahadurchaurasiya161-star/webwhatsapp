<?php

namespace App\Notifications;

use App\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Follow-up reminder email — assigned member (या बनाने वाले) को। Queue पर (queue:work भेजता है)।
 *
 * Model serialize नहीं होता — constructor में ज़रूरी text का snapshot बनता है, ताकि worker
 * (जहाँ कोई tenant context नहीं) को database से lead दोबारा न पढ़नी पड़े।
 */
class LeadFollowUpReminder extends Notification implements ShouldQueue
{
    use Queueable;

    /** @var array{name: string, phone: string, requirement: ?string, when: string, url: string, business: string} */
    public array $lead;

    public function __construct(Lead $lead, string $businessName, string $timezone)
    {
        $this->afterCommit();
        $this->lead = [
            'name' => (string) ($lead->name ?: $lead->phone),
            'phone' => (string) ($lead->phone ?? '—'),
            'requirement' => $lead->requirement ? mb_strimwidth($lead->requirement, 0, 300, '…') : null,
            'when' => $lead->follow_up_at
                ? CarbonImmutable::instance($lead->follow_up_at)->setTimezone($timezone)->format('d M Y, h:i A')
                : 'now',
            'url' => config('saas.frontend_url').'/leads/'.$lead->ulid,
            'business' => $businessName,
        ];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lead = $this->lead;

        $mail = (new MailMessage)
            ->subject("Follow-up reminder: {$lead['name']}")
            ->greeting("Hi {$notifiable->name},")
            ->line("You have a follow-up with **{$lead['name']}** ({$lead['business']}) at **{$lead['when']}**.")
            ->line('Mobile: '.$lead['phone']);

        if ($lead['requirement']) {
            $mail->line('Requirement: '.$lead['requirement']);
        }

        return $mail
            ->action('Open lead', $lead['url'])
            ->line('You are receiving this because the lead is assigned to you.');
    }
}
