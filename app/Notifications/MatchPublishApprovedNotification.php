<?php

namespace App\Notifications;

use App\Models\MatchEvent;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Middleware\RateLimited;

/**
 * Sent to the user who requested publication (falls back to the match
 * creator) once ExCo approves the request and the match transitions
 * from draft to open.
 */
class MatchPublishApprovedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly MatchEvent $match,
        private readonly User $approver,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function middleware(): array
    {
        return [new RateLimited('mail')];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $match = $this->match->fresh();

        return (new MailMessage)
            ->subject('Match published: '.($match?->name ?? 'your match'))
            ->greeting('Hi '.$notifiable->name.',')
            ->line($this->approver->name.' (ExCo) has approved **'.($match?->name ?? 'your match').'** for publication.')
            ->line('Entries are now open on the public calendar.')
            ->action('Open the match workspace', route('matches.overview', $match));
    }
}
