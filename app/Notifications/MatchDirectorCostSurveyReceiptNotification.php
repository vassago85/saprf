<?php

namespace App\Notifications;

use App\Models\MatchDirectorCostSurveyResponse;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Middleware\RateLimited;

/**
 * Receipt emailed to the respondent after they opt in on the confirmation
 * screen. Carries a short summary of what they submitted — no login
 * required to view it, since it mirrors what the respondent typed into
 * the public form themselves.
 */
class MatchDirectorCostSurveyReceiptNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly MatchDirectorCostSurveyResponse $response) {}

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

        $message = (new MailMessage)
            ->subject('Thanks — your SAPRF Match Director Cost Survey is in')
            ->greeting('Hi '.($response->respondent_name ?? 'there').',')
            ->line('Thanks for taking the time to complete the Match Director Cost Survey.')
            ->line('**Submitted:** '.($response->submitted_at?->format('Y-m-d H:i') ?? '—'))
            ->line('**Club:** '.($response->organisation ?? '—'))
            ->line('**Disciplines:** '.$this->disciplinesLabel($response->disciplines));

        $results = is_array($response->results) ? $response->results : [];
        $profiles = is_array($results['profiles'] ?? null) ? $results['profiles'] : [];
        foreach ($profiles as $format) {
            if (! is_array($format)) {
                continue;
            }
            foreach (($format['disciplines'] ?? []) as $code => $data) {
                if (! is_array($data)) {
                    continue;
                }
                $basis = (string) ($data['basis'] ?? 'not_started');
                $label = match ($basis) {
                    'actual' => 'Actual',
                    'estimated' => 'Estimated',
                    'na' => 'Not applicable',
                    default => 'Not answered',
                };
                $message->line('- '.($format['label'] ?? '—').' · '.$code.': '.$label);
            }
        }

        return $message
            ->line('You can still edit and resubmit your response from the same browser while the survey is open.')
            ->action('Open the survey', url(route('surveys.md-cost.show')))
            ->line('SAPRF — thanks for helping us understand what matches cost to run.');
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
