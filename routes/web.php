<?php

use App\Http\Controllers\AmmoLoadController;
use App\Http\Controllers\AmmoStringController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\ForcePasswordChangeController;
use App\Http\Controllers\BarrelController;
use App\Http\Controllers\BarrelShotEntryController;
use App\Http\Controllers\ClubController;
use App\Http\Controllers\CommunicationsController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CreditRefundController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DecisionController;
use App\Http\Controllers\Developer\BackupController;
use App\Http\Controllers\Developer\MailSettingsController;
use App\Http\Controllers\DivisionController;
use App\Http\Controllers\DocumentsController;
use App\Http\Controllers\EmailLogController;
use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\Exco\DecisionController as ExcoDecisionController;
use App\Http\Controllers\Exco\DisciplinaryCaseController;
use App\Http\Controllers\Exco\ExcoActionController;
use App\Http\Controllers\Exco\ExcoAgendaItemController;
use App\Http\Controllers\Exco\ExcoMeetingController;
use App\Http\Controllers\Exco\ExcoMemberController;
use App\Http\Controllers\Exco\ExcoMinuteAmendmentController;
use App\Http\Controllers\Exco\MatchPublishRequestController;
use App\Http\Controllers\FamilyController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\FederationColourAwardsController;
use App\Http\Controllers\FinancialController;
use App\Http\Controllers\FirearmReferenceController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\LadderSessionController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\LlmsTxtController;
use App\Http\Controllers\MailgunWebhookController;
use App\Http\Controllers\MatchAnnouncementController;
use App\Http\Controllers\MatchController;
use App\Http\Controllers\MatchDirectorCostSurveyController;
use App\Http\Controllers\MatchExpenseController;
use App\Http\Controllers\MatchSurveyController;
use App\Http\Controllers\MatchWorkspaceController;
use App\Http\Controllers\MediaAlbumController;
use App\Http\Controllers\MemberLookupController;
use App\Http\Controllers\MemberSearchController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MembershipFeeTierController;
use App\Http\Controllers\MyPayoutController;
use App\Http\Controllers\NationalTeamAppearanceController;
use App\Http\Controllers\NationalTeamController;
use App\Http\Controllers\NotificationPreferencesController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PostMatchReportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProvincialCommitteeController;
use App\Http\Controllers\ProvincialMembersController;
use App\Http\Controllers\PublicMediaController;
use App\Http\Controllers\PublicNationalTeamController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\QualificationRuleController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\RifleConfigurationController;
use App\Http\Controllers\RulesController;
use App\Http\Controllers\SascocReportController;
use App\Http\Controllers\SavedDistributionListController;
use App\Http\Controllers\ScoreController;
use App\Http\Controllers\ScoreImportController;
use App\Http\Controllers\SeasonEquipmentController;
use App\Http\Controllers\Selection\PublicSelectionPolicyController;
use App\Http\Controllers\Selection\SelectionAppealController;
use App\Http\Controllers\Selection\SelectionAthleteController;
use App\Http\Controllers\Selection\SelectionCycleController;
use App\Http\Controllers\Selection\SelectionDeclarationController;
use App\Http\Controllers\Selection\SelectionEvaluationController;
use App\Http\Controllers\Selection\SelectionPolicyController;
use App\Http\Controllers\Selection\SelectionWaiverController;
use App\Http\Controllers\Selection\ShooterSelectionController;
use App\Http\Controllers\ShooterProfileController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SiteSettingsController;
use App\Http\Controllers\SponsorController;
use App\Http\Controllers\SponsorTierController;
use App\Http\Controllers\StandingController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\VenueController;
use App\Http\Middleware\ForcePasswordChange;
use App\Models\User;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Volt\Volt;

// ── Public Pages ──

// Homepage — installed PWA launches with ?source=pwa (see manifest start_url).
// Send authenticated members straight to the app shell so an installed launch
// does not land on the guest marketing page.
Route::get('/', function () {
    if (auth()->check() && request()->query('source') === 'pwa') {
        return redirect()->route('dashboard');
    }

    return view('welcome');
})->name('home');

Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('/llms.txt', [LlmsTxtController::class, 'index'])->name('llms');
Route::get('/llms-full.txt', [LlmsTxtController::class, 'full'])->name('llms.full');
// Legal + governance documents are served by a controller so we can render
// the verbatim MD source under docs/legal/ and, for the T&Cs, inject the
// current membership-fee liability cap.
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/code-of-conduct', [LegalController::class, 'codeOfConduct'])->name('legal.code-of-conduct');
Route::get('/conflict-of-interest', [LegalController::class, 'conflictOfInterest'])->name('legal.conflict-of-interest');
Route::get('/constitution', [LegalController::class, 'constitution'])->name('legal.constitution');
Route::get('/judicial-code', [LegalController::class, 'judicialCode'])->name('legal.judicial-code');
Route::get('/social-media-policy', [LegalController::class, 'socialMediaPolicy'])->name('legal.social-media-policy');

// Sport rulebooks — rendered via the same MarkdownDocument pipeline as the
// legal docs so they share the sticky ToC / clause gutter / print chrome.
// The authoritative signed PDFs still live under public/publications/ and
// are linked from each page's header.
// Nested under /rules/ deliberately — the admin panel already owns /divisions
// via Route::resource('divisions', DivisionController::class), so the public
// pages get a /rules/ prefix to avoid the URL collision.
Route::get('/rules', [RulesController::class, 'rulesAndRegulations'])->name('rules.regulations');
Route::get('/rules/divisions', [RulesController::class, 'divisions'])->name('rules.divisions');
Route::get('/rules/pr22-rimfire', [RulesController::class, 'pr22RimfireSeries'])->name('rules.pr22-rimfire');
Route::get('/rules/national-series-2027', [RulesController::class, 'nationalSeries2027'])->name('rules.national-series-2027');

// Public FAQ. Markdown source at docs/faq.md; controller splits on H2 for accordion rendering.
Route::get('/faq', [FaqController::class, 'index'])->name('faq.index');

// Public contact form (with honeypot + time-trap in the controller).
// Deliberately unauthenticated so anyone can reach the federation.
Route::get('/contact', [ContactController::class, 'create'])->name('contact.create');
Route::post('/contact', [ContactController::class, 'store'])->name('contact.store');
Route::get('/contact/thanks', [ContactController::class, 'thanks'])->name('contact.thanks');
Route::get('/events', [MatchController::class, 'publicIndex'])->name('events.index');
Route::get('/events/{match}', [MatchController::class, 'publicShow'])->name('events.show');
// JSON scoreboard for the live Alpine poll on /events/{match}. Same payload
// the server-rendered Blade receives on first paint, so the client can
// replace the table in place without a full reload.
Route::get('/events/{match}/live-scores.json', [MatchController::class, 'liveScoresJson'])->name('events.live-scores');
// Phase 4.9: public results exports — anyone with the URL can download.
Route::get('/events/{match}/results.csv', [MatchController::class, 'publicExportCsv'])->name('events.results.csv');
Route::get('/events/{match}/results.pdf', [MatchController::class, 'publicExportPdf'])->name('events.results.pdf');
// Public standings — split by discipline so each one has its own URL,
// title, canonical, counting-rule line and live/next-match strip. The
// bare /standings URL stays live and 301s to /standings/prs (or
// /standings/pr22 when ?series=PR22) so old external bookmarks keep
// working. Every other filter (season, level, division_id, province_id,
// search) survives the redirect — see StandingController::publicRedirect.
Route::get('/standings', [StandingController::class, 'publicRedirect'])->name('standings.public');
Route::get('/standings/prs', [StandingController::class, 'publicDisciplineIndex'])
    ->defaults('series', 'PRS')
    ->name('standings.prs');
Route::get('/standings/pr22', [StandingController::class, 'publicDisciplineIndex'])
    ->defaults('series', 'PR22')
    ->name('standings.pr22');

Route::get('/season', [SeasonEquipmentController::class, 'index'])->name('season.equipment');
Route::get('/season/{year}/gear/{category}/{brand}', [SeasonEquipmentController::class, 'gear'])
    ->whereNumber('year')
    ->where('category', '[a-z_]+')
    ->where('brand', '.*')
    ->name('season.equipment.gear');
Route::get('/season/{year}', [SeasonEquipmentController::class, 'show'])
    ->whereNumber('year')
    ->name('season.equipment.year');

if (app()->environment('local')) {
    Route::get('/season-preview', [SeasonEquipmentController::class, 'preview'])->name('season.preview');
    Route::get('/season-preview/{year}', [SeasonEquipmentController::class, 'previewYear'])
        ->whereNumber('year')
        ->name('season.preview.year');
}

// Public "Represented South Africa" roster — every IPRF World Championship
// appearance grouped by year. Powered by the admin-maintained
// national_team_appearances table (admin UI lives at /national-team under
// the Exco role group, which is why the public URL uses a different slug).
Route::get('/sa-team', [PublicNationalTeamController::class, 'index'])->name('sa-team.index');
Route::get('/sa-team/{year}', [PublicNationalTeamController::class, 'index'])
    ->whereNumber('year')
    ->name('sa-team.year');

// Public photo library (albums + accessible lightbox).
Route::get('/media', [PublicMediaController::class, 'index'])->name('media.index');
Route::get('/media/{album:slug}', [PublicMediaController::class, 'show'])->name('media.show');

// Legacy shooter URL. Kept live so external bookmarks and the many
// {{ url('/standings/'.$season.'/shooter/'.$user->id) }} template links
// scattered through the app don't break. When the user has a SAPRF
// membership number we 301 to the new canonical /shooters/{saprfNumber}
// URL; when they don't (imports, guest shooters), we render in place.
Route::get('/standings/{season}/shooter/{user}', function (string $season, User $user) {
    $saprfNumber = $user->membership?->saprf_number;

    if ($saprfNumber !== null && $saprfNumber !== '') {
        return redirect()->route('shooters.show.season', [
            'saprfNumber' => $saprfNumber,
            'season' => $season,
        ], 301);
    }

    return app(StandingController::class)->publicShooter($season, $user);
})->name('standings.shooter');

