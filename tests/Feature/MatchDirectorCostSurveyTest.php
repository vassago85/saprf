<?php

use App\Models\MatchDirectorCostSurveyResponse;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\MatchDirectorCostSurveyReceiptNotification;
use App\Notifications\MatchDirectorCostSurveySubmittedNotification;
use App\Services\SettingsService;
use App\Services\Surveys\MatchDirectorCostCalculator;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    seedRoles();
    RateLimiter::clear('md-cost-survey-submit:127.0.0.1');
    RateLimiter::clear('md-cost-survey-autosave:127.0.0.1');
    RateLimiter::clear('md-cost-survey-receipt:127.0.0.1');
});

/** Pick the saprf_md_cost_draft cookie out of a response's Set-Cookie list. */
function mdCostDraftCookie(\Illuminate\Testing\TestResponse $response): ?\Symfony\Component\HttpFoundation\Cookie
{
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === 'saprf_md_cost_draft') {
            return $cookie;
        }
    }

    return null;
}

/**
 * Baseline payload: one provincial match, CF discipline, enough to pass
 * the server's validator. Tests tweak overrides for specific scenarios.
 *
 * @return array<string, mixed>
 */
function mdCostValidPayload(array $respondentOverrides = [], array $provincialProfile = []): array
{
    $blankProfile = [
        'basis' => '', 'province' => '', 'subtype' => '', 'stages' => '',
        'paidMain' => '', 'feeMain' => '', 'paidClub' => '', 'feeClub' => '', 'free' => '',
        'cashSponsor' => '', 'otherIncome' => '',
        'capitalPropsGongs' => '', 'capitalSpend' => '',
        'observations' => '',
        'expenses' => [], 'deductions' => [],
        'directShare' => '0',
        'costsCompleteness' => '',
        'volunteerHours' => '', 'volunteerRate' => '',
        'donatedValue' => '', 'shooterReceived' => '', 'reusableShare' => '',
    ];

    $provincial = array_merge($blankProfile, [
        'basis' => 'actual',
        'subtype' => 'provincial',
        'province' => 'Gauteng',
        'stages' => '6',
        'paidMain' => '20',
        'feeMain' => '350',
        'free' => '0',
        'costsCompleteness' => 'complete',
        'expenses' => [
            'range' => ['fixed' => '1500'],
            'range_officers' => ['quantity' => '3', 'unitPrice' => '400', 'paidDays' => '1'],
        ],
    ], $provincialProfile);

    return [
        'respondent' => array_merge([
            'name' => 'Jane Doe',
            'organisation' => 'Pretoria RPC',
            'disciplines' => 'CF',
            'notes' => '',
            'formats' => ['provincial_club'],
        ], $respondentOverrides),
        'profiles' => [
            'provincial_club' => ['CF' => $provincial, 'PR22' => $blankProfile],
            'national_1_day' => ['CF' => $blankProfile, 'PR22' => $blankProfile],
            'national_2_day' => ['CF' => $blankProfile, 'PR22' => $blankProfile],
        ],
    ];
}

it('serves the public form to a signed-out visitor', function () {
    $response = $this->get('/surveys/match-director-costs');
    $response->assertOk();
    $response->assertSee('Match Director Cost Survey');
    $response->assertSee('Authorised SAPRF admins can see your name');
    // Issues the draft cookie.
    expect($response->headers->getCookies())->not->toBeEmpty();
});

it('rejects a submission without name or organisation', function () {
    Notification::fake();
    $payload = mdCostValidPayload(['name' => '', 'organisation' => '']);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);

    $response->assertStatus(422);
    $issues = $response->json('issues');
    expect($issues)->toContain('Enter your full name.');
    expect($issues)->toContain('Enter your club or organising group.');
    Notification::assertNothingSent();
});

it('requires at least two words in the respondent name', function () {
    $payload = mdCostValidPayload(['name' => 'Jane']);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertStatus(422);
    expect($response->json('issues'))->toContain('Enter your full name — first name and surname.');
});

