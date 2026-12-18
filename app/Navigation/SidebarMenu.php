<?php

namespace App\Navigation;

use App\Enums\MatchPublishStatus;
use App\Http\Controllers\ApprovalController;
use App\Models\AnnouncementRecipient;
use App\Models\ContactMessage;
use App\Models\CreditRefundRequest;
use App\Models\MatchEvent;
use App\Models\MatchRegistration;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Single source of truth for the authenticated sidebar.
 *
 * The admin nav is organised into two super-groups (`Operations` and
 * `Governance`) each containing collapsible sections (Competition / Members
 * / Teams & selection / Communications under Operations; ExCo / Finance /
 * Reports / Settings under Governance). This mirrors the final SAPRF
 * dashboard mockup.
 *
 * Visibility is the intersection of:
 *   1. the user's Admin / Shooter view mode (navigation filtering only)
 *   2. the user's Spatie roles (authoritative — never weakened here)
 *
 * Route middleware / policies remain the access-control layer.
 */
final class SidebarMenu
{
    public const CONTEXT_ADMIN = 'admin';

    public const CONTEXT_SHOOTER = 'shooter';

    /** Super-group labels shown as a sub-divider in the admin sidebar. */
    public const SUPER_OPERATIONS = 'Operations';

    public const SUPER_GOVERNANCE = 'Governance';

    /** Badge counts are expensive — cache per user+key for 60s. */
    private const BADGE_TTL_SECONDS = 60;

    /**
     * Badges whose value does not depend on the viewing user — e.g. the
     * global "pending approvals" count is the same for every admin that
     * can see it. Keying these without a user_id means a single
     * self::clearBadge() call in the mutator (approve/reject etc.)
     * invalidates every admin's cached copy, instead of each admin
     * waiting out the 60-second TTL individually.
     */
    private const GLOBAL_BADGES = [
        'pending_approvals',
        'unhandled_contacts',
        'pending_md_payouts',
        'pending_credit_refunds',
        'score_imports_pending',
        'match_publish_requests',
    ];

