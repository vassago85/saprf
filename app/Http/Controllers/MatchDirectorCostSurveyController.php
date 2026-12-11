<?php

namespace App\Http\Controllers;

use App\Models\MatchDirectorCostSurveyResponse;
use App\Notifications\MatchDirectorCostSurveyReceiptNotification;
use App\Notifications\MatchDirectorCostSurveySubmittedNotification;
use App\Services\Settings\MatchDirectorCostSurveySettings;
use App\Services\Surveys\MatchDirectorCostCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use StdClass;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public Match Director Cost Survey.
 *
 * - One shareable URL under /surveys/match-director-costs — no auth.
 * - Drafts are keyed to a httpOnly cookie on the respondent's browser;
 *   the server only stores a SHA-256 of the raw token so a stolen DB
 *   row cannot reveal which browser owned which draft.
 * - A respondent can resubmit (edit) their own answer from the same
 *   browser while the survey is open. A different browser that tries to
 *   submit under the same name + club gets a polite "already submitted
 *   from another device" response and no edit path.
 * - Admin index / show / export are gated by the standard SAPRF admin
 *   role set.
 */
class MatchDirectorCostSurveyController extends Controller
{
    private const DRAFT_COOKIE = 'saprf_md_cost_draft';

    private const DRAFT_COOKIE_TTL_MINUTES = 60 * 24 * 60; // ~60 days

    private const SUBMIT_RATE_LIMIT_MAX = 10;

    private const SUBMIT_RATE_LIMIT_DECAY_SECONDS = 60 * 60;

    private const RECEIPT_RATE_LIMIT_MAX = 3;

    private const RECEIPT_RATE_LIMIT_DECAY_SECONDS = 60 * 10;

    private const AUTOSAVE_RATE_LIMIT_MAX = 120;

    private const AUTOSAVE_RATE_LIMIT_DECAY_SECONDS = 60;

    public function __construct(
        private readonly MatchDirectorCostCalculator $calculator,
        private readonly MatchDirectorCostSurveySettings $settings,
    ) {}

    // ── Public: form, draft autosave, submit, thanks ───────────────────

    public function show(Request $request): View|RedirectResponse|Response
    {
        if ($this->settings->isClosed()) {
            return $this->closedView();
        }

        [$token, $hash, $cookie] = $this->resolveDraftToken($request);

        $existing = $hash !== null
            ? MatchDirectorCostSurveyResponse::query()->where('draft_token_hash', $hash)->first()
            : null;

        $view = view('surveys.md-cost.form', [
            'draftPayload' => $existing?->answers,
            'existing' => $existing,
            'closesAt' => $this->settings->closesAt(),
            'endpoints' => [
                'autosave' => route('surveys.md-cost.autosave'),
                'submit' => route('surveys.md-cost.submit'),
                'thanks' => route('surveys.md-cost.thanks'),
            ],
            'constants' => $this->publicConstants(),
            'noticeMessage' => 'Authorised SAPRF admins can see your name and answers. Your draft is private to this browser.',
        ]);

        $response = response($view);
        if ($cookie !== null) {
            $response->withCookie($cookie);
        }

        return $response;
    }

    public function autosave(Request $request): JsonResponse
    {
        if ($this->settings->isClosed()) {
            return response()->json(['ok' => false, 'reason' => 'closed'], 423);
        }

        $key = 'md-cost-survey-autosave:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::AUTOSAVE_RATE_LIMIT_MAX)) {
            return response()->json(['ok' => false, 'reason' => 'rate_limited'], 429);
        }
        RateLimiter::hit($key, self::AUTOSAVE_RATE_LIMIT_DECAY_SECONDS);

        [, $hash, $cookie] = $this->resolveDraftToken($request);
        if ($hash === null) {
            return response()->json(['ok' => false, 'reason' => 'no_cookie'], 400);
        }

        $payload = $this->validatePayloadShape($request);
        if ($payload === null) {
            return response()->json(['ok' => false, 'reason' => 'bad_payload'], 422);
        }

