<?php

use App\Models\FirearmCalibre;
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

function seasonGroup(string $html, string $line, string $group): string
{
    $section = substr($html, strpos($html, 'data-line="'.$line.'"'));
    $start = strpos($section, 'data-group="'.$group.'"');
    $next = strpos($section, 'data-group="', $start + 12);

    return $next === false ? substr($section, $start) : substr($section, $start, $next - $start);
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

it('keeps a centrefire rifle out of the rimfire list even when the brand matches', function () {
    $shooter = User::factory()->create();
    $howa = FirearmMake::create(['name' => 'Howa Only']);
    $cz = FirearmMake::create(['name' => 'CZ 457 Only']);
    seasonScore(seasonMatch('PRS', '2026-05-01'), $shooter);
    seasonScore(seasonMatch('PR22', '2026-05-02'), $shooter);
    seasonRifle($shooter, 'PRS', ['firearm_make_id' => $howa->id]);
    seasonRifle($shooter, 'PR22', ['firearm_make_id' => $cz->id]);

    $centrefire = seasonGroup($this->get('/season/2026')->assertOk()->getContent(), 'rifle_brand', 'centrefire');
    $rimfire = seasonGroup($this->get('/season/2026?series=rimfire')->assertOk()->getContent(), 'rifle_brand', 'rimfire');

    expect($centrefire)->toContain('Howa Only')
        ->and($centrefire)->not->toContain('CZ 457 Only')
        ->and($rimfire)->toContain('Cz 457 Only')
        ->and($rimfire)->not->toContain('Howa Only');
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

    $top = seasonGroup($this->get('/season/2026?scope=top10')->assertOk()->getContent(), 'rifle_brand', 'centrefire_top');
    $everyone = seasonGroup($this->get('/season/2026')->assertOk()->getContent(), 'rifle_brand', 'centrefire');

    expect($top)->toContain('Rank Ten Brand')
        ->and($top)->not->toContain('Rank Eleven Brand')
        ->and($everyone)->toContain('Rank Eleven Brand');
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

    $html = $this->get('/season/2026?series=rimfire&scope=top10')->assertOk()->getContent();
    $rimfire = seasonGroup($html, 'rifle_brand', 'rimfire_top');

    expect($rimfire)->toContain('Tied Tenth')
        ->and($rimfire)->toContain('>2<');
});

it('folds powder case and rolls a chassis model up to its make', function () {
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
    $powder = seasonGroup($html, 'powder', 'centrefire');
    $make = seasonGroup($html, 'chassis_make', 'centrefire');
    $model = seasonGroup($html, 'chassis_model', 'centrefire');

    expect($powder)->toContain('Hodgdon')
        ->and($powder)->toContain('>2<')
        ->and($powder)->not->toContain('hodgdon')
        ->and($make)->toContain('MDT')
        ->and($make)->toContain('>3<')
        ->and($model)->toContain('MDT ACC')
        ->and($model)->toContain('>1<');
});

it('groups chassis makes and treats the same model spelling as one', function () {
    $entries = [
        'APW B-2 Spirit',
        'APW B2 Spirit',
        'APW Carbon X',
        'Warrior',
        'Warrior Gen 7 Comp',
        'AIM Engineering',
        'AIM',
        'Aim Delta 22',
        'Aim delta',
    ];

    foreach ($entries as $index => $chassis) {
        $shooter = User::factory()->create();
        seasonScore(seasonMatch('PRS', '2026-08-'.str_pad((string) ($index + 10), 2, '0', STR_PAD_LEFT)), $shooter);
        seasonRifle($shooter, 'PRS', ['chassis_description' => $chassis]);
    }

    $html = $this->get('/season/2026')->assertOk()->getContent();
    $make = seasonGroup($html, 'chassis_make', 'centrefire');
    $model = seasonGroup($html, 'chassis_model', 'centrefire');

    expect($make)->toContain('AIM')
        ->and($make)->toContain('>4<')
        ->and($make)->toContain('APW')
        ->and($make)->toContain('>3<')
        ->and($make)->toContain('Gun Warrior')
        ->and($make)->toContain('>2<')
        ->and($make)->not->toContain('AIM Engineering')
        ->and($make)->not->toContain('Gen 7 Comp')
        ->and($model)->toContain('APW B2 Spirit')
        ->and($model)->toContain('>2<')
        ->and($model)->toContain('APW Carbon X')
        ->and($model)->toContain('Gun Warrior Gen 7 Comp')
        ->and($model)->toContain('AIM Delta 22')
        ->and($model)->toMatch('/AIM Delta</')
        ->and($model)->not->toContain('B-2')
        ->and($model)->not->toContain('Engineering');
});

it('collapses rifle and scope aliases and keeps a mistyped warrior on the chassis make', function () {
    $cz = FirearmMake::create(['name' => 'CZ']);
    $cz457 = FirearmMake::create(['name' => 'CZ 457']);
    $akra = OpticMake::create(['name' => 'AKRA']);
    $akraOptics = OpticMake::create(['name' => 'Akra Optics']);

    $bare = User::factory()->create();
    $numbered = User::factory()->create();
    $scopeShort = User::factory()->create();
    $scopeFull = User::factory()->create();
    $typo = User::factory()->create();
    $gun = User::factory()->create();
    $brake = User::factory()->create();
    $brakeShort = User::factory()->create();
    $barrel = User::factory()->create();
    $competition = User::factory()->create();

    seasonScore(seasonMatch('PRS', '2026-11-01'), $bare);
    seasonScore(seasonMatch('PRS', '2026-11-02'), $numbered);
    seasonScore(seasonMatch('PRS', '2026-11-03'), $scopeShort);
    seasonScore(seasonMatch('PRS', '2026-11-04'), $scopeFull);
    seasonScore(seasonMatch('PRS', '2026-11-05'), $typo);
    seasonScore(seasonMatch('PRS', '2026-11-06'), $gun);
    seasonScore(seasonMatch('PRS', '2026-11-07'), $brake);
    seasonScore(seasonMatch('PRS', '2026-11-08'), $brakeShort);
    seasonScore(seasonMatch('PRS', '2026-11-09'), $barrel);
    seasonScore(seasonMatch('PRS', '2026-11-10'), $competition);

    seasonRifle($bare, 'PRS', ['firearm_make_id' => $cz->id]);
    seasonRifle($numbered, 'PRS', ['firearm_make_id' => $cz457->id]);
    seasonRifle($scopeShort, 'PRS', ['optic_make_id' => $akra->id]);
    seasonRifle($scopeFull, 'PRS', ['optic_make_id' => $akraOptics->id]);
    seasonRifle($typo, 'PRS', ['chassis_description' => 'Warrrior gen7 comp']);
    seasonRifle($gun, 'PRS', ['chassis_description' => 'Gunwarrior Comp7']);
    seasonRifle($competition, 'PRS', ['chassis_description' => 'Warrior Gen 7 Competition']);
    seasonRifle($brake, 'PRS', ['muzzle_brake_description' => 'WARRIOR 22LR']);
    seasonRifle($brakeShort, 'PRS', ['muzzle_brake_description' => 'APW']);
    seasonRifle($barrel, 'PRS', ['barrel_description' => 'Warrior']);

    $html = $this->get('/season/2026')->assertOk()->getContent();

    $rifles = seasonGroup($html, 'rifle_brand', 'centrefire');
    $scopes = seasonGroup($html, 'scope_brand', 'centrefire');
    $makes = seasonGroup($html, 'chassis_make', 'centrefire');
    $models = seasonGroup($html, 'chassis_model', 'centrefire');
    $brakes = seasonGroup($html, 'muzzle_brake', 'centrefire');
    $barrels = seasonGroup($html, 'barrel', 'centrefire');

    expect($rifles)->toContain('CZ')
        ->and($rifles)->toContain('>2<')
        ->and($rifles)->not->toContain('CZ 457')
        ->and($scopes)->toContain('Akra Optics')
        ->and($scopes)->toContain('>2<')
        ->and($makes)->toContain('Gun Warrior')
        ->and($makes)->toContain('>3<')
        ->and($makes)->not->toContain('Warrrior')
        ->and($makes)->not->toContain('Gunwarrior')
        ->and($makes)->not->toContain('Gen 7 Comp')
        ->and($makes)->not->toContain('Comp7')
        ->and($models)->toContain('Gun Warrior Gen 7 Comp')
        ->and($models)->toContain('>3<')
        ->and($models)->not->toContain('Comp7')
        ->and($models)->not->toContain('Competition')
        ->and($brakes)->toContain('Gun Warrior')
        ->and($brakes)->toContain('>2<')
        ->and($brakes)->not->toContain('22LR')
        ->and($barrels)->toContain('Gun Warrior');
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

it('collapses cartridge spellings into one entry each', function () {
    $variants = ['6.5cm', '6.5 Creedmoor', '6 dasher', 'Dasher', '308', '.308 win'];
    foreach ($variants as $index => $name) {
        $shooter = User::factory()->create();
        $calibre = FirearmCalibre::create(['name' => $name]);
        seasonScore(seasonMatch('PRS', sprintf('2026-03-%02d', $index + 1)), $shooter);
        seasonRifle($shooter, 'PRS', ['firearm_calibre_id' => $calibre->id]);
    }

    $cartridge = seasonGroup($this->get('/season/2026')->assertOk()->getContent(), 'cartridge', 'centrefire');

    expect($cartridge)->toContain('6.5 Creedmoor')
        ->and($cartridge)->toContain('6mm Dasher')
        ->and($cartridge)->toContain('.308 Winchester')
        ->and($cartridge)->toContain('>2<')
        ->and($cartridge)->not->toContain('6.5cm')
        ->and($cartridge)->not->toContain('6 dasher');
});

it('hides a one-cartridge rimfire panel', function () {
    $shooter = User::factory()->create();
    $calibre = FirearmCalibre::create(['name' => '22lr']);
    seasonScore(seasonMatch('PR22', '2026-04-01'), $shooter);
    seasonRifle($shooter, 'PR22', ['firearm_calibre_id' => $calibre->id]);

    $this->get('/season/2026?series=rimfire')->assertOk()->assertDontSee('data-line="cartridge"', false);
});

it('limits gear to the selected field scope', function () {
    $leader = User::factory()->create();
    $field = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-05-01'), $leader);
    seasonScore(seasonMatch('PRS', '2026-05-02'), $field);
    seasonRifle($leader, 'PRS', ['firearm_make_id' => FirearmMake::create(['name' => 'Podium Brand'])->id]);
    seasonRifle($field, 'PRS', ['firearm_make_id' => FirearmMake::create(['name' => 'Field Brand'])->id]);
    seasonStanding($leader, 'PRS', 1);
    seasonStanding($field, 'PRS', 30);

    $podium = $this->get('/season/2026?scope=podium')->assertOk()->getContent();
    $all = $this->get('/season/2026')->assertOk()->getContent();

    expect($podium)->toContain('Podium Brand')
        ->and($podium)->not->toContain('Field Brand')
        ->and($all)->toContain('Field Brand');
});

it('names the shooters who listed a brand', function () {
    $shooter = User::factory()->create(['name' => 'Listed Shooter']);
    seasonScore(seasonMatch('PRS', '2026-06-11'), $shooter);
    seasonRifle($shooter, 'PRS', ['firearm_make_id' => FirearmMake::create(['name' => 'Listed Brand'])->id]);

    $this->get(route('season.equipment.gear', [
        'year' => 2026,
        'category' => 'rifle_brand',
        'brand' => 'Listed Brand',
    ]))->assertOk()->assertSee('Listed Shooter');
});

it('hides rounds fired when stage round counts are not stored', function () {
    $shooter = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-07-01'), $shooter);

    $this->get('/season/2026')->assertOk()
        ->assertSee('Shooters scored')
        ->assertDontSee('Rounds fired')
        ->assertDontSee('Stages shot');
});

it('counts stored stage maximums as rounds fired', function () {
    $match = seasonMatch('PRS', '2026-07-02');
    $first = User::factory()->create();
    $second = User::factory()->create();
    seasonScore($match, $first);
    seasonScore($match, $second);
    Score::query()->where('match_id', $match->id)->each(function (Score $score): void {
        $score->update(['raw_meta' => ['impact' => ['stages' => [
            ['id' => 1, 'name' => 'Stage 1', 'max_shots' => 10],
            ['id' => 2, 'name' => 'Stage 2', 'max_shots' => 12],
        ]]]]);
    });

    $html = $this->get('/season/2026')->assertOk()->getContent();

    expect($html)->toContain('data-stat="stages">2<')
        ->and($html)->toContain('data-stat="rounds">44<');
});

it('returns 404 for a year with no scores', function () {
    $shooter = User::factory()->create();
    seasonScore(seasonMatch('PRS', '2026-01-01'), $shooter);

    $this->get('/season/2025')->assertNotFound();
});

it('shows an empty page when no season has a score', function () {
    $this->get('/season')->assertOk()->assertSee('No scored season is on the books yet.');
});

it('keeps the season preview off the public site outside local development', function () {
    $this->get('/season-preview')->assertNotFound();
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