    /**
     * @return list<array{
     *     key: string,
     *     heading: ?string,
     *     super_group: ?string,
     *     contexts: list<string>,
     *     expandable: bool,
     *     items: list<array<string, mixed>>
     * }>
     */
    public static function catalog(): array
    {
        $dashboard = [
            'id' => 'dashboard',
            'label' => 'Dashboard',
            'route' => 'dashboard',
            'icon' => 'home',
            'contexts' => [self::CONTEXT_ADMIN, self::CONTEXT_SHOOTER],
            'roles' => null,
            'current_route_is' => ['dashboard'],
        ];

        $rulesAndDocuments = [
            'id' => 'documents',
            'label' => 'Rules & documents',
            'route' => 'documents.index',
            'icon' => 'document-text',
            'contexts' => [self::CONTEXT_ADMIN, self::CONTEXT_SHOOTER],
            'roles' => null,
            'current_route_is' => ['documents.*', 'selection.policy.public', 'legal.*', 'rules.*'],
        ];

        $inbox = [
            'id' => 'communications',
            'label' => 'Inbox',
            'route' => 'communications.index',
            'icon' => 'inbox',
            'contexts' => [self::CONTEXT_ADMIN, self::CONTEXT_SHOOTER],
            'roles' => null,
            'current_route_is' => ['communications.*'],
            'badge' => 'communications_unread',
            'badge_color' => 'emerald',
        ];

        $iprf = [
            'id' => 'iprf',
            'label' => 'IPRF',
            'route' => 'iprf.index',
            'icon' => 'flag',
            'contexts' => [self::CONTEXT_ADMIN, self::CONTEXT_SHOOTER],
            'roles' => null,
            'current_route_is' => ['iprf.*'],
        ];

        return [
            // ─── Shared: Dashboard (+ Rules & documents in admin view)
            //
            // Rules & documents sits here in admin mode so every admin role
            // (Admin, Owner, Provincial, IPRF, Match director, Exco, Chair,
            // Developer) can reach the policy / constitution / rulebooks
            // hub without flipping to the shooter view. Shooters already
            // see it inside their Federation group, so we do not duplicate
            // it here for them.
            [
                'key' => 'main',
                'heading' => null,
                'super_group' => null,
                'contexts' => [self::CONTEXT_ADMIN, self::CONTEXT_SHOOTER],
                'expandable' => false,
                'items' => [
                    $dashboard,
                    array_merge($rulesAndDocuments, [
                        'id' => 'documents-admin',
                        'contexts' => [self::CONTEXT_ADMIN],
                    ]),
                ],
            ],

            // ─── Admin / Operations: Competition
            [
                'key' => 'competition_admin',
                'heading' => 'Competition',
                'super_group' => self::SUPER_OPERATIONS,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    // Match directors see a *radically slimmer* Competition
                    // group than other admin roles: just Matches and
                    // My payouts, plus the shooter-mode nav for personal
                    // things. Everything an MD does for a specific match
                    // (registrations, score imports, scores, finances,
                    // messages, settings) now lives inside the match
                    // workspace — the global index pages were causing MDs
                    // to filter across every match in the system when
                    // they only cared about their own.
                    [
                        'id' => 'events-admin',
                        'label' => 'Events',
                        'route' => 'events.index',
                        'icon' => 'calendar-days',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair', 'owner', 'admin', 'provincial_admin'],
                        'current_route_is' => ['events.*'],
                        'current_is' => 'events*',
                    ],
                    [
                        'id' => 'manage-matches',
                        'label' => 'Matches',
                        'route' => 'matches.index',
                        'icon' => 'trophy',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin', 'match_director'],
                        'current_route_is' => ['matches.*'],
                    ],
                    [
                        'id' => 'registrations-admin',
                        'label' => 'Registrations',
                        'route' => 'registrations.index',
                        'icon' => 'clipboard-document-list',
                        'contexts' => [self::CONTEXT_ADMIN],
                        // MDs manage entries inside their own match workspace
                        // (`/matches/{match}/entries`) — the global
                        // Registrations index is strictly for admin / exco
                        // oversight across every match.
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['registrations.*'],
                        'auto_switch' => false,
                    ],
                    [
                        'id' => 'score-imports',
                        'label' => 'Score imports',
                        'route' => 'score-imports.index',
                        'icon' => 'arrow-up-tray',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['score-imports.*'],
                        'badge' => 'score_imports_pending',
                        'badge_color' => 'amber',
                    ],
                    [
                        // Personal payout ledger. Admin, Exco and Owner see every
                        // MD payout in Finance → Payouts already, so leaving "My
                        // payouts" in their menu is a second door to the same job.
                        // Keep it strictly for people who actually have payouts of
                        // their own, plus developer for support.
                        'id' => 'my-payouts',
                        'label' => 'My payouts',
                        'route' => 'my-payouts.index',
                        'icon' => 'banknotes',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'match_director'],
                        'current_route_is' => ['my-payouts.*'],
                    ],
                    [
                        'id' => 'scores',
                        'label' => 'Scores',
                        'route' => 'scores.index',
                        'icon' => 'document-chart-bar',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['scores.*'],
                    ],
                    [
                        'id' => 'standings-admin',
                        'label' => 'Standings',
                        'route' => 'standings.public',
                        'icon' => 'chart-bar',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair', 'owner', 'admin', 'provincial_admin', 'iprf_selector'],
                        'current_route_is' => ['standings.*'],
                        'current_is' => 'standings*',
                    ],
                    [
                        'id' => 'venues',
                        'label' => 'Venues',
                        'route' => 'venues.index',
                        'icon' => 'map-pin',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['venues.*'],
                    ],
                    // Divisions and Qualification rules used to live here as
                    // Competition items. They are definitional (set up once
                    // a year by Owner/Exco/Developer) rather than daily
                    // match work, so they now sit under Settings alongside
                    // the other setup knobs (Fees, Sponsor tiers, etc.).
                ],
            ],

