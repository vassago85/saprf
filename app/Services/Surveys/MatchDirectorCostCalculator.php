<?php

namespace App\Services\Surveys;

/**
 * Server-side validator + totals calculator for the Match Director Cost
 * Survey. A faithful port of the pure helpers in the public HTML
 * calculator (validation, attendanceFor, costModel, lineCost, paymentsFor,
 * calculate). The client renders live totals from the same formulae, but
 * the server recomputes from the raw `answers` on submit so the stored
 * `results` is authoritative.
 *
 * Nothing here touches the DB or request state — pure functions in / pure
 * data out so it can be exercised directly from Pest tests.
 */
final class MatchDirectorCostCalculator
{
    /** @var list<array{id: string, label: string, days: int}> */
    public const FORMATS = [
        ['id' => 'provincial_club', 'label' => 'Provincial / Club', 'days' => 1],
        ['id' => 'national_1_day', 'label' => 'One-day national', 'days' => 1],
        ['id' => 'national_2_day', 'label' => 'Two-day national', 'days' => 2],
    ];

    public const DISCIPLINE_LABELS = ['CF' => 'Centrefire (PRS)', 'PR22' => 'Rimfire (PR22)'];

    public const PROVINCES = [
        'Eastern Cape', 'Free State', 'Gauteng', 'KwaZulu-Natal', 'Limpopo',
        'Mpumalanga', 'Northern Cape', 'North West', 'Western Cape',
    ];

    public const PERSONNEL_COSTS = [
        'range_officers' => 'Range officers',
        'scorers' => 'Scorers',
        'stats' => 'Stats officer',
        'setup' => 'Setup / breakdown',
        'staff_travel' => 'Staff travel / accommodation',
        'staff_meals' => 'Staff meals',
        'md_pay' => 'Match director pay',
    ];

    /** @var array<string, array<string, string>> */
    public const COST_SECTIONS = [
        'Venue and facilities' => [
            'range' => 'Range hire',
            'venue' => 'Venue / hall hire',
            'toilets' => 'Toilets / ablutions',
            'medical' => 'Medical standby',
        ],
        'Logistics and provisions' => [
            'fuel' => 'Fuel / transport / tolls',
            'trailer' => 'Trailer hire',
            'water' => 'Drinking water',
            'breakfast' => 'Breakfast / refreshments',
            'lunch' => 'Lunch',
            'dinner' => 'Dinner / prize-giving',
        ],
        'Equipment and other' => [
            'targets' => 'Targets / consumables',
            'match_books' => 'Match books (printed stage briefings)',
            'props_gongs_maintenance' => 'Props / gongs maintenance (paint, repair, replace)',
            'equipment' => 'Other equipment hire / maintenance',
            'prizes' => 'Trophies / prizes',
            'other' => 'Other operating costs',
        ],
    ];

    public const ACTUAL_DEDUCTIONS = [
        'federation' => 'SAPRF',
        'platform' => 'Platform',
        'gateway' => 'Gateway / bank / payout fees',
    ];

    public const FIGURE_LABELS = [
        'cashSponsor' => 'Cash sponsorship (R)',
        'otherIncome' => 'Other event income (R)',
        'capitalPropsGongs' => 'Props and gongs bought for this match (R)',
        'capitalSpend' => 'Other capital purchases for this match (R)',
    ];

    /**
     * Locked rates — not read from config so they always match the
     * reference HTML and the brief's "preserve the locked SAPRF and
     * platform rates" line. Changing one is a code change, not a settings
     * toggle.
     */
    public const RATES = [
        // Provincial paid entries: a flat R50 per entry for both SAPRF
        // and Platform, regardless of how the MD collected payment.
        'federationFlat' => 50.0,
        'platformFlat' => 50.0,
        // Club paid entries, routed through the payment option
        // (PayFast): 3% SAPRF + 3% Platform of the club entry fee +
        // PayFast pass-through. Club entries that the MD self-managed
        // (direct) pay zero fees of any kind — no SAPRF, no Platform,
        // no PayFast.
        'federationClubPct' => 3.0,
        'platformClubPct' => 3.0,
        // PayFast card processing: 3.2% + R2 per payment, plus 15% VAT
        // on the processing, plus one R8.70 payout fee per settlement
        // (regardless of how many payments settle in it).
        'cardPct' => 3.2,
        'cardFixed' => 2.0,
        'gatewayVatPct' => 15.0,
        'payout' => 8.7,
    ];

    /**
     * Discipline codes implied by the `disciplines` field on the
     * respondent block. `both` returns the ordered pair.
     *
     * @return list<string>
     */
    public static function activeDisciplines(string $disciplines): array
    {
        return $disciplines === 'both'
            ? ['CF', 'PR22']
            : [$disciplines === 'PR22' ? 'PR22' : 'CF'];
    }