// Canonical public shooter profile. saprfNumber is a string on the
// Membership model — some legacy imports use SAPRF-IMPORT-… prefixes,
// so the where() constraint is deliberately permissive.
Route::get('/shooters/{saprfNumber}', [ShooterProfileController::class, 'show'])
    ->where('saprfNumber', '[A-Za-z0-9\\-]+')
    ->name('shooters.show');
Route::get('/shooters/{saprfNumber}/{season}', [ShooterProfileController::class, 'show'])
    ->where('saprfNumber', '[A-Za-z0-9\\-]+')
    ->where('season', '[0-9]{4}')
    ->name('shooters.show.season');
Route::get('/verify/{saprfNumber}', [MembershipController::class, 'verify'])->name('membership.verify');

// Public verbatim publication of the SAPRF selection policy (current
// season by default, historical seasons via the optional second segment).
Route::get('/selection/{series}-policy/{season?}', [PublicSelectionPolicyController::class, 'show'])
    ->where('series', 'pr22|prs')
    ->where('season', '[0-9]{4}')
    ->name('selection.policy.public');

// Public Match Director Cost Survey — one shareable link, no auth. Drafts
// persist against a httpOnly cookie on the respondent's browser; the
// controller rate-limits submit + autosave + receipt independently so a
// leak of the URL can't drain the mail budget. See
// [MatchDirectorCostSurveyController] for the full contract.
Route::get('/surveys/match-director-costs', [MatchDirectorCostSurveyController::class, 'show'])
    ->name('surveys.md-cost.show');
Route::post('/surveys/match-director-costs/draft', [MatchDirectorCostSurveyController::class, 'autosave'])
    ->name('surveys.md-cost.autosave');
Route::post('/surveys/match-director-costs', [MatchDirectorCostSurveyController::class, 'submit'])
    ->name('surveys.md-cost.submit');
Route::get('/surveys/match-director-costs/thanks', [MatchDirectorCostSurveyController::class, 'thanks'])
    ->name('surveys.md-cost.thanks');
Route::post('/surveys/match-director-costs/{response}/receipt', [MatchDirectorCostSurveyController::class, 'receipt'])
    ->whereNumber('response')
    ->name('surveys.md-cost.receipt');

// Public Documents landing page — a directory of every SAPRF-published
// policy, selection process and legal document. Unauth so anyone can find
// governance material without needing to know the individual URLs. Ships
// with a cross-document search at /documents/search?q=…
Route::get('/documents', [DocumentsController::class, 'index'])
    ->name('documents.index');
Route::get('/documents/search', [DocumentsController::class, 'search'])
    ->name('documents.search');

// Decision Register — logged-in members only (anonymous reactions).
Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/decisions', [DecisionController::class, 'index'])
        ->name('decisions.index');
    Route::post('/decisions/{decision}/react', [DecisionController::class, 'react'])
        ->name('decisions.react');

    // Anonymous post-match survey. Only shooters who entered or shot the
    // match can answer, and only while the window is open. The service
    // writes a "this user replied" row separately from the answer row so
    // staff never sees the two joined. Kept off the `profile.complete`
    // guard so a shooter whose profile lapsed (expired membership, etc.)
    // can still answer the survey — same reasoning as the Decision
    // Register which also sits above.
    Route::get('/matches/{match}/survey', [MatchSurveyController::class, 'show'])
        ->name('matches.survey.show');
    Route::post('/matches/{match}/survey', [MatchSurveyController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('matches.survey.store');

    // Match-agnostic "what does the questionnaire look like?" preview —
    // open to any logged-in SAPRF member. Match Directors use this to
    // proof the form before a match; shooters use it to know what
    // they'll be asked afterwards. Not tied to any match row.
    Route::get('/survey/specimen', [MatchSurveyController::class, 'specimen'])
        ->name('survey.specimen');
});

// ── PayFast ITN Webhook (no auth / session / CSRF — PayFast POSTs here) ──
Route::post('/webhooks/payfast', [PaymentController::class, 'notify'])
    ->name('payments.notify')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        ForcePasswordChange::class,
    ]);

// ── Mailgun webhook (delivered / failed / complained events) ──
// No auth / session / CSRF — Mailgun POSTs here from its own servers.
// The controller itself verifies the HMAC-SHA256 signature on every
// request and rejects anything with a bad signature or stale timestamp.
Route::post('/webhooks/mailgun', [MailgunWebhookController::class, 'handle'])
    ->name('webhooks.mailgun')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        ForcePasswordChange::class,
    ]);

// ── RFC 8058 one-click email unsubscribe ──
// Signed URL, no session. Gmail POSTs here directly when a user clicks
// its built-in "Unsubscribe" link on a message that carries our
// List-Unsubscribe / List-Unsubscribe-Post headers. GET shows a confirm
// page so a prefetch cannot mute anyone. POST performs the unsubscribe.
Route::match(['GET', 'POST'], '/email/unsubscribe/{user}', [EmailUnsubscribeController::class, 'handle'])
    ->middleware('signed')
    ->name('email.unsubscribe')
    ->withoutMiddleware([
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        ForcePasswordChange::class,
    ]);

// ── Public Account Handover (junior accepts their account from parent) ──
Route::get('/family/handover/{token}', [FamilyController::class, 'acceptHandover'])->name('family.handover.accept');
Route::post('/family/handover/{token}', [FamilyController::class, 'completeHandover'])->name('family.handover.complete');

// ── Signed "I paid on the old site" confirmation ──
// Reached from the MD-triggered payment-inquiry email. Signed URL, no
// session required. The GET renders a landing page; the POST is what
// actually flips the row to `waived` (two-step so a link preview or
// forwarded email cannot silently self-confirm).
Route::get('/registrations/{registration}/confirm-old-site-payment', [RegistrationController::class, 'showOldSitePaymentConfirmation'])
    ->middleware('signed')
    ->name('registrations.confirm-old-site-payment.show');
Route::post('/registrations/{registration}/confirm-old-site-payment', [RegistrationController::class, 'confirmOldSitePayment'])
    ->middleware('signed')
    ->name('registrations.confirm-old-site-payment.apply');
Route::get('/registrations/{registration}/confirm-old-site-payment/done', [RegistrationController::class, 'oldSitePaymentConfirmationDone'])
    ->middleware('signed')
    ->name('registrations.confirm-old-site-payment.done');

// ── Auth (guest only) ──

Route::middleware('guest')->group(function (): void {
    Volt::route('/login', 'pages.auth.login')->name('login');
    Volt::route('/register', 'pages.auth.register')->name('register');
    Volt::route('/forgot-password', 'pages.auth.forgot-password')->name('password.request');
    Volt::route('/invitation/{token}', 'pages.auth.accept-invitation')->name('invitation.accept');
});

// Kept outside the guest group on purpose. A member who still has a
// session (remember-me, or they requested the link while signed in)
// must be able to open the email link. The guest middleware would
// otherwise send them straight to the dashboard, and Settings still
// asks for the password they no longer have.
Volt::route('/reset-password/{token}', 'pages.auth.reset-password')->name('password.reset');

Route::post('/logout', function () {
    Auth::logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect('/');
})->name('logout')->middleware('auth');

// ── Email Verification ──
// Signed link works on ANY device (no session required). OTP form remains as fallback.

Route::get('/email/verify/{id}/{hash}', EmailVerificationController::class)
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::middleware('auth')->group(function (): void {
    Volt::route('/verify-email', 'pages.auth.verify-email')->name('verification.notice');
});

// ── Authenticated ──

// Force password change — must be reachable BEFORE the profile.complete + verified
// gates so a fresh seeded user with a starter password can change it.
Route::middleware('auth')->group(function (): void {
    Route::get('/password/force-change', [ForcePasswordChangeController::class, 'edit'])->name('password.force.edit');
    Route::put('/password/force-change', [ForcePasswordChangeController::class, 'update'])->name('password.force.update');
});

// PWA Web Push — routes are auth+verified only (NOT gated by profile.complete)
// so users landing on the profile page with incomplete SASCOC fields can
// still toggle push on/off from the notification-preferences form.
Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/push/vapid-public-key', [PushSubscriptionController::class, 'vapidKey'])->name('push.vapid-key');
    Route::post('/push/subscribe', [PushSubscriptionController::class, 'store'])->name('push.subscribe');
    Route::delete('/push/subscribe', [PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
    Route::post('/push/test', [PushSubscriptionController::class, 'test'])->name('push.test');
});

// Developer-only user impersonation. Sits OUTSIDE the profile.complete
// gate — a developer may need to impersonate a member whose profile is
// incomplete (that's often what they're trying to diagnose). The stop
// route is deliberately not gated on the developer role because at
// stop-time the session is authenticated as the impersonated target,
// not the developer.
Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware('role:developer')->group(function (): void {
        Route::post('/impersonate/{user}', [ImpersonationController::class, 'start'])
            ->name('impersonate.start');
    });
    Route::get('/impersonate-stop', [ImpersonationController::class, 'stop'])
        ->name('impersonate.stop');
});

