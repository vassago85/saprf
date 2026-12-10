<?php

/**
 * Locks in the shape of the Impact-Scoring CSV export
 * (GET /matches/{match}/export-impact-scoring).
 *
 * Impact Scoring's importer creates one squad per unique value in the
 * Squad column — so if the exporter numbers shooters 1, 2, 3, … the MD
 * ends up with a squad-of-one for every shooter on import. The Squad
 * column must therefore be blank on every row (shooters land in the
 * unassigned pool and the MD squads them up inside Impact Scoring).
 *
 * Authorization for this route is covered by MatchDirectorAccessTest;
 * this file cares only about the CSV body.
 */

use App\Models\Division;
use App\Models\MatchEvent;
use App\Models\MatchRegistration;
use App\Models\Membership;
use App\Models\Province;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DivisionCategorySeeder;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    seedRoles();
    $this->seed(DivisionCategorySeeder::class);

    $province = Province::firstOrCreate(['name' => 'Gauteng'], ['abbreviation' => 'GP']);

    $this->md = User::factory()->create(['email_verified_at' => now()]);
    $this->md->assignRole('match_director');

    $this->match = MatchEvent::create([
        'name' => 'Rimfire PR22 MP 2-Day National',
        'match_type' => 'PR22',
        'series_level' => 'national',
        'series' => 'PR22',
        'season' => '2026',
        'province_id' => $province->id,
        'match_date' => Carbon::today()->addMonth(),
        'status' => 'open',
        'published' => true,
        'active_member_fee' => 550,
        'non_member_fee' => 750,
        'lapsed_member_fee' => 700,
        'created_by' => $this->md->id,
    ]);
});

function seedImpactRegistration(MatchEvent $match, string $name, string $saprf, int $secondsOffset, ?string $divisionSlug = null): void
{
    $user = User::factory()->create([
        'name' => $name,
        'email' => str($name)->slug('.').'@example.test',
        'phone' => '0821234567',
        'email_verified_at' => now(),
    ]);

    Membership::create([
        'user_id' => $user->id,
        'saprf_number' => $saprf,
        'membership_type' => 'paid',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => Carbon::today()->subMonths(6),
        'expiry_date' => Carbon::today()->addMonths(6),
    ]);

    MatchRegistration::create([
        'match_id' => $match->id,
        'user_id' => $user->id,
        'division_id' => $divisionSlug ? Division::where('slug', $divisionSlug)->value('id') : null,
        'shooter_name' => $user->name,
        'email' => $user->email,
        'phone' => $user->phone,
        'membership_fee_category' => 'active_member',
        'fee_amount' => 550,
        'payment_status' => 'paid',
        'registration_status' => 'confirmed',
        'registered_at' => now()->addSeconds($secondsOffset),
    ]);
}

/**
 * @return Collection<string, array<string, string>>
 */
function impactExportByName(string $csv): Collection
{
    return collect(impactExportRows($csv))->keyBy(
        fn (array $row) => trim($row['First Name'].' '.$row['Last Name'])
    );
}

/**
 * @return list<array<string, string>>
 */
function impactExportRows(string $csv): array
{
    $lines = array_values(array_filter(preg_split("/\r?\n/", trim($csv)) ?: []));
    $header = str_getcsv(array_shift($lines));
    $rows = [];
    foreach ($lines as $line) {
        $rows[] = array_combine($header, str_getcsv($line));
    }

    return $rows;
}

function impactMembership(User $user, string $saprf): void
{
    Membership::create([
        'user_id' => $user->id,
        'saprf_number' => $saprf,
        'membership_type' => 'paid',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => Carbon::today()->subMonths(6),
        'expiry_date' => Carbon::today()->addMonths(6),
    ]);
}

