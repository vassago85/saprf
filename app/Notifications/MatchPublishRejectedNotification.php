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
 * creator) when ExCo rejects the request. The match stays as a draft
 * so the MD can read the reason, fix whatever ExCo flagged, and
 * resubmit from the workspace chrome.
 */
class MatchPublishRejectedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly MatchEvent $match,
        private readonly User $decider,
        private readonly string $reason,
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
            ->subject('Publish request declined: '.($match?->name ?? 'your match'))
            ->greeting('Hi '.$notifiable->name.',')
            ->line($this->decider->name.' (ExCo) has declined the publish request for **'.($match?->name ?? 'your match').'**.')
            ->line('**Reason:** '.$this->reason)
            ->line('The match is still a draft and is hidden from the public calendar. Make the changes ExCo asked for, then request to publish again from the match workspace.')
            ->action('Open the match workspace', route('matches.overview', $match));
    }
}
