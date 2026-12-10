<?php

namespace App\Notifications;

use App\Models\MatchDirectorCostSurveyResponse;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Middleware\RateLimited;

/**
 * Admin-facing notification fired when a match director submits (or
 * resubmits) the public cost survey. Delivered to the configurable
 * `md_cost_survey_notification_email` address from Site Settings.
 *
 * The brief wants name, club and province in the subject or body — we
 * put the first province we can find into the subject so the inbox
 * triage is possible at a glance.
 */
class MatchDirectorCostSurveySubmittedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly MatchDirectorCostSurveyResponse $response,
        private readonly bool $isResubmission = false,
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
        $response = $this->response;
        $province = $this->firstProvince() ?? 'province unspecified';
        $verb = $this->isResubmission ? 'updated' : 'submitted';

        $message = (new MailMessage)
            ->subject(sprintf(
                'MD cost survey %s: %s · %s · %s',
                $verb,
                $response->respondent_name ?? 'unnamed respondent',
                $response->organisation ?? 'unknown club',
                $province,
            ))
            ->greeting("Match director cost survey {$verb}")
            ->line('**Name:** '.($response->respondent_name ?? '—'))
            ->line('**Club:** '.($response->organisation ?? '—'))
            ->line('**Disciplines:** '.$this->disciplinesLabel($response->disciplines))
            ->line('**Province(s):** '.$this->provinceList())
            ->line('**Submitted at:** '.($response->submitted_at?->format('Y-m-d H:i') ?? '—'));

        $issues = is_array($response->issues) ? $response->issues : [];
        if ($issues !== []) {
            $message->line('---')->line('**Validation notes:**');
            foreach ($issues as $issue) {
                $message->line('- '.$issue);
            }
        }

        return $message
            ->action('Open response', url(route('admin.md-cost-surveys.show', $response)))
            ->line('Admins can list and export all responses from the SAPRF admin dashboard.');
    }

    private function firstProvince(): ?string
    {
        $results = is_array($this->response->results) ? $this->response->results : [];
        $profiles = is_array($results['profiles'] ?? null) ? $results['profiles'] : [];
        foreach ($profiles as $format) {
            if (! is_array($format)) {
                continue;
            }
            foreach (($format['disciplines'] ?? []) as $data) {
                if (is_array($data) && ! empty($data['province'])) {
                    return (string) $data['province'];
                }
            }
        }

        return null;
    }

    private function provinceList(): string
    {
        $results = is_array($this->response->results) ? $this->response->results : [];
        $profiles = is_array($results['profiles'] ?? null) ? $results['profiles'] : [];
        $set = [];
        foreach ($profiles as $format) {
            if (! is_array($format)) {
                continue;
            }
            foreach (($format['disciplines'] ?? []) as $data) {
                if (is_array($data) && ! empty($data['province'])) {
                    $set[(string) $data['province']] = true;
                }
            }
        }

        return $set === [] ? '—' : implode(', ', array_keys($set));
    }

    private function disciplinesLabel(string $disciplines): string
    {
        return match ($disciplines) {
            'both' => 'CF + PR22',
            'PR22' => 'PR22',
            default => 'CF',
        };
    }
}