it('rejects negative numeric fields and names the specific field in the error', function () {
    // The lumped "Use non-negative amounts" message isn't actionable —
    // the MD can't tell which input is bad. Each offending field should
    // be named by its label.
    $payload = mdCostValidPayload(provincialProfile: ['cashSponsor' => '-100']);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertStatus(422);
    $issuesJoined = implode(' ', $response->json('issues'));
    expect($issuesJoined)->toContain('non-negative');
    expect($issuesJoined)->toContain('Cash sponsorship');
});

it('names the offending cost line when an expense value is negative', function () {
    $payload = mdCostValidPayload(provincialProfile: [
        'expenses' => [
            'range' => ['fixed' => '-500'],
        ],
    ]);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertStatus(422);
    expect(implode(' ', $response->json('issues')))->toContain('Range hire');
});

it('submits even when per-format counts and cost rows are blank', function () {
    // Blank cost rows and missing per-format counts used to block submission
    // with "Fix the 9 issues listed" — MDs gave up. The new rule: only true
    // blockers (missing name/org/format, negatives, bad percentages) stop
    // the submit; everything else goes through as a warning on the row.
    $uuid = Str::uuid()->toString();
    $payload = mdCostValidPayload(provincialProfile: [
        'paidMain' => '',
        'feeMain' => '',
        'free' => '',
        'expenses' => [
            'range' => ['fixed' => ''],
        ],
    ]);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => $uuid,
    ]);

    $response->assertOk();
    expect($response->json('ok'))->toBeTrue();

    $row = MatchDirectorCostSurveyResponse::query()->where('submission_uuid', $uuid)->firstOrFail();
    expect($row->status)->toBe('submitted');
    // Blank-count warnings end up on the row so SAPRF can see what
    // wasn't filled in without recomputing from answers.
    $issues = implode(' ', $row->issues ?? []);
    expect($issues)->toContain('Enter paid provincial entries');
});

it('still blocks submission when a true blocker is present (negative number)', function () {
    $payload = mdCostValidPayload(provincialProfile: ['cashSponsor' => '-100']);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertStatus(422);
    expect(implode(' ', $response->json('issues')))->toContain('non-negative');
});

it('rejects directShare > 100', function () {
    $payload = mdCostValidPayload(provincialProfile: [
        'subtype' => 'combined',
        'paidClub' => '5',
        'feeClub' => '150',
        'directShare' => '110',
    ]);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertStatus(422);
    expect(implode(' ', $response->json('issues')))->toContain('direct club payment share');
});

it('accepts a valid submission, recomputes totals, and redirects to thanks', function () {
    Notification::fake();
    $uuid = Str::uuid()->toString();

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(),
        'submission_uuid' => $uuid,
    ]);

    $response->assertOk();
    $response->assertJsonPath('ok', true);
    $response->assertJsonPath('redirect', url('/surveys/match-director-costs/thanks'));

    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    expect($row->status)->toBe('submitted');
    expect($row->submission_uuid)->toBe($uuid);
    expect($row->respondent_name)->toBe('Jane Doe');
    expect($row->organisation)->toBe('Pretoria RPC');
    expect($row->results)->toBeArray();
    $result = $row->results['profiles']['provincial_club']['disciplines']['CF']['reported'];
    expect($result['attendance'])->toBe(20);
    expect((float) $result['grossEntryRevenue'])->toBe(7000.0);
});

it('is idempotent on duplicate submission_uuid (double-tap safe)', function () {
    $uuid = Str::uuid()->toString();
    $payload = mdCostValidPayload();

    $first = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => $uuid,
    ]);
    $first->assertOk();

    $cookie = mdCostDraftCookie($first);
    expect($cookie)->not->toBeNull();

    $second = $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
        ->postJson('/surveys/match-director-costs', [
            'payload' => $payload,
            'submission_uuid' => $uuid,
        ]);

    $second->assertOk();
    $second->assertJsonPath('duplicate', true);
    expect(MatchDirectorCostSurveyResponse::query()->count())->toBe(1);
});