            // ─── Admin / Operations: Members
            [
                'key' => 'members',
                'heading' => 'Members',
                'super_group' => self::SUPER_OPERATIONS,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'memberships',
                        'label' => 'Memberships',
                        'route' => 'memberships.index',
                        'icon' => 'identification',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair', 'owner', 'admin'],
                        'current_route_is' => ['memberships.*'],
                    ],
                    [
                        'id' => 'approvals',
                        'label' => 'Approvals',
                        'route' => 'approvals.index',
                        'icon' => 'check-badge',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair', 'owner', 'admin'],
                        'current_route_is' => ['approvals.*'],
                        'badge' => 'pending_approvals',
                        'badge_color' => 'amber',
                    ],
                    [
                        'id' => 'clubs',
                        'label' => 'Clubs',
                        'route' => 'clubs.index',
                        'icon' => 'building-office-2',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair', 'owner', 'admin'],
                        'current_route_is' => ['clubs.*'],
                    ],
                    [
                        'id' => 'provincial-committees',
                        'label' => 'Provincial committees',
                        'route' => 'provincial-committees.index',
                        'icon' => 'building-library',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner'],
                        'current_route_is' => ['provincial-committees.*'],
                    ],
                    [
                        'id' => 'user-management',
                        'label' => 'Users',
                        'route' => 'user-management.index',
                        'icon' => 'user-group',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner'],
                        'current_route_is' => ['user-management.*'],
                    ],
                ],
            ],

            // ─── Admin / Operations: Teams & selection
            [
                'key' => 'selection',
                'heading' => 'Teams & selection',
                'super_group' => self::SUPER_OPERATIONS,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'selection-cycles',
                        'label' => 'Selection cycles',
                        'route' => 'selection.cycles.index',
                        'icon' => 'flag',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin', 'iprf_selector'],
                        'current_route_is' => ['selection.*'],
                    ],
                    [
                        'id' => 'team-years',
                        'label' => 'Team years',
                        'route' => 'team-years.index',
                        'icon' => 'calendar',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['team-years.*'],
                    ],
                    [
                        'id' => 'appearances',
                        'label' => 'Appearances & colours',
                        'route' => 'appearances.index',
                        'icon' => 'star',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['appearances.*'],
                    ],
                    array_merge($iprf, ['contexts' => [self::CONTEXT_ADMIN]]),
                ],
            ],

            // ─── Admin / Operations: Communications
            [
                'key' => 'comms',
                'heading' => 'Communications',
                'super_group' => self::SUPER_OPERATIONS,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    array_merge($inbox, ['contexts' => [self::CONTEXT_ADMIN]]),
                    [
                        'id' => 'announcements',
                        'label' => 'Announcements',
                        'route' => 'announcements.index',
                        'icon' => 'megaphone',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        'current_route_is' => ['announcements.*'],
                    ],
                    [
                        'id' => 'saved-lists',
                        'label' => 'Saved lists',
                        'route' => 'saved-lists.index',
                        'icon' => 'user-group',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        'current_route_is' => ['saved-lists.*'],
                    ],
                    [
                        'id' => 'contact-messages',
                        'label' => 'Contact enquiries',
                        'route' => 'contact-messages.index',
                        'icon' => 'envelope',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair', 'owner', 'admin'],
                        'current_route_is' => ['contact-messages.*'],
                        'badge' => 'unhandled_contacts',
                        'badge_color' => 'amber',
                    ],
                    [
                        'id' => 'media-albums',
                        'label' => 'Media albums',
                        'route' => 'media.albums.index',
                        'icon' => 'photo',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['media.albums.*'],
                    ],
                ],
            ],

            // ─── Admin / Governance: ExCo
            [
                'key' => 'exco',
                'heading' => 'ExCo',
                'super_group' => self::SUPER_GOVERNANCE,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'exco-meetings',
                        'label' => 'Meetings',
                        'route' => 'exco.meetings.index',
                        'icon' => 'calendar-days',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        // AI prompts is a reference page linked from the
                        // meetings index and the import form — keep the
                        // Meetings item highlighted when the user visits it
                        // so the nav still shows where they are.
                        'current_route_is' => ['exco.meetings.*', 'exco.prompts'],
                    ],
                    [
                        'id' => 'exco-actions',
                        'label' => 'Actions',
                        'route' => 'exco.actions.index',
                        'icon' => 'clipboard-document-check',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        'current_route_is' => ['exco.actions.*'],
                    ],
                    [
                        'id' => 'exco-decisions',
                        'label' => 'Decisions',
                        'route' => 'exco.decisions.index',
                        'icon' => 'hand-thumb-up',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        'current_route_is' => ['exco.decisions.*'],
                    ],
                    [
                        'id' => 'exco-match-publish-requests',
                        'label' => 'Publish requests',
                        'route' => 'exco.match-publish-requests.index',
                        'icon' => 'megaphone',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        'current_route_is' => ['exco.match-publish-requests.*'],
                        'badge' => 'match_publish_requests',
                    ],
                    [
                        'id' => 'exco-disciplinary',
                        'label' => 'Disciplinary',
                        'route' => 'exco.disciplinary.index',
                        'icon' => 'shield-exclamation',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        'current_route_is' => ['exco.disciplinary.*'],
                    ],
                    [
                        // "Committee" rather than "Members" — the admin menu
                        // already has a top-level Members group for federation
                        // memberships, and two menu items called "Members"
                        // confuses the picker. This one is the ExCo roster.
                        'id' => 'exco-members',
                        'label' => 'Committee',
                        'route' => 'exco.members.index',
                        'icon' => 'users',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair'],
                        'current_route_is' => ['exco.members.*'],
                    ],
                    // Rules & documents now lives in the shared admin top-row
                    // (next to Dashboard) so every admin role can reach it
                    // without flipping to the shooter view. Keeping a second
                    // copy inside ExCo would mean two menu items opening the
                    // same page.
                    // "AI prompts" lived here as a top-level menu item for a
                    // reference page used in two workflows: importing a meeting
                    // notice and generating minutes. Both of those pages link
                    // to it directly (see exco/meetings/import + show), and
                    // the meetings index now carries a quiet link too, so the
                    // top-level menu entry was just adding weight.
                ],
            ],

            // ─── Admin / Governance: Finance
            [
                'key' => 'finance',
                'heading' => 'Finance',
                'super_group' => self::SUPER_GOVERNANCE,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'financials-dashboard',
                        'label' => 'Overview',
                        'route' => 'financials.dashboard',
                        'icon' => 'banknotes',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['financials.dashboard'],
                    ],
                    [
                        'id' => 'financials-income',
                        'label' => 'Income',
                        'route' => 'financials.income',
                        'icon' => 'arrow-trending-up',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['financials.income*'],
                    ],
                    [
                        'id' => 'financials-expenses',
                        'label' => 'Expenses',
                        'route' => 'financials.expenses',
                        'icon' => 'receipt-percent',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['financials.expenses*'],
                    ],
                    [
                        'id' => 'financials-transactions',
                        'label' => 'Transactions',
                        'route' => 'financials.transactions',
                        'icon' => 'queue-list',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['financials.transactions'],
                    ],
                    [
                        'id' => 'financials-credit-refunds',
                        'label' => 'Refunds',
                        'route' => 'financials.credit-refunds.index',
                        'icon' => 'arrow-uturn-left',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['financials.credit-refunds.*'],
                        'badge' => 'pending_credit_refunds',
                        'badge_color' => 'amber',
                    ],
                    [
                        'id' => 'financials-payouts',
                        'label' => 'Payouts',
                        'route' => 'financials.payouts',
                        'icon' => 'credit-card',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['financials.payouts*'],
                        'badge' => 'pending_md_payouts',
                        'badge_color' => 'amber',
                    ],
                    [
                        'id' => 'sponsors',
                        'label' => 'Sponsors',
                        'route' => 'sponsors.index',
                        'icon' => 'megaphone',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'chair', 'owner', 'admin'],
                        'current_route_is' => ['sponsors.*'],
                    ],
                    // Membership fees and Sponsor tiers were here too; both
                    // are set once a year by Owner/Exco/Developer rather
                    // than touched on the daily money flow, so they moved
                    // to Settings next to Divisions and Qualification rules.
                ],
            ],

            // ─── Admin / Governance: Reports
            [
                'key' => 'reports',
                'heading' => 'Reports',
                'super_group' => self::SUPER_GOVERNANCE,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    // One entry: the hub. Previously every report had its own
                    // sibling menu item alongside the hub — two doors per
                    // report. The hub covers Sponsorship, Selection, Annual
                    // standings, Federation colours, Participation, Financial
                    // reports, SASCOC, Provincial members and MD cost
                    // surveys, so a single entry is enough.
                    //
                    // Provincial admins skip the hub and get a direct link to
                    // Provincial members — the only report their role is
                    // permitted to open — so the collapsed menu does not hide
                    // the one thing they came here for.
                    [
                        'id' => 'reports-hub',
                        'label' => 'Reports',
                        'route' => 'reports.index',
                        'icon' => 'chart-bar',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => [
                            'reports.*',
                            'admin.md-cost-surveys.*',
                            'sascoc-report.*',
                            'federation-colour-awards',
                        ],
                    ],
                    [
                        'id' => 'provincial-members',
                        'label' => 'Provincial members',
                        'route' => 'provincial-members.index',
                        'icon' => 'users',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['provincial_admin'],
                        'current_route_is' => ['provincial-members.*'],
                    ],
                ],
            ],

            // ─── Admin / Governance: Settings
            //
            // Settings holds every site-wide knob plus the four setup lists
            // (Divisions, Qualification rules, Membership fees, Sponsor tiers)
            // that used to pad out Competition and Finance. They are touched
            // once a year by Owner / Exco / Developer rather than during the
            // daily competition or money flow, so they belong here.
            [
                'key' => 'settings',
                'heading' => 'Settings',
                'super_group' => self::SUPER_GOVERNANCE,
                'contexts' => [self::CONTEXT_ADMIN],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'site-settings',
                        'label' => 'Site settings',
                        'route' => 'site-settings.index',
                        'icon' => 'adjustments-horizontal',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner'],
                        'current_route_is' => ['site-settings.*'],
                    ],
                    [
                        'id' => 'fees',
                        'label' => 'Membership fees',
                        'route' => 'fees.index',
                        'icon' => 'currency-dollar',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner'],
                        'current_route_is' => ['fees.*'],
                    ],
                    [
                        'id' => 'divisions',
                        'label' => 'Divisions',
                        'route' => 'divisions.index',
                        'icon' => 'squares-2x2',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner'],
                        'current_route_is' => ['divisions.*'],
                    ],
                    [
                        'id' => 'qualification-rules',
                        'label' => 'Qualification rules',
                        'route' => 'qualification-rules.index',
                        'icon' => 'cog-6-tooth',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner'],
                        'current_route_is' => ['qualification-rules.*'],
                    ],
                    [
                        'id' => 'sponsor-tiers',
                        'label' => 'Sponsor tiers',
                        'route' => 'sponsor-tiers.index',
                        'icon' => 'tag',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner'],
                        'current_route_is' => ['sponsor-tiers.*'],
                    ],
                    [
                        'id' => 'audit-logs',
                        'label' => 'Audit logs',
                        'route' => 'audit-logs.index',
                        'icon' => 'document-magnifying-glass',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['audit-logs.*'],
                    ],
                    [
                        'id' => 'email-logs',
                        'label' => 'Email log',
                        'route' => 'email-logs.index',
                        'icon' => 'envelope',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer', 'exco', 'owner', 'admin'],
                        'current_route_is' => ['email-logs.*'],
                    ],
                    // Developer tools — Mail and Backups were URL-only until
                    // now. Keeping them inside Settings puts them next to
                    // the other site-wide knobs, where a developer would
                    // expect to find them, rather than under a separate
                    // top-level "Developer" group for two items.
                    [
                        'id' => 'developer-mail',
                        'label' => 'Mail settings',
                        'route' => 'developer.mail.index',
                        'icon' => 'at-symbol',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer'],
                        'current_route_is' => ['developer.mail.*'],
                    ],
                    [
                        'id' => 'developer-backups',
                        'label' => 'Backups',
                        'route' => 'developer.backups.index',
                        'icon' => 'archive-box',
                        'contexts' => [self::CONTEXT_ADMIN],
                        'roles' => ['developer'],
                        'current_route_is' => ['developer.backups.*'],
                    ],
                ],
            ],

            // ─── Shooter: Competition
            [
                'key' => 'competition',
                'heading' => 'Competition',
                'super_group' => null,
                'contexts' => [self::CONTEXT_SHOOTER],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'events',
                        'label' => 'Events',
                        'route' => 'events.index',
                        'icon' => 'calendar-days',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'current_route_is' => ['events.*'],
                        'current_is' => 'events*',
                    ],
                    [
                        'id' => 'standings',
                        'label' => 'Standings',
                        'route' => 'standings.public',
                        'icon' => 'trophy',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'current_route_is' => ['standings.*'],
                        'current_is' => 'standings*',
                    ],
                    [
                        'id' => 'registrations',
                        'label' => 'My registrations',
                        'route' => 'registrations.index',
                        'icon' => 'clipboard-document-list',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'current_route_is' => ['registrations.*'],
                        'auto_switch' => false,
                        'badge' => 'unpaid_registrations',
                        'badge_color' => 'amber',
                    ],
                ],
            ],

            // ─── Shooter: Me
            [
                'key' => 'me',
                'heading' => 'Me',
                'super_group' => null,
                'contexts' => [self::CONTEXT_SHOOTER],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'my-membership',
                        'label' => 'My membership',
                        'route' => 'my-membership',
                        'icon' => 'identification',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'current_route_is' => ['my-membership', 'membership.certificate', 'membership.activity-report'],
                        'badge' => 'membership_attention',
                        'badge_color' => 'amber',
                    ],
                    [
                        'id' => 'family',
                        'label' => 'My family',
                        'route' => 'family.index',
                        'icon' => 'users',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'current_route_is' => ['family.*'],
                        'badge' => 'family_count',
                        'badge_color' => 'emerald',
                    ],
                    [
                        'id' => 'invoices',
                        'label' => 'My invoices',
                        'route' => 'invoices.index',
                        'icon' => 'document-text',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'current_route_is' => ['invoices.*'],
                    ],
                ],
            ],

            // ─── Shooter: Kit
            [
                'key' => 'kit',
                'heading' => 'Kit',
                'super_group' => null,
                'contexts' => [self::CONTEXT_SHOOTER],
                'expandable' => true,
                'items' => [
                    [
                        'id' => 'rifles',
                        'label' => 'My rifles',
                        'route' => 'rifle-configurations.index',
                        'icon' => 'wrench-screwdriver',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'requires_active_member' => true,
                        'current_route_is' => ['rifle-configurations.*'],
                    ],
                    [
                        'id' => 'ammo',
                        'label' => 'My ammo',
                        'route' => 'ammo-loads.index',
                        'icon' => 'fire',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'requires_active_member' => true,
                        'current_route_is' => ['ammo-loads.*'],
                    ],
                    [
                        'id' => 'barrels',
                        'label' => 'My barrels',
                        'route' => 'barrels.index',
                        'icon' => 'cube',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'requires_active_member' => true,
                        'current_route_is' => ['barrels.*'],
                    ],
                    [
                        'id' => 'load-tools',
                        'label' => 'Load tools',
                        'route' => 'load-tools.index',
                        'icon' => 'beaker',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'requires_active_member' => true,
                        'current_route_is' => ['load-tools.*', 'ladder-sessions.*', 'ammo-strings.*'],
                    ],
                ],
            ],

            // ─── Shooter: Federation
            [
                'key' => 'federation',
                'heading' => 'Federation',
                'super_group' => null,
                'contexts' => [self::CONTEXT_SHOOTER],
                'expandable' => true,
                'items' => [
                    array_merge($rulesAndDocuments, ['contexts' => [self::CONTEXT_SHOOTER]]),
                    [
                        'id' => 'decisions',
                        'label' => 'Decisions',
                        'route' => 'decisions.index',
                        'icon' => 'hand-thumb-up',
                        'contexts' => [self::CONTEXT_SHOOTER],
                        'roles' => null,
                        'current_route_is' => ['decisions.*'],
                    ],
                    array_merge($inbox, ['contexts' => [self::CONTEXT_SHOOTER], 'label' => 'Inbox']),
                    array_merge($iprf, ['contexts' => [self::CONTEXT_SHOOTER]]),
                ],
            ],
        ];
    }

    /**
     * Sections visible to this user in this view mode, with hrefs / current
     * / badges resolved for the current request.
     *
     * @return list<array{
     *     key: string,
     *     heading: ?string,
     *     super_group: ?string,
     *     expandable: bool,
     *     default_open: bool,
     *     expanded: bool,
     *     has_current: bool,
     *     badge: int|null,
     *     badge_color: string,
     *     items: list<array<string, mixed>>
     * }>
     */
    public static function sectionsFor(User $user, string $viewMode, ?Request $request = null): array
    {
        $request ??= request();
        $activeSectionKey = null;
        $resolved = [];

        foreach (self::catalog() as $section) {
            if (! in_array($viewMode, $section['contexts'], true)) {
                continue;
            }

            $items = [];
            $sectionHasCurrent = false;

            foreach ($section['items'] as $item) {
                if (! in_array($viewMode, $item['contexts'], true)) {
                    continue;
                }

                if (is_array($item['roles']) && ! $user->hasAnyRole($item['roles'])) {
                    continue;
                }

                // Member-only items — kit trackers, certificate etc. —
                // disappear from the sidebar for lapsed / non-members. The
                // route-level middleware is still the hard gate; this just
                // keeps dead links out of their nav.
                if (! empty($item['requires_active_member']) && ! $user->isActiveMember()) {
                    continue;
                }

                $current = self::itemIsCurrent($item, $request);
                $sectionHasCurrent = $sectionHasCurrent || $current;

                $items[] = [
                    'id' => $item['id'],
                    'label' => $item['label'],
                    'icon' => $item['icon'],
                    'href' => route($item['route']),
                    'route' => $item['route'],
                    'current' => $current,
                    'badge' => self::resolveBadge($item['badge'] ?? null, $user),
                    'badge_color' => $item['badge_color'] ?? 'emerald',
                ];
            }

            if ($items === []) {
                continue;
            }

            [$sectionBadge, $sectionBadgeColor] = self::aggregateSectionBadge($items);

            // Expandable groups start collapsed. The group that owns the
            // active route is forced open below (and again in Alpine so a
            // stale localStorage collapse can't hide the current page).
            $expandable = (bool) $section['expandable'];

            $resolved[] = [
                'key' => $section['key'],
                'heading' => $section['heading'],
                'super_group' => $section['super_group'] ?? null,
                'expandable' => $expandable,
                'default_open' => false,
                'expanded' => ! $expandable || $sectionHasCurrent,
                'has_current' => $sectionHasCurrent,
                'badge' => $sectionBadge,
                'badge_color' => $sectionBadgeColor,
                'items' => $items,
            ];

            if ($sectionHasCurrent) {
                $activeSectionKey = $section['key'];
            }
        }

        if ($activeSectionKey === null) {
            return $resolved;
        }

        // Only the group that owns the active route stays open; every other
        // expandable group collapses so the sidebar starts tidy.
        return array_map(function (array $section) use ($activeSectionKey): array {
            if (! $section['expandable']) {
                return $section;
            }

            $section['expanded'] = $section['key'] === $activeSectionKey;

            return $section;
        }, $resolved);
    }

    /**
     * Exclusive nav context for a named route, or null when the route is
     * shared / unknown / dual-purpose (do not flip View As).
     */
    public static function exclusiveContextForRoute(?string $routeName): ?string
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        $inAdmin = false;
        $inShooter = false;

        foreach (self::catalog() as $section) {
            foreach ($section['items'] as $item) {
                if (($item['auto_switch'] ?? true) === false) {
                    continue;
                }

                if (! self::routeMatchesItem($routeName, $item)) {
                    continue;
                }

                if (in_array(self::CONTEXT_ADMIN, $item['contexts'], true)) {
                    $inAdmin = true;
                }

                if (in_array(self::CONTEXT_SHOOTER, $item['contexts'], true)) {
                    $inShooter = true;
                }
            }
        }

        if ($inAdmin && ! $inShooter) {
            return self::CONTEXT_ADMIN;
        }

        if ($inShooter && ! $inAdmin) {
            return self::CONTEXT_SHOOTER;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function labelsFor(User $user, string $viewMode): array
    {
        $labels = [];

        foreach (self::sectionsFor($user, $viewMode) as $section) {
            foreach ($section['items'] as $item) {
                $labels[] = $item['label'];
            }
        }

        return $labels;
    }

    /**
     * Flat list of visible items for the Ctrl/Cmd+K dialog. Each entry has
     * everything needed to render a row and navigate on click.
     *
     * @return list<array{id: string, label: string, section: ?string, href: string, icon: string}>
     */
    public static function searchItemsFor(User $user, string $viewMode, ?Request $request = null): array
    {
        $out = [];

        foreach (self::sectionsFor($user, $viewMode, $request) as $section) {
            foreach ($section['items'] as $item) {
                $out[] = [
                    'id' => $section['key'].':'.$item['id'],
                    'label' => $item['label'],
                    'section' => $section['heading'],
                    'href' => $item['href'],
                    'icon' => $item['icon'],
                ];
            }
        }

        return $out;
    }

    // ──────────────────────────────────────────────────────────────────────
    // Internals

    /**
     * @param  array<string, mixed>  $item
     */
    private static function itemIsCurrent(array $item, Request $request): bool
    {
        if (isset($item['current_is']) && $request->is($item['current_is'])) {
            return true;
        }

        $patterns = $item['current_route_is'] ?? [];

        return $patterns !== [] && $request->routeIs(...$patterns);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function routeMatchesItem(string $routeName, array $item): bool
    {
        $patterns = $item['current_route_is'] ?? [];

        if ($patterns === []) {
            return ($item['route'] ?? null) === $routeName;
        }

        foreach ($patterns as $pattern) {
            if (str_ends_with($pattern, '*')) {
                $prefix = substr($pattern, 0, -1);
                if (str_starts_with($routeName, $prefix)) {
                    return true;
                }

                continue;
            }

            if ($pattern === $routeName) {
                return true;
            }
        }

        return false;
    }

    private static function resolveBadge(?string $badge, User $user): int|string|null
    {
        if ($badge === null) {
            return null;
        }

        $value = Cache::remember(
            self::badgeCacheKey($badge, $user),
            self::BADGE_TTL_SECONDS,
            fn () => self::computeBadge($badge, $user),
        );

        return $value > 0 ? $value : null;
    }

    /**
     * Build the cache key for one badge. Global badges omit the user_id so
     * one key serves every admin — see self::GLOBAL_BADGES for why.
     */
    private static function badgeCacheKey(string $badge, User $user): string
    {
        return in_array($badge, self::GLOBAL_BADGES, true)
            ? "sidebar:badge:{$badge}"
            : "sidebar:badge:{$badge}:{$user->id}";
    }

    /**
     * Invalidate a sidebar badge cache. For GLOBAL_BADGES, pass no user —
     * one call clears the badge for every admin. For per-user badges
     * (family_count, membership_attention, …) pass the user whose badge
     * is now stale.
     *
     * Call this from the controller action that mutates the underlying
     * data (ApprovalController::approve, ContactMessage::markHandled,
     * MembershipObserver::updated, …) so the sidebar snaps to the new
     * value on the next render instead of waiting out the 60s TTL.
     */
    public static function clearBadge(string $badge, ?User $user = null): void
    {
        if (in_array($badge, self::GLOBAL_BADGES, true)) {
            Cache::forget("sidebar:badge:{$badge}");

            return;
        }

        if ($user !== null) {
            Cache::forget("sidebar:badge:{$badge}:{$user->id}");
        }
    }

    private static function computeBadge(string $badge, User $user): int
    {
        return match ($badge) {
            'family_count' => (int) $user->managedAccounts()->count(),
            'communications_unread' => (int) AnnouncementRecipient::query()
                ->where('user_id', $user->id)
                ->whereNull('read_at')
                ->count(),
            'pending_approvals' => (int) ApprovalController::totalPendingCount(),
            'unhandled_contacts' => (int) ContactMessage::query()->clean()->unhandled()->count(),
            'pending_md_payouts' => (int) Payout::query()
                ->where('payee_type', 'match_director')
                ->where('status', 'pending')
                ->count(),
            'pending_credit_refunds' => (int) CreditRefundRequest::query()
                ->where('status', CreditRefundRequest::STATUS_PENDING)
                ->count(),
            // Only count genuinely actionable imports (pending/queued).
            // Historical 'failed' imports stay visible on the Score imports page
            // itself but shouldn't keep lighting the sidebar months after the
            // fact — mirrors the OwnerDashboardPresenter attention logic.
            'score_imports_pending' => (int) \DB::table('score_imports')
                ->whereIn('import_status', ['pending', 'queued'])
                ->count(),
            'match_publish_requests' => (int) MatchEvent::query()
                ->where('publish_status', MatchPublishStatus::Pending->value)
                ->count(),
            // Only count unpaid registrations for matches that are still live —
            // past / completed / cancelled matches shouldn't keep nagging the
            // shooter after the window to actually turn up has closed.
            'unpaid_registrations' => (int) MatchRegistration::query()
                ->where('user_id', $user->id)
                ->whereIn('registration_status', ['confirmed', 'waitlisted'])
                ->whereNotIn('payment_status', ['paid', 'waived'])
                ->whereHas('match', function ($q) {
                    $q->whereDate('match_date', '>=', Carbon::today())
                        ->whereNotIn('status', ['cancelled', 'completed']);
                })
                ->count(),
            'membership_attention' => self::membershipAttentionCount($user),
            default => 0,
        };
    }

    private static function membershipAttentionCount(User $user): int
    {
        $membership = $user->membership;

        if (! $membership) {
            return 0;
        }

        if ($membership->shouldShowDashboardRenewalNotice()) {
            return 1;
        }

        $label = $membership->effective_status_label;
        if (in_array($label, ['Lapsed', 'Lapsed (in grace)', 'Expired'], true)) {
            return 1;
        }

        return 0;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{0: int|null, 1: string}
     */
    private static function aggregateSectionBadge(array $items): array
    {
        $total = 0;
        $color = 'emerald';

        foreach ($items as $item) {
            if ($item['badge'] === null) {
                continue;
            }

            $total += (int) $item['badge'];

            if (($item['badge_color'] ?? 'emerald') === 'amber') {
                $color = 'amber';
            }
        }

        return [$total > 0 ? $total : null, $color];
    }
}
