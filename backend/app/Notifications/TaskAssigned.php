<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** "You have a new task" — किसी और ने task assign किया (खुद को assign करने पर नहीं जाता) */
class TaskAssigned extends TaskNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $t = $this->task;
        $mail = (new MailMessage)
            ->subject("New task: {$t['title']}")
            ->greeting("Hi {$notifiable->name},")
            ->line(($t['by'] ?? 'A teammate')." assigned you a task in {$t['business']}:")
            ->line("**{$t['title']}**")
            ->line("Priority: {$t['priority']}".($t['due'] ? " · Due: {$t['due']}" : ''));

        if ($t['related']) {
            $mail->line($t['related']);
        }
        if ($t['description']) {
            $mail->line($t['description']);
        }

        return $mail->action('Open task', $t['url']);
    }
}