it('resumes a draft via the draft cookie', function () {
    // First visit sets the cookie.
    $response = $this->get('/surveys/match-director-costs');
    $cookie = mdCostDraftCookie($response);
    expect($cookie)->not->toBeNull();

    // Autosave with the issued cookie.
    $payload = mdCostValidPayload(['name' => 'Alice Smith'], ['basis' => 'estimated']);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
        ->postJson('/surveys/match-director-costs/draft', ['payload' => $payload])
        ->assertOk();

    expect(MatchDirectorCostSurveyResponse::query()->count())->toBe(1);
    $draft = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    expect($draft->status)->toBe('draft');
    expect($draft->respondent_name)->toBe('Alice Smith');

    // Reloading with the same cookie must hydrate the saved draft — the
    // respondent name is embedded in the config JSON block the JS module reads.
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
        ->get('/surveys/match-director-costs')
        ->assertOk()
        ->assertSee('Alice Smith', false);
});

it('blocks a second browser from submitting under the same name + club', function () {
    // First browser submits.
    $uuid1 = Str::uuid()->toString();
    $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(),
        'submission_uuid' => $uuid1,
    ])->assertOk();

    // A fresh request simulates a different browser (no cookie sent → new cookie
    // minted inside the controller → different draft_token_hash).
    $uuid2 = Str::uuid()->toString();
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(),
        'submission_uuid' => $uuid2,
    ]);
    $response->assertStatus(409);
    $response->assertJsonPath('reason', 'already_submitted_elsewhere');
});

it('allows the same browser to edit and resubmit via the same draft cookie', function () {
    $uuid = Str::uuid()->toString();
    $firstResponse = $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(provincialProfile: ['paidMain' => '12', 'feeMain' => '300']),
        'submission_uuid' => $uuid,
    ]);
    $firstResponse->assertOk();
    $cookie = mdCostDraftCookie($firstResponse);
    expect($cookie)->not->toBeNull();

    // Owning browser submits again with new totals.
    $uuid2 = Str::uuid()->toString();
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
        ->postJson('/surveys/match-director-costs', [
            'payload' => mdCostValidPayload(provincialProfile: ['paidMain' => '25', 'feeMain' => '400']),
            'submission_uuid' => $uuid2,
        ])
        ->assertOk();

    expect(MatchDirectorCostSurveyResponse::query()->count())->toBe(1);
    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    $r = $row->results['profiles']['provincial_club']['disciplines']['CF']['reported'];
    expect($r['attendance'])->toBe(25);
    expect((float) $r['grossEntryRevenue'])->toBe(10000.0);
});

it('refuses submissions once the survey is closed', function () {
    Setting::query()->updateOrCreate(
        ['key' => 'md_cost_survey_close_date'],
        ['value' => now()->subDay()->toDateTimeString(), 'description' => 'closed'],
    );
    app(SettingsService::class)->clearCache();

    $this->get('/surveys/match-director-costs')->assertOk()->assertSee('Survey closed');
    $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(),
        'submission_uuid' => Str::uuid()->toString(),
    ])->assertStatus(423);
});

it('sends an admin notification when configured', function () {
    Notification::fake();
    Setting::query()->updateOrCreate(
        ['key' => 'md_cost_survey_notification_email'],
        ['value' => 'ops@example.com', 'description' => 'admin inbox'],
    );
    app(SettingsService::class)->clearCache();

    $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(),
        'submission_uuid' => Str::uuid()->toString(),
    ])->assertOk();

    Notification::assertSentOnDemand(MatchDirectorCostSurveySubmittedNotification::class);
});

it('skips admin notification when none is configured', function () {
    Notification::fake();
    // Default: no notification email configured.
    $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(),
        'submission_uuid' => Str::uuid()->toString(),
    ])->assertOk();
    Notification::assertNothingSent();
});