Route::middleware(['auth', 'verified', 'profile.complete'])->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/dashboard/view-mode', [DashboardController::class, 'switchViewMode'])->name('dashboard.view-mode');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password.update');
    Route::put('/profile/notification-preferences', [NotificationPreferencesController::class, 'update'])
        ->name('profile.notification-preferences.update');
    // Save-only endpoint for the one-time post-login prompt. Lives
    // inside the profile.complete group because by the time the banner
    // can appear the user has already landed on an authed page — if
    // they're on the force-password or SASCOC-complete flow the banner
    // itself is hidden by the layout component.
    Route::post('/profile/score-notification-prompt', [NotificationPreferencesController::class, 'savePrompt'])
        ->name('profile.score-notification-prompt.save');

    // Family / Managed Junior Accounts
    Route::prefix('family')->name('family.')->group(function (): void {
        Route::get('/', [FamilyController::class, 'index'])->name('index');
        Route::get('/add', [FamilyController::class, 'create'])->name('create');
        Route::post('/', [FamilyController::class, 'store'])->name('store');
        Route::get('/{junior}', [FamilyController::class, 'show'])->name('show');
        Route::get('/{junior}/edit', [FamilyController::class, 'edit'])->name('edit');
        Route::put('/{junior}', [FamilyController::class, 'update'])->name('update');
        Route::delete('/{junior}', [FamilyController::class, 'destroy'])->name('destroy');
        Route::post('/{junior}/handover', [FamilyController::class, 'startHandover'])->name('handover.start');
        Route::delete('/{junior}/handover', [FamilyController::class, 'cancelHandover'])->name('handover.cancel');
    });

    // Firearm reference data — user-submitted entries
    Route::post('/api/firearm-makes', [FirearmReferenceController::class, 'storeMake'])->name('api.firearm-makes.store');
    Route::post('/api/firearm-models', [FirearmReferenceController::class, 'storeModel'])->name('api.firearm-models.store');
    Route::post('/api/firearm-calibres', [FirearmReferenceController::class, 'storeCalibre'])->name('api.firearm-calibres.store');

    // Optic reference data — user-submitted entries
    Route::post('/api/optic-makes', [FirearmReferenceController::class, 'storeOpticMake'])->name('api.optic-makes.store');
    Route::post('/api/optic-models', [FirearmReferenceController::class, 'storeOpticModel'])->name('api.optic-models.store');

    // Standings (dashboard context — authenticated)
    Route::get('/app/standings', [StandingController::class, 'index'])->name('standings.index');
    Route::get('/app/standings/{series}/{season}', [StandingController::class, 'show'])->name('standings.show');

    // Event Registration (auth required)
    Route::get('/events/{match}/register', [MatchController::class, 'showRegistration'])->name('events.register');
    Route::post('/events/{match}/register', [MatchController::class, 'storeRegistration'])->name('events.register.store');
    // Sponsor search: look up another member by name or SAPRF number to enter
    // or pay for them on this match. Auth-only; no PII beyond name/number.
    Route::get('/events/{match}/members/search', [MemberSearchController::class, 'search'])
        ->middleware('throttle:30,1')
        ->name('events.members.search');
    Route::middleware(['role:developer|exco|owner|admin|chair|iprf_selector|provincial_admin', 'throttle:30,1'])
        ->get('/members/search', [MemberLookupController::class, 'search'])
        ->name('members.search');

    // ── Notification Centre — member archive ──
    Route::get('/communications', [CommunicationsController::class, 'index'])->name('communications.index');
    Route::get('/communications/unread-count', [CommunicationsController::class, 'unreadCount'])->name('communications.unread-count');
    Route::get('/communications/{announcement}', [CommunicationsController::class, 'show'])->name('communications.show');
    Route::post('/communications/{announcement}/acknowledge', [CommunicationsController::class, 'acknowledge'])->name('communications.acknowledge');
    Route::get('/communications/{announcement}/attachments/{attachment}', [CommunicationsController::class, 'attachment'])->name('communications.attachment');

    // Stateless markdown -> HTML endpoint. Used by every composer (Exco
    // announcement composer + MD match bulletin composer). No side effects,
    // so we keep it outside the role gate so match directors can preview too.
    Route::post('/announcements/body-preview', [AnnouncementController::class, 'bodyPreview'])->name('announcements.body-preview');

    // ── Notification Centre — Exco / Chair compose + admin ──
    Route::middleware(['role:developer|exco|chair'])->group(function (): void {
        Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
        Route::get('/announcements/create', [AnnouncementController::class, 'create'])->name('announcements.create');
        Route::post('/announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
        Route::post('/announcements/preview', [AnnouncementController::class, 'preview'])->name('announcements.preview');
        Route::get('/announcements/recipients/search', [AnnouncementController::class, 'searchRecipients'])->name('announcements.recipients.search');
        Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show'])->name('announcements.show');
        Route::get('/announcements/{announcement}/attachments/{attachment}', [AnnouncementController::class, 'attachment'])->name('announcements.attachment');
        Route::delete('/announcements/{announcement}/attachments/{attachment}', [AnnouncementController::class, 'destroyAttachment'])->name('announcements.attachment.destroy');
        Route::get('/announcements/{announcement}/outstanding-acknowledgements.csv', [AnnouncementController::class, 'outstandingAcknowledgementsCsv'])->name('announcements.outstanding-csv');
        Route::post('/announcements/{announcement}/send', [AnnouncementController::class, 'send'])->name('announcements.send');
        Route::post('/announcements/{announcement}/approve', [AnnouncementController::class, 'approve'])->name('announcements.approve');
        Route::post('/announcements/{announcement}/cancel', [AnnouncementController::class, 'cancel'])->name('announcements.cancel');
        Route::post('/announcements/{announcement}/retract', [AnnouncementController::class, 'retract'])->name('announcements.retract');
        Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');

        // Reusable audience rule sets — Exco-only CRUD; resolver expands
        // saved_list rules embedded on any announcement at send time.
        Route::get('/saved-lists', [SavedDistributionListController::class, 'index'])->name('saved-lists.index');
        Route::get('/saved-lists/create', [SavedDistributionListController::class, 'create'])->name('saved-lists.create');
        Route::post('/saved-lists', [SavedDistributionListController::class, 'store'])->name('saved-lists.store');
        Route::post('/saved-lists/preview', [SavedDistributionListController::class, 'preview'])->name('saved-lists.preview');
        Route::get('/saved-lists/{savedList}/edit', [SavedDistributionListController::class, 'edit'])->name('saved-lists.edit');
        Route::put('/saved-lists/{savedList}', [SavedDistributionListController::class, 'update'])->name('saved-lists.update');
        Route::delete('/saved-lists/{savedList}', [SavedDistributionListController::class, 'destroy'])->name('saved-lists.destroy');
    });

    // ── ExCo workspace — meetings, action items, disciplinary cases ──
    // Confidential to ExCo/Chair (developer for support). Owner/admin
    // do NOT get in here even though they see most other admin surfaces.
    Route::middleware(['role:developer|exco|chair'])->prefix('exco')->name('exco.')->group(function (): void {
        // AI prompt reference. Anyone with ExCo access can view.
        Route::get('/prompts', [ExcoMeetingController::class, 'prompts'])->name('prompts');

        // Committee roster + per-member position editing. Positions
        // render alongside owner names in minutes / agenda.
        Route::get('/members', [ExcoMemberController::class, 'index'])->name('members.index');
        Route::put('/members/{user}', [ExcoMemberController::class, 'update'])->name('members.update');

        // JSON import. Uses the notice→JSON AI prompt to shell up a
        // whole meeting + agenda in one paste. Defined BEFORE the
        // /meetings/{meeting} routes so /meetings/import is not caught
        // by the {meeting} wildcard.
        Route::get('/meetings/import', [ExcoMeetingController::class, 'showImportForm'])->name('meetings.import.form');
        Route::post('/meetings/import', [ExcoMeetingController::class, 'import'])->name('meetings.import');

        // Meetings + nested agenda items.
        Route::get('/meetings', [ExcoMeetingController::class, 'index'])->name('meetings.index');
        Route::get('/meetings/create', [ExcoMeetingController::class, 'create'])->name('meetings.create');
        Route::post('/meetings', [ExcoMeetingController::class, 'store'])->name('meetings.store');
        Route::get('/meetings/{meeting}', [ExcoMeetingController::class, 'show'])->name('meetings.show');
        Route::get('/meetings/{meeting}/edit', [ExcoMeetingController::class, 'edit'])->name('meetings.edit');
        Route::put('/meetings/{meeting}', [ExcoMeetingController::class, 'update'])->name('meetings.update');
        Route::delete('/meetings/{meeting}', [ExcoMeetingController::class, 'destroy'])->name('meetings.destroy');
        Route::post('/meetings/{meeting}/transition', [ExcoMeetingController::class, 'transition'])->name('meetings.transition');

        // Archive (closed meetings) + unarchive. Soft-hide alternative to
        // hard delete so audit logs and linked actions survive intact.
        Route::post('/meetings/{meeting}/archive', [ExcoMeetingController::class, 'archive'])->name('meetings.archive');
        Route::post('/meetings/{meeting}/unarchive', [ExcoMeetingController::class, 'unarchive'])->name('meetings.unarchive');

        // Printable minutes + circulation/adoption lifecycle.
        Route::get('/meetings/{meeting}/minutes/print', [ExcoMeetingController::class, 'printMinutes'])->name('meetings.minutes.print');
        Route::post('/meetings/{meeting}/mark-circulated', [ExcoMeetingController::class, 'markCirculated'])->name('meetings.mark-circulated');
        Route::post('/meetings/{meeting}/resend-circulation', [ExcoMeetingController::class, 'resendCirculation'])->name('meetings.resend-circulation');
        Route::post('/meetings/{meeting}/mark-adopted', [ExcoMeetingController::class, 'markAdopted'])->name('meetings.mark-adopted');

        Route::post('/meetings/{meeting}/agenda', [ExcoAgendaItemController::class, 'store'])->name('meetings.agenda.store');
        Route::post('/meetings/{meeting}/agenda/import', [ExcoMeetingController::class, 'importAgenda'])->name('meetings.agenda.import');
        Route::post('/meetings/{meeting}/minutes/import', [ExcoMeetingController::class, 'importMinutes'])->name('meetings.minutes.import');
        Route::put('/meetings/{meeting}/agenda/{agendaItem}', [ExcoAgendaItemController::class, 'update'])->name('meetings.agenda.update');
        Route::delete('/meetings/{meeting}/agenda/{agendaItem}', [ExcoAgendaItemController::class, 'destroy'])->name('meetings.agenda.destroy');
        Route::post('/meetings/{meeting}/agenda/{agendaItem}/move', [ExcoAgendaItemController::class, 'move'])->name('meetings.agenda.move');

        Route::post('/meetings/{meeting}/actions', [ExcoActionController::class, 'storeForMeeting'])->name('meetings.actions.store');

        // Proposed amendments to circulated minutes. Submittable during
        // the review window (circulated -> adopted); resolved by chair.
        Route::post('/meetings/{meeting}/amendments', [ExcoMinuteAmendmentController::class, 'store'])->name('meetings.amendments.store');
        Route::post('/meetings/{meeting}/amendments/{amendment}/resolve', [ExcoMinuteAmendmentController::class, 'resolve'])->name('meetings.amendments.resolve');
        Route::delete('/meetings/{meeting}/amendments/{amendment}', [ExcoMinuteAmendmentController::class, 'destroy'])->name('meetings.amendments.destroy');

        // Actions (standalone list + CRUD).
        Route::get('/actions', [ExcoActionController::class, 'index'])->name('actions.index');
        Route::post('/actions', [ExcoActionController::class, 'store'])->name('actions.store');
        Route::put('/actions/{action}', [ExcoActionController::class, 'update'])->name('actions.update');
        Route::post('/actions/{action}/status', [ExcoActionController::class, 'setStatus'])->name('actions.set-status');
        Route::delete('/actions/{action}', [ExcoActionController::class, 'destroy'])->name('actions.destroy');

        // Match publish approval queue. MDs raise a publish request
        // from their match workspace; ExCo clears or declines it here.
        Route::get('/match-publish-requests', [MatchPublishRequestController::class, 'index'])
            ->name('match-publish-requests.index');
        Route::post('/match-publish-requests/{match}/approve', [MatchPublishRequestController::class, 'approve'])
            ->name('match-publish-requests.approve');
        Route::post('/match-publish-requests/{match}/reject', [MatchPublishRequestController::class, 'reject'])
            ->name('match-publish-requests.reject');

        // Decision Register (ExCo writes / publishes).
        Route::get('/decisions', [ExcoDecisionController::class, 'index'])->name('decisions.index');
        Route::get('/decisions/create', [ExcoDecisionController::class, 'create'])->name('decisions.create');
        Route::post('/decisions', [ExcoDecisionController::class, 'store'])->name('decisions.store');
        Route::post('/decisions/publish-batch', [ExcoDecisionController::class, 'publishBatch'])->name('decisions.publish-batch');
        Route::get('/decisions/{decision}/edit', [ExcoDecisionController::class, 'edit'])->name('decisions.edit');
        Route::put('/decisions/{decision}', [ExcoDecisionController::class, 'update'])->name('decisions.update');
        Route::post('/decisions/{decision}/publish', [ExcoDecisionController::class, 'publish'])->name('decisions.publish');
        Route::delete('/decisions/{decision}', [ExcoDecisionController::class, 'destroy'])->name('decisions.destroy');
        Route::post('/decisions/visibility', [ExcoDecisionController::class, 'updateVisibility'])->name('decisions.visibility');

        // Disciplinary case register.
        Route::get('/disciplinary', [DisciplinaryCaseController::class, 'index'])->name('disciplinary.index');
        Route::get('/disciplinary/create', [DisciplinaryCaseController::class, 'create'])->name('disciplinary.create');
        Route::post('/disciplinary', [DisciplinaryCaseController::class, 'store'])->name('disciplinary.store');
        Route::get('/disciplinary/subject-search', [DisciplinaryCaseController::class, 'subjectSearch'])->name('disciplinary.subject-search');
        Route::get('/disciplinary/{case}', [DisciplinaryCaseController::class, 'show'])->name('disciplinary.show');
        Route::get('/disciplinary/{case}/edit', [DisciplinaryCaseController::class, 'edit'])->name('disciplinary.edit');
        Route::put('/disciplinary/{case}', [DisciplinaryCaseController::class, 'update'])->name('disciplinary.update');
        Route::delete('/disciplinary/{case}', [DisciplinaryCaseController::class, 'destroy'])->name('disciplinary.destroy');

        Route::post('/disciplinary/{case}/notes', [DisciplinaryCaseController::class, 'storeNote'])->name('disciplinary.notes.store');
        Route::delete('/disciplinary/{case}/notes/{note}', [DisciplinaryCaseController::class, 'destroyNote'])->name('disciplinary.notes.destroy');

        Route::post('/disciplinary/{case}/attachments', [DisciplinaryCaseController::class, 'uploadAttachment'])->name('disciplinary.attachments.store');
        Route::get('/disciplinary/{case}/attachments/{attachment}', [DisciplinaryCaseController::class, 'downloadAttachment'])->name('disciplinary.attachments.download');
        Route::delete('/disciplinary/{case}/attachments/{attachment}', [DisciplinaryCaseController::class, 'destroyAttachment'])->name('disciplinary.attachments.destroy');
    });

    // Payments
    Route::get('/payments/{payment}/redirect', [PaymentController::class, 'redirect'])->name('payments.redirect');
    Route::get('/payments/{payment}/status', [PaymentController::class, 'status'])->name('payments.status');
    Route::get('/payments/return', [PaymentController::class, 'returnFromGateway'])->name('payments.return');
    Route::get('/payments/cancel', [PaymentController::class, 'cancel'])->name('payments.cancel');
    Route::post('/payments/membership/{membership}', [PaymentController::class, 'payMembership'])->name('payments.membership');
    Route::post('/payments/registration/{registration}', [PaymentController::class, 'payRegistration'])->name('payments.registration');
    Route::post('/membership/join', [PaymentController::class, 'joinMembership'])->name('membership.join');

    // Member-facing invoice archive. The index lists every completed
    // payment made by the signed-in user (or their managed family),
    // and the per-payment download streams the PDF. Both are gated by
    // the standard payment authorization rules in PaymentController.
    Route::get('/invoices', [PaymentController::class, 'invoicesIndex'])->name('invoices.index');
    Route::get('/payments/{payment}/invoice', [PaymentController::class, 'downloadInvoice'])->name('payments.invoice');
    Route::get('/my-membership', [MembershipController::class, 'myMembership'])->name('my-membership');
    // Certificate and activity report are "proof of membership" artefacts;
    // non-members have nothing to prove. Gate them explicitly so a lapsed
    // renewal that forgets to pay doesn't still hand out a valid-looking
    // certificate PDF.
    Route::get('/my-membership/certificate', [MembershipController::class, 'certificate'])
        ->middleware('active_member')
        ->name('membership.certificate');
    Route::get('/my-membership/activity-report', [MembershipController::class, 'activityReport'])
        ->middleware('active_member')
        ->name('membership.activity-report');

    Route::get('/account/refund', [CreditRefundController::class, 'create'])->name('account.refund');
    Route::post('/account/refund', [CreditRefundController::class, 'store'])->name('account.refund.store');

    // Registrations — any authenticated user can view own / register
    Route::get('/registrations', [RegistrationController::class, 'index'])->name('registrations.index');
    Route::get('/registrations/{registration}', [RegistrationController::class, 'show'])->name('registrations.show');
    Route::post('/registrations', [RegistrationController::class, 'store'])->name('registrations.store');
    Route::post('/registrations/{registration}/withdraw', [RegistrationController::class, 'withdraw'])->name('registrations.withdraw');
    Route::put('/registrations/{registration}/shooter-name', [RegistrationController::class, 'updateShooterName'])->name('registrations.update-shooter-name');
    Route::put('/registrations/{registration}/impact-email', [RegistrationController::class, 'updateImpactEmail'])->name('registrations.update-impact-email');
    Route::put('/registrations/{registration}/member', [RegistrationController::class, 'moveToMember'])->name('registrations.move-member');
    Route::put('/registrations/{registration}/transfer-fee', [RegistrationController::class, 'transferFee'])->name('registrations.transfer-fee');
    Route::put('/registrations/{registration}/division', [RegistrationController::class, 'updateDivision'])->name('registrations.update-division');
    Route::put('/registrations/{registration}/rifle', [RegistrationController::class, 'updateRifle'])->name('registrations.update-rifle');
    Route::put('/registrations/{registration}/shots', [RegistrationController::class, 'updateShotCount'])->name('registrations.update-shots');
    Route::post('/registrations/{registration}/payment-inquiry', [RegistrationController::class, 'sendPaymentInquiry'])->name('registrations.payment-inquiry');
    Route::post('/registrations/{registration}/mark-settled', [RegistrationController::class, 'markPaymentSettled'])->name('registrations.mark-settled');
    Route::post('/registrations/{registration}/comp', [RegistrationController::class, 'compEntry'])->name('registrations.comp');

    // Kit trackers (rifles, loads, barrels, ladder + confirmation-string
    // analysers) are member-only. Non-members can still shoot the matches —
    // they just can't bank a cumulative shooting record on the platform.
    // Gating the whole kit section in one middleware group keeps future
    // route additions (practice logs, factory ammo tracking) consistent.
    Route::middleware('active_member')->group(function (): void {
        // Rifle Configurations
        Route::resource('rifle-configurations', RifleConfigurationController::class)
            ->names('rifle-configurations');

        // Ammo Loads — nested under rifles for create, flat for edit/update/destroy
        Route::get('/ammo-loads', [AmmoLoadController::class, 'index'])->name('ammo-loads.index');
        Route::get('/rifle-configurations/{rifleConfiguration}/ammo-loads/create', [AmmoLoadController::class, 'create'])->name('ammo-loads.create');
        Route::post('/rifle-configurations/{rifleConfiguration}/ammo-loads', [AmmoLoadController::class, 'store'])->name('ammo-loads.store');
        Route::get('/ammo-loads/{ammoLoad}/edit', [AmmoLoadController::class, 'edit'])->name('ammo-loads.edit');
        Route::put('/ammo-loads/{ammoLoad}', [AmmoLoadController::class, 'update'])->name('ammo-loads.update');
        Route::delete('/ammo-loads/{ammoLoad}', [AmmoLoadController::class, 'destroy'])->name('ammo-loads.destroy');

        // Barrels — physical barrels, owner-only. Round count travels with the
        // barrel rather than the rifle so ladder sessions and future truing data
        // can attach cleanly. Practice and non-SAPRF shot entries live nested
        // under a barrel and feed its cached lifetime round_count.
        Route::resource('barrels', BarrelController::class)->names('barrels');
        Route::post('/barrels/{barrel}/shot-entries', [BarrelShotEntryController::class, 'store'])
            ->name('barrels.shot-entries.store');
        Route::put('/barrels/{barrel}/shot-entries/{shotEntry}', [BarrelShotEntryController::class, 'update'])
            ->name('barrels.shot-entries.update');
        Route::delete('/barrels/{barrel}/shot-entries/{shotEntry}', [BarrelShotEntryController::class, 'destroy'])
            ->name('barrels.shot-entries.destroy');

        // Load tools hub — tiny landing page that links to the Ladder Analyser
        // and the Confirmation-string analyser. Lets the sidebar collapse those
        // two tools under a single "Load tools" entry without hiding either.
        Route::view('/load-tools', 'load-tools.index')->name('load-tools.index');

        // Ladder Analyser — index/store/destroy live on the controller; the
        // show/edit surface is a Volt component that recomputes on every wire
        // update. Owner-only via LadderSessionPolicy.
        Route::get('/ladder-sessions', [LadderSessionController::class, 'index'])->name('ladder-sessions.index');
        Route::post('/ladder-sessions', [LadderSessionController::class, 'store'])->name('ladder-sessions.store');
        Route::get('/ladder-sessions/{ladderSession}', [LadderSessionController::class, 'show'])->name('ladder-sessions.show');
        Route::delete('/ladder-sessions/{ladderSession}', [LadderSessionController::class, 'destroy'])->name('ladder-sessions.destroy');
        Route::get('/ladder-sessions/{ladderSession}/export.csv', [LadderSessionController::class, 'exportCsv'])->name('ladder-sessions.export.csv');

        // Confirmation-string analyser — one load, N shots, in fire order. Same
        // controller-plus-Volt-view shape as ladders. Owner-only via
        // AmmoStringPolicy which the developer/exco global gate bypass carves out.
        Route::get('/ammo-strings', [AmmoStringController::class, 'index'])->name('ammo-strings.index');
        Route::post('/ammo-strings', [AmmoStringController::class, 'store'])->name('ammo-strings.store');
        Route::get('/ammo-strings/{ammoString}', [AmmoStringController::class, 'show'])->name('ammo-strings.show');
        Route::delete('/ammo-strings/{ammoString}', [AmmoStringController::class, 'destroy'])->name('ammo-strings.destroy');
        Route::get('/ammo-strings/{ammoString}/export.csv', [AmmoStringController::class, 'exportCsv'])->name('ammo-strings.export.csv');
    });

    // Venues — admin/exco/owner address book + create/edit. Match directors
    // enter a venue inline on the match creation form via the venue selector
    // (see resources/views/matches/_venue-selector.blade.php), so they never
    // need to visit this page; keeping the route open to them was a hidden
    // second door to the same job and the menu already hid it.
    Route::middleware(['role:developer|exco|owner|admin'])->group(function (): void {
        Route::get('/venues', [VenueController::class, 'index'])->name('venues.index');
        Route::get('/venues/create', [VenueController::class, 'create'])->name('venues.create');
        Route::post('/venues', [VenueController::class, 'store'])->name('venues.store');
    });

    Route::middleware(['role:developer|exco|owner|admin'])->group(function (): void {
        Route::get('/venues/{venue}/edit', [VenueController::class, 'edit'])->name('venues.edit');
        Route::put('/venues/{venue}', [VenueController::class, 'update'])->name('venues.update');
        Route::patch('/venues/{venue}', [VenueController::class, 'update']);
        Route::delete('/venues/{venue}', [VenueController::class, 'destroy'])->name('venues.destroy');
    });

    // ──────────────────────────────────────────────────────────────────
    // Match workspace: one match, one URL per tab, one layout.
    //
    // Routes below replace the old "jump between matches.show +
    // matches.edit + registrations?match_id= + score-imports?match_id=
    // + financials.match-report + matches.announcements.create" dance.
    // Every tab is a real deep-linkable URL rendered inside the shared
    // workspace chrome (header + stage bar + next action + tabs).
    //
    // `matches.show` keeps its name as a legacy alias for anything in
    // the codebase that still routes to it (notifications, old emails,
    // audit logs); it now hands control to the overview tab.
    // ──────────────────────────────────────────────────────────────────
    Route::middleware(['role:developer|exco|owner|admin|match_director'])
        ->prefix('matches/{match}')
        ->whereNumber('match')
        ->group(function (): void {
            Route::get('/', [MatchWorkspaceController::class, 'overview'])->name('matches.overview');
            Route::get('/entries', [MatchWorkspaceController::class, 'entries'])->name('matches.entries');
            Route::get('/entries/squads', [MatchWorkspaceController::class, 'squadRecommendation'])->name('matches.squad-recommendation');
            Route::post('/entries/squads', [MatchWorkspaceController::class, 'moveSquadRecommendation'])->name('matches.squad-recommendation.move');
            Route::post('/entries/squads/draft', [MatchWorkspaceController::class, 'saveSquadDraft'])->name('matches.squad-recommendation.draft');
            Route::match(['get', 'post'], '/entries/squads/pdf', [MatchWorkspaceController::class, 'downloadSquadSheet'])->name('matches.squad-recommendation.pdf');
            Route::match(['get', 'post'], '/entries/squads/export', [MatchWorkspaceController::class, 'exportSquadRecommendation'])->name('matches.squad-recommendation.export');
            Route::get('/scores', [MatchWorkspaceController::class, 'scores'])->name('matches.scores');
            // Championship post-match report (division top 5 + year breakdown).
            // Only renders on a `final`-level match; the controller redirects
            // away with a flash on anything else so an MD who clicks it on
            // the wrong match is not stuck on a 404.
            Route::get('/post-match-report', [PostMatchReportController::class, 'show'])
                ->name('matches.post-match-report');
            Route::get('/post-match-report/pdf', [PostMatchReportController::class, 'pdf'])
                ->name('matches.post-match-report.pdf');
            // MD "scores are checked — send the notifications" gate. POST
            // routes (not GET) so a prefetch / crawler can't accidentally
            // mark a match complete.
            Route::post('/scores/complete', [MatchWorkspaceController::class, 'completeScores'])
                ->name('matches.scores.complete');
            Route::post('/scores/day1-provincial/preview', [MatchWorkspaceController::class, 'previewDay1Provincial'])
                ->name('matches.scores.day1-provincial.preview');
            Route::post('/scores/day1-provincial', [MatchWorkspaceController::class, 'storeDay1Provincial'])
                ->name('matches.scores.day1-provincial.store');
            Route::post('/scores/uncomplete', [MatchWorkspaceController::class, 'uncompleteScores'])
                ->name('matches.scores.uncomplete');
            // Wizard: step 2 (names & allocations). Division override on a
            // single score — the MD can repoint a stub or mis-divisioned
            // row to the right division before closing out.
            Route::put('/scores/{score}/allocation', [MatchWorkspaceController::class, 'updateScoreAllocation'])
                ->name('matches.scores.allocation');
            // Wizard: step 3 (walk-in fee agreement). The POST stamps the
            // acknowledgement so the complete-and-request-payout gate opens.
            Route::post('/scores/acknowledge-walkin-fees', [MatchWorkspaceController::class, 'acknowledgeWalkinFees'])
                ->name('matches.scores.acknowledge-walkin-fees');
            Route::post('/notify-unpaid', [MatchWorkspaceController::class, 'notifyUnpaid'])
                ->name('matches.notify-unpaid');
            // Director links an Impact name that does not exactly match an
            // entry to one of this match's entries. Next live pull uses it.
            Route::post('/impact-name-map', [MatchWorkspaceController::class, 'mapImpactName'])
                ->name('matches.impact-name-map');
            Route::post('/email-whatsapp-invite', [MatchWorkspaceController::class, 'emailWhatsappInvite'])
                ->name('matches.email-whatsapp-invite');
            Route::post('/apply-club-entry', [MatchWorkspaceController::class, 'applyClubEntry'])
                ->name('matches.apply-club-entry');
            Route::get('/finances', [MatchWorkspaceController::class, 'finances'])->name('matches.finances');
            Route::put('/estimated-shooters', [MatchWorkspaceController::class, 'updateEstimatedShooters'])
                ->name('matches.estimated-shooters.update');
            Route::get('/messages', [MatchWorkspaceController::class, 'messages'])->name('matches.messages');
            Route::get('/settings', [MatchWorkspaceController::class, 'settings'])->name('matches.settings');

            // Status transitions — replace the old free-form Status select
            // that lived on the settings form. Each transition is its own
            // POST so the stage bar's Next-action button and the chrome's
            // More menu can wire a one-click action to it. Policy gate is
            // the same `update` ability the old select relied on.
            Route::post('/publish-draft', [MatchWorkspaceController::class, 'publishDraft'])
                ->name('matches.publish-draft');
            Route::post('/withdraw-publish-request', [MatchWorkspaceController::class, 'withdrawPublishRequest'])
                ->name('matches.withdraw-publish-request');
            Route::post('/close-entries', [MatchWorkspaceController::class, 'closeEntries'])
                ->name('matches.close-entries');
            Route::post('/mark-completed', [MatchWorkspaceController::class, 'markCompleted'])
                ->name('matches.mark-completed');
            Route::post('/cancel', [MatchWorkspaceController::class, 'cancelMatch'])
                ->name('matches.cancel');
            Route::post('/revert-to-draft', [MatchWorkspaceController::class, 'revertToDraft'])
                ->name('matches.revert-to-draft');

            // Anonymous post-match survey — results, invite, and a
            // read-only preview of the shooter-facing form. Open to
            // Match Director (on their own match), Exco, Owner, Admin,
            // and Developer; the per-match scoping lives inside the
            // controller via MatchPolicy::view().
            Route::get('/survey/preview', [MatchSurveyController::class, 'preview'])
                ->name('matches.survey.preview');
            Route::get('/survey/results', [MatchSurveyController::class, 'results'])
                ->name('matches.survey.results');
            Route::post('/survey/invite', [MatchSurveyController::class, 'invite'])
                ->name('matches.survey.invite');
        });

    // Legacy name alias. `matches.show` is referenced from a lot of
    // places (notifications, audit entries, bookmarks, test suite). To
    // keep every `route('matches.show', $match)` call pointing at the
    // workspace overview, we re-expose the same URL under a second
    // name — Laravel deduplicates routes by URL+method, so we point
    // the alias at a sibling path (`/matches/{match}/`) and let the
    // 301 redirect carry the viewer home.
    //
    // `matches.edit` is likewise kept as a 301 alias so bookmarks and
    // the "Edit match details" item in the sidebar overflow menu
    // land in the settings tab.
    Route::redirect('/matches/{match}/show', '/matches/{match}', 301)
        ->name('matches.show');
    Route::redirect('/matches/{match}/edit', '/matches/{match}/settings', 301)
        ->name('matches.edit');

    // Match Director + Admin + Owner (+ Developer)
    Route::middleware(['role:developer|exco|owner|admin|match_director'])->group(function (): void {
        Route::resource('matches', MatchController::class)->except(['destroy', 'show', 'edit']);
        Route::get('/matches/{match}/export-impact-scoring', [MatchController::class, 'exportImpactScoringCsv'])->name('matches.export-impact-scoring');
        Route::get('/matches/{match}/impact-import', [ScoreImportController::class, 'createForMatch'])
            ->name('matches.impact-import');
        // MD-side "add shooter" action from the match edit page. Seeds a
        // confirmed + paid entry without touching PayFast; used when the
        // fee was collected off-platform (cash, EFT, comp'd).
        Route::post('/matches/{match}/entries', [MatchController::class, 'storeAdminEntry'])->name('matches.entries.store');
        // Status changes (incl. removing a comp'd shooter) re-authorize via
        // RegistrationPolicy::update, which limits MDs to their own matches.
        Route::put('/registrations/{registration}/status', [RegistrationController::class, 'updateStatus'])->name('registrations.update-status');
        // MD broadcast to entrants on the match's entry list. Both actions
        // re-authorize via MatchPolicy::update so a match_director without
        // ownership of the match hits 403 even if the middleware lets them in.
        Route::get('/matches/{match}/announcements/create', [MatchAnnouncementController::class, 'create'])
            ->name('matches.announcements.create');
        Route::post('/matches/{match}/announcements', [MatchAnnouncementController::class, 'store'])
            ->name('matches.announcements.store');
        Route::post('/matches/{match}/expenses', [MatchExpenseController::class, 'store'])->name('match-expenses.store');
        Route::put('/matches/{match}/expenses/{expense}', [MatchExpenseController::class, 'update'])->name('match-expenses.update');
        Route::delete('/matches/{match}/expenses/{expense}', [MatchExpenseController::class, 'destroy'])->name('match-expenses.destroy');
        // "Request MD payout" flow: GET renders the form so the MD can enter
        // banking details and confirm the net amount, POST completes the match
        // + creates the pending payout record. Authorization is re-checked in
        // the controller via MatchPolicy::update so an MD can only complete
        // their own match.
        Route::get('/matches/{match}/request-payout', [MatchController::class, 'showRequestPayout'])
            ->name('matches.request-payout');
        Route::post('/matches/{match}/complete-and-request-payout', [MatchController::class, 'completeAndRequestPayout'])
            ->name('matches.complete-and-request-payout');
        Route::get('/score-imports/template', [ScoreImportController::class, 'template'])->name('score-imports.template');
        Route::post('/score-imports/impact/preview', [ScoreImportController::class, 'previewImpact'])
            ->name('score-imports.impact.preview');
        Route::post('/score-imports/csv/preview', [ScoreImportController::class, 'previewCsv'])
            ->name('score-imports.csv.preview');
        Route::post('/score-imports/{scoreImport}/notify-unpaid', [ScoreImportController::class, 'notifyUnpaid'])
            ->name('score-imports.notify-unpaid');
        Route::post('/score-imports/impact', [ScoreImportController::class, 'storeImpact'])
            ->name('score-imports.impact.store');
        Route::resource('score-imports', ScoreImportController::class)
            ->only(['index', 'create', 'store', 'show'])
            ->names('score-imports');
        Route::post('/scores/{score}/link-impact-member', [ScoreImportController::class, 'linkImpactScore'])
            ->name('scores.link-impact-member');
        // Zero-score confirmation: MD (or uploader) resolves whether a shooter
        // with a 0 raw_score actually participated (confirm) or was on the CSV
        // by mistake (mark absent → deletes the score row).
        Route::post('/score-imports/{scoreImport}/scores/{score}/confirm-participation',
            [ScoreImportController::class, 'confirmParticipation'])
            ->name('score-imports.scores.confirm-participation');
        Route::delete('/score-imports/{scoreImport}/scores/{score}',
            [ScoreImportController::class, 'markAbsent'])
            ->name('score-imports.scores.mark-absent');
        Route::get('/scores', [ScoreController::class, 'index'])->name('scores.index');
        Route::get('/scores/{score}', [ScoreController::class, 'show'])->name('scores.show');
        Route::patch('/scores/{score}/display-name', [ScoreController::class, 'updateDisplayName'])
            ->name('scores.display-name');
        Route::get('/matches/{match}/scores/entry', [ScoreController::class, 'entry'])->name('scores.entry');
        Route::post('/matches/{match}/scores/entry', [ScoreController::class, 'storeEntry'])->name('scores.entry.store');
        // Inline "remove this zero-score shooter" action used from the public
        // event results table by MDs/admins reviewing their own matches.
        // Guarded server-side to only accept raw_score = 0 rows.
        Route::delete('/scores/{score}/remove-zero', [ScoreController::class, 'removeZero'])
            ->name('scores.remove-zero');
        // Standalone twin of the import-nested confirm-participation action
        // for zero-score rows that have no parent ScoreImport — e.g. rows
        // written by the Impact live-sync or manual entry. The controller
        // guards against non-zero rows so the two routes behave the same.
        Route::post('/scores/{score}/confirm-participation', [ScoreController::class, 'confirmParticipation'])
            ->name('scores.confirm-participation');
    });

    // EXCO-only match ownership override. Match directors and owner/admin
    // cannot reassign a match — that has to route through EXCO. The picker
    // autocomplete lives on the same gate so it's not a member enumeration
    // surface.
    Route::middleware(['role:developer|exco|chair'])->group(function (): void {
        Route::get('/matches/directors/search', [MatchController::class, 'directorCandidateSearch'])
            ->name('matches.directors.search');
        Route::post('/matches/{match}/change-director', [MatchController::class, 'changeDirector'])
            ->name('matches.change-director');
    });

    // Provincial admin + Admin + Owner + Developer (read-only member view)
    Route::middleware(['role:developer|exco|provincial_admin|owner|admin'])->group(function (): void {
        Route::get('/provincial-members', [ProvincialMembersController::class, 'index'])
            ->name('provincial-members.index');
        Route::get('/provincial-members/csv', [ProvincialMembersController::class, 'downloadCsv'])
            ->name('provincial-members.csv');
    });

    // Reports (Admin + Owner)
    // MD cost survey admin — list, single view, exports. The public
    // form + submit sit above auth; only the inbox is gated.
    Route::middleware(['role:developer|exco|owner|admin'])
        ->prefix('admin/surveys/match-director-costs')
        ->name('admin.md-cost-surveys.')
        ->group(function (): void {
            Route::get('/', [MatchDirectorCostSurveyController::class, 'index'])->name('index');
            Route::get('/export.csv', [MatchDirectorCostSurveyController::class, 'exportCsv'])->name('export.csv');
            Route::get('/export.json', [MatchDirectorCostSurveyController::class, 'exportJson'])->name('export.json');
            Route::get('/{response}', [MatchDirectorCostSurveyController::class, 'adminShow'])
                ->whereNumber('response')
                ->name('show');
        });

    Route::middleware(['role:developer|exco|owner|admin'])->prefix('reports')->name('reports.')->group(function (): void {
        Route::get('/', [ReportsController::class, 'index'])->name('index');
        Route::get('/sponsorship', [ReportsController::class, 'sponsorship'])->name('sponsorship');
        Route::get('/sponsorship/export', [ReportsController::class, 'sponsorshipExport'])->name('sponsorship.export');
        Route::get('/selection', [ReportsController::class, 'selection'])->name('selection');
        Route::get('/selection/export', [ReportsController::class, 'selectionExport'])->name('selection.export');
        Route::get('/participation', [ReportsController::class, 'participation'])->name('participation');
        Route::get('/participation/export', [ReportsController::class, 'participationExport'])->name('participation.export');
        // Annual standings report for the year: top 5 per division, year totals,
        // the nationals that count, and the SA Champs contribution. Resolves a
        // series+season and redirects into the per-match championship report
        // (same data, just reachable from Reports instead of the match page).
        Route::get('/annual-standings', [ReportsController::class, 'annualStandings'])
            ->name('annual-standings');
        Route::get('/federation-colours', [ReportsController::class, 'federationColours'])->name('federation-colours');
        Route::get('/federation-colours/csv', [ReportsController::class, 'federationColoursCsv'])->name('federation-colours.csv');
        Route::get('/federation-colours/pdf', [ReportsController::class, 'federationColoursPdf'])->name('federation-colours.pdf');
        Route::get('/federation-colour-awards', [FederationColourAwardsController::class, 'index'])->name('federation-colour-awards');
        Route::get('/federation-colour-awards/csv', [FederationColourAwardsController::class, 'csv'])->name('federation-colour-awards.csv');
        Route::post('/federation-colours/overrides', [ReportsController::class, 'storeFederationColourOverride'])->name('federation-colours.overrides.store');
        Route::delete('/federation-colours/overrides/{override}', [ReportsController::class, 'destroyFederationColourOverride'])->name('federation-colours.overrides.destroy');
    });

    // Admin + Owner
    Route::middleware(['role:developer|exco|owner|admin'])->group(function (): void {
        Route::get('/admin/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
        Route::post('/admin/approvals/{type}/{id}/approve', [ApprovalController::class, 'approve'])->name('approvals.approve');
        Route::post('/admin/approvals/{type}/{id}/reject', [ApprovalController::class, 'reject'])->name('approvals.reject');

        Route::post('/scores/{score}/override', [ScoreController::class, 'override'])->name('scores.override');
        Route::get('/memberships/export/csv', [MembershipController::class, 'downloadCsv'])->name('memberships.csv');
        Route::post('/memberships/invite-pending', [MembershipController::class, 'invitePending'])->name('memberships.invite-pending');
        Route::resource('memberships', MembershipController::class)->except(['destroy']);
        Route::delete('/memberships/{membership}', [MembershipController::class, 'destroy'])->name('memberships.destroy');
        Route::post('/memberships/{membership}/revoke', [MembershipController::class, 'revoke'])->name('memberships.revoke');
        Route::post('/memberships/{membership}/reinstate', [MembershipController::class, 'reinstate'])->name('memberships.reinstate');
        Route::post('/memberships/{membership}/invite', [MembershipController::class, 'invite'])->name('memberships.invite');
        Route::post('/memberships/{membership}/reset-password', [MembershipController::class, 'resetPassword'])->name('memberships.reset-password');
        Route::put('/registrations/{registration}/category', [RegistrationController::class, 'updateCategory'])->name('registrations.update-category');
        Route::resource('audit-logs', AuditLogController::class)
            ->only(['index', 'show'])
            ->names('audit-logs');
        Route::post('/email-logs/dismiss-queued', [EmailLogController::class, 'dismissQueued'])
            ->name('email-logs.dismiss-queued');
        Route::post('/email-logs/{emailLog}/dismiss', [EmailLogController::class, 'dismiss'])
            ->name('email-logs.dismiss');
        Route::post('/email-logs/{emailLog}/resend', [EmailLogController::class, 'resend'])
            ->name('email-logs.resend');
        Route::resource('email-logs', EmailLogController::class)
            ->only(['index', 'show'])
            ->parameters(['email-logs' => 'emailLog'])
            ->names('email-logs');
        Route::resource('sponsors', SponsorController::class)->except(['show']);

        // National-team appearances (IPRF worlds + comparable events).
        // Each row is one year a shooter represented SA; the
        // awarded_colours flag on the ONE colours-awarding row shows the
        // Protea Colours hero card on the shooter's public profile.
        Route::resource('appearances', NationalTeamAppearanceController::class)
            ->only(['index', 'create', 'store', 'edit', 'update', 'destroy'])
            ->parameters(['appearances' => 'appearance']);

        // Team-year records — venue, dates, cover photo for each
        // championship the SA team has sent a roster to. The appearances
        // table hangs off these via national_team_id.
        Route::resource('team-years', NationalTeamController::class)
            ->only(['index', 'create', 'store', 'edit', 'update'])
            ->parameters(['team-years' => 'teamYear']);

        // Media library: albums + photos, with homepage-feature toggle.
        // Mounted under /admin/… so the admin URLs can't collide with the
        // public /media/{album:slug} album page.
        Route::resource('admin/media/albums', MediaAlbumController::class)
            ->parameters(['albums' => 'album'])
            ->names('media.albums');
        Volt::route('/admin/media/albums/{album}/items', 'admin.media.album-manager')
            ->name('media.albums.items');

        // Shooting clubs — master list, recognition toggle, merge tool.
        // Recognition drives IPRF ELG-03 / ELG-05 checks.
        Route::get('/clubs', [ClubController::class, 'index'])->name('clubs.index');
        Route::get('/clubs/create', [ClubController::class, 'create'])->name('clubs.create');
        Route::post('/clubs', [ClubController::class, 'store'])->name('clubs.store');
        Route::get('/clubs/{club}/edit', [ClubController::class, 'edit'])->name('clubs.edit');
        Route::put('/clubs/{club}', [ClubController::class, 'update'])->name('clubs.update');
        Route::post('/clubs/{club}/toggle-recognition', [ClubController::class, 'toggleRecognition'])->name('clubs.toggle-recognition');
        Route::get('/clubs/{club}/merge', [ClubController::class, 'mergeForm'])->name('clubs.merge-form');
        Route::post('/clubs/{club}/merge', [ClubController::class, 'merge'])->name('clubs.merge');
        Route::delete('/clubs/{club}', [ClubController::class, 'destroy'])->name('clubs.destroy');

        // Public /contact form submissions — triage inbox for admins.
        Route::get('/contact-messages', [ContactController::class, 'index'])->name('contact-messages.index');
        Route::get('/contact-messages/{contactMessage}', [ContactController::class, 'show'])->name('contact-messages.show');
        Route::post('/contact-messages/{contactMessage}/reply', [ContactController::class, 'reply'])->name('contact-messages.reply');
        Route::post('/contact-messages/{contactMessage}/mark-handled', [ContactController::class, 'markHandled'])->name('contact-messages.mark-handled');
        Route::post('/contact-messages/{contactMessage}/reopen', [ContactController::class, 'reopen'])->name('contact-messages.reopen');
    });

    // The per-match report has been folded into the match workspace's
    // Finances tab. Keep the old URL and name wired as a 301 redirect so
    // emailed statement links, bookmarks, and the odd notification keep
    // landing in the right place.
    Route::redirect('/financials/match/{match}', '/matches/{match}/finances', 301)
        ->name('financials.match-report');

    // MD-facing payout portal — a match director sees only their own payouts;
    // finance roles see every MD payout. Enforced by PayoutPolicy.
    Route::middleware('role:developer|exco|owner|admin|match_director')
        ->prefix('my-payouts')
        ->name('my-payouts.')
        ->group(function (): void {
            Route::get('/', [MyPayoutController::class, 'index'])->name('index');
            Route::get('/{payout}', [MyPayoutController::class, 'show'])->name('show');
            Route::get('/{payout}/statement.pdf', [MyPayoutController::class, 'downloadPdf'])->name('pdf');
            Route::get('/{payout}/statement.csv', [MyPayoutController::class, 'downloadCsv'])->name('csv');
        });

    // Financials (Admin + Owner)
    Route::middleware(['role:developer|exco|owner|admin'])->prefix('financials')->name('financials.')->group(function (): void {
        Route::get('/', [FinancialController::class, 'dashboard'])->name('dashboard');

        // Clear Finance Data — irreversible, developer only.
        Route::middleware('role:developer')->group(function (): void {
            Route::get('/reset', [FinancialController::class, 'confirmReset'])->name('reset');
            Route::post('/reset', [FinancialController::class, 'reset'])->name('reset.perform');
        });
        Route::get('/credit-refunds', [CreditRefundController::class, 'index'])->name('credit-refunds.index');
        Route::post('/credit-refunds/{creditRefundRequest}/pay', [CreditRefundController::class, 'pay'])->name('credit-refunds.pay');
        Route::post('/credit-refunds/{creditRefundRequest}/decline', [CreditRefundController::class, 'decline'])->name('credit-refunds.decline');

        Route::get('/payouts', [FinancialController::class, 'payouts'])->name('payouts');
        Route::get('/payouts/create', [FinancialController::class, 'createPayout'])->name('payouts.create');
        Route::post('/payouts', [FinancialController::class, 'storePayout'])->name('payouts.store');
        Route::get('/payouts/platform/create', [FinancialController::class, 'createPlatformPayout'])->name('payouts.platform.create');
        Route::post('/payouts/platform', [FinancialController::class, 'storePlatformPayout'])->name('payouts.platform.store');
        Route::post('/payouts/platform/dismiss', [FinancialController::class, 'dismissPlatformPayoutMonth'])->name('payouts.platform.dismiss');
        Route::post('/payouts/platform/dismiss-all', [FinancialController::class, 'dismissAllPlatformPayoutMonths'])->name('payouts.platform.dismiss-all');
        Route::post('/payouts/{payout}/mark-paid', [FinancialController::class, 'markPaid'])->name('payouts.mark-paid');
        // Every write against a Charsley invoice — issuing, voiding, marking
        // paid, undoing a mark — is a developer-only action. Admin, exco, and
        // owner can still see the dashboard and the history list; they just
        // get no buttons and a 403 if they craft a direct POST.
        Route::middleware('role:developer')->group(function (): void {
            Route::post('/charsley/{invoice}/mark-paid', [FinancialController::class, 'markCharsleyPaid'])->name('charsley.mark-paid');
            Route::post('/charsley/{invoice}/unmark-paid', [FinancialController::class, 'unmarkCharsleyPaid'])->name('charsley.unmark-paid');
            Route::post('/charsley/{invoice}/void', [FinancialController::class, 'voidCharsleyInvoice'])->name('charsley.void');
            Route::post('/charsley/issue', [FinancialController::class, 'issueCharsleyForPeriod'])->name('charsley.issue');
        });
        Route::post('/payouts/{payout}/regenerate-statement', [FinancialController::class, 'regeneratePayoutStatement'])->name('payouts.regenerate-statement');
        Route::get('/payouts/{payout}/statement.pdf', [FinancialController::class, 'downloadPayoutStatementPdf'])->name('payouts.statement-pdf');
        Route::get('/payouts/{payout}/statement.csv', [FinancialController::class, 'downloadPayoutStatementCsv'])->name('payouts.statement-csv');
        Route::get('/transactions', [FinancialController::class, 'transactions'])->name('transactions');

        Route::get('/expenses', [FinancialController::class, 'expenses'])->name('expenses');
        Route::get('/expenses/create', [FinancialController::class, 'createExpense'])->name('expenses.create');
        Route::post('/expenses', [FinancialController::class, 'storeExpense'])->name('expenses.store');
        Route::get('/expenses/{expense}/edit', [FinancialController::class, 'editExpense'])->name('expenses.edit');
        Route::put('/expenses/{expense}', [FinancialController::class, 'updateExpense'])->name('expenses.update');
        Route::delete('/expenses/{expense}', [FinancialController::class, 'destroyExpense'])->name('expenses.destroy');

        Route::get('/income', [FinancialController::class, 'income'])->name('income');
        Route::get('/income/create', [FinancialController::class, 'createIncome'])->name('income.create');
        Route::post('/income', [FinancialController::class, 'storeIncome'])->name('income.store');
        Route::get('/income/{income}/edit', [FinancialController::class, 'editIncome'])->name('income.edit')->whereNumber('income');
        Route::put('/income/{income}', [FinancialController::class, 'updateIncome'])->name('income.update')->whereNumber('income');
        Route::delete('/income/{income}', [FinancialController::class, 'destroyIncome'])->name('income.destroy')->whereNumber('income');

        Route::get('/export/summary-csv', [FinancialController::class, 'exportDashboardCsv'])->name('export.dashboard-csv');
        Route::get('/export/summary-pdf', [FinancialController::class, 'exportDashboardPdf'])->name('export.dashboard-pdf');
        Route::get('/export/matches-csv', [FinancialController::class, 'exportMatchesCsv'])->name('export.matches-csv');
        Route::get('/export/payouts-csv', [FinancialController::class, 'exportPayoutsCsv'])->name('export.payouts-csv');
    });

    // Owner only
    Route::middleware(['role:developer|exco|owner'])->group(function (): void {
        Route::get('/site-settings', [SiteSettingsController::class, 'index'])->name('site-settings.index');
        Route::put('/site-settings', [SiteSettingsController::class, 'update'])->name('site-settings.update');
        Route::post('/site-settings/test-email', [SiteSettingsController::class, 'sendTestEmail'])->name('site-settings.test-email');

        Route::middleware('role:developer')->group(function (): void {
            Route::put('/site-settings/invoice-ninja', [SiteSettingsController::class, 'updateInvoiceNinja'])->name('site-settings.invoice-ninja.update');
            Route::post('/site-settings/invoice-ninja/test', [SiteSettingsController::class, 'testInvoiceNinja'])->name('site-settings.invoice-ninja.test');
            Route::post('/site-settings/invoice-ninja/issue', [SiteSettingsController::class, 'invoicePreviousMonth'])->name('site-settings.invoice-ninja.issue');
        });

        Route::get('/user-management', [UserManagementController::class, 'index'])->name('user-management.index');
        Route::get('/user-management/{user}/edit', [UserManagementController::class, 'edit'])->name('user-management.edit');
        Route::put('/user-management/{user}/role', [UserManagementController::class, 'updateRole'])->name('user-management.update-role');
        Route::put('/user-management/{user}/membership', [UserManagementController::class, 'updateMembership'])->name('user-management.update-membership');
        Route::put('/user-management/{user}/guardian', [UserManagementController::class, 'updateGuardian'])->name('user-management.update-guardian');
        Route::delete('/user-management/{user}', [UserManagementController::class, 'destroy'])->name('user-management.destroy');
        Route::post('/user-management/bulk-destroy', [UserManagementController::class, 'bulkDestroy'])->name('user-management.bulk-destroy');
        Route::post('/user-management/{id}/restore', [UserManagementController::class, 'restore'])->name('user-management.restore');
        Route::get('/user-management/{id}/confirm-delete', [UserManagementController::class, 'confirmForceDelete'])->name('user-management.confirm-force-delete');
        Route::delete('/user-management/{id}/force-delete', [UserManagementController::class, 'forceDelete'])->name('user-management.force-delete');

        Route::resource('qualification-rules', QualificationRuleController::class)
            ->except(['destroy', 'show'])
            ->names('qualification-rules');

        Route::resource('sponsor-tiers', SponsorTierController::class)
            ->except(['show', 'destroy'])
            ->names('sponsor-tiers');

        Route::resource('divisions', DivisionController::class)
            ->except(['show', 'destroy'])
            ->names('divisions');

        Route::resource('fees', MembershipFeeTierController::class)
            ->parameters(['fees' => 'fee'])
            ->except(['show'])
            ->names('fees');

        Route::get('/sascoc-report', [SascocReportController::class, 'index'])->name('sascoc-report.index');
        Route::get('/sascoc-report/excel', [SascocReportController::class, 'downloadExcel'])->name('sascoc-report.excel');
        Route::get('/sascoc-report/pdf', [SascocReportController::class, 'downloadPdf'])->name('sascoc-report.pdf');

        Route::resource('provincial-committees', ProvincialCommitteeController::class)
            ->names('provincial-committees');
    });

    // Developer (sysadmin tools)
    Route::middleware(['role:developer|exco|owner'])->prefix('developer')->name('developer.')->group(function (): void {
        Route::get('/mail', [MailSettingsController::class, 'index'])->name('mail.index');
        Route::put('/mail', [MailSettingsController::class, 'update'])->name('mail.update');
        Route::post('/mail/test', [MailSettingsController::class, 'test'])->name('mail.test');

        Route::middleware('role:developer')->group(function (): void {
            Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
            Route::post('/backups', [BackupController::class, 'store'])->name('backups.store');
            Route::get('/backups/download/{disk}/{path}', [BackupController::class, 'download'])
                ->where('path', '.*')->name('backups.download');
        });
    });

    // Shooter-facing IPRF dashboard. Any authenticated + verified member can
    // reach this to opt into an open cycle, complete the combined DEC-01 /
    // Eligibility-to-Compete form, and see their live ELG / PART status. The
    // staff-only subsystem below is a separate group.
    Route::prefix('iprf')->name('iprf.')->group(function (): void {
        Route::get('/', [ShooterSelectionController::class, 'index'])->name('index');
        Route::post('/{cycle}/opt-in', [ShooterSelectionController::class, 'optIn'])->name('opt-in');
        Route::post('/{cycle}/withdraw', [ShooterSelectionController::class, 'withdraw'])->name('withdraw');
        Route::post('/{cycle}/form', [ShooterSelectionController::class, 'storeForm'])->name('form');
    });

    // IPRF / national team selection subsystem.
    Route::middleware(['role:developer|exco|owner|admin|iprf_selector'])
        ->prefix('selection')
        ->name('selection.')
        ->group(function (): void {
            Route::get('/cycles', [SelectionCycleController::class, 'index'])->name('cycles.index');
            Route::get('/cycles/create', [SelectionCycleController::class, 'create'])->name('cycles.create');
            Route::post('/cycles', [SelectionCycleController::class, 'store'])->name('cycles.store');
            Route::get('/cycles/{cycle}', [SelectionCycleController::class, 'show'])->name('cycles.show');
            Route::get('/cycles/{cycle}/qualification-report', [SelectionCycleController::class, 'qualificationReport'])->name('cycles.qualification-report');
            Route::get('/cycles/{cycle}/declarations-outstanding', [SelectionCycleController::class, 'declarationOutstanding'])->name('cycles.declarations-outstanding');
            Route::get('/cycles/{cycle}/declarations-outstanding.pdf', [SelectionCycleController::class, 'declarationOutstandingPdf'])->name('cycles.declarations-outstanding.pdf');
            Route::get('/cycles/{cycle}/edit', [SelectionCycleController::class, 'edit'])->name('cycles.edit');
            Route::put('/cycles/{cycle}', [SelectionCycleController::class, 'update'])->name('cycles.update');

            Route::post('/cycles/{cycle}/policies', [SelectionPolicyController::class, 'store'])->name('cycles.policies.store');
            Route::get('/cycles/{cycle}/policies/{policy}', [SelectionPolicyController::class, 'show'])->name('cycles.policies.show');

            Route::post('/cycles/{cycle}/reevaluate', [SelectionEvaluationController::class, 'run'])->name('cycles.reevaluate');

            Route::get('/cycles/{cycle}/athletes', [SelectionAthleteController::class, 'index'])->name('cycles.athletes.index');
            Route::get('/cycles/{cycle}/athletes/create', [SelectionAthleteController::class, 'create'])->name('cycles.athletes.create');
            Route::post('/cycles/{cycle}/athletes', [SelectionAthleteController::class, 'store'])->name('cycles.athletes.store');
            Route::post('/cycles/{cycle}/athletes/bulk-register', [SelectionAthleteController::class, 'bulkRegister'])->name('cycles.athletes.bulk-register');
            Route::post('/cycles/{cycle}/athletes/declaration-reminders', [SelectionAthleteController::class, 'remindDeclarations'])->name('cycles.athletes.declaration-reminders');
            Route::get('/cycles/{cycle}/athletes/{athlete}', [SelectionAthleteController::class, 'show'])->name('cycles.athletes.show');
            Route::put('/cycles/{cycle}/athletes/{athlete}', [SelectionAthleteController::class, 'update'])->name('cycles.athletes.update');
            Route::post('/cycles/{cycle}/athletes/{athlete}/reevaluate', [SelectionAthleteController::class, 'reevaluate'])->name('cycles.athletes.reevaluate');

            Route::post('/cycles/{cycle}/athletes/{athlete}/declaration', [SelectionDeclarationController::class, 'store'])->name('cycles.athletes.declaration.store');

            Route::post('/cycles/{cycle}/athletes/{athlete}/waivers', [SelectionWaiverController::class, 'store'])->name('cycles.athletes.waivers.store');
            Route::put('/cycles/{cycle}/athletes/{athlete}/waivers/{waiver}', [SelectionWaiverController::class, 'decide'])->name('cycles.athletes.waivers.decide');
            Route::get('/cycles/{cycle}/athletes/{athlete}/waivers/{waiver}/download', [SelectionWaiverController::class, 'download'])->name('cycles.athletes.waivers.download');

            Route::post('/cycles/{cycle}/athletes/{athlete}/appeals', [SelectionAppealController::class, 'store'])->name('cycles.athletes.appeals.store');
            Route::put('/cycles/{cycle}/athletes/{athlete}/appeals/{appeal}', [SelectionAppealController::class, 'decide'])->name('cycles.athletes.appeals.decide');
        });
});