it('emits an empty Squad column on every row so Impact Scoring does not create one squad per shooter', function () {
    seedImpactRegistration($this->match, 'Stelios Christofi', '972', 1);
    seedImpactRegistration($this->match, 'Justin Coverly', '1745', 2);
    seedImpactRegistration($this->match, 'Russell Ferreira', '474', 3);

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    $csv = $response->streamedContent();
    $rows = array_values(array_filter(preg_split("/\r?\n/", trim($csv))));

    // Header + three shooters.
    expect($rows)->toHaveCount(4);
    expect($rows[0])->toBe('Email,"First Name","Last Name",Phone,Squad,Division,Categories');
    expect($csv)->not->toContain('Member Number')
        ->not->toContain('972')
        ->not->toContain('1745')
        ->not->toContain('474');

    // Squad is the fifth field. A per-shooter counter here would read
    // "1", "2", or "3" and Impact would create one squad per shooter.
    foreach (array_slice($rows, 1) as $row) {
        $cols = str_getcsv($row);
        expect($cols)->toHaveCount(7);
        expect($cols[4])->toBe('');
    }
});

it('puts equipment classes in Division and demographic classes in Categories', function () {
    // Impact's shooter CSV treats Open/Factory/Limited/Production as
    // divisions, and Lady/Junior/Senior as categories. SAPRF stores both
    // in one division field. The old export wrote "Ladies" into Division,
    // which does not match a division on a SAPRF Impact match.
    seedImpactRegistration($this->match, 'Open Shooter', '900', 1, 'open');
    seedImpactRegistration($this->match, 'Ladies Shooter', '901', 2, 'ladies');
    seedImpactRegistration($this->match, 'Senior Shooter', '902', 3, 'senior');
    seedImpactRegistration($this->match, 'Undecided Shooter', '903', 4);

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    $rows = array_values(array_filter(preg_split("/\r?\n/", trim($response->streamedContent()))));
    $byName = [];
    foreach (array_slice($rows, 1) as $row) {
        $cols = str_getcsv($row);
        $byName[trim($cols[1].' '.$cols[2])] = ['division' => $cols[5], 'categories' => $cols[6]];
    }

    expect($byName['Open Shooter'])->toBe(['division' => 'Open', 'categories' => '']);
    expect($byName['Ladies Shooter'])->toBe(['division' => '', 'categories' => 'Lady']);
    expect($byName['Senior Shooter'])->toBe(['division' => '', 'categories' => 'Senior']);
    expect($byName['Undecided Shooter'])->toBe(['division' => '', 'categories' => '']);

    expect(collect($byName)->pluck('division')->all())->not->toContain('PR22');
});

it('keeps both registrations when they share an email on the entry', function () {
    seedImpactRegistration($this->match, 'First Shooter', '910', 1, 'open');
    seedImpactRegistration($this->match, 'Duplicate Shooter', '911', 2, 'factory');

    MatchRegistration::where('shooter_name', 'Duplicate Shooter')
        ->update(['email' => 'first.shooter@example.test']);

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    $csv = $response->streamedContent();
    $byName = impactExportByName($csv);

    expect($byName)->toHaveCount(2);
    expect($byName['First Shooter']['Email'])->toBe('first.shooter@example.test');
    expect($byName['First Shooter']['First Name'])->toBe('First');
    expect($byName['First Shooter']['Last Name'])->toBe('Shooter');
    // The entry copied the other shooter's address, but this account has its own.
    expect($byName['Duplicate Shooter']['Email'])->toBe('duplicate.shooter@example.test');
    expect($byName['Duplicate Shooter']['Division'])->toBe('Factory');
    expect($csv)->not->toContain('910')
        ->not->toContain('911');
});

it('excludes cancelled registrations from the export', function () {
    seedImpactRegistration($this->match, 'Active Shooter', '100', 1);
    seedImpactRegistration($this->match, 'Cancelled Shooter', '200', 2);

    MatchRegistration::where('shooter_name', 'Cancelled Shooter')
        ->update(['registration_status' => 'cancelled']);

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    $csv = $response->streamedContent();
    expect($csv)->toContain('active.shooter@example.test')
        ->toContain('Active,Shooter')
        ->not->toContain('cancelled.shooter@example.test')
        ->not->toContain('Cancelled');
});

