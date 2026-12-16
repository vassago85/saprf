<?php

use App\Enums\MatchPublishStatus;
use App\Models\MatchEvent;
use App\Models\Province;
use App\Models\User;
use App\Notifications\MatchPublishApprovedNotification;
use App\Notifications\MatchPublishRejectedNotification;
use App\Notifications\MatchPublishRequestedNotification;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * ExCo approval gate between an MD pressing Publish and a match
 * actually going live on the public calendar.
 *
 * The flow has three states that matter to tests:
 *
 *   1. MD submits  → status stays draft, publish_status = pending,
 *                    configured approvers get a notification.
 *   2. ExCo approves → status flips to open, MD gets a notification.
 *   3. ExCo rejects  → status stays draft, reason is persisted, MD gets
 *                      a notification carrying the reason.
 *
 * Plus two guardrails:
 *   • Only users with the `exco` role can approve / reject.
 *   • Editing a review-relevant field (fee, date, venue, …) while the
 *     request is pending auto-cancels the request so ExCo is never
 *     reviewing a stale snapshot.
 */
beforeEach(function () {
    seedRoles();

    $this->province = Province::firstOrCreate(
        ['name' => 'Gauteng'],
        ['abbreviation' => 'GP'],
    );

    $this->md = User::factory()->create(['name' => 'Hendrie Brink']);
    $this->md->assignRole('match_director');

    $this->excoApprover = User::factory()->create(['name' => 'ExCo One']);
    $this->excoApprover->assignRole('exco');

    // Site setting: this ExCo user is the one who gets notified on submit.
    app(SettingsService::class)->set(
        SettingsService::MATCH_PUBLISH_NOTIFY_USER_IDS,
        json_encode([$this->excoApprover->id]),
    );
});

function draftMatch(User $md, Province $province, array $overrides = []): MatchEvent
{
    return MatchEvent::create(array_merge([
        'name' => 'Approval Test Match',
        'match_type' => 'PRS',
        'series_level' => 'provincial',
        'series' => 'PRS',
        'season' => '2027',
        'province_id' => $province->id,
        'match_date' => Carbon::today()->addMonth(),
        'status' => 'draft',
        'published' => false,
        'match_director' => $md->name,
        'active_member_fee' => 500,
        'non_member_fee' => 750,
        'lapsed_member_fee' => 650,
        'created_by' => $md->id,
    ], $overrides));
}

it('turns the MD publish button into a pending publish request and emails the configured ExCo list', function () {
    Notification::fake();
    $match = draftMatch($this->md, $this->province);

    $this->actingAs($this->md)
        ->post(route('matches.publish-draft', $match))
        ->assertRedirect(route('matches.overview', $match));

    $match->refresh();

    expect($match->status)->toBe('draft')
        ->and($match->published)->toBeFalse()
        ->and($match->publish_status)->toBe(MatchPublishStatus::Pending)
        ->and($match->publish_requested_by)->toBe($this->md->id)
        ->and($match->publish_requested_at)->not->toBeNull();

    Notification::assertSentTo($this->excoApprover, MatchPublishRequestedNotification::class);
});

it('refuses to submit a publish request when required setup is missing', function () {
    $match = draftMatch($this->md, $this->province, [
        'match_director' => null,
        'active_member_fee' => null,
    ]);

    $this->actingAs($this->md)
        ->post(route('matches.publish-draft', $match))
        ->assertRedirect(route('matches.settings', $match));

    $match->refresh();

    expect($match->publish_status)->toBe(MatchPublishStatus::NotSubmitted)
        ->and($match->status)->toBe('draft');
});

it('lets the MD withdraw a pending publish request', function () {
    Notification::fake();
    $match = draftMatch($this->md, $this->province);
    $this->actingAs($this->md)->post(route('matches.publish-draft', $match));
    $match->refresh();
    expect($match->publish_status)->toBe(MatchPublishStatus::Pending);

    $this->actingAs($this->md)
        ->post(route('matches.withdraw-publish-request', $match))
        ->assertRedirect(route('matches.overview', $match));

    $match->refresh();
    expect($match->publish_status)->toBe(MatchPublishStatus::NotSubmitted)
        ->and($match->publish_requested_by)->toBeNull()
        ->and($match->publish_requested_at)->toBeNull();
});