        $respondent = $payload['respondent'];
        $disciplines = in_array($respondent['disciplines'], ['CF', 'PR22', 'both'], true) ? $respondent['disciplines'] : 'CF';
        $issues = $this->calculator->validate($payload);

        $response = MatchDirectorCostSurveyResponse::query()
            ->where('draft_token_hash', $hash)
            ->first();

        if ($response === null) {
            $response = new MatchDirectorCostSurveyResponse();
            $response->draft_token_hash = $hash;
            $response->status = 'draft';
        }

        if ($response->status !== 'submitted') {
            $response->status = 'draft';
        }

        $response->respondent_name = Str::limit(trim((string) ($respondent['name'] ?? '')), 180, '');
        $response->organisation = Str::limit(trim((string) ($respondent['organisation'] ?? '')), 180, '');
        $response->disciplines = $disciplines;
        $response->answers = $payload;
        $response->issues = $issues;
        $response->save();

        $json = response()->json([
            'ok' => true,
            'status' => $response->status,
            'issues' => $issues,
            'updated_at' => $response->updated_at?->toIso8601String(),
        ]);
        if ($cookie !== null) {
            $json->withCookie($cookie);
        }

        return $json;
    }

    public function submit(Request $request): JsonResponse
    {
        if ($this->settings->isClosed()) {
            return response()->json(['ok' => false, 'reason' => 'closed', 'message' => 'The survey has closed.'], 423);
        }

        $key = 'md-cost-survey-submit:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::SUBMIT_RATE_LIMIT_MAX)) {
            return response()->json([
                'ok' => false,
                'reason' => 'rate_limited',
                'message' => 'Too many submissions from this network. Please wait a few minutes and try again.',
            ], 429);
        }
        RateLimiter::hit($key, self::SUBMIT_RATE_LIMIT_DECAY_SECONDS);

        [, $hash, $cookie] = $this->resolveDraftToken($request);
        if ($hash === null) {
            return response()->json(['ok' => false, 'reason' => 'no_cookie', 'message' => 'Enable cookies and refresh.'], 400);
        }

        $payload = $this->validatePayloadShape($request);
        if ($payload === null) {
            return response()->json(['ok' => false, 'reason' => 'bad_payload', 'message' => 'The form payload could not be read.'], 422);
        }

        $submissionUuid = (string) $request->input('submission_uuid', '');
        if (! Str::isUuid($submissionUuid)) {
            return response()->json(['ok' => false, 'reason' => 'bad_uuid', 'message' => 'Missing submission reference.'], 422);
        }

        // Idempotency: if we have already stored this exact UUID, return
        // the stored row untouched. Protects against double-tap + retries.
        $existingByUuid = MatchDirectorCostSurveyResponse::query()
            ->where('submission_uuid', $submissionUuid)
            ->first();
        if ($existingByUuid !== null && $existingByUuid->isSubmitted()) {
            $json = response()->json([
                'ok' => true,
                'duplicate' => true,
                'redirect' => route('surveys.md-cost.thanks'),
            ]);
            if ($cookie !== null) {
                $json->withCookie($cookie);
            }

            return $json;
        }

        // Submit was being a chore — the review tab told MDs to "fix
        // the 9 issues" when 8 of those were just blank cost rows.
        // Only *real* blockers (missing name/org/format, negative
        // numbers, > 100% percentages, directShare out of range) stop
        // the submit. Everything else is captured as a warning on the
        // stored response and surfaced in the admin view.
        $allIssues = $this->calculator->validate($payload);
        $blockers = MatchDirectorCostCalculator::filterBlockers($allIssues);
        if ($blockers !== []) {
            return response()->json([
                'ok' => false,
                'reason' => 'invalid',
                'issues' => $blockers,
            ], 422);
        }
        $warnings = array_values(array_diff($allIssues, $blockers));

        $respondent = $payload['respondent'];
        $name = trim((string) $respondent['name']);
        $organisation = trim((string) $respondent['organisation']);
        $disciplines = $respondent['disciplines'];

        // "Already submitted from another device" guard — only trips when
        // a *different* browser (different draft_token_hash) has already
        // submitted under the same case-folded name + organisation. Does
        // not block the owning browser's resubmission.
        $otherOwner = MatchDirectorCostSurveyResponse::query()
            ->whereNotNull('submitted_at')
            ->where('status', 'submitted')
            ->whereRaw('LOWER(respondent_name) = ?', [mb_strtolower($name)])
            ->whereRaw('LOWER(organisation) = ?', [mb_strtolower($organisation)])
            ->where(function ($query) use ($hash) {
                $query->whereNull('draft_token_hash')->orWhere('draft_token_hash', '!=', $hash);
            })
            ->first();
        if ($otherOwner !== null) {
            return response()->json([
                'ok' => false,
                'reason' => 'already_submitted_elsewhere',
                'message' => 'A response has already been submitted for this name and club from another device. Contact SAPRF if that was not you.',
            ], 409);
        }

        $results = $this->calculator->calculateAll($payload);

        $response = DB::transaction(function () use ($hash, $submissionUuid, $payload, $results, $warnings, $name, $organisation, $disciplines, $request) {
            $row = MatchDirectorCostSurveyResponse::query()
                ->where('draft_token_hash', $hash)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $row = new MatchDirectorCostSurveyResponse();
                $row->draft_token_hash = $hash;
            }

            $row->submission_uuid = $submissionUuid;
            $row->respondent_name = Str::limit($name, 180, '');
            $row->organisation = Str::limit($organisation, 180, '');
            $row->disciplines = $disciplines;
            $row->status = 'submitted';
            $row->answers = $payload;
            $row->results = $results;
            // Warnings (blank cost rows, missing per-format counts) are
            // kept on the submitted row so SAPRF can see what wasn't
            // filled in without having to compute it from the answers.
            $row->issues = $warnings;
            $row->submitted_at = Carbon::now();
            $row->ip_hash = hash('sha256', (string) $request->ip());
            $row->user_agent = Str::limit((string) $request->userAgent(), 255, '');
            $row->save();

            return $row;
        });

        $this->notifyAdmins($response, isResubmission: $existingByUuid !== null || $this->priorSubmissionForHash($hash, $response->id));

        $json = response()->json([
            'ok' => true,
            'redirect' => route('surveys.md-cost.thanks'),
            'submission_id' => $response->id,
        ]);
        if ($cookie !== null) {
            $json->withCookie($cookie);
        }

        return $json;
    }

    public function thanks(Request $request): View|RedirectResponse
    {
        [, $hash] = $this->resolveDraftToken($request);
        $response = $hash === null
            ? null
            : MatchDirectorCostSurveyResponse::query()
                ->where('draft_token_hash', $hash)
                ->where('status', 'submitted')
                ->orderByDesc('submitted_at')
                ->first();

        if ($response === null) {
            return redirect()->route('surveys.md-cost.show');
        }

        return view('surveys.md-cost.thanks', [
            'response' => $response,
            'summary' => $this->renderSummary($response),
            'receiptEndpoint' => route('surveys.md-cost.receipt', ['response' => $response->id]),
            'editUrl' => $this->settings->isClosed() ? null : route('surveys.md-cost.show'),
            'closesAt' => $this->settings->closesAt(),
        ]);
    }

    public function receipt(Request $request, MatchDirectorCostSurveyResponse $response): JsonResponse
    {
        if (! $response->isSubmitted()) {
            return response()->json(['ok' => false, 'message' => 'Not available.'], 404);
        }

        // Only the owning browser can send itself a receipt.
        [, $hash] = $this->resolveDraftToken($request);
        if ($hash === null || $hash !== $response->draft_token_hash) {
            return response()->json(['ok' => false, 'message' => 'Receipt links only work on the browser that submitted this response.'], 403);
        }

        $key = 'md-cost-survey-receipt:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::RECEIPT_RATE_LIMIT_MAX)) {
            return response()->json(['ok' => false, 'message' => 'Too many receipt requests. Try again in a few minutes.'], 429);
        }
        RateLimiter::hit($key, self::RECEIPT_RATE_LIMIT_DECAY_SECONDS);

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email:rfc', 'max:255'],
        ]);
        if ($validator->fails()) {
            return response()->json(['ok' => false, 'message' => 'Enter a valid email address.'], 422);
        }

        $email = (string) $validator->validated()['email'];
        Notification::route('mail', $email)->notify(new MatchDirectorCostSurveyReceiptNotification($response));

        return response()->json(['ok' => true, 'message' => 'Receipt sent to '.$email.'.']);
    }

    // ── Admin: index, show, export ─────────────────────────────────────

    public function index(Request $request): View
    {
        $provinceFilter = (string) $request->query('province', '');
        $disciplineFilter = (string) $request->query('disciplines', '');

        $query = MatchDirectorCostSurveyResponse::query()->orderByDesc('submitted_at')->orderByDesc('updated_at');

        if ($disciplineFilter !== '' && in_array($disciplineFilter, ['CF', 'PR22', 'both'], true)) {
            $query->where('disciplines', $disciplineFilter);
        }

        /** @var \Illuminate\Pagination\LengthAwarePaginator $responses */
        $responses = $query->paginate(50)->withQueryString();

        $filtered = $responses->getCollection();
        if ($provinceFilter !== '') {
            $filtered = $filtered->filter(function (MatchDirectorCostSurveyResponse $row) use ($provinceFilter) {
                return in_array($provinceFilter, $this->provincesFromResponse($row), true);
            });
        }
        $responses->setCollection($filtered->values());

        $rows = $responses->getCollection()->map(function (MatchDirectorCostSurveyResponse $row) {
            return [
                'id' => $row->id,
                'name' => $row->respondent_name,
                'organisation' => $row->organisation,
                'provinces' => $this->provincesFromResponse($row),
                'disciplines' => $row->disciplines,
                'status' => $row->status,
                'submitted_at' => $row->submitted_at,
                'updated_at' => $row->updated_at,
                'perFormat' => $this->calculator->perFormatStatus(is_array($row->answers) ? $row->answers : []),
                // Rolled up by calculateAll() at submit time. True when
                // at least one answered profile is still flagged as
                // "costs incomplete" or the MD didn't answer the costs
                // completeness question. Index view shows a badge.
                'has_incomplete_costs' => (bool) (is_array($row->results)
                    ? ($row->results['hasIncompleteCosts'] ?? false)
                    : false),
            ];
        });

        return view('admin.md-cost-surveys.index', [
            'responses' => $responses,
            'rows' => $rows,
            'provinces' => MatchDirectorCostCalculator::PROVINCES,
            'provinceFilter' => $provinceFilter,
            'disciplineFilter' => $disciplineFilter,
            'formats' => MatchDirectorCostCalculator::FORMATS,
            'closesAt' => $this->settings->closesAt(),
            'notificationEmail' => $this->settings->notificationEmail(),
        ]);
    }

    public function adminShow(MatchDirectorCostSurveyResponse $response): View
    {
        return view('admin.md-cost-surveys.show', [
            'response' => $response,
            'calculator' => $this->calculator,
            'figureLabels' => MatchDirectorCostCalculator::FIGURE_LABELS,
            'costSections' => MatchDirectorCostCalculator::COST_SECTIONS,
            'personnelLabels' => MatchDirectorCostCalculator::PERSONNEL_COSTS,
            'deductionLabels' => MatchDirectorCostCalculator::ACTUAL_DEDUCTIONS,
            'summary' => $this->renderSummary($response),
        ]);
    }

    public function exportJson(): Response
    {
        $rows = MatchDirectorCostSurveyResponse::query()->orderByDesc('submitted_at')->get()->map(fn (MatchDirectorCostSurveyResponse $row) => [
            'id' => $row->id,
            'submission_uuid' => $row->submission_uuid,
            'respondent_name' => $row->respondent_name,
            'organisation' => $row->organisation,
            'disciplines' => $row->disciplines,
            'status' => $row->status,
            'submitted_at' => $row->submitted_at?->toIso8601String(),
            'created_at' => $row->created_at?->toIso8601String(),
            'updated_at' => $row->updated_at?->toIso8601String(),
            'answers' => $row->answers,
            'results' => $row->results,
            'issues' => $row->issues,
        ])->values();

        return response(
            (string) json_encode([
                'exported_at' => Carbon::now()->toIso8601String(),
                'count' => $rows->count(),
                'responses' => $rows,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            200,
            [
                'Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="md-cost-survey-responses-'.Carbon::now()->format('Ymd-His').'.json"',
            ],
        );
    }

    public function exportCsv(): StreamedResponse
    {
        $filename = 'md-cost-survey-responses-'.Carbon::now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

            // Single streaming pass. The previous implementation
            // bootstrapped the header from a first query and then
            // reopened the cursor with `->skip(1)` to emit the rest —
            // which SQLite rejects (`OFFSET` without `LIMIT` is a
            // syntax error) and MariaDB tolerates only by accident.
            // Keep the header derived from the first row's keys, but
            // reuse the same cursor for the remaining rows.
            $columns = [];
            $wroteHeader = false;
            foreach (MatchDirectorCostSurveyResponse::query()->orderByDesc('submitted_at')->cursor() as $row) {
                $flat = $this->flattenForCsv($row);
                if (! $wroteHeader) {
                    $columns = array_keys($flat);
                    fputcsv($out, $columns);
                    $wroteHeader = true;
                }
                $ordered = [];
                foreach ($columns as $column) {
                    $ordered[] = $flat[$column] ?? '';
                }
                fputcsv($out, array_map([$this, 'csvCellSanitize'], $ordered));
            }

            if (! $wroteHeader) {
                fputcsv($out, ['id', 'respondent_name', 'organisation', 'status']);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=utf-8',
        ]);
    }

    // ── Helpers ────────────────────────────────────────────────────────

    /**
     * @return array{0: ?string, 1: ?string, 2: ?Cookie}
     */
    private function resolveDraftToken(Request $request): array
    {
        $raw = $request->cookie(self::DRAFT_COOKIE);
        if (is_string($raw) && strlen($raw) === 64 && ctype_xdigit($raw)) {
            return [$raw, hash('sha256', $raw), null];
        }

        $new = bin2hex(random_bytes(32));
        $cookie = cookie(
            name: self::DRAFT_COOKIE,
            value: $new,
            minutes: self::DRAFT_COOKIE_TTL_MINUTES,
            path: '/surveys/match-director-costs',
            domain: null,
            secure: request()->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: 'Lax',
        );

        return [$new, hash('sha256', $new), $cookie];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validatePayloadShape(Request $request): ?array
    {
        $payload = $request->input('payload');
        if (! is_array($payload)) {
            return null;
        }
        if (! isset($payload['respondent']) || ! is_array($payload['respondent'])) {
            return null;
        }
        if (! isset($payload['profiles']) || ! is_array($payload['profiles'])) {
            return null;
        }

        $respondent = $payload['respondent'];
        $respondent['name'] = is_scalar($respondent['name'] ?? null) ? (string) $respondent['name'] : '';
        $respondent['organisation'] = is_scalar($respondent['organisation'] ?? null) ? (string) $respondent['organisation'] : '';
        // Disciplines is validated downstream; don't coerce an empty value
        // into 'CF' here or the "pick your discipline" check never fires.
        $respondent['disciplines'] = is_scalar($respondent['disciplines'] ?? null) ? (string) $respondent['disciplines'] : '';
        $payload['respondent'] = $respondent;

        return $payload;
    }

    private function publicConstants(): array
    {
        return [
            'formats' => MatchDirectorCostCalculator::FORMATS,
            'disciplineLabels' => MatchDirectorCostCalculator::DISCIPLINE_LABELS,
            'provinces' => MatchDirectorCostCalculator::PROVINCES,
            'personnelCosts' => MatchDirectorCostCalculator::PERSONNEL_COSTS,
            'sections' => MatchDirectorCostCalculator::COST_SECTIONS,
            'actualDeductions' => MatchDirectorCostCalculator::ACTUAL_DEDUCTIONS,
            'figures' => MatchDirectorCostCalculator::FIGURE_LABELS,
            'rates' => MatchDirectorCostCalculator::RATES,
        ];
    }

    private function closedView(): View
    {
        return view('surveys.md-cost.closed', [
            'closedAt' => $this->settings->closesAt(),
        ]);
    }

    private function notifyAdmins(MatchDirectorCostSurveyResponse $response, bool $isResubmission): void
    {
        $email = $this->settings->notificationEmail();
        if ($email === null) {
            return;
        }

        Notification::route('mail', $email)
            ->notify(new MatchDirectorCostSurveySubmittedNotification($response, $isResubmission));
    }

    private function priorSubmissionForHash(string $hash, int $exceptId): bool
    {
        return MatchDirectorCostSurveyResponse::query()
            ->where('draft_token_hash', $hash)
            ->where('id', '!=', $exceptId)
            ->whereNotNull('submitted_at')
            ->exists();
    }

    /**
     * @return array<string, scalar|null>
     */
    private function flattenForCsv(MatchDirectorCostSurveyResponse $row): array
    {
        $results = is_array($row->results) ? $row->results : [];
        $flat = [
            'id' => $row->id,
            'submission_uuid' => $row->submission_uuid,
            'respondent_name' => $row->respondent_name,
            'organisation' => $row->organisation,
            'disciplines' => $row->disciplines,
            'status' => $row->status,
            'submitted_at' => $row->submitted_at?->toIso8601String(),
            'created_at' => $row->created_at?->toIso8601String(),
            'updated_at' => $row->updated_at?->toIso8601String(),
            'provinces' => implode('|', $this->provincesFromResponse($row)),
            // Top-level flag so SAPRF can filter the CSV to only
            // complete responses when computing averages.
            'has_incomplete_costs' => ! empty($results['hasIncompleteCosts']) ? 'yes' : 'no',
            'issues' => is_array($row->issues) ? implode(' | ', $row->issues) : '',
        ];

        $perFormat = $this->calculator->perFormatStatus(is_array($row->answers) ? $row->answers : []);
        foreach (MatchDirectorCostCalculator::FORMATS as $format) {
            foreach (['CF', 'PR22'] as $code) {
                $flat['status_'.$format['id'].'_'.$code] = $perFormat[$format['id']][$code] ?? '';
            }
        }

        $profiles = is_array($results['profiles'] ?? null) ? $results['profiles'] : [];
        foreach ($profiles as $formatId => $format) {
            if (! is_array($format)) {
                continue;
            }
            foreach (($format['disciplines'] ?? []) as $code => $data) {
                if (! is_array($data)) {
                    continue;
                }
                $prefix = 'r_'.$formatId.'_'.$code.'_';
                $flat[$prefix.'province'] = $data['province'] ?? null;
                $flat[$prefix.'costs_completeness'] = $data['costsCompleteness'] ?? '';
                $flat[$prefix.'is_provisional'] = ! empty($data['isProvisional']) ? 'yes' : 'no';
                $flat[$prefix.'attendance'] = $data['entries']['attendance'] ?? null;
                $flat[$prefix.'gross'] = $data['reported']['grossEntryRevenue'] ?? null;
                $flat[$prefix.'op_cash_cost'] = $data['reported']['operatingCashCost'] ?? null;
                $flat[$prefix.'cash_balance'] = $data['reported']['reportedCashBalance'] ?? null;
                $flat[$prefix.'break_even_fee'] = $data['reported']['breakEvenFee'] ?? null;
                $flat[$prefix.'break_even_att'] = $data['reported']['breakEvenAttendance'] ?? null;
                // Optional full-cost-picture context so SAPRF can compare
                // volunteer-run matches to paid ones in the CSV.
                $picture = is_array($data['fullCostPicture'] ?? null) ? $data['fullCostPicture'] : [];
                $flat[$prefix.'volunteer_hours'] = $picture['volunteerHours'] ?? null;
                $flat[$prefix.'volunteer_rate'] = $picture['volunteerRate'] ?? null;
                $flat[$prefix.'volunteer_cost'] = $picture['volunteerCost'] ?? null;
                $flat[$prefix.'donated_value'] = $picture['donatedValue'] ?? null;
                $flat[$prefix.'reusable_share_pct'] = $picture['reusableSharePct'] ?? null;
                $flat[$prefix.'shooter_received'] = $picture['shooterReceived'] ?? null;

                // Locked fee scenarios so SAPRF can crunch "how much
                // would this match have cost through PayFast vs. the
                // MD's actual routing" in a spreadsheet.
                $fees = is_array($data['fees'] ?? null) ? $data['fees'] : [];
                $flat[$prefix.'paid_entry_revenue'] = $fees['paidEntryRevenue'] ?? null;
                $flat[$prefix.'paid_entries'] = $fees['paidEntries'] ?? null;
                foreach (['allPayFast' => 'allpayfast', 'withDirect' => 'withdirect'] as $block => $slug) {
                    $scenario = is_array($fees[$block] ?? null) ? $fees[$block] : [];
                    $flat[$prefix.$slug.'_saprf'] = $scenario['saprf'] ?? null;
                    $flat[$prefix.$slug.'_platform'] = $scenario['platform'] ?? null;
                    $flat[$prefix.$slug.'_processing'] = $scenario['processing'] ?? null;
                    $flat[$prefix.$slug.'_payout'] = $scenario['payout'] ?? null;
                    $flat[$prefix.$slug.'_total_fees'] = $scenario['totalFees'] ?? null;
                    $flat[$prefix.$slug.'_pct_of_revenue'] = $scenario['percentOfPaidRevenue'] ?? null;
                    $flat[$prefix.$slug.'_balance_after_fees'] = $scenario['cashBalanceAfterFees'] ?? null;
                }
            }
        }

        return $flat;
    }

    private function csvCellSanitize(mixed $value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        $str = is_scalar($value) ? (string) $value : json_encode($value);
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@'], true)) {
            $str = "'".$str;
        }

        return $str;
    }

    /**
     * @return list<string>
     */
    private function provincesFromResponse(MatchDirectorCostSurveyResponse $row): array
    {
        $results = is_array($row->results) ? $row->results : [];
        $out = [];
        foreach ($results['profiles'] ?? [] as $format) {
            if (! is_array($format)) {
                continue;
            }
            foreach (($format['disciplines'] ?? []) as $data) {
                if (is_array($data) && ! empty($data['province'])) {
                    $out[(string) $data['province']] = true;
                }
            }
        }

        if ($out === [] && is_array($row->answers)) {
            foreach ($row->answers['profiles'] ?? [] as $format) {
                if (! is_array($format)) {
                    continue;
                }
                foreach ($format as $profile) {
                    if (is_array($profile) && ! empty($profile['province'])) {
                        $out[(string) $profile['province']] = true;
                    }
                }
            }
        }

        return array_keys($out);
    }

    /**
     * @return array<int, array{title: string, lines: array<int, string>}>
     */
    private function renderSummary(MatchDirectorCostSurveyResponse $response): array
    {
        $results = is_array($response->results) ? $response->results : [];
        $profiles = is_array($results['profiles'] ?? null) ? $results['profiles'] : [];
        $sections = [];

        foreach (MatchDirectorCostCalculator::FORMATS as $format) {
            $formatResult = $profiles[$format['id']] ?? null;
            if (! is_array($formatResult)) {
                continue;
            }
            foreach (($formatResult['disciplines'] ?? []) as $code => $data) {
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
                $lines = [];
                if (in_array($basis, ['actual', 'estimated'], true) && isset($data['reported'])) {
                    $r = $data['reported'];
                    $lines[] = ($data['province'] ?? 'Province unanswered').' · '.$r['attendance'].' attendees';
                    if (isset($r['grossEntryRevenue'])) {
                        $lines[] = 'Entry fees: R '.number_format((float) $r['grossEntryRevenue'], 2);
                    }
                    if (isset($r['operatingCashCost'])) {
                        $lines[] = 'Operating cash cost: R '.number_format((float) $r['operatingCashCost'], 2);
                    }
                    if (isset($r['reportedCashBalance'])) {
                        $lines[] = 'Cash balance: R '.number_format((float) $r['reportedCashBalance'], 2);
                    }
                }
                $sections[] = [
                    'title' => $format['label'].' · '.$code.' — '.$label,
                    'lines' => $lines,
                ];
            }
        }

        return $sections;
    }
}