it('includes an unpaid registration and leaves out one with no email address', function () {
    seedImpactRegistration($this->match, 'Paid Shooter', '300', 1);
    seedImpactRegistration($this->match, 'Unpaid Shooter', '301', 2);
    MatchRegistration::where('shooter_name', 'Unpaid Shooter')
        ->update(['payment_status' => 'pending', 'registration_status' => 'pending']);

    $noEmail = User::factory()->create([
        'name' => 'No Email Shooter',
        'email' => 'no.email.shooter@example.test',
        'email_verified_at' => now(),
    ]);
    $missing = MatchRegistration::create([
        'match_id' => $this->match->id,
        'user_id' => $noEmail->id,
        'shooter_name' => 'No Email Shooter',
        'email' => '',
        'phone' => '0820000000',
        'membership_fee_category' => 'active_member',
        'fee_amount' => 550,
        'payment_status' => 'paid',
        'registration_status' => 'confirmed',
        'registered_at' => now()->addSeconds(3),
    ]);
    $noEmail->update(['email' => '']);

    $logged = [];
    Log::listen(function (MessageLogged $log) use (&$logged) {
        $logged[] = $log;
    });

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    $byName = impactExportByName($response->streamedContent());

    expect($byName->keys()->all())->toBe(['Paid Shooter', 'Unpaid Shooter']);

    $warning = collect($logged)->first(fn (MessageLogged $log) => $log->level === 'warning'
        && $log->message === 'Impact scoring export omitted registrations');

    expect($warning)->not->toBeNull()
        ->and($warning->context['match_id'])->toBe($this->match->id)
        ->and($warning->context['missing_registration_ids'])->toBe([$missing->id]);

    $this->actingAs($this->md)
        ->get(route('matches.entries', $this->match))
        ->assertOk()
        ->assertSee('No Email Shooter')
        ->assertSee('left out of the Impact export');
});

it('exports a managed member on their own row when they share the parent email', function () {
    $parent = User::factory()->create([
        'name' => 'Stephan van der Merwe',
        'email' => 'stepvandermerwe@gmail.com',
        'phone' => '0821111111',
        'email_verified_at' => now(),
    ]);
    impactMembership($parent, '1001');

    $junior = User::factory()->create([
        'name' => 'Pierre van der Merwe',
        'email' => 'managed-pierre-ab12cd@managed.saprf.co.za',
        'phone' => null,
        'parent_id' => $parent->id,
        'is_managed_account' => true,
        'managed_relationship' => 'junior',
        'email_verified_at' => now(),
    ]);
    impactMembership($junior, '1842');

    MatchRegistration::create([
        'match_id' => $this->match->id,
        'user_id' => $junior->id,
        'division_id' => Division::where('slug', 'junior')->value('id'),
        'shooter_name' => $junior->name,
        'email' => $parent->email,
        'phone' => null,
        'membership_fee_category' => 'active_member',
        'fee_amount' => 550,
        'payment_status' => 'paid',
        'registration_status' => 'confirmed',
        'registered_at' => now(),
    ]);
    MatchRegistration::create([
        'match_id' => $this->match->id,
        'user_id' => $parent->id,
        'division_id' => Division::where('slug', 'open')->value('id'),
        'shooter_name' => $parent->name,
        'email' => $parent->email,
        'phone' => $parent->phone,
        'membership_fee_category' => 'active_member',
        'fee_amount' => 550,
        'payment_status' => 'paid',
        'registration_status' => 'confirmed',
        'registered_at' => now()->addSecond(),
    ]);

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    $csv = $response->streamedContent();
    $byName = impactExportByName($csv);

    expect($byName)->toHaveCount(2);
    expect($byName['Stephan van der Merwe'])->toMatchArray([
        'Email' => 'stepvandermerwe@gmail.com',
        'First Name' => 'Stephan',
        'Last Name' => 'van der Merwe',
        'Phone' => '0821111111',
        'Division' => 'Open',
        'Categories' => '',
    ]);
    expect($byName['Pierre van der Merwe'])->toMatchArray([
        'Email' => '',
        'First Name' => 'Pierre',
        'Last Name' => 'van der Merwe',
        'Phone' => '0821111111',
        'Squad' => '',
        'Division' => '',
        'Categories' => 'Junior',
    ]);
    expect($csv)->not->toContain('1001')
        ->not->toContain('1842');
});

