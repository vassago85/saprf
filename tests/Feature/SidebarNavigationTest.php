<?php

use App\Http\Middleware\EnsureProfileComplete;
use App\Models\ContactMessage;
use App\Models\FirearmMake;
use App\Models\MatchEvent;
use App\Models\MatchRegistration;
use App\Models\Membership;
use App\Models\Province;
use App\Models\User;
use App\Navigation\SidebarMenu;
use App\Support\SidebarNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    seedRoles();
    Cache::flush();
    // Giving sidebar test users an active membership (required for the Kit
    // group to appear) also activates the EnsureProfileComplete redirect;
    // that gate has its own tests.
    $this->withoutMiddleware(EnsureProfileComplete::class);
});

function staffUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);
    $user->assignRole('member');

    // Sidebar items in the Kit group (rifles, ammo, barrels, load tools) are
    // only shown to active SAPRF members. The staff users in this suite are
    // expected to see the full shooter nav, so give each one a paid
    // membership. Non-active cases are covered by a dedicated test below.
    Membership::create([
        'user_id' => $user->id,
        'saprf_number' => 'T-SIDEBAR-'.$user->id,
        'membership_type' => 'paid',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    return $user->fresh(['membership']);
}

it('lists the expected shooter items for a member', function () {
    $member = staffUser('member');

    expect(sidebarLabels($member, 'shooter'))->toBe([
        'Dashboard',
        'Events',
        'Standings',
        'My registrations',
        'My membership',
        'My family',
        'My invoices',
        'My rifles',
        'My ammo',
        'My barrels',
        'Load tools',
        'Rules & documents',
        'Decisions',
        'Inbox',
        'IPRF',
    ]);
});

it('tags admin sections with their Operations or Governance super-group', function () {
    $owner = staffUser('owner');

    $sections = sidebarSections($owner, 'admin');

    $byKey = collect($sections)->keyBy('key');

    expect($byKey['main']['super_group'])->toBeNull()
        ->and($byKey['competition_admin']['super_group'])->toBe('Operations')
        ->and($byKey['members']['super_group'])->toBe('Operations')
        ->and($byKey['selection']['super_group'])->toBe('Operations')
        ->and($byKey['comms']['super_group'])->toBe('Operations')
        ->and($byKey['finance']['super_group'])->toBe('Governance')
        ->and($byKey['reports']['super_group'])->toBe('Governance')
        ->and($byKey['settings']['super_group'])->toBe('Governance');
});

it('hides admin functions from a member even if admin mode is requested', function () {
    $member = staffUser('member');

    $labels = sidebarLabels($member, 'admin');

    // Shared no-role items (Dashboard, Events, Standings, Messages, Rules &
    // documents, IPRF) show in either mode — real members never land in admin
    // mode because the toggle is hidden for them. The role-gated admin items
    // must stay out.
    expect($labels)->not->toContain('Matches')
        ->and($labels)->not->toContain('Memberships')
        ->and($labels)->not->toContain('Users')
        ->and($labels)->not->toContain('Audit logs')
        ->and($labels)->toContain('Dashboard');
});

it('shows admin groups for an owner with every route accounted for', function () {
    $owner = staffUser('owner');

    $sections = sidebarSections($owner, 'admin');
    $keys = array_column($sections, 'key');

    expect($keys)->toContain('main', 'competition_admin', 'members', 'selection', 'comms', 'finance', 'reports', 'settings');
});

it('hides the Finance group from a user without a finance role', function () {
    $director = staffUser('match_director');

    $sections = sidebarSections($director, 'admin');
    $keys = array_column($sections, 'key');

    expect($keys)->not->toContain('finance')
        ->and($keys)->toContain('competition_admin');
});

it('hides the EXCO group from a user without EXCO or chair role', function () {
    $admin = staffUser('admin');

    $sections = sidebarSections($admin, 'admin');
    $keys = array_column($sections, 'key');

    expect($keys)->not->toContain('exco');
});

it('places every current admin route in exactly one nav item', function () {
    // Every item.route in the admin catalog must land in exactly one section.
    // Guards against a route being accidentally shown twice or dropped
    // altogether during future menu re-shuffles. documents.index legitimately
    // appears twice (Comms for admin, ExCo for sensitive docs) via distinct
    // item ids — count those as acceptable duplicates by filtering on id.
    $counts = [];
    foreach (SidebarMenu::catalog() as $section) {
        if (! in_array(SidebarMenu::CONTEXT_ADMIN, $section['contexts'], true)) {
            continue;
        }
        foreach ($section['items'] as $item) {
            if (! in_array(SidebarMenu::CONTEXT_ADMIN, $item['contexts'], true)) {
                continue;
            }
            // documents is intentionally offered under both Comms and ExCo
            // because members need it under Comms and ExCo keeps a quick link
            // to the same hub. Skip it from the duplicate check.
            if ($item['route'] === 'documents.index') {
                continue;
            }
            $counts[$item['route']] = ($counts[$item['route']] ?? 0) + 1;
        }
    }

    $duplicates = array_filter($counts, fn (int $n) => $n > 1);

    expect($duplicates)->toBe([])
        ->and($counts)->toHaveKeys([
            'dashboard', 'matches.index', 'registrations.index', 'score-imports.index',
            'scores.index', 'venues.index', 'memberships.index', 'approvals.index',
            'clubs.index', 'provincial-committees.index', 'provincial-members.index',
            'events.index', 'standings.public', 'selection.cycles.index',
            'appearances.index', 'team-years.index', 'iprf.index',
            'communications.index', 'announcements.index', 'contact-messages.index',
            'saved-lists.index', 'media.albums.index',
            'financials.dashboard', 'financials.income', 'financials.expenses',
            'financials.payouts', 'financials.credit-refunds.index',
            'financials.transactions', 'sponsors.index',
            // Reports collapsed to the hub — participation/selection/
            // sponsorship/sascoc/md-cost-surveys all reachable from it.
            'reports.index',
            'exco.meetings.index', 'exco.actions.index', 'exco.disciplinary.index',
            'exco.members.index',
            // Setup items that moved out of Competition/Finance into
            // Settings; they are still catalog entries, just relocated.
            'fees.index', 'divisions.index', 'qualification-rules.index',
            'sponsor-tiers.index', 'site-settings.index',
            'user-management.index', 'audit-logs.index', 'email-logs.index',
            'developer.mail.index', 'developer.backups.index',
        ]);
});

function requestForRoute(string $routeName): Request
{
    $route = app('router')->getRoutes()->getByName($routeName);
    expect($route)->not->toBeNull("Route {$routeName} is missing");
    $request = Request::create('/'.ltrim($route->uri(), '/'));
    $request->setRouteResolver(fn () => $route);

    return $request;
}

it('expands the Settings group when a settings route is active', function () {
    $owner = staffUser('owner');

    $sections = SidebarMenu::sectionsFor($owner, 'admin', requestForRoute('audit-logs.index'));

    $settings = collect($sections)->firstWhere('key', 'settings');

    expect($settings)->not->toBeNull()
        ->and($settings['has_current'])->toBeTrue()
        ->and($settings['expanded'])->toBeTrue();
});

it('keeps every expandable group collapsed except the one that owns the active route', function () {
    // ExCo is gated to developer/exco/chair — developer sees everything so
    // we can assert the collapsed-by-default behaviour across the tree.
    $dev = staffUser('developer');

    $sections = SidebarMenu::sectionsFor($dev, 'admin', requestForRoute('matches.index'));

    $exco = collect($sections)->firstWhere('key', 'exco');
    $finance = collect($sections)->firstWhere('key', 'finance');
    $reports = collect($sections)->firstWhere('key', 'reports');
    $settings = collect($sections)->firstWhere('key', 'settings');
    $members = collect($sections)->firstWhere('key', 'members');
    $competition = collect($sections)->firstWhere('key', 'competition_admin');

    expect($exco)->not->toBeNull()
        ->and($finance)->not->toBeNull()
        ->and($reports)->not->toBeNull()
        ->and($settings)->not->toBeNull()
        ->and($members)->not->toBeNull()
        ->and($exco['expanded'])->toBeFalse()
        ->and($finance['expanded'])->toBeFalse()
        ->and($reports['expanded'])->toBeFalse()
        ->and($settings['expanded'])->toBeFalse()
        ->and($members['expanded'])->toBeFalse()
        ->and($competition['expanded'])->toBeTrue();
});

it('starts shooter groups collapsed unless they own the active route', function () {
    $member = staffUser('member');

    $onDashboard = SidebarMenu::sectionsFor($member, 'shooter', requestForRoute('dashboard'));
    $onEvents = SidebarMenu::sectionsFor($member, 'shooter', requestForRoute('events.index'));

    $competitionOnDash = collect($onDashboard)->firstWhere('key', 'competition');
    $meOnDash = collect($onDashboard)->firstWhere('key', 'me');
    $kitOnDash = collect($onDashboard)->firstWhere('key', 'kit');
    $federationOnDash = collect($onDashboard)->firstWhere('key', 'federation');

    expect($competitionOnDash['expandable'])->toBeTrue()
        ->and($competitionOnDash['expanded'])->toBeFalse()
        ->and($meOnDash['expanded'])->toBeFalse()
        ->and($kitOnDash['expanded'])->toBeFalse()
        ->and($federationOnDash['expanded'])->toBeFalse();

    $competitionOnEvents = collect($onEvents)->firstWhere('key', 'competition');

    expect($competitionOnEvents['expanded'])->toBeTrue()
        ->and(collect($onEvents)->firstWhere('key', 'me')['expanded'])->toBeFalse();
});

it('hides Kit items from a member without an active membership', function () {
    // Non-active member (no Membership row at all): the Kit group should
    // disappear entirely because every item in it is gated.
    $member = User::factory()->create();
    $member->assignRole('member');

    $labels = sidebarLabels($member, 'shooter');

    expect($labels)->not->toContain('My rifles')
        ->and($labels)->not->toContain('My ammo')
        ->and($labels)->not->toContain('My barrels')
        ->and($labels)->not->toContain('Load tools')
        ->and($labels)->toContain('Events')
        ->and($labels)->toContain('My registrations');
});

it('shows Kit and Load tools in shooter mode without any admin groups', function () {
    $owner = staffUser('owner');

    $this->actingAs($owner)
        ->post(route('dashboard.view-mode'), ['mode' => 'shooter']);

    $sections = SidebarMenu::sectionsFor($owner->fresh(), 'shooter');
    $keys = array_column($sections, 'key');

    expect($keys)->toBe(['main', 'competition', 'me', 'kit', 'federation']);

    $kit = collect($sections)->firstWhere('key', 'kit');
    $labels = array_column($kit['items'], 'label');
    expect($labels)->toContain('Load tools')
        ->and($labels)->toContain('My rifles');
});

it('exposes a flat search catalog for the ⌘K dialog', function () {
    $owner = staffUser('owner');

    $results = SidebarMenu::searchItemsFor($owner, 'admin');
    $labels = array_column($results, 'label');

    expect($labels)->toContain('Matches')
        ->and($labels)->toContain('Audit logs')
        ->and(count($results))->toBeGreaterThan(30);
});

it('does not offer the view-as switch to a pure member', function () {
    $member = staffUser('member');

    $this->actingAs($member)
        ->get(route('profile'))
        ->assertOk()
        ->assertDontSee('View as admin', escape: false)
        ->assertSee('My rifles')
        ->assertSee('Rules & documents')
        ->assertDontSee('Manage matches');
});

it('renders admin navigation for an admin in admin mode', function () {
    $admin = staffUser('admin');

    $this->actingAs($admin)
        ->get(route('profile'))
        ->assertOk()
        ->assertSee('View as admin', escape: false)
        ->assertSee('Matches')
        ->assertSee('Inbox')
        ->assertDontSee('My rifles')
        ->assertDontSee('Load tools');
});

it('renders shooter navigation after an admin flips the toggle', function () {
    $admin = staffUser('admin');

    $this->actingAs($admin)
        ->post(route('dashboard.view-mode'), ['mode' => 'shooter']);

    $this->get(route('profile'))
        ->assertOk()
        ->assertSee('My rifles')
        ->assertSee('Load tools')
        ->assertSee('Rules & documents');
});

it('persists view mode across a page refresh', function () {
    $admin = staffUser('admin');

    $this->actingAs($admin)
        ->post(route('dashboard.view-mode'), ['mode' => 'shooter']);

    expect(session('view_mode'))->toBe('shooter');

    $this->get(route('communications.index'))->assertOk();

    expect(session('view_mode'))->toBe('shooter')
        ->and($admin->fresh()->effectiveViewMode())->toBe('shooter');
});

it('switches a staff user to admin context when they open an admin route', function () {
    $admin = staffUser('admin');

    $this->actingAs($admin)
        ->post(route('dashboard.view-mode'), ['mode' => 'shooter']);

    expect(session('view_mode'))->toBe('shooter');

    $this->get(route('matches.index'))
        ->assertOk();

    expect(session('view_mode'))->toBe('admin');
});

it('switches a staff user to shooter context when they open a personal route', function () {
    $admin = staffUser('admin');

    $this->actingAs($admin)
        ->get(route('rifle-configurations.index'))
        ->assertOk()
        ->assertSee('My rifles');

    expect(session('view_mode'))->toBe('shooter');
});

it('does not switch context on shared routes', function () {
    $admin = staffUser('admin');

    $this->actingAs($admin)
        ->post(route('dashboard.view-mode'), ['mode' => 'shooter']);

    $this->get(route('communications.index'))->assertOk();

    expect(session('view_mode'))->toBe('shooter');
});

it('does not expose admin routes to a member', function () {
    $member = staffUser('member');

    $this->actingAs($member)
        ->get(route('matches.index'))
        ->assertForbidden();
});

it('lets a provincial admin switch view mode so they can reach reports', function () {
    $provincial = staffUser('provincial_admin');

    expect($provincial->canSwitchViewMode())->toBeTrue()
        ->and($provincial->effectiveViewMode())->toBe('admin')
        ->and(sidebarLabels($provincial, 'admin'))->toContain('Provincial members')
        ->and(sidebarLabels($provincial, 'admin'))->not->toContain('Matches')
        ->and(sidebarLabels($provincial, 'admin'))->not->toContain('My rifles');
});

it('keeps match-director admin items limited to match management', function () {
    $director = staffUser('match_director');

    $labels = sidebarLabels($director, 'admin');

    // Match directors run the match workspace from inside each match; they
    // do not need the cross-match staff lists (Registrations, Score imports,
    // Scores, Venues, Standings, Events) that admins/exco use for the whole
    // federation. Keep the item we DO expect (`Matches`, `My payouts`) and
    // explicitly assert the removed ones stay off their sidebar.
    expect($labels)->toContain('Matches')
        ->and($labels)->toContain('My payouts')
        ->and($labels)->not->toContain('Score imports')
        ->and($labels)->not->toContain('Registrations')
        ->and($labels)->not->toContain('Scores')
        ->and($labels)->not->toContain('Venues')
        ->and($labels)->not->toContain('Standings')
        ->and($labels)->not->toContain('Events')
        ->and($labels)->not->toContain('Memberships')
        ->and($labels)->not->toContain('Users')
        ->and($labels)->not->toContain('My rifles');
});

it('labels the shared messages page as "Inbox" in both views', function () {
    // Admin view and shooter view route to the same page (communications.index);
    // using two different labels for it ("Messages" vs "Inbox") made the ⌘K
    // picker and the breadcrumbs inconsistent. One label everywhere.
    $admin = staffUser('admin');

    expect(sidebarLabels($admin, 'admin'))->toContain('Inbox')
        ->and(sidebarLabels($admin, 'shooter'))->toContain('Inbox')
        ->and(sidebarLabels($admin, 'admin'))->not->toContain('Messages');
});

it('hides My payouts from finance roles who already see every payout', function () {
    // Admin, Exco and Owner see every MD payout via Finance → Payouts, so
    // leaving "My payouts" in their menu was a second door to the same job.
    foreach (['admin', 'exco', 'owner'] as $role) {
        $user = staffUser($role);
        $labels = sidebarLabels($user, 'admin');
        expect($labels)->not->toContain('My payouts');
    }
});

it('keeps My payouts for the match director who owns them', function () {
    $md = staffUser('match_director');

    expect(sidebarLabels($md, 'admin'))->toContain('My payouts');
});

it('labels the ExCo roster as Committee so it does not collide with federation Members', function () {
    $exco = staffUser('exco');

    $labels = sidebarLabels($exco, 'admin');

    // The admin menu already has a Members group for federation memberships;
    // the ExCo roster under the ExCo group is now labelled "Committee" so two
    // menu items do not share the same word.
    expect($labels)->toContain('Committee')
        ->and($labels)->toContain('Memberships');
});

it('no longer surfaces the AI prompts reference as its own menu item', function () {
    // The prompts page is still routed and still linked from the ExCo meetings
    // index + import form; it was removed from the top-level menu because a
    // reference page should not take a slot next to real workspaces.
    $exco = staffUser('exco');

    expect(sidebarLabels($exco, 'admin'))->not->toContain('AI prompts');
});

it('exposes developer-only Mail settings and Backups under Settings', function () {
    $developer = staffUser('developer');
    $owner = staffUser('owner');

    expect(sidebarLabels($developer, 'admin'))->toContain('Mail settings')
        ->and(sidebarLabels($developer, 'admin'))->toContain('Backups')
        ->and(sidebarLabels($owner, 'admin'))->not->toContain('Backups');
});

it('surfaces the SASCOC report on the Reports hub for every role the route allows', function () {
    // SASCOC no longer has its own menu item — Reports collapsed to the hub.
    // The hub must therefore show the SASCOC card to every role the route
    // allows (developer|exco|owner), or those roles lose their entry point.
    foreach (['developer', 'exco', 'owner'] as $role) {
        $user = staffUser($role);
        $this->actingAs($user)
            ->get(route('reports.index'))
            ->assertOk()
            ->assertSee('SASCOC Report');
    }
});

it('forbids a match director from the venues admin page', function () {
    // MDs enter venue details inline on the match creation form via the
    // venue selector; the standalone Venues admin page is address-book
    // maintenance for Admin, Owner, Exco and Developer only.
    $md = staffUser('match_director');

    $this->actingAs($md)
        ->get(route('venues.index'))
        ->assertForbidden();

    $this->actingAs($md)
        ->get(route('venues.create'))
        ->assertForbidden();
});

it('shows Rules & documents in the admin top row for every admin role', function () {
    // Previously only ExCo/Chair/Developer saw Rules & documents inside the
    // ExCo group; Admin, Owner and Provincial had to flip to shooter view
    // to read a policy. The hub now sits in the shared admin top-row next
    // to Dashboard so every admin role reaches it in one click.
    foreach (['developer', 'exco', 'chair', 'owner', 'admin', 'provincial_admin', 'iprf_selector', 'match_director'] as $role) {
        $user = staffUser($role);
        $labels = sidebarLabels($user, 'admin');
        expect($labels)->toContain('Rules & documents');
    }
});

it('does not duplicate Rules & documents for a shooter after the admin move', function () {
    // The admin version is CONTEXT_ADMIN-only; the shooter still sees the
    // item exactly once, inside the Federation group.
    $member = staffUser('member');

    $labels = sidebarLabels($member, 'shooter');
    $occurrences = array_filter($labels, fn (string $l) => $l === 'Rules & documents');

    expect(count($occurrences))->toBe(1);
});

it('collapses Finance from nine items to the operational seven', function () {
    $owner = staffUser('owner');

    $sections = SidebarMenu::sectionsFor($owner, 'admin');
    $finance = collect($sections)->firstWhere('key', 'finance');
    $labels = array_column($finance['items'], 'label');

    // Fees and Sponsor tiers are setup — once-a-year knobs — and now live
    // under Settings. Finance holds only the daily money workflow:
    // Overview + the ledger + the two queues + sponsor roster.
    expect($labels)->toBe(['Overview', 'Income', 'Expenses', 'Transactions', 'Refunds', 'Payouts', 'Sponsors']);
});

it('collapses Reports to the hub plus the provincial-admin shortcut', function () {
    $owner = staffUser('owner');
    $provincial = staffUser('provincial_admin');

    $ownerReports = collect(SidebarMenu::sectionsFor($owner, 'admin'))->firstWhere('key', 'reports');
    $provincialReports = collect(SidebarMenu::sectionsFor($provincial, 'admin'))->firstWhere('key', 'reports');

    // Owner sees one entry — the hub — and reaches Participation, Selection,
    // Sponsorship, Federation colours, Annual standings, Financial reports,
    // SASCOC and MD cost surveys from there.
    expect(array_column($ownerReports['items'], 'label'))->toBe(['Reports']);

    // Provincial admin has no access to the other reports, so the hub
    // would be a dead end for them. They keep a direct shortcut to the
    // one list their role is permitted to open.
    expect(array_column($provincialReports['items'], 'label'))->toBe(['Provincial members']);
});

it('moves setup items (Divisions, Qualification rules, Fees, Sponsor tiers) into Settings', function () {
    $owner = staffUser('owner');

    $sections = SidebarMenu::sectionsFor($owner, 'admin');
    $settings = collect($sections)->firstWhere('key', 'settings');
    $competition = collect($sections)->firstWhere('key', 'competition_admin');
    $finance = collect($sections)->firstWhere('key', 'finance');

    $settingsLabels = array_column($settings['items'], 'label');
    $competitionLabels = array_column($competition['items'], 'label');
    $financeLabels = array_column($finance['items'], 'label');

    // Settings gained four setup lists — all definitional, once-a-year work.
    expect($settingsLabels)->toContain('Membership fees')
        ->and($settingsLabels)->toContain('Divisions')
        ->and($settingsLabels)->toContain('Qualification rules')
        ->and($settingsLabels)->toContain('Sponsor tiers');

    // Competition dropped the two setup items that used to pad it.
    expect($competitionLabels)->not->toContain('Divisions')
        ->and($competitionLabels)->not->toContain('Qualification rules');

    // Finance dropped the two setup items that used to pad it.
    expect($financeLabels)->not->toContain('Membership fees')
        ->and($financeLabels)->not->toContain('Sponsor tiers');
});

it('offers an MD Cost Surveys card on the hub so it is not orphaned', function () {
    $owner = staffUser('owner');

    $this->actingAs($owner)
        ->get(route('reports.index'))
        ->assertOk()
        ->assertSee('MD Cost Surveys');
});

it('offers the signed-in 403 page a Sign out action, not a Return home link', function () {
    // A signed-in user who hits 403 rarely wants the public marketing page
    // (they are clearly inside the app). Dashboard stays primary; the
    // secondary action is Sign out, not Return home. Force debug off so the
    // Whoops page is not rendered in its place.
    config(['app.debug' => false]);

    $member = staffUser('member');

    $this->actingAs($member)
        ->get(route('matches.index')) // 403 for a plain member
        ->assertForbidden()
        ->assertSee('Go to dashboard')
        ->assertSee('Sign out')
        ->assertDontSee('Return home');
});

it('treats registrations as dual-purpose and does not auto-switch', function () {
    $admin = staffUser('admin');

    $this->actingAs($admin)
        ->get(route('registrations.index'))
        ->assertOk();

    expect(session('view_mode'))->toBeNull()
        ->and($admin->fresh()->effectiveViewMode())->toBe('admin');
});

it('shows a parent badge on comms group when contact messages are unhandled', function () {
    $admin = staffUser('admin');

    ContactMessage::create([
        'first_name' => 'Bob',
        'surname' => 'Byte',
        'email' => 'bob@example.com',
        'subject' => 'A question',
        'message' => 'test message here please read',
        'spam_status' => ContactMessage::SPAM_CLEAN,
    ]);

    Cache::flush();

    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $comms = collect($sections)->firstWhere('key', 'comms');

    expect($comms)->not->toBeNull()
        ->and($comms['badge'])->toBe(1)
        ->and($comms['badge_color'])->toBe('amber');
});

it('caches per-user badge counts for 60 seconds', function () {
    $admin = staffUser('admin');

    ContactMessage::create([
        'first_name' => 'Bob',
        'surname' => 'Byte',
        'email' => 'bob@example.com',
        'subject' => 'A question',
        'message' => 'test message here please read',
        'spam_status' => ContactMessage::SPAM_CLEAN,
    ]);

    Cache::flush();
    SidebarMenu::sectionsFor($admin, 'admin');

    // Second contact added after the first resolve — the cached count should
    // still read 1 until the TTL expires.
    ContactMessage::create([
        'first_name' => 'Carol',
        'surname' => 'Cache',
        'email' => 'carol@example.com',
        'subject' => 'Another',
        'message' => 'another message to double-check caching',
        'spam_status' => ContactMessage::SPAM_CLEAN,
    ]);

    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $comms = collect($sections)->firstWhere('key', 'comms');

    expect($comms['badge'])->toBe(1);
});

it('does not raise the Score imports badge for historical failed imports', function () {
    $admin = staffUser('admin');
    $province = Province::firstOrCreate(
        ['abbreviation' => 'GP'],
        ['name' => 'Gauteng', 'display_order' => 1]
    );
    $match = MatchEvent::create([
        'name' => 'Score Import Fixture',
        'match_type' => 'PRS',
        'series_level' => 'provincial',
        'series' => 'PRS',
        'season' => '2026',
        'province_id' => $province->id,
        'match_date' => now()->subMonths(2)->toDateString(),
        'status' => 'completed',
        'active_member_fee' => 500,
        'non_member_fee' => 500,
        'created_by' => $admin->id,
    ]);

    // Three ancient failures (like the real server state) and nothing pending.
    foreach (range(1, 3) as $i) {
        DB::table('score_imports')->insert([
            'match_id' => $match->id,
            'uploaded_by' => $admin->id,
            'original_filename' => "ancient-{$i}.csv",
            'import_status' => 'failed',
            'created_at' => now()->subMonths(2),
            'updated_at' => now()->subMonths(2),
        ]);
    }

    Cache::flush();
    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $competition = collect($sections)->firstWhere('key', 'competition_admin');
    $scoreImports = collect($competition['items'])->firstWhere('route', 'score-imports.index');

    expect($scoreImports['badge'])->toBeNull();

    // A truly actionable pending import SHOULD light the badge.
    DB::table('score_imports')->insert([
        'match_id' => $match->id,
        'uploaded_by' => $admin->id,
        'original_filename' => 'fresh.csv',
        'import_status' => 'pending',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Cache::flush();
    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $competition = collect($sections)->firstWhere('key', 'competition_admin');
    $scoreImports = collect($competition['items'])->firstWhere('route', 'score-imports.index');

    expect($scoreImports['badge'])->toBe(1);
});

it('does not raise the My registrations badge for past or completed matches', function () {
    $shooter = staffUser('member');
    $province = Province::firstOrCreate(
        ['abbreviation' => 'GP'],
        ['name' => 'Gauteng', 'display_order' => 1]
    );

    $makeMatch = fn (string $name, string $date, string $status) => MatchEvent::create([
        'name' => $name,
        'match_type' => 'PRS',
        'series_level' => 'provincial',
        'series' => 'PRS',
        'season' => '2026',
        'province_id' => $province->id,
        'match_date' => $date,
        'status' => $status,
        'active_member_fee' => 500,
        'non_member_fee' => 500,
        'created_by' => $shooter->id,
    ]);

    // Past completed match the shooter never paid for — should NOT nag.
    $past = $makeMatch('Yesterday Memorial', now()->subDays(3)->toDateString(), 'completed');
    MatchRegistration::create([
        'match_id' => $past->id,
        'user_id' => $shooter->id,
        'shooter_name' => $shooter->name,
        'membership_fee_category' => 'active_member',
        'fee_amount' => 500,
        'registration_status' => 'confirmed',
        'payment_status' => 'unpaid',
    ]);

    Cache::flush();
    $sections = SidebarMenu::sectionsFor($shooter, 'shooter');
    $competition = collect($sections)->firstWhere('key', 'competition');
    $registrations = collect($competition['items'])->firstWhere('route', 'registrations.index');

    expect($registrations['badge'])->toBeNull();

    // Future unpaid registration — this one SHOULD nag.
    $future = $makeMatch('Next Weekend Open', now()->addDays(7)->toDateString(), 'open');
    MatchRegistration::create([
        'match_id' => $future->id,
        'user_id' => $shooter->id,
        'shooter_name' => $shooter->name,
        'membership_fee_category' => 'active_member',
        'fee_amount' => 500,
        'registration_status' => 'confirmed',
        'payment_status' => 'unpaid',
    ]);

    Cache::flush();
    $sections = SidebarMenu::sectionsFor($shooter, 'shooter');
    $competition = collect($sections)->firstWhere('key', 'competition');
    $registrations = collect($competition['items'])->firstWhere('route', 'registrations.index');

    expect($registrations['badge'])->toBe(1);
});

it('keeps the old SidebarNavigation API functional as a shim', function () {
    $owner = staffUser('owner');

    expect(SidebarNavigation::CONTEXT_ADMIN)->toBe('admin')
        ->and(SidebarNavigation::labelsFor($owner, 'admin'))
        ->toEqual(SidebarMenu::labelsFor($owner, 'admin'));
});

it('shares the pending-approvals badge cache across every admin', function () {
    // Global badges (pending_approvals, unhandled_contacts, pending_md_payouts,
    // pending_credit_refunds, score_imports_pending) are keyed WITHOUT the
    // viewer's user_id so one `SidebarMenu::clearBadge()` call invalidates
    // the badge for every admin simultaneously — otherwise each admin's own
    // 60-second TTL would have to time out independently after an approve.
    $adminA = staffUser('admin');
    $adminB = staffUser('admin');

    FirearmMake::create([
        'name' => 'Pending Make',
        'country' => 'ZA',
        'is_active' => true,
        'user_submitted' => true,
        'is_approved' => false,
    ]);

    // Both admins see the badge, pulling the same cached value.
    $sectionsA = SidebarMenu::sectionsFor($adminA, 'admin');
    $sectionsB = SidebarMenu::sectionsFor($adminB, 'admin');
    $approvalsA = collect($sectionsA)
        ->flatMap(fn ($s) => $s['items'])
        ->firstWhere('route', 'approvals.index');
    $approvalsB = collect($sectionsB)
        ->flatMap(fn ($s) => $s['items'])
        ->firstWhere('route', 'approvals.index');

    expect($approvalsA['badge'])->toBe(1)
        ->and($approvalsB['badge'])->toBe(1)
        // Keys collide → it's a shared cache entry, not two per-user entries.
        ->and(Cache::has('sidebar:badge:pending_approvals'))->toBeTrue();
});

it('drops the pending-approvals badge cache when clearBadge is called', function () {
    $admin = staffUser('admin');

    FirearmMake::create([
        'name' => 'Still Pending',
        'country' => 'ZA',
        'is_active' => true,
        'user_submitted' => true,
        'is_approved' => false,
    ]);

    SidebarMenu::sectionsFor($admin, 'admin');
    expect(Cache::has('sidebar:badge:pending_approvals'))->toBeTrue();

    SidebarMenu::clearBadge('pending_approvals');

    expect(Cache::has('sidebar:badge:pending_approvals'))->toBeFalse();
});

it('drops the sidebar badge cache the moment an admin approves', function () {
    $admin = staffUser('admin');

    $make = FirearmMake::create([
        'name' => 'Pending Make To Approve',
        'country' => 'ZA',
        'is_active' => true,
        'user_submitted' => true,
        'is_approved' => false,
    ]);

    // Warm the sidebar cache so the badge is sitting at "1".
    SidebarMenu::sectionsFor($admin, 'admin');
    expect(Cache::has('sidebar:badge:pending_approvals'))->toBeTrue();

    // Approve through the real controller route — this must flush the cache
    // so the next sidebar render shows "0" instead of the stale "1".
    $this->actingAs($admin)
        ->post(route('approvals.approve', ['type' => 'firearm-make', 'id' => $make->id]))
        ->assertRedirect(route('approvals.index'));

    expect(Cache::has('sidebar:badge:pending_approvals'))->toBeFalse();

    // Recomputing confirms the badge is now null (0 pending collapses to null).
    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $approvals = collect($sections)
        ->flatMap(fn ($s) => $s['items'])
        ->firstWhere('route', 'approvals.index');

    expect($approvals['badge'])->toBeNull();
});

it('drops the contact-enquiries badge the moment an admin marks one handled', function () {
    $admin = staffUser('admin');

    $message = ContactMessage::create([
        'first_name' => 'Jane',
        'surname' => 'Doe',
        'email' => 'jane@example.test',
        'subject' => 'Hello',
        'message' => 'Please get back to me when you can.',
        'spam_status' => ContactMessage::SPAM_CLEAN,
    ]);

    // Warm the sidebar cache so the badge is sitting at "1".
    SidebarMenu::sectionsFor($admin, 'admin');
    expect(Cache::has('sidebar:badge:unhandled_contacts'))->toBeTrue();

    // Mark handled through the real controller route — this must flush the
    // cache so the next sidebar render shows "0" instead of the stale "1".
    $this->actingAs($admin)
        ->post(route('contact-messages.mark-handled', $message))
        ->assertRedirect(route('contact-messages.show', $message));

    expect(Cache::has('sidebar:badge:unhandled_contacts'))->toBeFalse();

    // Recomputing confirms the badge is now null (0 unhandled collapses to null).
    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $contacts = collect($sections)
        ->flatMap(fn ($s) => $s['items'])
        ->firstWhere('route', 'contact-messages.index');

    expect($contacts['badge'])->toBeNull();
});

it('bumps the contact-enquiries badge the moment an admin reopens a handled message', function () {
    $admin = staffUser('admin');

    $message = ContactMessage::create([
        'first_name' => 'Jane',
        'surname' => 'Doe',
        'email' => 'jane@example.test',
        'subject' => 'Hello',
        'message' => 'Please get back to me when you can.',
        'spam_status' => ContactMessage::SPAM_CLEAN,
        'handled_at' => now(),
        'handled_by' => $admin->id,
    ]);

    // Warm the sidebar cache so the badge is sitting at null (0 unhandled).
    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $contacts = collect($sections)
        ->flatMap(fn ($s) => $s['items'])
        ->firstWhere('route', 'contact-messages.index');
    expect($contacts['badge'])->toBeNull()
        ->and(Cache::has('sidebar:badge:unhandled_contacts'))->toBeTrue();

    // Reopening must flush the cache so the sidebar badge snaps up to "1".
    $this->actingAs($admin)
        ->post(route('contact-messages.reopen', $message))
        ->assertRedirect(route('contact-messages.show', $message));

    expect(Cache::has('sidebar:badge:unhandled_contacts'))->toBeFalse();

    $sections = SidebarMenu::sectionsFor($admin, 'admin');
    $contacts = collect($sections)
        ->flatMap(fn ($s) => $s['items'])
        ->firstWhere('route', 'contact-messages.index');

    expect($contacts['badge'])->toBe(1);
});