    public static function formatDays(string $formatId): int
    {
        foreach (self::FORMATS as $format) {
            if ($format['id'] === $formatId) {
                return $format['days'];
            }
        }

        return 1;
    }

    /**
     * Formats the respondent said they host. Missing / malformed key
     * falls back to Provincial / Club (the most common case); an explicit
     * empty array survives so the validator can complain about it.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{id: string, label: string, days: int}>
     */
    public static function selectedFormats(array $payload): array
    {
        $respondent = is_array($payload['respondent'] ?? null) ? $payload['respondent'] : [];
        $allIds = array_column(self::FORMATS, 'id');

        if (! array_key_exists('formats', $respondent)) {
            // Legacy / missing key — default to Provincial / Club so new
            // drafts land on the most common case without breaking old ones.
            $picked = ['provincial_club'];
        } else {
            $raw = is_array($respondent['formats']) ? $respondent['formats'] : [];
            $picked = array_values(array_intersect($allIds, array_map('strval', $raw)));
        }

        return array_values(array_filter(
            self::FORMATS,
            static fn (array $f) => in_array($f['id'], $picked, true),
        ));
    }

    /**
     * Validate the whole submission. Returns the list of human-readable
     * issues; empty list == safe to mark `status=submitted`.
     *
     * The structural checks here are strictly the server-side counterpart
     * of the client's `validation()` function, with two additions
     * demanded by the brief:
     *   - every numeric field must be >= 0 (negatives rejected explicitly,
     *     including `directShare`),
     *   - respondent name must be at least two words.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    /**
     * Issue substrings that actually prevent the response from being
     * stored or interpreted. Everything else is a soft warning that
     * the MD can submit past — a blank cost row is just missing data,
     * a negative number is bad data.
     *
     * Keep this list narrow. If in doubt, make it a warning.
     */
    private const BLOCKER_PATTERNS = [
        'Enter your full name',
        'Enter your club or organising group',
        'Pick your discipline',
        'Pick at least one match format',
        'must be a non-negative number',
        'percentage cost line must be 100% or less',
        'Enter a direct club payment share from 0 to 100',
    ];

    /**
     * Only the issues that must be fixed before submit.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function blockers(array $payload): array
    {
        return self::filterBlockers($this->validate($payload));
    }

    /**
     * Issues that are OK to submit with — admin sees them as "things
     * to check" on the stored response.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function warnings(array $payload): array
    {
        $all = $this->validate($payload);
        $blockers = self::filterBlockers($all);

        return array_values(array_diff($all, $blockers));
    }

    /**
     * @param  list<string>  $issues
     * @return list<string>
     */
    public static function filterBlockers(array $issues): array
    {
        return array_values(array_filter($issues, function ($issue) {
            foreach (self::BLOCKER_PATTERNS as $pattern) {
                if (str_contains($issue, $pattern)) {
                    return true;
                }
            }

            return false;
        }));
    }