it('keeps provincial PayFast charges intact when directShare is 100 on a combined event', function () {
    // Provincial always routes through PayFast — the direct-club setting
    // must never change the provincial SAPRF, Platform or PayFast cost.
    $calculator = new MatchDirectorCostCalculator();
    $payload = mdCostValidPayload(provincialProfile: [
        'subtype' => 'combined',
        'paidMain' => '10',
        'feeMain' => '500',
        'paidClub' => '10',
        'feeClub' => '200',
        'directShare' => '100', // every club payment self-managed by the club
    ]);

    $results = $calculator->calculateAll($payload);
    $fees = $results['profiles']['provincial_club']['disciplines']['CF']['fees'];

    // Provincial (10 paid): R500 SAPRF + R500 Platform + 10 × (3.2% × 500 + 2) × 1.15
    //   = 500 + 500 + 10 × 18 × 1.15 = 500 + 500 + 207.00.
    // Club self-managed: no fees at all.
    // Payout R8.70 (provincial routes through PayFast).
    expect($fees['withDirect']['saprf'])->toBe(500.0);           // provincial only
    expect($fees['withDirect']['platform'])->toBe(500.0);        // provincial only — no club fees when direct
    expect($fees['withDirect']['processing'])->toBe(207.00);     // provincial only
    expect($fees['withDirect']['payout'])->toBe(8.7);            // provincial still settles
    // All-PayFast charges every club entry through too: adds R60 SAPRF + R60 Platform + R207 PayFast.
    expect($fees['allPayFast']['saprf'])->toBe(560.0);           // provincial 500 + club 3% × 500 × 10
    expect($fees['allPayFast']['platform'])->toBe(560.0);        // same shape (3% of club revenue)
});

it('matches the brief\u2019s combined example: R24 532,10 all PayFast, R25 039,10 all direct', function () {
    // 30 provincial @ R800, 10 club @ R500, 10 free → revenue R29 000.
    // All PayFast: fees R4 467,90, balance after fees R24 532,10.
    // All direct (directShare = 100): club pays zero fees, total fees
    // drop to R3 960,90, balance R25 039,10. In both cases the 30
    // provincial entries still incur their full R1 500 SAPRF +
    // R1 500 Platform + R952,20 PayFast + R8,70 payout.
    $calculator = new MatchDirectorCostCalculator();
    $payload = mdCostValidPayload(provincialProfile: [
        'subtype' => 'combined',
        'paidMain' => '30',
        'feeMain' => '800',
        'paidClub' => '10',
        'feeClub' => '500',
        'free' => '10',
        'directShare' => '0',
    ]);

    $results = $calculator->calculateAll($payload);
    $profile = $results['profiles']['provincial_club']['disciplines']['CF'];
    $fees = $profile['fees'];

    expect($fees['paidEntryRevenue'])->toBe(29000.0);
    expect($fees['paidEntries'])->toBe(40);
    // All through PayFast: 1500 + 1500 + 952.20 + 150 + 150 + 207.00 + 8.70 = 4467.90
    expect($fees['allPayFast']['totalFees'])->toBe(4467.9);
    expect($fees['allPayFast']['percentOfPaidRevenue'])->toBe(15.41);
    expect($fees['allPayFast']['cashBalanceAfterFees'])->toBe(24532.10);

    // Flip directShare to 100: provincial stays unchanged; the club
    // self-manages and pays no fees of any kind.
    $payload['profiles']['provincial_club']['CF']['directShare'] = '100';
    $results = $calculator->calculateAll($payload);
    $profile = $results['profiles']['provincial_club']['disciplines']['CF'];
    $fees = $profile['fees'];

    // withDirect: 1500 (prov SAPRF) + 1500 (prov Platform)
    //           + 952.20 (prov PayFast) + 8.70 (payout) = 3960.90
    expect($fees['withDirect']['saprf'])->toBe(1500.0);
    expect($fees['withDirect']['platform'])->toBe(1500.0);
    expect($fees['withDirect']['processing'])->toBe(952.20);
    expect($fees['withDirect']['payout'])->toBe(8.7);
    expect($fees['withDirect']['totalFees'])->toBe(3960.9);
    expect($fees['withDirect']['percentOfPaidRevenue'])->toBe(13.66); // 3960.9 / 29000 × 100 = 13.6583...
    expect($fees['withDirect']['cashBalanceAfterFees'])->toBe(25039.10);
});