it('uses a managed member own email and phone when they have them', function () {
    $parent = User::factory()->create([
        'name' => 'Parent Shooter',
        'email' => 'parent.shooter@example.test',
        'phone' => '0821111111',
        'email_verified_at' => now(),
    ]);
    $junior = User::factory()->create([
        'name' => 'Own Contact Junior',
        'email' => 'own.contact.junior@example.test',
        'phone' => '0830000000',
        'parent_id' => $parent->id,
        'is_managed_account' => true,
        'managed_relationship' => 'junior',
        'email_verified_at' => now(),
    ]);
    impactMembership($junior, '1843');

    MatchRegistration::create([
        'match_id' => $this->match->id,
        'user_id' => $junior->id,
        'division_id' => Division::where('slug', 'junior')->value('id'),
        'shooter_name' => 'Stale Registration Name',
        'email' => $parent->email,
        'phone' => $parent->phone,
        'membership_fee_category' => 'active_member',
        'fee_amount' => 550,
        'payment_status' => 'paid',
        'registration_status' => 'confirmed',
        'registered_at' => now(),
    ]);

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    $csv = $response->streamedContent();
    $row = impactExportRows($csv)[0];

    expect($row)->toMatchArray([
        'Email' => 'own.contact.junior@example.test',
        'First Name' => 'Own',
        'Last Name' => 'Contact Junior',
        'Phone' => '0830000000',
        'Categories' => 'Junior',
    ]);
    expect($csv)->not->toContain('1843');
});

it('writes an impact email into the file and leaves the saprf login alone', function () {
    seedImpactRegistration($this->match, 'Open Shooter', '100', 1, 'open');
    $registration = MatchRegistration::where('shooter_name', 'Open Shooter')->first();
    $registration->update(['impact_email' => 'impact.login@example.test']);

    $response = $this->actingAs($this->md)
        ->get(route('matches.export-impact-scoring', $this->match))
        ->assertOk();

    expect(impactExportByName($response->streamedContent())['Open Shooter']['Email'])
        ->toBe('impact.login@example.test')
        ->and($registration->user->fresh()->email)->toBe('open.shooter@example.test');
});

it('saves a different impact email from the squad form', function () {
    seedImpactRegistration($this->match, 'Open Shooter', '100', 1, 'open');
    $registration = MatchRegistration::where('shooter_name', 'Open Shooter')->first();

    $this->actingAs($this->md)
        ->post(route('matches.squad-recommendation.export', $this->match), [
            'squads' => 1,
            'placement' => [$registration->id => 1],
            'impact_email' => [$registration->id => 'range.day@example.test'],
        ])
        ->assertOk();

    $registration->refresh();
    expect($registration->impact_email)->toBe('range.day@example.test')
        ->and($registration->user->fresh()->email)->toBe('open.shooter@example.test');

    $this->actingAs($this->md)
        ->put(route('registrations.update-impact-email', $registration), [
            'impact_email' => 'open.shooter@example.test',
        ])
        ->assertRedirect();

    expect($registration->fresh()->impact_email)->toBeNull();
});

it('rejects an invalid impact email on the squad form', function () {
    seedImpactRegistration($this->match, 'Open Shooter', '100', 1, 'open');
    $registration = MatchRegistration::where('shooter_name', 'Open Shooter')->first();

    $this->actingAs($this->md)
        ->post(route('matches.squad-recommendation.move', $this->match), [
            'squads' => 1,
            'placement' => [$registration->id => 1],
            'impact_email' => [$registration->id => 'not-an-email'],
        ])
        ->assertRedirect(route('matches.squad-recommendation', [$this->match, 'squads' => 1]))
        ->assertSessionHas('error');

    expect($registration->fresh()->impact_email)->toBeNull();
});
