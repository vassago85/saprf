<?php

declare(strict_types=1);

use App\Models\MatchEvent;
use App\Models\MatchRegistration;
use App\Models\Province;
use App\Models\User;
use Carbon\Carbon;

/**
 * Public /events card must distinguish the four lifecycle states a visitor
 * cares about:
 *
 *   1. Scheduled opening — opens on a known future date.
 *   2. Opening date unknown — pre-open, no date announced yet.
 *   3. Open with zero entries — accepting entries, no one signed up yet.
 *   4. Future match manually closed — match date is in the future but the
 *      MD has closed registration. Must NOT be inferred from match date.
 *
 * Wording and entry-count visibility must agree between the card grid and
 * the table view. Director-name must never fall back to the owning account.
 */
beforeEach(function () {
    seedRoles();

    $this->province = Province::firstOrCreate(
        ['name' => 'Gauteng'],
        ['abbreviation' => 'GP'],
    );

    $this->md = User::factory()->create(['name' => 'SAPRF Developer']);
    $this->md->assignRole('developer');
});

function cardStateMatch(User $creator, Province $province, array $overrides = []): MatchEvent
{
    return MatchEvent::create(array_merge([
        'name' => 'Card State Match',
        'match_type' => 'PRS',
        'series_level' => 'provincial',
        'series' => 'PRS',
        'season' => '2026',
        'province_id' => $province->id,
        'match_date' => Carbon::today()->addMonths(2),
        'status' => 'open',
        'published' => true,
        'match_director' => 'Hendrie Brink',
        'active_member_fee' => 250,
        'non_member_fee' => 300,
        'lapsed_member_fee' => 275,
        'created_by' => $creator->id,
    ], $overrides));
}

// ─── director_name accessor ───────────────────────────────────────────────

it('returns the trimmed match_director as director_name when set', function () {
    $match = cardStateMatch($this->md, $this->province, [
        'match_director' => '  Hendrie Brink  ',
    ]);

    expect($match->director_name)->toBe('Hendrie Brink');
});

it('returns null for director_name when match_director is missing', function () {
    $match = cardStateMatch($this->md, $this->province, [
        'match_director' => null,
    ]);

    expect($match->director_name)->toBeNull();
});

it('returns null for director_name when match_director is a placeholder', function () {
    foreach (['To be confirmed', 'TBC', 'tbd', 'N/A', ''] as $placeholder) {
        $match = cardStateMatch($this->md, $this->province, [
            'match_director' => $placeholder,
            'name' => 'Placeholder '.$placeholder,
        ]);

        expect($match->director_name)->toBeNull();
    }
});

it('does NOT fall back to the creator account for director_name', function () {
    // The creator is literally "SAPRF Developer" — the brief's example of a
    // name that must never leak onto the public card as if it were the MD.
    $match = cardStateMatch($this->md, $this->province, [
        'match_director' => null,
    ]);

    expect($match->director_name)->not->toBe($this->md->name)
        ->and($match->director_name)->toBeNull();

    // Public card and show page both guard with `@if($match->director_name)`
    // so a null accessor hides the MD line entirely.
    $this->get(route('events.index'))
        ->assertOk()
        ->assertDontSee('MD: SAPRF Developer')
        ->assertDontSee('SAPRF Developer');
});

// ─── registration_status: new 'upcoming' branch ──────────────────────────

it('returns registration_status = upcoming when the open date is in the future', function () {
    $match = cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->addDays(10),
    ]);

    expect($match->registration_status)->toBe('upcoming');
});

it('returns registration_status = open once the open date has passed', function () {
    $match = cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->subDay(),
    ]);

    expect($match->registration_status)->toBe('open');
});

it('respects a manual closure on a future match', function () {
    // Match date is in the future but the MD has flipped status to closed.
    // The brief is explicit: do NOT infer registration status from the match
    // date alone. A future match can genuinely be closed.
    $match = cardStateMatch($this->md, $this->province, [
        'match_date' => Carbon::today()->addMonths(3),
        'status' => 'closed',
    ]);

    expect($match->registration_status)->toBe('closed');
});

