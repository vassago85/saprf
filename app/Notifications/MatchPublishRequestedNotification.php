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
 * Sent to every user on the `match_publish_notify_user_ids` setting
 * when an MD (or admin, owner) raises the ExCo publish request on a
 * draft match. Email-only: the ExCo workspace already has a sidebar
 * "Publish requests" page with a live badge for the in-app surface.
 */
class MatchPublishRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly MatchEvent $match,
        private readonly User $submitter,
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
        $date = $match?->match_date?->format('D, j M Y') ?? 'date TBC';
        $venue = trim((string) ($match?->venue_name ?: $match?->city ?: '')) ?: 'venue TBC';
        $fee = $match?->active_member_fee !== null
            ? 'R'.number_format((float) $match->active_member_fee, 2)
            : 'not set';

        return (new MailMessage)
            ->subject('Publish request: '.($match?->name ?? 'match'))
            ->greeting('Hi '.$notifiable->name.',')
            ->line($this->submitter->name.' has asked for ExCo approval to publish a match.')
            ->line('**Match:** '.($match?->name ?? '—'))
            ->line('**Date:** '.$date)
            ->line('**Venue:** '.$venue)
            ->line('**Active-member fee:** '.$fee)
            ->action('Review publish request', route('exco.match-publish-requests.index'))
            ->line('Approving opens entries immediately. Rejecting sends the match back to draft with your reason attached.');
    }
}
