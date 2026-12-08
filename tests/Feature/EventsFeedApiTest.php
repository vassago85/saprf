<?php

use App\Models\Club;
use App\Models\MatchEvent;
use App\Models\Province;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * /api/v1/events/feed is read by partner calendars (shootingsports.co.za).
 * These tests pin the keys and the rules for which matches are listed, so a
 * change to the public events page cannot silently break the partner import.
 */
beforeEach(function () {
    seedRoles();
    config(['services.partner_feed.token' => 'test-partner-feed-token']);
    $this->province = Province::firstOrCreate(['name' => 'North West'], ['abbreviation' => 'NW']);
    $this->creator = User::factory()->create();
});

function feedRequest(): TestResponse
{
    return test()
        ->withHeader('Authorization', 'Bearer test-partner-feed-token')
        ->getJson('/api/v1/events/feed');
}

function makeFeedMatch(array $overrides = []): MatchEvent
{
    return MatchEvent::create(array_merge([
        'name' => 'Feed Test Match',
        'match_type' => 'PRS',
        'series_level' => 'national',
        'series' => 'PRS',
        'season' => (string) now()->year,
        'province_id' => test()->province->id,
        'match_date' => Carbon::today()->addMonth(),
        'status' => 'open',
        'published' => true,
        'match_director' => test()->creator->name,
        'active_member_fee' => 500,
        'created_by' => test()->creator->id,
    ], $overrides));
}

function feedRow(MatchEvent $match): ?array
{
    $rows = feedRequest()->assertOk()->json('data');

    return collect($rows)->firstWhere('id', $match->id);
}

it('lists an upcoming match with every field a partner calendar reads', function () {
    $club = Club::findOrCreateByName('Feed Test Club');

    $match = makeFeedMatch([
        'name' => 'Feed Test Two Day Final',
        'match_type' => 'PR22',
        'series_level' => 'final',
        'season' => '2027',
        'club_id' => $club->id,
        'venue_name' => ' Feed Test Range ',
        'city' => 'Feed Test Town',
        'match_date' => Carbon::today()->addMonth(),
        'match_end_date' => Carbon::today()->addMonth()->addDay(),
    ]);

    expect(feedRow($match))->toBe([
        'id' => $match->id,
        'name' => 'Feed Test Two Day Final',
        'url' => url('/events/'.$match->id),
        'discipline' => 'PR22',
        'level' => 'final',
        'season' => '2027',
        'starts_on' => Carbon::today()->addMonth()->format('Y-m-d'),
        'ends_on' => Carbon::today()->addMonth()->addDay()->format('Y-m-d'),
        'status' => 'open',
        'registration_status' => 'open',
        'province' => 'North West',
        'province_code' => 'NW',
        'venue_name' => 'Feed Test Range',
        'town' => 'Feed Test Town',
        'host_club' => 'Feed Test Club',
    ]);
});

it('sends no end date for a one-day match and no venue name when only the town is known', function () {
    $match = makeFeedMatch([
        'venue_name' => '',
        'city' => 'Feed Test Town',
        'match_end_date' => null,
    ]);

    expect(feedRow($match))
        ->ends_on->toBeNull()
        ->venue_name->toBeNull()
        ->town->toBe('Feed Test Town')
        ->host_club->toBeNull();
});

it('reports entries that have not opened yet as upcoming, not open', function () {
    $match = makeFeedMatch([
        'registration_open_date' => Carbon::today()->addDays(10),
    ]);

    expect(feedRow($match))
        ->status->toBe('open')
        ->registration_status->toBe('upcoming');
});

it('keeps a cancelled match in the feed so partners can show the cancellation', function () {
    $match = makeFeedMatch(['status' => 'cancelled']);

    expect(feedRow($match))
        ->status->toBe('cancelled')
        ->registration_status->toBe('cancelled');
});

it('keeps a two-day match that started yesterday until its last day is over', function () {
    $running = makeFeedMatch([
        'match_date' => Carbon::yesterday(),
        'match_end_date' => Carbon::today(),
    ]);
    $finished = makeFeedMatch([
        'match_date' => Carbon::today()->subDays(2),
        'match_end_date' => Carbon::yesterday(),
    ]);

    expect(feedRow($running))->not->toBeNull()
        ->and(feedRow($finished))->toBeNull();
});

it('leaves out drafts and the day-1 provincial copy of a two-day national', function () {
    $national = makeFeedMatch();
    $draft = makeFeedMatch(['status' => 'draft']);
    $dayOne = makeFeedMatch([
        'series_level' => 'provincial',
        'source_national_match_id' => $national->id,
    ]);

    expect(feedRow($national))->not->toBeNull()
        ->and(feedRow($draft))->toBeNull()
        ->and(feedRow($dayOne))->toBeNull();
});

it('refuses a request with no bearer token', function () {
    makeFeedMatch();

    $this->getJson('/api/v1/events/feed')
        ->assertUnauthorized()
        ->assertJsonMissing(['data']);
});

it('refuses a request with the wrong bearer token', function () {
    makeFeedMatch();

    $this->withHeader('Authorization', 'Bearer not-the-right-token')
        ->getJson('/api/v1/events/feed')
        ->assertUnauthorized()
        ->assertJsonMissing(['data']);
});

it('refuses every request when no partner feed token is configured on the server', function () {
    config(['services.partner_feed.token' => null]);
    makeFeedMatch();

    feedRequest()->assertUnauthorized();
});