    public function validate(array $payload): array
    {
        $issues = [];

        $respondent = is_array($payload['respondent'] ?? null) ? $payload['respondent'] : [];

        $name = trim((string) ($respondent['name'] ?? ''));
        if ($name === '') {
            $issues[] = 'Enter your full name.';
        } elseif (! self::hasAtLeastTwoWords($name)) {
            $issues[] = 'Enter your full name — first name and surname.';
        }

        $organisation = trim((string) ($respondent['organisation'] ?? ''));
        if ($organisation === '') {
            $issues[] = 'Enter your club or organising group.';
        }

        $disciplines = (string) ($respondent['disciplines'] ?? '');
        if (! in_array($disciplines, ['CF', 'PR22', 'both'], true)) {
            $issues[] = 'Pick your discipline — Centrefire (PRS), Rimfire (PR22), or both.';
        }

        $profiles = is_array($payload['profiles'] ?? null) ? $payload['profiles'] : [];
        $activeDisciplines = self::activeDisciplines($disciplines ?: 'CF');
        $selectedFormats = self::selectedFormats($payload);

        if ($selectedFormats === []) {
            $issues[] = 'Pick at least one match format you host.';

            return array_values(array_unique($issues));
        }

        $anyAnswered = false;
        foreach ($selectedFormats as $format) {
            $perFormat = is_array($profiles[$format['id']] ?? null) ? $profiles[$format['id']] : [];
            foreach ($activeDisciplines as $code) {
                $profile = is_array($perFormat[$code] ?? null) ? $perFormat[$code] : [];
                $profileIssues = $this->validateProfile($profile, $format);
                if ($profileIssues === [] && in_array($profile['basis'] ?? '', ['actual', 'estimated', 'na'], true)) {
                    $anyAnswered = true;
                }
                foreach ($profileIssues as $issue) {
                    $issues[] = $format['label'].' · '.$code.' — '.$issue;
                }
            }
        }

        if (! $anyAnswered) {
            $issues[] = 'Answer at least one match type before submitting.';
        }

        return array_values(array_unique($issues));
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array{id: string, label: string, days: int}  $format
     * @return list<string>
     */
    private function validateProfile(array $profile, array $format): array
    {
        $basis = (string) ($profile['basis'] ?? '');
        if ($basis === 'na') {
            return [];
        }

        // Empty basis = MD hasn't started this format. Submit skips it —
        // the top-level validate() still blocks if *every* selected format
        // is unanswered via the `anyAnswered` guard.
        if ($basis === '') {
            return [];
        }

        if (! in_array($basis, ['actual', 'estimated'], true)) {
            return ['Choose actual, estimated or not applicable.'];
        }

        // Blank costs vs genuine zero: the MD must say whether all costs
        // are entered, some are missing, or the match had none. Without
        // this, a partially-filled response can show a huge cash balance
        // that would skew SAPRF's averages.
        $costsCompleteness = (string) ($profile['costsCompleteness'] ?? '');
        if (! in_array($costsCompleteness, ['complete', 'incomplete', 'none'], true)) {
            return ['Say whether your costs are complete, some are missing, or there were none for this match.'];
        }

        $isProv = $format['id'] === 'provincial_club';
        $subtype = (string) ($profile['subtype'] ?? '');
        $hasMain = ! $isProv || in_array($subtype, ['provincial', 'combined'], true);
        $hasClub = $isProv && in_array($subtype, ['club', 'combined'], true);

        $issues = [];

        $province = trim((string) ($profile['province'] ?? ''));
        if ($province === '') {
            $issues[] = 'Choose a province.';
        } elseif (! in_array($province, self::PROVINCES, true)) {
            $issues[] = 'Choose a valid province.';
        }

        if ($isProv && ! in_array($subtype, ['provincial', 'club', 'combined'], true)) {
            $issues[] = 'Choose provincial, club or combined.';
        }

        $stages = self::toInt($profile['stages'] ?? null);
        if ($stages === null || $stages < 1) {
            $issues[] = 'Enter the number of stages.';
        }

        $free = self::toInt($profile['free'] ?? null);
        if ($free === null) {
            $issues[] = 'Enter free entries, including zero.';
        }

        if ($hasMain) {
            $paidMain = self::toInt($profile['paidMain'] ?? null);
            if ($paidMain === null) {
                $issues[] = 'Enter paid '.($isProv ? 'provincial' : 'national').' entries, including zero.';
            }
            if ($paidMain !== null && $paidMain > 0) {
                $feeMain = self::toFloat($profile['feeMain'] ?? null);
                if ($feeMain === null || $feeMain <= 0) {
                    $issues[] = 'Enter a positive average fee for paid '.($isProv ? 'provincial' : 'national').' entries.';
                }
            }
        }

        if ($hasClub) {
            $paidClub = self::toInt($profile['paidClub'] ?? null);
            if ($paidClub === null) {
                $issues[] = 'Enter paid club entries, including zero.';
            }
            if ($paidClub !== null && $paidClub > 0) {
                $feeClub = self::toFloat($profile['feeClub'] ?? null);
                if ($feeClub === null || $feeClub <= 0) {
                    $issues[] = 'Enter a positive average fee for paid club entries.';
                }
            }
        }

        $attendance = $this->attendanceFor($profile, $format);
        if ($attendance === 0) {
            $issues[] = 'Enter at least one paid or free attendee.';
        }

        if ($hasClub) {
            $directShare = self::toFloat($profile['directShare'] ?? null);
            if ($directShare === null || $directShare < 0 || $directShare > 100) {
                $issues[] = 'Enter a direct club payment share from 0 to 100%.';
            }
        }

        // Name the offending money field instead of a lumped
        // "non-negative" message — MDs can't act on a message that
        // doesn't say which input is wrong.
        foreach (self::FIGURE_LABELS as $key => $label) {
            $raw = $profile[$key] ?? '';
            if ($raw === '' || $raw === null) {
                continue;
            }
            $value = self::toFloat($raw);
            if ($value === null || $value < 0) {
                $issues[] = $label.' must be a non-negative number.';
            }
        }

        $expenses = is_array($profile['expenses'] ?? null) ? $profile['expenses'] : [];
        $deductions = is_array($profile['deductions'] ?? null) ? $profile['deductions'] : [];
        $expenseLabels = array_merge(...array_values(self::COST_SECTIONS));

        foreach ($expenses as $key => $record) {
            if (! is_array($record)) {
                continue;
            }
            $label = self::PERSONNEL_COSTS[$key] ?? $expenseLabels[$key] ?? $key;
            $issues = array_merge($issues, $this->validateRecord($label, $record));
        }
        foreach ($deductions as $key => $record) {
            if (! is_array($record)) {
                continue;
            }
            $label = self::ACTUAL_DEDUCTIONS[$key] ?? $key;
            $issues = array_merge($issues, $this->validateRecord($label, $record));
        }

        return array_values(array_unique($issues));
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    private function validateRecord(string $label, array $record): array
    {
        if (self::usesQuantity($record)) {
            if ($this->personnelAmount($record) === null) {
                return [$label.' needs a whole quantity, a cost each and a positive whole number of days if used.'];
            }

            return [];
        }

        $issues = [];
        foreach (['fixed', 'daily', 'unit'] as $part) {
            if (($record[$part] ?? '') === '' || ($record[$part] ?? null) === null) {
                continue;
            }
            $value = self::toFloat($record[$part]);
            if ($value === null || $value < 0) {
                $issues[] = $label.' must be a non-negative number in every column you filled in.';
                break;
            }
        }
        $basis = (string) ($record['basis'] ?? '');
        $unit = self::toFloat($record['unit'] ?? null);
        if ($basis === 'revenue' && $unit !== null && $unit > 100) {
            $issues[] = $label.' percentage cost line must be 100% or less.';
        }

        return $issues;
    }

    /**
     * Full result tree: mirrors the JS calculator's `calculate()` output
     * plus a couple of convenience fields the admin single-view uses
     * (per-format status label).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function calculateAll(array $payload): array
    {
        $respondent = is_array($payload['respondent'] ?? null) ? $payload['respondent'] : [];
        $disciplines = (string) ($respondent['disciplines'] ?? 'CF');
        $active = self::activeDisciplines($disciplines);
        $profiles = is_array($payload['profiles'] ?? null) ? $payload['profiles'] : [];
        $selectedFormats = self::selectedFormats($payload);

        $out = [
            'activeDisciplines' => $active,
            'selectedFormats' => array_column($selectedFormats, 'id'),
            'profiles' => [],
            'lockedScenarioRates' => self::RATES,
            // Rolled up across every answered profile below. Admin index
            // + CSV export use this to flag responses whose cash balance
            // is provisional, so they don't skew the averages SAPRF
            // reports back to MDs.
            'hasIncompleteCosts' => false,
        ];

        foreach ($selectedFormats as $format) {
            $perFormat = is_array($profiles[$format['id']] ?? null) ? $profiles[$format['id']] : [];
            $formatOut = ['format' => $format['id'], 'label' => $format['label'], 'days' => $format['days'], 'disciplines' => []];
            foreach ($active as $code) {
                $profile = is_array($perFormat[$code] ?? null) ? $perFormat[$code] : [];
                $result = $this->profileResult($profile, $format);
                $formatOut['disciplines'][$code] = $result;
                if (! empty($result['isProvisional'])) {
                    $out['hasIncompleteCosts'] = true;
                }
            }
            $out['profiles'][$format['id']] = $formatOut;
        }

        return $out;
    }

    /**
     * Per-format status label used by the admin index + response summary.
     * `draft` means the respondent hasn't ticked actual/estimated/NA yet.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, array<string, string>>  format id => discipline => label
     */
    public function perFormatStatus(array $payload): array
    {
        $respondent = is_array($payload['respondent'] ?? null) ? $payload['respondent'] : [];
        $active = self::activeDisciplines((string) ($respondent['disciplines'] ?? 'CF'));
        $profiles = is_array($payload['profiles'] ?? null) ? $payload['profiles'] : [];
        $selectedIds = array_column(self::selectedFormats($payload), 'id');
        $labels = ['actual' => 'Actual', 'estimated' => 'Estimated', 'na' => 'Not applicable'];

        $out = [];
        foreach (self::FORMATS as $format) {
            $perFormat = is_array($profiles[$format['id']] ?? null) ? $profiles[$format['id']] : [];
            foreach ($active as $code) {
                if (! in_array($format['id'], $selectedIds, true)) {
                    $out[$format['id']][$code] = 'Not hosted';

                    continue;
                }
                $profile = is_array($perFormat[$code] ?? null) ? $perFormat[$code] : [];
                $basis = (string) ($profile['basis'] ?? '');
                $out[$format['id']][$code] = $labels[$basis] ?? 'Draft';
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    private static function fullCostPicture(array $profile): array
    {
        $hours = self::toFloat($profile['volunteerHours'] ?? null);
        $rate = self::toFloat($profile['volunteerRate'] ?? null);
        $donated = self::toFloat($profile['donatedValue'] ?? null);
        $share = self::toFloat($profile['reusableShare'] ?? null);
        $received = self::trimOrNull($profile['shooterReceived'] ?? null);

        return [
            'volunteerHours' => $hours,
            'volunteerRate' => $rate,
            'volunteerCost' => ($hours !== null && $rate !== null) ? $hours * $rate : null,
            'donatedValue' => $donated,
            'reusableSharePct' => $share !== null ? max(0.0, min(100.0, $share)) : null,
            'shooterReceived' => $received,
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array{id: string, label: string, days: int}  $format
     * @return array<string, mixed>
     */
    private function profileResult(array $profile, array $format): array
    {
        $basis = (string) ($profile['basis'] ?? '');
        $rawCompleteness = (string) ($profile['costsCompleteness'] ?? '');
        $costsCompleteness = in_array($rawCompleteness, ['complete', 'incomplete', 'none'], true)
            ? $rawCompleteness
            : '';
        $details = [
            'basis' => $basis === '' ? 'not_started' : $basis,
            'province' => self::trimOrNull($profile['province'] ?? null),
            'subtype' => self::trimOrNull($profile['subtype'] ?? null),
            'costsCompleteness' => $costsCompleteness,
            // True whenever the MD has answered the format but not told us
            // all costs are captured. Downstream views mark the cash
            // balance as provisional.
            'isProvisional' => in_array($basis, ['actual', 'estimated'], true)
                && $costsCompleteness !== 'complete'
                && $costsCompleteness !== 'none',
            // Optional "full cost picture" context — volunteer labour,
            // donated items, what shooters got with entry, share of
            // reusable equipment. Lets SAPRF compare volunteer-run to
            // paid matches fairly. All nullable; `volunteerCost` is the
            // derived hours × rate for admin display.
            'fullCostPicture' => self::fullCostPicture($profile),
        ];

        if (! in_array($basis, ['actual', 'estimated'], true)) {
            return $details;
        }

        $isProv = $format['id'] === 'provincial_club';
        $subtype = (string) ($profile['subtype'] ?? '');
        $hasMain = ! $isProv || in_array($subtype, ['provincial', 'combined'], true);
        $hasClub = $isProv && in_array($subtype, ['club', 'combined'], true);

        $mainPaid = $hasMain ? (self::toInt($profile['paidMain'] ?? null) ?? 0) : 0;
        $clubPaid = $hasClub ? (self::toInt($profile['paidClub'] ?? null) ?? 0) : 0;
        $mainFee = self::toFloat($profile['feeMain'] ?? null) ?? 0.0;
        $clubFee = self::toFloat($profile['feeClub'] ?? null) ?? 0.0;
        $free = self::toInt($profile['free'] ?? null) ?? 0;
        $attendance = $mainPaid + $clubPaid + $free;
        if ($attendance === 0) {
            return $details;
        }
        if (($mainPaid > 0 && $mainFee <= 0) || ($clubPaid > 0 && $clubFee <= 0)) {
            return $details;
        }

        $paid = $mainPaid + $clubPaid;
        $gross = $mainPaid * $mainFee + $clubPaid * $clubFee;

        $cashSupport = (self::toFloat($profile['cashSponsor'] ?? null) ?? 0.0)
            + (self::toFloat($profile['otherIncome'] ?? null) ?? 0.0);

        $operating = $this->costModel(array_values(is_array($profile['expenses'] ?? null) ? $profile['expenses'] : []), $format['days']);
        // SAPRF/platform/PayFast fees are no longer MD-reportable — the
        // server computes them from locked rates further down. Legacy
        // responses may still carry a `deductions` block; we keep it in
        // the raw `answers` JSON (for admin review) but don't fold it
        // into the reported cash balance. `$deductions` is zeroed out
        // so the break-even formulas below keep the same shape.
        $deductions = ['fixed' => 0.0, 'perAttendee' => 0.0, 'revenueRate' => 0.0];

        $operatingCashCost = $this->lineCost($operating, $attendance, $gross);
        $reportedDeductions = 0.0;
        $cashCostBeforeCapex = $operatingCashCost;
        $reportedCashBalance = $gross + $cashSupport - $cashCostBeforeCapex;

        $capexPropsGongs = self::toFloat($profile['capitalPropsGongs'] ?? null);
        $capexOther = self::toFloat($profile['capitalSpend'] ?? null);
        $capex = ($capexPropsGongs === null && $capexOther === null)
            ? null
            : ($capexPropsGongs ?? 0.0) + ($capexOther ?? 0.0);
        $cashBalanceAfterCapex = $capex === null ? null : $reportedCashBalance - $capex;

        $rateBeforeFees = 1 - $operating['revenueRate'];
        $rateAfterReported = $rateBeforeFees - $deductions['revenueRate'];
        $grossPerAttendee = $gross / $attendance;

        $fixedOperatingBalance = $cashSupport - $operating['fixed'];

        $directShare = max(0.0, min(100.0, self::toFloat($profile['directShare'] ?? null) ?? 0.0)) / 100.0;
        // Two routings: "all paid entries went through PayFast" (direct
        // share treated as 0) and "actual routing per the MD's slider".
        // Both include the same provincial SAPRF + Platform + PayFast
        // charges — those never move with `direct`. What differs is the
        // club portion: at direct=0 everything is PayFast-charged; at
        // direct=1 club entries drop SAPRF + PayFast but keep Platform.
        $allPayFast = $this->paymentsFor($mainPaid, $clubPaid, $mainFee, $clubFee, 0.0);
        $withDirect = $this->paymentsFor($mainPaid, $clubPaid, $mainFee, $clubFee, $directShare);
        $withDirectTotal = $withDirect['federation'] + $withDirect['platform'] + $withDirect['gateway'] + $withDirect['payout'];

        $feeAtZero = $this->paymentTotal($this->paymentsFor($mainPaid, $clubPaid, 0.0, 0.0, $directShare));
        $feeAtOne = $this->paymentTotal($this->paymentsFor($mainPaid, $clubPaid, 1.0, 1.0, $directShare));
        $recoveryAtZero = $fixedOperatingBalance - $operating['perAttendee'] * $attendance;

        $fees = [
            'paidEntryRevenue' => self::round($gross),
            'paidEntries' => $paid,
            'allPayFast' => $this->feeScenario($mainPaid, $clubPaid, $mainFee, $clubFee, 0.0, $gross),
            'withDirect' => $hasClub
                ? $this->feeScenario($mainPaid, $clubPaid, $mainFee, $clubFee, $directShare, $gross)
                : null,
        ];

        $reportedResults = [
            'attendance' => $attendance,
            'paid' => $paid,
            'free' => $free,
            'grossEntryRevenue' => self::round($gross),
            'averagePaidEntryFee' => $paid ? self::round($gross / $paid) : null,
            'operatingCashCost' => self::round($operatingCashCost),
            'reportedDeductions' => self::round($reportedDeductions),
            'cashCostBeforeCapex' => self::round($cashCostBeforeCapex),
            'reportedCashBalance' => self::round($reportedCashBalance),
            'cashBalanceAfterCapex' => self::roundOrNull($cashBalanceAfterCapex),
            'operatingCostPerAttendee' => self::round($operatingCashCost / $attendance),
            'breakEvenFee' => self::minimumFee(
                $recoveryAtZero - $deductions['fixed'] - $deductions['perAttendee'] * $attendance,
                $paid * $rateAfterReported,
                $paid,
            ),
            'breakEvenAttendance' => self::minimumAttendance(
                $fixedOperatingBalance - $deductions['fixed'],
                $grossPerAttendee * $rateAfterReported - $operating['perAttendee'] - $deductions['perAttendee'],
            ),
        ];

        // `scenario` carries the actually-charged ("with your direct
        // club payments") figures so the admin view and the
        // cash-balance metric stay consistent with the MD's selected
        // routing. The all-PayFast worst-case still lives in
        // `fees.allPayFast` for the side-by-side comparison row in the
        // live panel.
        $scenario = [
            'federation' => self::round($withDirect['federation']),
            'platform' => self::round($withDirect['platform']),
            'gateway' => self::round($withDirect['gateway']),
            'payout' => self::round($withDirect['payout']),
            'gatewayPaid' => self::round($withDirect['gatewayPaid']),
            'totalDeductions' => self::round($withDirectTotal),
            'cashBalance' => self::round($gross + $cashSupport - $operatingCashCost - $withDirectTotal),
            'breakEvenFee' => self::minimumFee($recoveryAtZero - $feeAtZero, $paid * $rateBeforeFees - ($feeAtOne - $feeAtZero), $paid),
            'breakEvenAttendance' => self::minimumAttendance(
                $fixedOperatingBalance - $withDirect['payout'],
                $grossPerAttendee * $rateBeforeFees - $operating['perAttendee'] - ($withDirectTotal - $withDirect['payout']) / $attendance,
            ),
            'directClubSharePct' => $hasClub ? (self::toFloat($profile['directShare'] ?? null) ?? 0.0) : null,
            'payFastCardSharePct' => 100.0,
        ];

        return array_merge($details, [
            'eventType' => $isProv ? ($subtype ?: null) : 'national',
            'reported' => $reportedResults,
            'fees' => $fees,
            'scenario' => $scenario,
            'stages' => self::toInt($profile['stages'] ?? null),
            'entries' => [
                'main' => $hasMain ? ['paid' => $mainPaid, 'averageFee' => $mainPaid > 0 ? self::round($mainFee) : null] : null,
                'club' => $hasClub ? ['paid' => $clubPaid, 'averageFee' => $clubPaid > 0 ? self::round($clubFee) : null] : null,
                'free' => $free,
                'attendance' => $attendance,
            ],
            'sponsorship' => [
                'cash' => self::toFloat($profile['cashSponsor'] ?? null),
            ],
            'otherIncome' => self::toFloat($profile['otherIncome'] ?? null),
            'capital' => [
                'propsGongs' => $capexPropsGongs,
                'other' => $capexOther,
                'purchases' => $capex,
            ],
            'notes' => self::trimOrNull($profile['observations'] ?? null),
        ]);
    }

    /**
     * @param  array<int, mixed>  $records
     * @return array{fixed: float, perAttendee: float, revenueRate: float}
     */
    private function costModel(array $records, int $days): array
    {
        $result = ['fixed' => 0.0, 'perAttendee' => 0.0, 'revenueRate' => 0.0];
        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }
            if (self::usesQuantity($record)) {
                $result['fixed'] += $this->personnelAmount($record) ?? 0.0;

                continue;
            }
            $result['fixed'] += (self::toFloat($record['fixed'] ?? null) ?? 0.0)
                + (self::toFloat($record['daily'] ?? null) ?? 0.0) * $days;
            $unit = self::toFloat($record['unit'] ?? null) ?? 0.0;
            $basis = (string) ($record['basis'] ?? '');
            if ($basis === 'revenue') {
                $result['revenueRate'] += $unit / 100.0;
            } else {
                $result['perAttendee'] += $unit * ($basis === 'attendee_day' ? $days : 1);
            }
        }

        return $result;
    }

    /**
     * @param  array{fixed: float, perAttendee: float, revenueRate: float}  $model
     */
    private function lineCost(array $model, int $attendance, float $revenue): float
    {
        return $model['fixed'] + $model['perAttendee'] * $attendance + $model['revenueRate'] * $revenue;
    }

    /**
     * SAPRF + Platform + PayFast fees for a given club-payment routing,
     * from the locked RATES.
     *
     * Routing rules (`$direct` = share 0..1 of club paid entries that
     * the MD collected directly to the club, outside the payment option):
     *   - Provincial: flat R50 SAPRF + R50 Platform + PayFast processing
     *     on every paid provincial entry. The `direct` share NEVER
     *     changes provincial charges.
     *   - Club through PayFast (`clubPaid * (1 - direct)` entries):
     *     3% SAPRF + 3% Platform of the club fee, PayFast processing on
     *     their revenue.
     *   - Club self-managed / direct (`clubPaid * direct` entries):
     *     zero fees of any kind — 0 SAPRF, 0 Platform, no PayFast.
     *   - Payout fee R8.70 charged once if ANY paid entry routes through
     *     PayFast (always true when there are provincial entries).
     *   - Free entries incur none of the three.
     *
     * @return array{federation: float, platform: float, gateway: float, payout: float, gatewayPaid: float}
     */
    private function paymentsFor(int $mainPaid, int $clubPaid, float $mainFee, float $clubFee, float $direct): array
    {
        $clubViaPayFast = $clubPaid * (1 - $direct);
        $gatewayPaid = $mainPaid + $clubViaPayFast;
        $gatewayRevenue = $mainPaid * $mainFee + $clubViaPayFast * $clubFee;

        $provincialFederation = $mainPaid * self::RATES['federationFlat'];
        $provincialPlatform = $mainPaid * self::RATES['platformFlat'];
        // Club SAPRF + Platform only apply to the PayFast-routed
        // portion — direct club entries bypass every fee.
        $clubFederation = $clubViaPayFast * $clubFee * self::RATES['federationClubPct'] / 100.0;
        $clubPlatform = $clubViaPayFast * $clubFee * self::RATES['platformClubPct'] / 100.0;

        return [
            'federation' => $provincialFederation + $clubFederation,
            'platform' => $provincialPlatform + $clubPlatform,
            'gateway' => ($gatewayRevenue * self::RATES['cardPct'] / 100.0 + $gatewayPaid * self::RATES['cardFixed']) * (1 + self::RATES['gatewayVatPct'] / 100.0),
            'payout' => $gatewayPaid > 0 ? self::RATES['payout'] : 0.0,
            'gatewayPaid' => $gatewayPaid,
        ];
    }

    /**
     * Rich fee breakdown for one direct-club-share scenario: SAPRF,
     * Platform, PayFast processing, PayFast payout, the sum, and the
     * sum as a percentage of total paid entry revenue (the denominator
     * is the match's gross paid entry revenue — never reduced by the
     * direct share — so the two combined-match rows "all through
     * PayFast" and "with your direct club payments" share the same
     * base and are directly comparable).
     *
     * `percentOfPaidRevenue` is null when the match has no paid revenue
     * at all, so the UI can show a dash instead of dividing by zero.
     *
     * @return array{saprf: float, platform: float, processing: float, payout: float, totalFees: float, percentOfPaidRevenue: float|null}
     */
    private function feeScenario(int $mainPaid, int $clubPaid, float $mainFee, float $clubFee, float $direct, float $paidRevenue): array
    {
        $payments = $this->paymentsFor($mainPaid, $clubPaid, $mainFee, $clubFee, $direct);
        $totalFees = $payments['federation'] + $payments['platform'] + $payments['gateway'] + $payments['payout'];

        return [
            'saprf' => self::round($payments['federation']),
            'platform' => self::round($payments['platform']),
            'processing' => self::round($payments['gateway']),
            'payout' => self::round($payments['payout']),
            'totalFees' => self::round($totalFees),
            'percentOfPaidRevenue' => $paidRevenue > 0 ? self::round($totalFees / $paidRevenue * 100.0) : null,
            // Match the brief: "balance after fees, before other costs"
            // = paid entry revenue - locked fees. Operating costs and
            // capital are not folded in here (those live on the reported
            // cash balance).
            'cashBalanceAfterFees' => self::round($paidRevenue - $totalFees),
        ];
    }

    /**
     * @param  array{federation: float, platform: float, gateway: float, payout: float, gatewayPaid: float}  $payment
     */
    private function paymentTotal(array $payment): float
    {
        return $payment['federation'] + $payment['platform'] + $payment['gateway'] + $payment['payout'];
    }

    /**
     * Minimum additional attendance required to break even. Null when
     * there is no positive solution.
     */
    private static function minimumAttendance(float $fixedBalance, float $margin): ?int
    {
        if (! is_finite($fixedBalance) || ! is_finite($margin)) {
            return null;
        }
        if ($fixedBalance + $margin >= -1e-8) {
            return 1;
        }
        if ($margin <= 0) {
            return null;
        }

        return max(1, (int) ceil(-$fixedBalance / $margin - 1e-9));
    }

    private static function minimumFee(float $balanceAtZero, float $retainedPerRand, int $paid): ?float
    {
        if (! $paid) {
            return null;
        }
        if ($balanceAtZero >= -1e-8) {
            return 0.0;
        }
        if ($retainedPerRand <= 0) {
            return null;
        }

        return ceil(-$balanceAtZero / $retainedPerRand * 100.0 - 1e-8) / 100.0;
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function attendanceFor(array $profile, array $format): ?int
    {
        $isProv = $format['id'] === 'provincial_club';
        $subtype = (string) ($profile['subtype'] ?? '');
        if ($isProv && ! in_array($subtype, ['provincial', 'club', 'combined'], true)) {
            return null;
        }
        $hasMain = ! $isProv || in_array($subtype, ['provincial', 'combined'], true);
        $hasClub = $isProv && in_array($subtype, ['club', 'combined'], true);

        $main = $hasMain ? self::toInt($profile['paidMain'] ?? null) : 0;
        $club = $hasClub ? self::toInt($profile['paidClub'] ?? null) : 0;
        $free = self::toInt($profile['free'] ?? null);
        if ($main === null || $club === null || $free === null) {
            return null;
        }

        return $main + $club + $free;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function personnelAmount(array $record): ?float
    {
        $quantity = self::toInt($record['quantity'] ?? null);
        $unitPrice = self::toFloat($record['unitPrice'] ?? null);
        if ($quantity === null || $unitPrice === null) {
            return null;
        }
        $paidDays = ($record['paidDays'] ?? '') === '' || ($record['paidDays'] ?? null) === null
            ? 1
            : self::toInt($record['paidDays']);
        if ($paidDays === null || $paidDays < 1) {
            return null;
        }

        return $quantity * $unitPrice * $paidDays;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private static function usesQuantity(array $record): bool
    {
        foreach (['quantity', 'unitPrice', 'paidDays'] as $key) {
            $value = $record[$key] ?? null;
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    private static function hasAtLeastTwoWords(string $value): bool
    {
        $parts = preg_split('/\s+/u', trim($value)) ?: [];
        $wordLike = 0;
        foreach ($parts as $part) {
            if (mb_strlen($part) >= 2) {
                $wordLike++;
            }
            if ($wordLike >= 2) {
                return true;
            }
        }

        return false;
    }

    public static function toInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }
        $f = (float) $value;
        if ($f < 0 || floor($f) !== $f || ! is_finite($f)) {
            return null;
        }

        return (int) $f;
    }

    public static function toFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }
        $f = (float) $value;
        if ($f < 0 || ! is_finite($f)) {
            return null;
        }

        return $f;
    }

    private static function trimOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function round(float $value): ?float
    {
        if (! is_finite($value)) {
            return null;
        }

        return round($value, 2);
    }

    private static function roundOrNull(?float $value): ?float
    {
        if ($value === null) {
            return null;
        }

        return self::round($value);
    }
}