it('charges no fees at all when every paid entry is a self-managed club payment', function () {
    // Club-only match, directShare = 100 → club handles everything,
    // SAPRF + Platform + PayFast all drop to zero.
    $calculator = new MatchDirectorCostCalculator();
    $payload = mdCostValidPayload(provincialProfile: [
        'subtype' => 'club',
        'paidMain' => '0',
        'feeMain' => '0',
        'paidClub' => '15',
        'feeClub' => '300',
        'directShare' => '100',
    ]);

    $results = $calculator->calculateAll($payload);
    $fees = $results['profiles']['provincial_club']['disciplines']['CF']['fees'];

    expect($fees['withDirect']['saprf'])->toBe(0.0);
    expect($fees['withDirect']['platform'])->toBe(0.0);
    expect($fees['withDirect']['processing'])->toBe(0.0);
    expect($fees['withDirect']['payout'])->toBe(0.0);
    expect($fees['withDirect']['totalFees'])->toBe(0.0);
});

it('leaves the PayFast percentage null when paid entry revenue is zero', function () {
    // Free match: no paid entries, no paid revenue → % is undefined, UI
    // must show a dash instead of dividing by zero.
    $calculator = new MatchDirectorCostCalculator();
    $payload = mdCostValidPayload(provincialProfile: [
        'subtype' => 'provincial',
        'paidMain' => '0',
        'feeMain' => '0',
        'free' => '20',
    ]);

    $results = $calculator->calculateAll($payload);
    $fees = $results['profiles']['provincial_club']['disciplines']['CF']['fees'];

    expect($fees['paidEntryRevenue'])->toBe(0.0);
    expect($fees['allPayFast']['percentOfPaidRevenue'])->toBeNull();
});

it('requires an admin role to view the admin index', function () {
    /** @var User $member */
    $member = User::factory()->create();
    $member->assignRole('member');

    $this->actingAs($member)
        ->get(route('admin.md-cost-surveys.index'))
        ->assertForbidden();
});

it('lets an admin see the index and export', function () {
    /** @var User $admin */
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    // Seed a submitted row directly.
    MatchDirectorCostSurveyResponse::create([
        'submission_uuid' => Str::uuid()->toString(),
        'draft_token_hash' => hash('sha256', 'test'),
        'respondent_name' => 'Jane Doe',
        'organisation' => 'Pretoria RPC',
        'disciplines' => 'CF',
        'status' => 'submitted',
        'answers' => mdCostValidPayload(),
        'results' => (new MatchDirectorCostCalculator())->calculateAll(mdCostValidPayload()),
        'issues' => [],
        'submitted_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.md-cost-surveys.index'))
        ->assertOk()
        ->assertSee('Jane Doe')
        ->assertSee('Pretoria RPC');

    $this->actingAs($admin)->get(route('admin.md-cost-surveys.export.json'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json; charset=utf-8');

    $csv = $this->actingAs($admin)->get(route('admin.md-cost-surveys.export.csv'))
        ->assertOk()
        ->streamedContent();

    // The fee-scenario columns are the headline reason SAPRF opens the
    // CSV at all — without them the comparison has to be recomputed by
    // hand for every row.
    expect($csv)->toContain('r_provincial_club_CF_paid_entry_revenue');
    expect($csv)->toContain('r_provincial_club_CF_allpayfast_total_fees');
    expect($csv)->toContain('r_provincial_club_CF_allpayfast_pct_of_revenue');
    expect($csv)->toContain('r_provincial_club_CF_allpayfast_balance_after_fees');
    expect($csv)->toContain('r_provincial_club_CF_withdirect_total_fees');
});

it('sends a receipt email only to the owning browser', function () {
    Notification::fake();

    $uuid = Str::uuid()->toString();
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => mdCostValidPayload(),
        'submission_uuid' => $uuid,
    ]);
    $response->assertOk();
    $cookie = mdCostDraftCookie($response);
    expect($cookie)->not->toBeNull();
    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();

    // Owning browser.
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
        ->postJson('/surveys/match-director-costs/'.$row->id.'/receipt', ['email' => 'me@example.com'])
        ->assertOk();

    Notification::assertSentOnDemand(MatchDirectorCostSurveyReceiptNotification::class);

    // Different browser (no / different cookie) is rejected. The test
    // helper's withCredentials / unencryptedCookies state persists across
    // calls, so we reset both before the "rogue" call to simulate a browser
    // that never had the draft cookie.
    (function () {
        $this->withCredentials = false;
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
    })->call($this);

    $this->postJson('/surveys/match-director-costs/'.$row->id.'/receipt', ['email' => 'rogue@example.com'])
        ->assertForbidden();
});