it('keeps isRegistrationOpen false while upcoming so the entry form stays gated', function () {
    $match = cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->addDays(5),
    ]);

    expect($match->registration_status)->toBe('upcoming')
        ->and($match->isRegistrationOpen())->toBeFalse()
        ->and($match->isWaitlistOpen())->toBeFalse();
});

// ─── public /events card copy ─────────────────────────────────────────────

it('shows the opening date as "Entries open <date>" when the open date is known', function () {
    $openDate = Carbon::today()->addDays(10);
    cardStateMatch($this->md, $this->province, [
        'registration_open_date' => $openDate,
    ]);

    $this->get(route('events.index'))
        ->assertOk()
        ->assertSee('Entries open '.$openDate->format('j M'), false)
        ->assertSee('Not open yet', false)        // the status chip
        ->assertDontSee('Enter match', false)
        ->assertDontSee('Entries closed', false);
});

it('shows "Entries not open yet" when the match is pre-open with no announced date', function () {
    cardStateMatch($this->md, $this->province, [
        'active_member_fee' => null,         // setup_incomplete
        'registration_open_date' => null,
    ]);

    $this->get(route('events.index'))
        ->assertOk()
        ->assertSee('Entries not open yet', false)
        ->assertSee('Not open yet', false)        // the chip
        ->assertDontSee('Enter match', false);
});

it('hides the entry count on a pre-open card', function () {
    cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->addDays(10),
    ]);

    $this->get(route('events.index'))
        ->assertOk()
        ->assertDontSee('0 entries', false)
        ->assertDontSee('0 entry', false);
});

it('shows "Enter match" and the entry count while entries are open with zero entries', function () {
    cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->subDay(),
    ]);

    $this->get(route('events.index'))
        ->assertOk()
        ->assertSee('Enter match', false)
        ->assertSee('0 entries', false)
        ->assertDontSee('Entries not open yet', false)
        ->assertDontSee('Entries closed', false);
});

it('uses the singular "entry" when exactly one shooter has signed up', function () {
    $match = cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->subDay(),
    ]);

    $shooter = User::factory()->create();
    MatchRegistration::create([
        'match_id' => $match->id,
        'user_id' => $shooter->id,
        'shooter_name' => $shooter->name,
        'email' => $shooter->email,
        'membership_fee_category' => 'active_member',
        'fee_amount' => 250.00,
        'payment_status' => 'pending',
        'registration_status' => 'pending',
        'registered_at' => now(),
    ]);

    $this->get(route('events.index'))
        ->assertOk()
        ->assertSee('1 entry', false)
        ->assertDontSee('1 entries', false);
});

it('shows "Entries closed" and hides the entry action on a future match that was manually closed', function () {
    cardStateMatch($this->md, $this->province, [
        'match_date' => Carbon::today()->addMonths(3),
        'status' => 'closed',
    ]);

    $this->get(route('events.index'))
        ->assertOk()
        ->assertSee('Entries closed', false)
        ->assertDontSee('Enter match', false);
});

// ─── table view agrees with cards ─────────────────────────────────────────

it('uses the same status chip wording in the table view as in the card view', function () {
    cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->addDays(10),
    ]);

    // The chip renders "Not open yet" for both the upcoming registration
    // state and setup_incomplete — both views must speak the same language.
    // The old table used a raw-`$match->status` chip that would have read
    // "Open" instead (the match is still `status='open'` underneath).
    $this->get(route('events.index', ['view' => 'table']))
        ->assertOk()
        ->assertSee('Not open yet', false);
});

it('uses "Enter" as the table CTA for open matches, not "Register"', function () {
    cardStateMatch($this->md, $this->province, [
        'registration_open_date' => Carbon::today()->subDay(),
    ]);

    $response = $this->get(route('events.index', ['view' => 'table']))->assertOk();

    // Looking for the table-row CTA specifically: the card version is
    // "Enter match", the table version is just "Enter →".
    expect($response->getContent())->toContain('Enter &rarr;');
});