it('lets an ExCo user approve a pending request, flipping the match to open and emailing the MD', function () {
    Notification::fake();
    $match = draftMatch($this->md, $this->province);
    $this->actingAs($this->md)->post(route('matches.publish-draft', $match));

    $this->actingAs($this->excoApprover)
        ->post(route('exco.match-publish-requests.approve', $match))
        ->assertRedirect(route('exco.match-publish-requests.index'));

    $match->refresh();

    expect($match->publish_status)->toBe(MatchPublishStatus::Approved)
        ->and($match->status)->toBe('open')
        ->and($match->published)->toBeTrue()
        ->and($match->publish_decided_by)->toBe($this->excoApprover->id)
        ->and($match->publish_decided_at)->not->toBeNull();

    Notification::assertSentTo($this->md, MatchPublishApprovedNotification::class);
});

it('lets an ExCo user reject with a reason, keeping the match as draft and notifying the MD', function () {
    Notification::fake();
    $match = draftMatch($this->md, $this->province);
    $this->actingAs($this->md)->post(route('matches.publish-draft', $match));

    $this->actingAs($this->excoApprover)
        ->post(route('exco.match-publish-requests.reject', $match), [
            'reason' => 'Clashes with the SA Championships. Please move to the following weekend.',
        ])
        ->assertRedirect(route('exco.match-publish-requests.index'));

    $match->refresh();

    expect($match->publish_status)->toBe(MatchPublishStatus::Rejected)
        ->and($match->status)->toBe('draft')
        ->and($match->published)->toBeFalse()
        ->and($match->publish_rejection_reason)->toContain('SA Championships');

    Notification::assertSentTo(
        $this->md,
        MatchPublishRejectedNotification::class,
        fn ($notification) => true,
    );
});

it('blocks non-ExCo users from the approval queue, approve, and reject actions', function () {
    $match = draftMatch($this->md, $this->province);
    $this->actingAs($this->md)->post(route('matches.publish-draft', $match));

    $this->actingAs($this->md)
        ->get(route('exco.match-publish-requests.index'))
        ->assertForbidden();

    $this->actingAs($this->md)
        ->post(route('exco.match-publish-requests.approve', $match))
        ->assertForbidden();

    $this->actingAs($this->md)
        ->post(route('exco.match-publish-requests.reject', $match), ['reason' => 'nope'])
        ->assertForbidden();
});

it('auto-cancels a pending request when the MD edits a review-relevant field', function () {
    Notification::fake();
    $match = draftMatch($this->md, $this->province);
    $this->actingAs($this->md)->post(route('matches.publish-draft', $match));
    $match->refresh();
    expect($match->publish_status)->toBe(MatchPublishStatus::Pending);

    // Any field in MatchEvent::PUBLISH_REVIEW_FIELDS trips the guard.
    $match->active_member_fee = 999;
    $match->save();

    $match->refresh();

    expect($match->publish_status)->toBe(MatchPublishStatus::NotSubmitted)
        ->and($match->publish_requested_by)->toBeNull()
        ->and($match->publish_requested_at)->toBeNull();
});

it('drops a user from the notification list the moment they lose the ExCo role', function () {
    $this->excoApprover->syncRoles([]);

    $approvers = app(SettingsService::class)->matchPublishApprovers();

    expect($approvers)->toHaveCount(0);
});

it('rejects saving the approver setting with a user who does not have the ExCo role', function () {
    $owner = User::factory()->create();
    $owner->assignRole('owner');
    $notExco = User::factory()->create();

    $this->actingAs($owner)
        ->from(route('site-settings.index'))
        ->put(route('site-settings.update'), payloadFor([
            'match_publish_notify_user_ids' => [$notExco->id],
        ]))
        ->assertSessionHasErrors('match_publish_notify_user_ids.0');
});

/**
 * Pack a minimal valid payload for the Site Settings form so a test
 * can override the single key it cares about and leave the rest of
 * the required fields on their defaults.
 */
function payloadFor(array $overrides): array
{
    return array_merge([
        'non_member_surcharge' => 0,
        'lapsed_member_surcharge' => 0,
        'withdrawal_admin_fee' => 0,
        'withdrawal_deadline_hours' => 0,
        'division_single_select' => 1,
        'saprf_fee_type' => 'fixed',
        'saprf_fee_value' => 0,
        'membership_platform_fee_pct' => 0,
        'estimated_gateway_fee_percentage' => 0,
        'estimated_gateway_flat_fee' => 0,
        'payfast_sandbox' => 1,
        'payments_enabled' => 0,
        'notifications_enabled' => 1,
        'mailgun_endpoint' => 'api.eu.mailgun.net',
    ], $overrides);
}