it('requires at least one match format to be ticked', function () {
    $payload = mdCostValidPayload(['formats' => []]);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertStatus(422);
    expect($response->json('issues'))->toContain('Pick at least one match format you host.');
});

it('sums capital props/gongs and other capex into cashBalanceAfterCapex', function () {
    $payload = mdCostValidPayload(provincialProfile: [
        'paidMain' => '10',
        'feeMain' => '400',
        'capitalPropsGongs' => '6000',
        'capitalSpend' => '1500',
        'expenses' => [
            'range' => ['fixed' => '500'],
            'props_gongs_maintenance' => ['fixed' => '250'],
        ],
    ]);
    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertOk();

    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    $data = $row->results['profiles']['provincial_club']['disciplines']['CF'];
    expect((float) $data['capital']['propsGongs'])->toBe(6000.0);
    expect((float) $data['capital']['other'])->toBe(1500.0);
    expect((float) $data['capital']['purchases'])->toBe(7500.0);

    // Gross 10 * 400 = 4000; operating = 500 range + 250 maintenance = 750;
    // reported balance before capex = 4000 - 750 = 3250; after capex = 3250 - 7500 = -4250.
    expect((float) $data['reported']['reportedCashBalance'])->toBe(3250.0);
    expect((float) $data['reported']['cashBalanceAfterCapex'])->toBe(-4250.0);
});

it('surfaces the optional full-cost-picture fields in the stored results', function () {
    $payload = mdCostValidPayload(
        ['formats' => ['provincial_club']],
        provincialProfile: [
            'volunteerHours' => '24',
            'volunteerRate' => '150',
            'donatedValue' => '3500',
            'reusableShare' => '18',
            'shooterReceived' => 'Lunch, water, SAPRF branded cap.',
        ],
    );

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertOk();

    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    $picture = $row->results['profiles']['provincial_club']['disciplines']['CF']['fullCostPicture'];
    expect((float) $picture['volunteerHours'])->toBe(24.0);
    expect((float) $picture['volunteerRate'])->toBe(150.0);
    expect((float) $picture['volunteerCost'])->toBe(3600.0);
    expect((float) $picture['donatedValue'])->toBe(3500.0);
    expect((float) $picture['reusableSharePct'])->toBe(18.0);
    expect($picture['shooterReceived'])->toBe('Lunch, water, SAPRF branded cap.');
});

it('blocks submit when discipline and formats are left empty (no accidental defaults)', function () {
    $payload = mdCostValidPayload(
        ['disciplines' => '', 'formats' => []],
    );

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);

    $response->assertUnprocessable();
    expect($response->json('issues'))
        ->toContain('Pick your discipline — Centrefire (PRS), Rimfire (PR22), or both.')
        ->toContain('Pick at least one match format you host.');
});

it('submits but warns when an answered format has no costs completeness answer', function () {
    // Missing costsCompleteness used to be a hard block. After the "don't
    // make submission a chore" change it's a warning — stored on the row
    // so SAPRF sees it, but the MD isn't locked out of submitting.
    $uuid = Str::uuid()->toString();
    $payload = mdCostValidPayload(
        ['formats' => ['provincial_club']],
        provincialProfile: ['paidMain' => '30', 'feeMain' => '800', 'costsCompleteness' => ''],
    );

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => $uuid,
    ]);

    $response->assertOk();
    expect($response->json('ok'))->toBeTrue();

    $row = MatchDirectorCostSurveyResponse::query()->where('submission_uuid', $uuid)->firstOrFail();
    expect($row->status)->toBe('submitted');
    expect(implode(' ', $row->issues ?? []))->toContain(
        'Say whether your costs are complete, some are missing, or there were none for this match.'
    );
});

