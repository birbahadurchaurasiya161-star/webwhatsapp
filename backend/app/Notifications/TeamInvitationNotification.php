<?php

namespace App\Notifications;

use App\Models\TeamInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "आपको X workspace में invite किया गया है" — Queue पर, DB commit के बाद।
 *
 * Plain token सिर्फ़ इसी email के link में है (DB में hash)। Snapshot array — model serialize नहीं।
 * जिसका account नहीं है उसे on-demand भेजते हैं: Notification::route('mail', $email)।
 */
class TeamInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** @var array{business: string, role: string, by: ?string, name: ?string, url: string, expires: string} */
    public array $invite;

    public function __construct(TeamInvitation $invitation, string $token, string $businessName, string $roleName, ?string $byName)
    {
        $this->afterCommit();

        $this->invite = [
            'business' => $businessName,
            'role' => $roleName,
            'by' => $byName,
            'name' => $invitation->name,
            'url' => config('saas.frontend_url').'/invite/'.$token,
            'expires' => $invitation->expires_at->format('d M Y'),
        ];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $i = $this->invite;

        return (new MailMessage)
            ->subject("You're invited to join {$i['business']}")
            ->greeting($i['name'] ? "Hello {$i['name']}," : 'Hello,')
            ->line(($i['by'] ? "{$i['by']} has invited you" : 'You have been invited').' to join **'.$i['business'].'** as **'.$i['role'].'**.')
            ->action('Accept invitation', $i['url'])
            ->line("This invitation expires on {$i['expires']}.")
            ->line('If you were not expecting this invitation, you can ignore this email.');
    }
}
