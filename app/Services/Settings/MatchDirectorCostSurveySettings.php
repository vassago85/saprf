<?php

namespace App\Services\Settings;

use App\Services\SettingsService;
use Illuminate\Support\Carbon;

/**
 * Thin typed facade over the two site-settings keys the Match Director
 * Cost Survey needs:
 *
 *   - `md_cost_survey_close_date` — ISO date/datetime at which the public
 *     link should flip to a "survey closed" page. Blank == never closes.
 *   - `md_cost_survey_notification_email` — admin address that receives a
 *     notification on each new submission. Blank == notifications skipped.
 */
final class MatchDirectorCostSurveySettings
{
    public const KEY_CLOSE_DATE = 'md_cost_survey_close_date';

    public const KEY_NOTIFICATION_EMAIL = 'md_cost_survey_notification_email';

    public function __construct(private readonly SettingsService $settings) {}

    public function closesAt(): ?Carbon
    {
        $raw = trim((string) $this->settings->get(self::KEY_CLOSE_DATE, ''));
        if ($raw === '') {
            return null;
        }

        try {
            $datetime = Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }

        // If only a date was provided, treat it as the end of that day in
        // the app's timezone — a respondent stepping in at 11:55 PM on the
        // close date still counts.
        if (strlen($raw) === 10 /* YYYY-MM-DD */) {
            $datetime = $datetime->endOfDay();
        }

        return $datetime;
    }

    public function isClosed(?Carbon $at = null): bool
    {
        $closesAt = $this->closesAt();
        if ($closesAt === null) {
            return false;
        }
        $now = $at ?? Carbon::now();

        return $now->greaterThan($closesAt);
    }

    public function notificationEmail(): ?string
    {
        $raw = trim((string) $this->settings->get(self::KEY_NOTIFICATION_EMAIL, ''));

        return $raw !== '' && filter_var($raw, FILTER_VALIDATE_EMAIL) ? $raw : null;
    }
}
