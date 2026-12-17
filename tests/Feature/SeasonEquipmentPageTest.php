<?php

use App\Models\FirearmMake;
use App\Models\MatchEvent;
use App\Models\OpticMake;
use App\Models\RifleConfiguration;
use App\Models\Score;
use App\Models\Standing;
use App\Models\User;
use App\Services\SettingsService;

function seasonMatch(string $type, string $date): MatchEvent
{
    return MatchEvent::create([
        'name' => $type.' '.$date,
        'match_type' => $type,
        'series' => $type,
        'series_level' => 'national',
        'season' => substr($date, 0, 4),
        'match_date' => $date,
        'status' => 'completed',
        'created_by' => User::factory()->create()->id,
        'published' => true,
    ]);
}

function seasonScore(MatchEvent $match, User $shooter, string $status = 'valid'): void
{
    Score::create([
        'match_id' => $match->id,
        'user_id' => $shooter->id,
        'shooter_name' => $shooter->name,
        'raw_score' => 80,
        'status' => $status,
        'is_member' => true,
        'match_date' => $match->match_date,
    ]);
}

function seasonRifle(User $shooter, string $series, array $extra = []): RifleConfiguration
{
    return RifleConfiguration::create(array_merge([
        'user_id' => $shooter->id,
        'nickname' => $series.' rifle',
        'primary_series' => $series,
        'show_on_profile' => true,
        'is_active' => true,
    ], $extra));
}

function seasonStanding(User $shooter, string $series, int $rank, string $season = '2026'): void
{
    Standing::create([
        'user_id' => $shooter->id,
        'series' => $series,
        'season' => $season,
        'points' => 100 - $rank,
        'rank' => $rank,
    ]);
}

it('redirects /season to the latest year with a score', function () {
    $shooter = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-03-01'), $shooter);
    seasonScore(seasonMatch('PR22', '2027-02-01'), $shooter);

    $this->get('/season')->assertRedirect(route('season.equipment.year', 2027));
});

it('counts a public rifle and ignores a private one', function () {
    $open = User::factory()->create();
    $hidden = User::factory()->create();
    $make = FirearmMake::create(['name' => 'Accuracy International']);
    $secret = FirearmMake::create(['name' => 'Secret Works']);

    seasonScore(seasonMatch('PRS', '2026-04-01'), $open);
    seasonScore(seasonMatch('PRS', '2026-04-02'), $hidden);
    seasonRifle($open, 'PRS', ['firearm_make_id' => $make->id]);
    seasonRifle($hidden, 'PRS', ['firearm_make_id' => $secret->id, 'show_on_profile' => false]);

    $html = $this->get('/season/2026')->assertOk()->getContent();

    expect($html)->toContain('Accuracy International')
        ->and($html)->not->toContain('Secret Works');
});

it('counts one person once when both rifles share a scope brand', function () {
    $shooter = User::factory()->create();
    $vortex = OpticMake::create(['name' => 'Shared Vortex']);
    seasonScore(seasonMatch('PRS', '2026-05-01'), $shooter);
    seasonScore(seasonMatch('PR22', '2026-05-02'), $shooter);
    seasonRifle($shooter, 'PRS', ['optic_make_id' => $vortex->id]);
    seasonRifle($shooter, 'PR22', ['optic_make_id' => $vortex->id]);

    $html = $this->get('/season/2026')->assertOk()->getContent();
    $everyone = substr($html, strpos($html, 'data-group="everyone"'), 800);

    expect($everyone)->toContain('Shared Vortex')
        ->and($everyone)->toContain('>1<');
});

it('keeps rank 10 in the top 10 and leaves rank 11 out of that column', function () {
    $tenth = User::factory()->create();
    $eleventh = User::factory()->create();
    $tenthMake = FirearmMake::create(['name' => 'Rank Ten Brand']);
    $eleventhMake = FirearmMake::create(['name' => 'Rank Eleven Brand']);
    seasonScore(seasonMatch('PRS', '2026-06-01'), $tenth);
    seasonScore(seasonMatch('PRS', '2026-06-02'), $eleventh);
    seasonRifle($tenth, 'PRS', ['firearm_make_id' => $tenthMake->id]);
    seasonRifle($eleventh, 'PRS', ['firearm_make_id' => $eleventhMake->id]);
    seasonStanding($tenth, 'PRS', 10);
    seasonStanding($eleventh, 'PRS', 11);

    $html = $this->get('/season/2026')->assertOk()->getContent();
    $centrefire = substr($html, strpos($html, 'data-line="rifle_brand"'));
    $centrefire = substr($centrefire, strpos($centrefire, 'data-group="centrefire"'));
    $centrefire = substr($centrefire, 0, strpos($centrefire, 'data-group="rimfire"'));

    expect($centrefire)->toContain('Rank Ten Brand')
        ->and($centrefire)->not->toContain('Rank Eleven Brand');
});

