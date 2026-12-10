<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per Match Director Cost Survey submission (or in-progress draft).
 *
 * Deliberately standalone — no user relation. The survey is public, so
 * identity is captured only as the free-text `respondent_name` and
 * `organisation` the respondent typed in. Admins see those fields; nothing
 * else is linkable back to a SAPRF user record.
 *
 * @property int $id
 * @property string|null $submission_uuid
 * @property string|null $draft_token_hash
 * @property string|null $respondent_name
 * @property string|null $organisation
 * @property string $disciplines
 * @property string $status
 * @property array<string, mixed> $answers
 * @property array<string, mixed>|null $results
 * @property array<int, string>|null $issues
 * @property \Illuminate\Support\Carbon|null $submitted_at
 * @property string|null $ip_hash
 * @property string|null $user_agent
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 */
class MatchDirectorCostSurveyResponse extends Model
{
    protected $table = 'match_director_cost_survey_responses';

    protected $fillable = [
        'submission_uuid',
        'draft_token_hash',
        'respondent_name',
        'organisation',
        'disciplines',
        'status',
        'answers',
        'results',
        'issues',
        'submitted_at',
        'ip_hash',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'results' => 'array',
            'issues' => 'array',
            'submitted_at' => 'datetime',
        ];
    }

    public function isSubmitted(): bool
    {
        return $this->status === 'submitted' && $this->submitted_at !== null;
    }
}
