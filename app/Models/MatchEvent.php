<?php

namespace App\Models;

use App\Enums\MatchPublishStatus;
use App\Enums\MatchStage;
use App\Services\MembershipValidationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class MatchEvent extends Model
{
    protected $table = 'matches';

    protected $appends = ['is_featured'];

    protected $fillable = [
        'name',
        'slug',
        'match_type',
        'series_level',
        'is_sa_championships',
        'series',
        'season',
        'province_id',
        'club_id',
        'venue_name',
        'venue_location',
        'venue_details',
        'schedule_json',
        'squadding_json',
        'squad_draft',
        'attachments_json',
        'city',
        'match_director',
        'match_director_contact',
        'show_md_contact_publicly',
        'whatsapp_invite_url',
        'description',
        'banner_path',
        'poster_path',
        'match_date',
        'match_end_date',
        'registration_open_date',
        'registration_close_date',
        'registration_close_notified_at',
        'status',
        'scores_finalized_at',
        'scores_finalized_by',
        'scores_finalized_notified_at',
        'walkin_fees_acknowledged_at',
        'walkin_fees_acknowledged_by',
        'survey_invites_sent_at',
        'survey_report_sent_at',
        'created_by',
        'active_member_fee',
        'non_member_fee',
        'lapsed_member_fee',
        'junior_fee',
        'club_entry_fee',
        'club_entry_enabled',
        'registration_method',
        'external_registration_url',
        'platform_fee_type',
        'platform_fee_value',
        'saprf_fee_type',
        'saprf_fee_value',
        'max_competitors',
        'estimated_shooters',
        'waitlist_enabled',
        'published',
        'publish_status',
        'publish_requested_by',
        'publish_requested_at',
        'publish_decided_by',
        'publish_decided_at',
        'publish_rejection_reason',
        'also_counts_for_provincial',
        'everyone_counts',
        'impact_match_id',
        'impact_live_sync',
        'impact_live_synced_at',
        'impact_live_ended_at',
        'impact_live_error',
        'impact_live_unmatched',
        'impact_live_name_map',
        'impact_stage_days',
        'source_national_match_id',
        'provincial_stage_columns',
    ];

    protected function casts(): array
    {
        return [
            'match_date' => 'date',
            'match_end_date' => 'date',
            'registration_open_date' => 'date',
            'registration_close_date' => 'date',
            'registration_close_notified_at' => 'datetime',
            'scores_finalized_at' => 'datetime',
            'scores_finalized_notified_at' => 'datetime',
            'walkin_fees_acknowledged_at' => 'datetime',
            'survey_invites_sent_at' => 'datetime',
            'survey_report_sent_at' => 'datetime',
            'active_member_fee' => 'decimal:2',
            'non_member_fee' => 'decimal:2',
            'lapsed_member_fee' => 'decimal:2',
            'junior_fee' => 'decimal:2',
            'club_entry_fee' => 'decimal:2',
            'club_entry_enabled' => 'boolean',
            'platform_fee_value' => 'decimal:2',
            'saprf_fee_value' => 'decimal:2',
            'max_competitors' => 'integer',
            'estimated_shooters' => 'integer',
            'waitlist_enabled' => 'boolean',
            'published' => 'boolean',
            'publish_status' => MatchPublishStatus::class,
            'publish_requested_at' => 'datetime',
            'publish_decided_at' => 'datetime',
            'is_sa_championships' => 'boolean',
            'also_counts_for_provincial' => 'boolean',
            'everyone_counts' => 'boolean',
            'impact_match_id' => 'integer',
            'impact_live_sync' => 'boolean',
            'impact_live_synced_at' => 'datetime',
            'impact_live_ended_at' => 'datetime',
            'impact_live_unmatched' => 'array',
            'impact_live_name_map' => 'array',
            'impact_stage_days' => 'array',
            // Phase 3.3: structured match-day details. Each JSON blob is
            // optional and the UI only renders cards when its payload is
            // non-empty — see the matching accessors below for shape.
            'schedule_json' => 'array',
            'squadding_json' => 'array',
            'squad_draft' => 'array',
            'attachments_json' => 'array',
            // Phase 3.4: default-false privacy guard for the MD phone.
            'show_md_contact_publicly' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (MatchEvent $match) {
            $match->slug = Str::slug($match->name).'-'.Str::random(5);
        });

        static::saving(function (MatchEvent $match) {
            $match->published = $match->status !== 'draft';

            // If the MD edits anything the approver cared about while the
            // request is still pending, drop the request back to
            // not_submitted so ExCo isn't reviewing a stale snapshot. The
            // MD has to click "Request to publish" again for a re-review.
            //
            // Scope: user-visible, approver-relevant fields only. Things
            // like score imports, payout state, or internal flags do not
            // invalidate a pending request.
            if ($match->exists
                && $match->publish_status === MatchPublishStatus::Pending
                && $match->isDirty(self::PUBLISH_REVIEW_FIELDS)
                // The approve action itself flips status to `open` on
                // the same save — don't fight that.
                && ! $match->isDirty('status')
            ) {
                $match->publish_status = MatchPublishStatus::NotSubmitted;
                $match->publish_requested_by = null;
                $match->publish_requested_at = null;
                $match->publish_rejection_reason = null;
            }
        });
    }

    /**
     * Fields whose change invalidates a pending publish request. See the
     * `saving` hook above. Deliberately narrow: approver cares about what
     * the match *looks like* (name, date, venue, headline fees, MD), not
     * about internal plumbing (Impact IDs, poster/banner swaps, cached
     * registration-notified stamps).
     */
    public const PUBLISH_REVIEW_FIELDS = [
        'name',
        'match_date',
        'match_end_date',
        'match_type',
        'series',
        'series_level',
        'venue_name',
        'venue_location',
        'city',
        'club_id',
        'match_director',
        'match_director_contact',
        'registration_open_date',
        'registration_close_date',
        'active_member_fee',
        'club_entry_fee',
        'registration_method',
        'external_registration_url',
    ];

    /**
     * Only official WhatsApp group invite links are stored. Trailing slash is
     * allowed so directors can paste either form of the share URL.
     *
     * @return list<string>
     */
    public static function whatsappInviteUrlRules(): array
    {
        return [
            'nullable',
            'string',
            'max:255',
            'regex:/^https:\/\/chat\.whatsapp\.com\/[A-Za-z0-9_-]+\/?$/',
        ];
    }

    public function whatsappInviteUrl(): ?string
    {
        $url = $this->whatsapp_invite_url;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function hasWhatsappInvite(): bool
    {
        return $this->whatsappInviteUrl() !== null;
    }

    // ── Relationships ──

    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /**
     * The host club for a `club_only` or `club_provincial` match. Null on
     * every other level, and null on legacy club rows (the column did not
     * exist when they were created) — the entry gate skips the host-club
     * check while this is null.
     */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publishRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'publish_requested_by');
    }

    public function publishDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'publish_decided_by');
    }

    /**
     * The user who should be notified of the ExCo decision on this
     * match's publish request. That's the submitter (so a delegated
     * admin who submitted on an MD's behalf also gets the yes/no), with
     * the creator as a fallback for historical rows that have no
     * requester stamped — grandfathered approved matches, mostly.
     */
    public function publishDecisionRecipient(): ?User
    {
        return $this->publishRequester ?? $this->creator;
    }

    public function isPendingPublishApproval(): bool
    {
        return $this->publish_status === MatchPublishStatus::Pending;
    }

    public function wasPublishRejected(): bool
    {
        return $this->publish_status === MatchPublishStatus::Rejected;
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(MatchRegistration::class, 'match_id');
    }

    public function scoreImports(): HasMany
    {
        return $this->hasMany(ScoreImport::class, 'match_id');
    }

    public function scores(): HasMany
    {
        return $this->hasMany(Score::class, 'match_id');
    }

    /**
     * When this match is a Day-1 provincial sibling, the 2-day national it came from.
     */
    public function sourceNationalMatch(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_national_match_id');
    }

    /**
     * The match that holds the paid entry.
     *
     * Day 1 of a 2-day national is the provincial result, but the shooter
     * paid once, on the national. Score imports and the link picker read
     * that entry (and its division) instead of a second provincial entry.
     */
    public function paidEntryMatch(): self
    {
        if ($this->source_national_match_id === null) {
            return $this;
        }

        return $this->sourceNationalMatch ?? $this;
    }

    /**
     * Day-1 provincial sibling created from this 2-day national (at most one).
     */
    public function provincialDay1Match(): HasOne
    {
        return $this->hasOne(self::class, 'source_national_match_id');
    }

    public function divisions(): BelongsToMany
    {
        return $this->belongsToMany(Division::class, 'match_division', 'match_id', 'division_id');
    }

    /**
     * Divisions a shooter may enter for this match: the divisions explicitly
     * assigned to the match, falling back to every active division when none
     * have been configured.
     *
     * @return Collection<int, Division>
     */
    public function availableDivisions(): Collection
    {
        $divisions = $this->divisions()
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        return $divisions->isNotEmpty()
            ? $divisions
            : Division::query()->active()->ordered()->get();
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(MatchExpense::class, 'match_id');
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(MatchAnnouncement::class, 'match_id');
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class, 'match_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scoresFinalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scores_finalized_by');
    }

    // ── Score finalisation ──

    /**
     * Whether the MD has explicitly marked the scores for this match as
     * complete (names checked, entries reconciled). Independent of
     * `status === 'completed'` — the status flag can move automatically
     * after a successful import or payout request without the MD
     * confirming the scores are actually final.
     */
    public function scoresAreFinalized(): bool
    {
        return $this->scores_finalized_at !== null;
    }

    // ── Computed Accessors ──

    /**
     * Display name for the match director. Returns the confirmed MD name, or
     * null when none is set. We intentionally do NOT fall back to the account
     * that created the match: console seeds and staff accounts (e.g. "SAPRF
     * Developer", "SAPRF Admin") would otherwise bleed onto every un-staffed
     * card as if they were directing the event. Placeholder tokens the seeds
     * use ("To be confirmed", "TBC", "TBD") also resolve to null so the card
     * can simply hide the MD line until a real director is assigned.
     */
    protected function directorName(): Attribute
    {
        return Attribute::get(function (): ?string {
            $raw = is_string($this->match_director) ? trim($this->match_director) : '';
            if ($raw === '') {
                return null;
            }

            $placeholders = ['to be confirmed', 'tbc', 'tbd', 'n/a', 'na'];
            if (in_array(mb_strtolower($raw), $placeholders, true)) {
                return null;
            }

            return $raw;
        });
    }

    /**
     * Phase 3.4: decide whether the MD phone number is safe to render for
     * the given viewer. Admins and the owning MD always see it; everyone
     * else only sees it when the MD has explicitly opted-in with
     * `show_md_contact_publicly`. A null or anonymous viewer gets the
     * public-opt-in rule applied with no owner-override.
     */
    public function canShowDirectorContactTo(?User $viewer): bool
    {
        if (! filled($this->match_director_contact)) {
            return false;
        }

        if ($viewer !== null) {
            if ($viewer->hasRole('admin')) {
                return true;
            }
            if ($this->created_by !== null && (int) $this->created_by === (int) $viewer->id) {
                return true;
            }
        }

        return (bool) $this->show_md_contact_publicly;
    }

    /**
     * Phase 3.3: normalise the schedule JSON into an ordered list of
     * `{time, label}` rows. Empty rows are dropped so the UI card is
     * only rendered when at least one real line is present.
     */
    protected function scheduleItems(): Attribute
    {
        return Attribute::get(function (): array {
            $raw = $this->schedule_json ?? [];
            if (! is_array($raw)) {
                return [];
            }

            return collect($raw)
                ->map(fn ($row) => is_array($row) ? [
                    'time' => isset($row['time']) ? trim((string) $row['time']) : '',
                    'label' => isset($row['label']) ? trim((string) $row['label']) : '',
                ] : null)
                ->filter(fn ($row) => $row !== null && ($row['time'] !== '' || $row['label'] !== ''))
                ->values()
                ->all();
        });
    }

    /**
     * Phase 3.3: squadding list — each entry is `{squad_name, members[]}`.
     * Members is a free-form list of strings (names, member numbers, free
     * text) so match directors aren't forced to pre-match-register everyone.
     */
    protected function squaddingItems(): Attribute
    {
        return Attribute::get(function (): array {
            $raw = $this->squadding_json ?? [];
            if (! is_array($raw)) {
                return [];
            }

            return collect($raw)
                ->map(function ($row) {
                    if (! is_array($row)) {
                        return null;
                    }
                    $members = isset($row['members']) && is_array($row['members'])
                        ? collect($row['members'])->map(fn ($m) => trim((string) $m))->filter()->values()->all()
                        : [];

                    return [
                        'squad_name' => isset($row['squad_name']) ? trim((string) $row['squad_name']) : '',
                        'members' => $members,
                    ];
                })
                ->filter(fn ($row) => $row !== null && ($row['squad_name'] !== '' || ! empty($row['members'])))
                ->values()
                ->all();
        });
    }

    /**
     * Phase 3.3: attachments list — each `{label, url}` is validated at
     * form-boundary; here we just drop empties and leave URL rendering
     * to the view (which already escapes).
     */
    protected function attachmentItems(): Attribute
    {
        return Attribute::get(function (): array {
            $raw = $this->attachments_json ?? [];
            if (! is_array($raw)) {
                return [];
            }

            return collect($raw)
                ->map(fn ($row) => is_array($row) ? [
                    'label' => isset($row['label']) ? trim((string) $row['label']) : '',
                    'url' => isset($row['url']) ? trim((string) $row['url']) : '',
                ] : null)
                ->filter(fn ($row) => $row !== null && $row['url'] !== '')
                ->values()
                ->all();
        });
    }

    protected function registrationStatus(): Attribute
    {
        return Attribute::get(function () {
            if ($this->status === 'cancelled') {
                return 'cancelled';
            }
            if ($this->status === 'completed') {
                return 'closed';
            }
            if (! $this->hasRequiredSetup()) {
                return 'setup_incomplete';
            }
            if ($this->registration_close_date && $this->registration_close_date->isPast()) {
                return 'closed';
            }
            // A match with a future opening date is "pre-open" — entries have
            // not started yet. Takes priority over the capacity check (a cap
            // isn't meaningful before entries are open) but sits below the
            // terminal states above, so a manual cancellation / completed /
            // past-close still wins. isRegistrationOpen()/isWaitlistOpen()
            // both derive from this accessor and continue to return false
            // in the upcoming state — the entry-form gate is unchanged.
            if ($this->registration_open_date && $this->registration_open_date->isFuture()) {
                return 'upcoming';
            }
            if ($this->isFull()) {
                return $this->waitlist_enabled ? 'waitlist' : 'full';
            }
            if ($this->status === 'open' && $this->published) {
                return 'open';
            }

            return 'closed';
        });
    }

    protected function availableSlots(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->max_competitors) {
                return null;
            }

            $confirmed = $this->registrations()
                ->whereIn('registration_status', ['confirmed', 'pending'])
                ->count();

            return max(0, $this->max_competitors - $confirmed);
        });
    }

    protected function formattedDate(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->match_date) {
                return '';
            }

            if ($this->match_end_date && ! $this->match_end_date->isSameDay($this->match_date)) {
                if ($this->match_date->month === $this->match_end_date->month) {
                    return $this->match_date->format('j').'–'.$this->match_end_date->format('j M Y');
                }

                return $this->match_date->format('j M').' – '.$this->match_end_date->format('j M Y');
            }

            return $this->match_date->format('D, j M Y');
        });
    }

    public function isMultiDay(): bool
    {
        return $this->match_end_date && ! $this->match_end_date->isSameDay($this->match_date);
    }

    /**
     * A two-day national, including the championship stored as a final.
     * Day 1 of either is its own provincial match. The parent keeps its level,
     * so a championship stays a final and is not counted twice.
     */
    public function isTwoDayNational(): bool
    {
        return $this->isMultiDay() && in_array($this->series_level, ['national', 'final'], true);
    }

    /**
     * Find or create the provincial Day-1 sibling used so day-1 totals from a
     * 2-day national or championship feed shooter logs and provincial standings
     * without dual-counting the parent match.
     */
    public function findOrCreateProvincialDay1Sibling(): self
    {
        if (! $this->isTwoDayNational()) {
            throw new \InvalidArgumentException(
                'Provincial Day-1 siblings can only be created from a 2-day national or championship.'
            );
        }

        $existing = $this->provincialDay1Match;
        if ($existing) {
            return $existing;
        }

        return self::create([
            'name' => $this->name.' — Provincial (Day 1)',
            'match_type' => $this->match_type,
            'series' => $this->series,
            'series_level' => 'provincial',
            'season' => $this->season,
            'province_id' => $this->province_id,
            'venue_name' => $this->venue_name,
            'venue_location' => $this->venue_location,
            'city' => $this->city,
            'match_director' => $this->match_director,
            'match_director_contact' => $this->match_director_contact,
            'match_date' => $this->match_date,
            'match_end_date' => null,
            'status' => 'completed',
            'created_by' => $this->created_by,
            'published' => true,
            // Membership check applies as normal. Historically this defaulted
            // to `true` while the old SAPRF site was still in the migration
            // window — day-1 CSVs arrived with a mix of expired / never-
            // registered members whose current-platform membership rows
            // hadn't been backfilled yet, so we blanket-accepted every
            // shooter to avoid demoting scores whose "lapsed" status was
            // actually just a data-migration gap. That window is closed:
            // the old site is retired and everyone with a real membership
            // has a live record here. Flip an individual match back on via
            // the match edit page if a specific import genuinely needs it.
            'everyone_counts' => false,
            'also_counts_for_provincial' => false,
            'source_national_match_id' => $this->id,
            'description' => 'Day-1 provincial results from the linked 2-day national. Counts toward provincial standings and shooter logs.',
            'active_member_fee' => $this->active_member_fee ?? 0,
            'non_member_fee' => $this->non_member_fee ?? 0,
            'lapsed_member_fee' => $this->lapsed_member_fee ?? 0,
            'junior_fee' => $this->junior_fee,
        ]);
    }

    protected function locationDisplay(): Attribute
    {
        return Attribute::get(function () {
            $cityPart = $this->city ?: $this->venue_location;
            $provinceName = $this->province?->name;

            if (! $cityPart && ! $provinceName) {
                return '';
            }

            if ($provinceName && $cityPart && str_contains($cityPart, $provinceName)) {
                return $cityPart;
            }

            return implode(', ', array_filter([$cityPart, $provinceName]));
        });
    }

    // ── Helper Methods ──

    public function isFull(): bool
    {
        if (! $this->max_competitors) {
            return false;
        }

        return $this->registrations()
            ->whereIn('registration_status', ['confirmed', 'pending'])
            ->count() >= $this->max_competitors;
    }

    /**
     * A match only accepts sign-ups once it is fully set up: a named match
     * director and a configured entry fee. A NULL fee means "not set yet"
     * (stays closed); R0 is a valid free match and passes this check.
     */
    public function hasRequiredSetup(): bool
    {
        return filled($this->match_director) && $this->active_member_fee !== null;
    }

    /**
     * Club-hosted and provincial matches may offer a club-entry price:
     * non-members pay the match-director-set club price (or the active-member
     * fee when no club price is set) with no non-member surcharge.
     *
     * On a provincial or club_provincial the same flag is the permission to
     * enter. It is off by default, and club members cannot register until
     * the match director turns it on. On a club_only match the flag only
     * chooses the price — the host-club check (not this flag) controls who
     * can enter. Nationals, finals, and internationals ignore the flag and
     * keep the non-member surcharge.
     */
    public function supportsClubEntry(): bool
    {
        return in_array(
            $this->series_level,
            ['club_only', 'club_provincial', 'provincial'],
            true,
        ) && (bool) $this->club_entry_enabled;
    }

    /**
     * Whether the match is hosted by a specific club. Both `club_only` and
     * `club_provincial` are club-hosted; only `club_only` restricts entry to
     * that club's members.
     */
    public function isClubHosted(): bool
    {
        return in_array($this->series_level, ['club_only', 'club_provincial'], true);
    }

    /**
     * Whether a score on this match feeds the provincial season log.
     * `provincial` and `club_provincial` do; `club_only` (and everything
     * else) does not.
     */
    public function countsOnProvincialLog(): bool
    {
        return in_array($this->series_level, ['provincial', 'club_provincial'], true);
    }

    /**
     * On an external match the shooter still creates an entry here, then is
     * sent to the club's own registration URL. PayFast and entry credit are
     * skipped — the club collects the fee off-platform and the MD marks the
     * entry paid by hand once the money arrives.
     */
    public function usesExternalRegistration(): bool
    {
        return $this->registration_method === 'external'
            && filled($this->external_registration_url);
    }

    /**
     * Full SAPRF members can always enter a provincial. Club members can
     * enter only when the match director has allowed them. Other series
     * levels are not gated here.
     */
    public function allowsShooter(?User $user): bool
    {
        return app(MembershipValidationService::class)->mayEnterMatch($this, $user);
    }

    public function isRegistrationOpen(): bool
    {
        return $this->registration_status === 'open';
    }

    /**
     * Staff who can edit this match may still book a shooter after entries
     * have closed. The entry is a normal unpaid registration, so the shooter
     * still has to pay. Completed, cancelled, draft, and unpublished matches
     * stay closed.
     */
    public function staffMayEnterDespiteClosedRegistration(?User $actor): bool
    {
        if ($actor === null || ! $actor->can('update', $this)) {
            return false;
        }

        if (in_array($this->status, ['completed', 'cancelled', 'draft'], true) || ! $this->published) {
            return false;
        }

        return $this->registration_status === 'closed';
    }

    /**
     * Entries are finished: the match was closed, registration's close
     * date has passed, or the match date itself is in the past. A draft
     * or a cancelled match is not a payout candidate.
     */
    public function registrationsAreClosed(): bool
    {
        if (in_array($this->status, ['draft', 'cancelled'], true)) {
            return false;
        }

        if (in_array($this->status, ['closed', 'completed'], true)) {
            return true;
        }

        return ($this->registration_close_date !== null && $this->registration_close_date->isPast())
            || ($this->match_date !== null && $this->match_date->isPast());
    }

    /**
     * Match day has arrived (today is the start date, or later).
     * A match with no date is treated as already started so it keeps a
     * single full payout instead of a before-match slot that never closes.
     */
    public function matchDayHasArrived(): bool
    {
        if ($this->match_date === null) {
            return true;
        }

        return $this->match_date->copy()->startOfDay()->lte(now()->startOfDay());
    }

    /**
     * Match-director payouts already raised for this match.
     *
     * @return Collection<int, Payout>
     */
    public function mdPayouts(): Collection
    {
        $payouts = $this->relationLoaded('payouts')
            ? $this->payouts
            : $this->payouts()->get();

        return $payouts->where('payee_type', 'match_director')->values();
    }

    /**
     * The payout slot that can be requested right now.
     *
     * One before the match starts, one from match day onward. A payout
     * raised before this split has no phase and counts as the before-match
     * payout, so the post-match slot stays open for entries that pay later.
     * Two payouts is the cap.
     *
     * @return 'before_match'|'after_match'|null
     */
    public function openMdPayoutPhase(): ?string
    {
        $payouts = $this->mdPayouts();

        if ($payouts->count() >= 2) {
            return null;
        }

        $taken = $payouts->map(function (Payout $payout) {
            return $payout->payout_phase === 'after_match' ? 'after_match' : 'before_match';
        })->unique();

        if (! $this->matchDayHasArrived()) {
            return $taken->contains('before_match') ? null : 'before_match';
        }

        return $taken->contains('after_match') ? null : 'after_match';
    }

    public function hasBeforeMatchPayout(): bool
    {
        return $this->mdPayouts()->contains(function (Payout $payout) {
            return $payout->payout_phase !== 'after_match';
        });
    }

    public function mdPayoutRequestBlockReason(): string
    {
        if (! $this->matchDayHasArrived() && $this->hasBeforeMatchPayout()) {
            return 'The before-match payout is already requested. The post-match payout opens on match day, for entries that pay after this one.';
        }

        return 'This match already has its before-match and post-match payouts.';
    }

    /**
     * Walk-ins the director still has to score. They are not in a payout
     * raised before that score lands, so the levies open as a negative
     * on the next payout.
     *
     * @return Collection<int, MatchRegistration>
     */
    public function walkInsNeedingScores(): Collection
    {
        $scoredUserIds = $this->scores()->whereNotNull('user_id')->pluck('user_id');

        return $this->registrations()
            ->where('registration_source', 'walk_in')
            ->where(function (Builder $query) {
                $query->whereNull('registration_status')
                    ->orWhere('registration_status', '!=', 'cancelled');
            })
            ->orderBy('shooter_name')
            ->get()
            ->filter(fn (MatchRegistration $registration) => $registration->user_id === null
                || ! $scoredUserIds->contains($registration->user_id))
            ->values();
    }

    /**
     * Every active walk-in on this match (regardless of whether a score has
     * landed yet). Used by the wizard's "agree walk-ins" step so the MD
     * sees exactly which rows are going to be deducted from the payout.
     *
     * @return Collection<int, MatchRegistration>
     */
    public function walkInRegistrations(): Collection
    {
        return $this->registrations()
            ->where('registration_source', 'walk_in')
            ->where(function (Builder $query) {
                $query->whereNull('registration_status')
                    ->orWhere('registration_status', '!=', 'cancelled');
            })
            ->with(['user:id,name', 'division:id,name'])
            ->orderBy('shooter_name')
            ->get();
    }

    public function walkinFeesAcknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'walkin_fees_acknowledged_by');
    }

    /**
     * The MD has ticked the "I agree the platform fee and SAPRF levy come
     * off my payout for these walk-ins" box on the wizard. Adding a new
     * walk-in after that point clears both columns (see
     * WalkInRegistrationService) so the MD re-confirms the fresh total.
     */
    public function walkInFeesAreAcknowledged(): bool
    {
        return $this->walkin_fees_acknowledged_at !== null;
    }

    public function isWaitlistOpen(): bool
    {
        return $this->registration_status === 'waitlist';
    }

    public function confirmedRegistrationCount(): int
    {
        return $this->registrations()
            ->whereIn('registration_status', ['confirmed', 'pending'])
            ->count();
    }

    public function bannerUrl(): ?string
    {
        if (! $this->banner_path) {
            return null;
        }

        return asset('storage/'.$this->banner_path);
    }

    /**
     * Full vertical flyer for the match page. Prefer this over the wide
     * listing banner when presenting the complete promotional graphic.
     */
    public function posterUrl(): ?string
    {
        if (! $this->poster_path) {
            return null;
        }

        return asset('storage/'.$this->poster_path);
    }

    /**
     * Image used on public event cards / wide heroes. Falls back to the
     * poster only when no dedicated listing crop was uploaded.
     */
    public function listingImageUrl(): ?string
    {
        return $this->bannerUrl() ?? $this->posterUrl();
    }

    /**
     * Short label for a subtle strip on the listing image — e.g. "2-Day Championship".
     * Returns null for ordinary club matches so the overlay stays rare.
     */
    public function listingCaption(): ?string
    {
        $level = match ($this->series_level) {
            'final' => 'Championship',
            'national' => 'National',
            'international' => 'International',
            default => null,
        };

        if ($level === null) {
            return null;
        }

        return $this->isMultiDay() ? "2-Day {$level}" : $level;
    }

    public function userRegistration(?User $user): ?MatchRegistration
    {
        if (! $user) {
            return null;
        }

        return $this->registrations()
            ->where('user_id', $user->id)
            ->whereNotIn('registration_status', ['cancelled'])
            ->first();
    }

    // ── Query Scopes ──

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('published', true)->where('status', '!=', 'draft');
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('match_date', '>=', now()->startOfDay())
                ->orWhere(function (Builder $q2) {
                    $q2->whereNotNull('match_end_date')
                        ->where('match_end_date', '>=', now()->startOfDay());
                });
        })->where(function (Builder $q) {
            $q->whereIn('status', ['open', 'closed', 'draft', 'cancelled'])
                ->orWhere(function (Builder $q2) {
                    // Paid out, but the scores are not confirmed and Impact
                    // is still being pulled. Keep it with the matches still on.
                    $q2->where('status', 'completed')
                        ->whereNull('scores_finalized_at')
                        ->where('impact_live_sync', true)
                        ->whereNotNull('impact_match_id')
                        ->whereNull('impact_live_ended_at');
                });
        });
    }

    /**
     * Matches that fall on today — the start date is on or before today, and
     * the effective end (match_end_date, else match_date) is still today or
     * later. Used on the homepage "Live now" block. Open, closed, or a
     * completed match whose scores are not confirmed yet — a payout does
     * not take a 2-day national off this list while it is still being shot.
     */
    public function scopeLive(Builder $query): Builder
    {
        $today = now()->startOfDay()->toDateString();

        // whereDate, not a raw compare: SQLite stores date casts as
        // "Y-m-d H:i:s", so match_date <= '2026-10-28' misses a match on today.
        return $query->where(function (Builder $q) {
            $q->whereIn('status', ['open', 'closed'])
                ->orWhere(function (Builder $q2) {
                    // A payout can set status to completed while the match
                    // is still being shot. Keep it on the live board until
                    // the scores are actually confirmed.
                    $q2->where('status', 'completed')
                        ->whereNull('scores_finalized_at')
                        ->where('impact_live_sync', true)
                        ->whereNotNull('impact_match_id')
                        ->whereNull('impact_live_ended_at');
                });
        })
            ->whereDate('match_date', '<=', $today)
            ->where(function (Builder $q) use ($today) {
                $q->where(function (Builder $q2) use ($today) {
                    $q2->whereNull('match_end_date')
                        ->whereDate('match_date', $today);
                })->orWhere(function (Builder $q2) use ($today) {
                    $q2->whereNotNull('match_end_date')
                        ->whereDate('match_end_date', '>=', $today);
                });
            });
    }

    /**
     * Matches the scheduler should pull from Impact: on today, sync switched
     * on, an Impact id saved, and Impact has not already marked it finished.
     */
    public function scopeDueForImpactLiveSync(Builder $query): Builder
    {
        $today = now()->startOfDay()->toDateString();

        // whereDate, not a raw equality: SQLite stores date casts as
        // "Y-m-d H:i:s", so match_date = '2026-10-28' would miss them.
        // MariaDB DATE columns compare the same way through whereDate.
        return $query->where(function (Builder $q) {
            $q->whereIn('status', ['open', 'closed'])
                ->orWhere(function (Builder $q2) {
                    $q2->where('status', 'completed')
                        ->whereNull('scores_finalized_at');
                });
        })
            ->whereDate('match_date', '<=', $today)
            ->where(function (Builder $q) use ($today) {
                $q->where(function (Builder $q2) use ($today) {
                    $q2->whereNull('match_end_date')
                        ->whereDate('match_date', $today);
                })->orWhere(function (Builder $q2) use ($today) {
                    $q2->whereNotNull('match_end_date')
                        ->whereDate('match_end_date', '>=', $today);
                });
            })
            ->where('impact_live_sync', true)
            ->whereNotNull('impact_match_id')
            ->whereNull('impact_live_ended_at');
    }

    public function isDueForImpactLiveSync(): bool
    {
        if (! $this->impact_live_sync || ! $this->impact_match_id || $this->impact_live_ended_at !== null) {
            return false;
        }

        $stillShooting = in_array($this->status, ['open', 'closed'], true)
            || ($this->status === 'completed' && ! $this->scoresAreFinalized());

        if (! $stillShooting || $this->match_date === null) {
            return false;
        }

        $today = now()->startOfDay();
        if ($this->match_date->gt($today)) {
            return false;
        }

        $end = $this->match_end_date ?? $this->match_date;

        if ($this->match_end_date === null) {
            return $this->match_date->isSameDay($today);
        }

        return $end->gte($today);
    }

    public function scopePast(Builder $query): Builder
    {
        // Cancelled matches never belong under Results — they can still appear
        // on Upcoming while the date is in the future, then drop off entirely.
        return $query->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) {
                $q->where(function (Builder $q2) {
                    $q2->whereNull('match_end_date')
                        ->where('match_date', '<', now()->startOfDay());
                })->orWhere(function (Builder $q2) {
                    $q2->whereNotNull('match_end_date')
                        ->where('match_end_date', '<', now()->startOfDay());
                })->orWhere(function (Builder $q2) {
                    // A completed match is a result, unless Impact is still
                    // being pulled and the scores have not been confirmed.
                    // That is a payout taken while the match is on the range.
                    $q2->where('status', 'completed')
                        ->where(function (Builder $q3) {
                            $q3->whereNotNull('scores_finalized_at')
                                ->orWhere('impact_live_sync', false)
                                ->orWhereNull('impact_match_id')
                                ->orWhereNotNull('impact_live_ended_at');
                        });
                });
            });
    }

    public function scopeFeatured(Builder $query): Builder
    {
        $ids = static::nextUpcomingNationalIds();

        return $query->whereIn('id', $ids);
    }

    protected static ?array $featuredIdsCache = null;

    /**
     * Returns the IDs of the next upcoming national for each series (PRS + PR22).
     * Cached per request to avoid repeated queries when rendering card lists.
     */
    public static function nextUpcomingNationalIds(): array
    {
        if (static::$featuredIdsCache !== null) {
            return static::$featuredIdsCache;
        }

        $ids = [];

        foreach (['PRS', 'PR22'] as $series) {
            $match = static::query()
                ->published()
                ->where('match_type', $series)
                ->whereIn('series_level', ['national', 'final'])
                ->where(function (Builder $q) {
                    $q->where('match_date', '>=', now()->startOfDay())
                        ->orWhere(function (Builder $q2) {
                            $q2->whereNotNull('match_end_date')
                                ->where('match_end_date', '>=', now()->startOfDay());
                        });
                })
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->orderBy('match_date')
                ->first(['id']);

            if ($match) {
                $ids[] = $match->id;
            }
        }

        return static::$featuredIdsCache = $ids;
    }

    public static function clearFeaturedCache(): void
    {
        static::$featuredIdsCache = null;
    }

    public function getIsFeaturedAttribute(): bool
    {
        return in_array($this->id, static::nextUpcomingNationalIds());
    }

    public function scopeForDiscipline(Builder $query, ?string $discipline): Builder
    {
        return $discipline ? $query->where('match_type', $discipline) : $query;
    }

    public function scopeForLevel(Builder $query, ?string $level): Builder
    {
        return $level ? $query->where('series_level', $level) : $query;
    }

    public function scopeForProvince(Builder $query, ?int $provinceId): Builder
    {
        return $provinceId ? $query->where('province_id', $provinceId) : $query;
    }

    public function scopeForStatus(Builder $query, ?string $status): Builder
    {
        if (! $status) {
            return $query;
        }

        return match ($status) {
            'open' => $query->where('status', 'open'),
            'closed' => $query->where('status', 'closed'),
            'completed' => $query->where('status', 'completed'),
            'cancelled' => $query->where('status', 'cancelled'),
            'upcoming' => $query->upcoming(),
            'past' => $query->past(),
            default => $query,
        };
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (! $term) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term) {
            $q->where('name', 'like', "%{$term}%")
                ->orWhere('venue_name', 'like', "%{$term}%")
                ->orWhere('venue_location', 'like', "%{$term}%")
                ->orWhere('city', 'like', "%{$term}%");
        });
    }

    // ── Workspace stage + next-action ──

    /**
     * Current lifecycle stage of the match, derived from existing columns
     * (no new persisted status). Signals used:
     *
     *   - Draft:          status === 'draft' or hasRequiredSetup() === false
     *   - EntriesOpen:    published and (status === 'open' or registration
     *                     not yet closed) and no score import exists
     *   - EntriesClosed:  entries closed by date/status, no score import yet
     *   - Scores:         at least one score import on the match
     *   - Results:        a non-pending score import exists AND the match
     *                     has scores (results visible to public)
     *   - Payout:         match status === 'completed' or an MD payout row
     *                     exists for this match
     */
    public function currentStage(): MatchStage
    {
        if ($this->status === 'completed' || $this->payouts()->where('payee_type', 'match_director')->exists()) {
            return MatchStage::Payout;
        }

        $hasAnyScore = $this->scores()->exists();
        $hasImport = $this->scoreImports()->exists();

        if ($hasAnyScore) {
            return MatchStage::Results;
        }

        if ($hasImport) {
            return MatchStage::Scores;
        }

        if ($this->status === 'draft' || ! $this->hasRequiredSetup()) {
            return MatchStage::Draft;
        }

        if ($this->status === 'cancelled') {
            // Cancelled matches never reach payout; treat as closed for
            // workspace purposes. The MatchStage enum does not model
            // cancellation separately — status badge in the header
            // conveys that detail.
            return MatchStage::EntriesClosed;
        }

        $closed = $this->status === 'closed'
            || ($this->registration_close_date && $this->registration_close_date->isPast())
            || ($this->match_date && $this->match_date->isPast());

        if ($closed) {
            return MatchStage::EntriesClosed;
        }

        return MatchStage::EntriesOpen;
    }

    /**
     * Describes the current stage, the full stepper, and the single
     * recommended next action for the match workspace chrome.
     *
     * @return array{
     *     stage: MatchStage,
     *     steps: list<array{stage: MatchStage, label: string, detail: ?string, done: bool, current: bool}>,
     *     next: ?array{label: string, detail: ?string, route: ?string, params: array<string, mixed>, variant: string, secondary?: array{label: string, route: string, params: array<string, mixed>}}
     * }
     */
    public function stageContext(): array
    {
        $current = $this->currentStage();
        $currentOrder = $current->order();
        // A completed match that never had a payout request is settled.
        // The payout step is finished rather than the amber "awaiting" step.
        $payoutSettled = $current === MatchStage::Payout && $this->mdPayoutSettledWithoutRequest();

        $steps = [];
        foreach (MatchStage::orderedSteps() as $stage) {
            $settledStep = $payoutSettled && $stage === MatchStage::Payout;
            $steps[] = [
                'stage' => $stage,
                'label' => $stage->label(),
                'detail' => $this->stageDetailLine($stage),
                'done' => $stage->order() < $currentOrder || $settledStep,
                'current' => $stage === $current && ! $settledStep,
            ];
        }

        return [
            'stage' => $current,
            'steps' => $steps,
            'next' => $this->nextActionFor($current),
        ];
    }

    /**
     * Short caption shown under each step name in the workspace stepper.
     * Intentionally terse — the step label does the talking.
     */
    private function stageDetailLine(MatchStage $stage): ?string
    {
        return match ($stage) {
            MatchStage::Draft => $this->hasRequiredSetup() ? 'Ready to publish' : 'Set up',
            MatchStage::EntriesOpen => $this->registration_close_date
                ? 'Closes '.$this->registration_close_date->format('j M')
                : 'Taking entries',
            MatchStage::EntriesClosed => $this->registration_close_date
                ? 'Closed '.$this->registration_close_date->format('j M')
                : 'Closed',
            MatchStage::Scores => 'Imported '.optional($this->scoreImports()->latest('created_at')->value('created_at'))->format('j M'),
            MatchStage::Results => 'Published',
            MatchStage::Payout => $this->payoutStatusLine(),
        };
    }

    /**
     * Completed matches with no match-director payout request are treated
     * as paid. A real payout row, pending or paid, still wins.
     */
    public function mdPayoutSettledWithoutRequest(): bool
    {
        if ($this->status !== 'completed') {
            return false;
        }

        return ! $this->payouts()->where('payee_type', 'match_director')->exists();
    }

    /**
     * Draft stage has three sub-cases now that ExCo approval sits
     * between the MD and the public calendar:
     *
     *   1. Setup incomplete — same as before, point at the Settings tab.
     *   2. Setup complete, request not yet submitted — show "Request
     *      to publish", POST to the publish-draft route which creates
     *      the ExCo request.
     *   3. Request pending — don't offer a primary action. The
     *      awaiting-approval banner in the chrome tells the MD why.
     */
    private function draftNextAction(): ?array
    {
        if (! $this->hasRequiredSetup()) {
            return [
                'label' => 'Finish match setup',
                'detail' => 'Add a match director and entry fee before you can request publication.',
                'route' => 'matches.settings',
                'params' => ['match' => $this->id],
                'variant' => 'primary',
            ];
        }

        if ($this->publish_status === MatchPublishStatus::Pending) {
            // The banner in `_chrome.blade.php` is the one surface
            // showing "Awaiting ExCo approval"; the Next step bar sits
            // quiet while we wait on a decision.
            return null;
        }

        $label = $this->publish_status === MatchPublishStatus::Rejected
            ? 'Resubmit for publication'
            : 'Request to publish';

        $detail = $this->publish_status === MatchPublishStatus::Rejected
            ? 'ExCo declined. Address the reason in the banner above, then resubmit when you are ready.'
            : 'Send this to ExCo for approval. Entries open automatically once it is approved.';

        return [
            'label' => $label,
            'detail' => $detail,
            'route' => 'matches.publish-draft',
            'params' => ['match' => $this->id],
            'variant' => 'primary',
            'method' => 'POST',
            'confirm' => 'Send this match to ExCo for publication approval?',
        ];
    }

    private function payoutStatusLine(): string
    {
        $payout = $this->payouts()->where('payee_type', 'match_director')->latest('id')->first();
        if (! $payout) {
            return $this->status === 'completed' ? 'Paid' : 'Awaiting request';
        }

        if ($this->openMdPayoutPhase() === 'after_match' && $this->hasBeforeMatchPayout()) {
            return 'Post-match payout still open';
        }

        return match ($payout->status) {
            'paid' => 'Paid R '.number_format((float) $payout->paid_amount, 2),
            'partial' => 'Partially paid',
            default => 'Pending R '.number_format((float) $payout->net_amount, 2),
        };
    }

    /**
     * Single-primary-action banner for the current stage. Returns null when
     * nothing is actionable (e.g. the payout has been paid and no further MD
     * step exists).
     */
    private function nextActionFor(MatchStage $stage): ?array
    {
        $payout = $this->payouts()->where('payee_type', 'match_director')->latest('id')->first();

        return match ($stage) {
            MatchStage::Draft => $this->draftNextAction(),
            MatchStage::EntriesOpen => [
                'label' => 'Close entries',
                'detail' => 'Shut registrations when sign-ups are done. You can still edit entries from the Entries tab.',
                'route' => 'matches.close-entries',
                'params' => ['match' => $this->id],
                'variant' => 'primary',
                'method' => 'POST',
                'confirm' => 'Close entries on this match? Shooters will no longer be able to register.',
            ],
            MatchStage::EntriesClosed => $this->withPayoutOffer([
                'label' => 'Export entries for Impact',
                'detail' => 'Download the CSV, score the match in Impact, then import results. You can request the payout now that registration is closed.',
                'route' => 'matches.export-impact-scoring',
                'params' => ['match' => $this->id],
                'variant' => 'primary',
            ]),
            MatchStage::Scores => $this->withPayoutOffer([
                'label' => 'Import scores from Impact',
                'detail' => 'Upload the Impact export to publish results. You can request the payout now that registration is closed.',
                'route' => 'matches.scores',
                'params' => ['match' => $this->id],
                'variant' => 'primary',
            ]),
            MatchStage::Results => $this->payoutRequestAction()
                ?? ($payout
                    ? [
                        'label' => 'View payout statement',
                        'detail' => 'Payout '.$payout->reference.' already requested.',
                        'route' => 'matches.finances',
                        'params' => ['match' => $this->id],
                        'variant' => 'primary',
                    ]
                    : [
                        'label' => 'Request MD payout',
                        'detail' => 'Fill in your banking details and raise the payout statement.',
                        'route' => 'matches.request-payout',
                        'params' => ['match' => $this->id],
                        'variant' => 'primary',
                    ]),
            MatchStage::Payout => $this->payoutRequestAction()
                ?? ($payout
                    ? [
                        'label' => 'View payout statement',
                        'detail' => $this->payoutStatusLine().' · '.$payout->reference,
                        'route' => 'matches.finances',
                        'params' => ['match' => $this->id],
                        'variant' => $payout->status === 'paid' ? 'ghost' : 'primary',
                    ]
                    : null),
        };
    }

    /**
     * Registration is closed, so the director can raise the payout before
     * scores land. The primary step (export or import) stays in place.
     *
     * @param  array{label: string, detail: ?string, route: ?string, params: array<string, mixed>, variant: string}  $action
     * @return array{label: string, detail: ?string, route: ?string, params: array<string, mixed>, variant: string, secondary?: array{label: string, route: string, params: array<string, mixed>}}
     */
    private function withPayoutOffer(array $action): array
    {
        if ($this->status === 'cancelled') {
            return $action;
        }

        $offer = $this->payoutRequestAction();
        if ($offer === null) {
            return $action;
        }

        $action['secondary'] = [
            'label' => $offer['label'],
            'route' => $offer['route'],
            'params' => $offer['params'],
        ];

        return $action;
    }

    /**
     * The payout request the director can raise right now, if either slot is open.
     *
     * @return array{label: string, detail: string, route: string, params: array<string, mixed>, variant: string}|null
     */
    private function payoutRequestAction(): ?array
    {
        $phase = $this->openMdPayoutPhase();
        if ($phase === null || ! $this->registrationsAreClosed() || $this->status === 'cancelled') {
            return null;
        }

        $before = $phase === 'before_match';

        return [
            'label' => $before ? 'Request before-match payout' : 'Request post-match payout',
            'detail' => $before
                ? 'Comp and cash deductions come off this payout. Online entries that have not paid yet wait until after the match.'
                : 'Pays entries that were not on the before-match payout, including anyone who pays late.',
            'route' => 'matches.request-payout',
            'params' => ['match' => $this->id],
            'variant' => 'primary',
        ];
    }
}