it('includes a tie at rank 10', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $make = FirearmMake::create(['name' => 'Tied Tenth']);
    seasonScore(seasonMatch('PR22', '2026-07-01'), $a);
    seasonScore(seasonMatch('PR22', '2026-07-02'), $b);
    seasonRifle($a, 'PR22', ['firearm_make_id' => $make->id]);
    seasonRifle($b, 'PR22', ['firearm_make_id' => $make->id]);
    seasonStanding($a, 'PR22', 10);
    seasonStanding($b, 'PR22', 10);

    $html = $this->get('/season/2026')->assertOk()->getContent();
    $rimfire = substr($html, strpos($html, 'data-line="rifle_brand"'));
    $rimfire = substr($rimfire, strpos($rimfire, 'data-group="rimfire"'));

    expect($rimfire)->toContain('Tied Tenth')
        ->and($rimfire)->toContain('>2<')
        ->and($rimfire)->toContain('2 of 2 shared this');
});

it('folds powder case and keeps different chassis strings apart', function () {
    $one = User::factory()->create();
    $two = User::factory()->create();
    $three = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-08-01'), $one);
    seasonScore(seasonMatch('PRS', '2026-08-02'), $two);
    seasonScore(seasonMatch('PRS', '2026-08-03'), $three);
    seasonRifle($one, 'PRS', ['powder_description' => 'Hodgdon', 'chassis_description' => 'MDT']);
    seasonRifle($two, 'PRS', ['powder_description' => 'hodgdon', 'chassis_description' => 'MDT ACC']);
    seasonRifle($three, 'PRS', ['chassis_description' => 'MDT']);

    $html = $this->get('/season/2026')->assertOk()->getContent();
    $powder = substr($html, strpos($html, 'data-line="powder"'));
    $powderEveryone = substr($powder, strpos($powder, 'data-group="everyone"'), 2000);

    expect($powderEveryone)->toContain('Hodgdon')
        ->and($powderEveryone)->toContain('>2<')
        ->and($powderEveryone)->not->toContain('hodgdon')
        ->and($html)->toContain('MDT ACC')
        ->and(substr_count($html, 'MDT'))->toBeGreaterThan(substr_count($html, 'MDT ACC'));
});

it('does not treat a bullet weight as a manufacturer', function () {
    $shooter = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-09-01'), $shooter);
    seasonRifle($shooter, 'PRS', [
        'bullet_make' => 'Berger',
        'bullet_weight' => '140gr Uniqueweight',
        'bullet_type' => 'Hybrid',
    ]);

    $html = $this->get('/season/2026')->assertOk()->getContent();

    expect($html)->toContain('Berger')
        ->and($html)->not->toContain('140gr Uniqueweight')
        ->and($html)->not->toContain('Hybrid');
});

it('hides a gear line nobody filled', function () {
    $shooter = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-10-01'), $shooter);
    seasonRifle($shooter, 'PRS', ['powder_description' => 'Varget']);

    $this->get('/season/2026')->assertOk()
        ->assertSee('Powder')
        ->assertDontSee('Chassis');
});

it('returns 404 for a year with no scores', function () {
    $shooter = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-01-01'), $shooter);

    $this->get('/season/2025')->assertNotFound();
});

it('shows an empty page when no season has a score', function () {
    $this->get('/season')->assertOk()->assertSee('No scored season is on the books yet.');
});

it('hides the season page and nav when site settings turn it off', function () {
    $shooter = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-01-01'), $shooter);

    app(SettingsService::class)->set(SettingsService::SEASON_EQUIPMENT_ENABLED, '0');

    $this->get('/season')->assertNotFound();
    $this->get('/season/2026')->assertNotFound();
    $this->get(route('faq.index'))
        ->assertOk()
        ->assertDontSee(route('season.equipment'), false);
});

it('lets an owner turn the season page off from site settings', function () {
    seedRoles();
    $owner = User::factory()->create();
    $owner->assignRole('owner');

    $this->actingAs($owner)
        ->get(route('site-settings.index'))
        ->assertOk()
        ->assertSee('Show the Season page');

    $this->actingAs($owner)
        ->put(route('site-settings.update'), [
            'non_member_surcharge' => '250',
            'lapsed_member_surcharge' => '150',
            'withdrawal_admin_fee' => '100',
            'withdrawal_deadline_hours' => '72',
            'division_single_select' => '1',
            'saprf_fee_type' => 'fixed',
            'saprf_fee_value' => '50',
            'membership_platform_fee_pct' => '2.5',
            'estimated_gateway_fee_percentage' => '3.5',
            'estimated_gateway_flat_fee' => '2.00',
            'payfast_sandbox' => '1',
            'payments_enabled' => '1',
            'notifications_enabled' => '1',
            'season_equipment_enabled' => '0',
        ])
        ->assertRedirect(route('site-settings.index'));

    expect(app(SettingsService::class)->seasonEquipmentEnabled())->toBeFalse();
    $this->get('/season')->assertNotFound();
});