it('marks the response and the per-format result as provisional when costs are incomplete', function () {
    $payload = mdCostValidPayload(
        ['formats' => ['provincial_club']],
        provincialProfile: [
            'paidMain' => '30', 'feeMain' => '800',
            'paidClub' => '10', 'feeClub' => '500',
            'subtype' => 'combined',
            'costsCompleteness' => 'incomplete',
            'expenses' => [], // The whole point: income entered, costs blank.
        ],
    );

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertOk();

    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    expect($row->results['hasIncompleteCosts'])->toBeTrue();
    $cf = $row->results['profiles']['provincial_club']['disciplines']['CF'];
    expect($cf['costsCompleteness'])->toBe('incomplete');
    expect($cf['isProvisional'])->toBeTrue();
    // The cash balance is still computed (so the MD can see what they've
    // got so far), but the admin flow treats it as provisional.
    expect($cf['reported']['reportedCashBalance'])->toBeGreaterThan(0);
});

it('does not flag a complete response', function () {
    $payload = mdCostValidPayload(
        ['formats' => ['provincial_club']],
        provincialProfile: ['costsCompleteness' => 'complete'],
    );

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertOk();

    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    expect($row->results['hasIncompleteCosts'])->toBeFalse();
    expect($row->results['profiles']['provincial_club']['disciplines']['CF']['isProvisional'])
        ->toBeFalse();
});

it('accepts a submit when some ticked formats are still not started', function () {
    // MD ticks all three formats but only fills in Provincial / Club.
    // The other two are "Not started" (basis=''). Must not block submit;
    // results should only include the answered format with a real basis,
    // and the two not-started ones are stored as 'not_started'.
    $payload = mdCostValidPayload(
        ['formats' => ['provincial_club', 'national_1_day', 'national_2_day']],
        provincialProfile: ['paidMain' => '22', 'feeMain' => '350'],
    );
    $payload['profiles']['national_1_day']['CF']['basis'] = '';
    $payload['profiles']['national_2_day']['CF']['basis'] = '';

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertOk();

    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    expect($row->results['selectedFormats'])
        ->toBe(['provincial_club', 'national_1_day', 'national_2_day']);
    expect($row->results['profiles']['provincial_club']['disciplines']['CF']['basis'])
        ->toBe('actual');
    expect($row->results['profiles']['national_1_day']['disciplines']['CF']['basis'])
        ->toBe('not_started');
    expect($row->results['profiles']['national_2_day']['disciplines']['CF']['basis'])
        ->toBe('not_started');
});

it('ignores answers for formats the MD did not tick', function () {
    // MD only hosts Provincial / Club. They happen to have left blank
    // national_1_day data in the payload (would otherwise fail validation
    // because basis is empty). The server must skip it.
    $payload = mdCostValidPayload(
        ['formats' => ['provincial_club']],
        provincialProfile: ['paidMain' => '18', 'feeMain' => '300'],
    );
    // Garbage data on an unticked format must not block the submission.
    $payload['profiles']['national_1_day']['CF']['basis'] = '';
    $payload['profiles']['national_2_day']['CF']['basis'] = '';

    $response = $this->postJson('/surveys/match-director-costs', [
        'payload' => $payload,
        'submission_uuid' => Str::uuid()->toString(),
    ]);
    $response->assertOk();

    $row = MatchDirectorCostSurveyResponse::query()->firstOrFail();
    expect($row->results['selectedFormats'])->toBe(['provincial_club']);
    expect($row->results['profiles'])->toHaveKey('provincial_club');
    expect($row->results['profiles'])->not->toHaveKey('national_1_day');
    expect($row->results['profiles'])->not->toHaveKey('national_2_day');
});

