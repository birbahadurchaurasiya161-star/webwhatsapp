<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** Task का reminder समय आ गया — tasks:send-reminders से */
class TaskDueReminder extends TaskNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $t = $this->task;
        $mail = (new MailMessage)
            ->subject("Task reminder: {$t['title']}")
            ->greeting("Hi {$notifiable->name},")
            ->line("Reminder from {$t['business']}: **{$t['title']}**".($t['due'] ? " is due at **{$t['due']}**." : '.'))
            ->line("Priority: {$t['priority']}");

        if ($t['related']) {
            $mail->line($t['related']);
        }

        return $mail
            ->action('Open task', $t['url'])
            ->line('You are receiving this because the task is assigned to you.');
    }
}
