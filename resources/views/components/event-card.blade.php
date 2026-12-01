@props(['match', 'compact' => false, 'showPodium' => false])

@php
    $regStatus = $match->registration_status;
    $effectiveEnd = $match->match_end_date ?? $match->match_date;
    // Count whole calendar days so an evening "now" doesn't truncate a 2-days-out
    // match down to "Tomorrow" (compare date-to-date, ignoring time of day).
    $matchDay = $match->match_date->copy()->startOfDay();
    $daysAway = $matchDay->gte(now()->startOfDay())
        ? (int) now()->startOfDay()->diffInDays($matchDay)
        : null;
    $userReg = auth()->check() ? $match->userRegistration(auth()->user()) : null;

    // The entry count only tells shooters something useful while entries are
    // actively being taken. Before they open (upcoming / setup_incomplete)
    // the "0 entries" line is misleading, and once they close the count is
    // noise next to the "Entries closed" message.
    $showEntryCount = in_array($regStatus, ['open', 'waitlist', 'full'], true);

    // Pre-open copy for the CTA area. `registration_open_date` is `date`-cast
    // so we only have the day — no time column exists yet. The brief's
    // "Entries open 5 Feb at 09:00 SAST" wording hooks in here once a
    // separate open-time column ships.
    $entriesOpenLine = null;
    if ($regStatus === 'upcoming' && $match->registration_open_date) {
        $entriesOpenLine = 'Entries open '.$match->registration_open_date->format('j M');
    } elseif (in_array($regStatus, ['upcoming', 'setup_incomplete'], true)) {
        $entriesOpenLine = 'Entries not open yet';
    }

    // Phase 2.4 + 4.7: top-ranked shooter per division. Scores arrive sorted
    // by overall_rank (publicIndex eager-load), so grouping and taking the
    // first per division yields the winner in each. Rows without a division
    // (orphan non-member imports) are skipped so the line only lists real
    // divisions. When the site-wide "show non-members on podium" setting is
    // off (default), non-member scores are excluded from both the podium and
    // the division-winner line so a casual walk-in doesn't eclipse a paid-up
    // member on the overview card.
    $showNonMembersOnPodium = (bool) app(\App\Services\SettingsService::class)
        ->get(\App\Services\SettingsService::SHOW_NON_MEMBERS_ON_PODIUM, false);

    $podiumScores = $showPodium
        ? $match->scores->filter(fn ($s) => $showNonMembersOnPodium || $s->status !== 'non_member')
        : collect();

    $divisionWinners = $showPodium
        ? $podiumScores
            ->filter(fn ($s) => $s->division_id !== null && $s->division)
            ->groupBy('division_id')
            ->map(fn ($rows) => $rows->first())
            ->sortBy(fn ($s) => $s->division?->display_order ?? 999)
            ->values()
        : collect();
@endphp

<div {{ $attributes->merge(['class' => 'group bg-white rounded-2xl border border-stone-200 shadow-[0_1px_3px_0_rgb(0_0_0/0.04)] hover:shadow-[0_4px_12px_-2px_rgb(0_0_0/0.08)] hover:border-stone-300 transition-all duration-200 flex flex-col h-full overflow-hidden']) }}>
    @if($match->listingImageUrl())
        {{-- Bias crop toward the top so flyer chrome falls out of frame.
             Optional thin caption strip (not the flyer’s orange bar). --}}
        <a href="{{ url('/events/' . $match->id) }}"
           class="relative block overflow-hidden bg-stone-100 {{ $match->is_featured ? 'aspect-[16/9]' : 'aspect-[2.4/1]' }}"
           tabindex="-1" aria-hidden="true">
            <img src="{{ $match->listingImageUrl() }}"
                 alt=""
                 class="h-full w-full object-cover object-[center_28%] transition duration-300 group-hover:scale-[1.02]"
                 loading="lazy">
            @if($match->listingCaption())
                <span class="pointer-events-none absolute inset-x-0 bottom-0 bg-stone-950/50 px-3 py-1.5 backdrop-blur-[2px]">
                    <span class="block text-[10px] font-semibold uppercase tracking-[0.14em] text-white/90">
                        {{ $match->listingCaption() }}
                    </span>
                </span>
            @else
                <span class="pointer-events-none absolute inset-x-0 bottom-0 h-10 bg-gradient-to-t from-white/80 to-transparent" aria-hidden="true"></span>
            @endif
        </a>
    @endif
    {{-- Card body --}}
    <div class="p-5 flex flex-col flex-1">
        {{-- Top row: date badge + urgency cue --}}
        <div class="flex items-start justify-between gap-3 mb-3">
            <x-date-badge :date="$match->match_date" :end-date="$match->match_end_date" :compact="true" />

            <div class="flex flex-col items-end gap-1.5">
                @if($match->is_featured)
                    <span class="bg-amber-50 text-amber-700 rounded-md px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider ring-1 ring-inset ring-amber-600/20">Featured</span>
                @endif
                @if($daysAway !== null && $daysAway <= 14 && $daysAway >= 0)
                    <span class="text-[10px] font-bold uppercase tracking-wider {{ $daysAway <= 3 ? 'text-red-600' : 'text-amber-600' }}">
                        {{ $daysAway === 0 ? 'Today' : ($daysAway === 1 ? 'Tomorrow' : $daysAway . 'd away') }}
                    </span>
                @endif
            </div>
        </div>

        {{-- Title --}}
        <a href="{{ url('/events/' . $match->id) }}"
           class="font-semibold text-stone-900 group-hover:text-emerald-800 transition leading-snug line-clamp-2 mb-2">
            {{ $match->name }}
        </a>

        {{-- Venue + Location --}}
        <div class="space-y-1 text-sm mb-3">
            @if($match->venue_name)
                <div class="flex items-center gap-1.5 text-stone-700">
                    <svg class="size-3.5 text-stone-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 0 1 15 0Z" /></svg>
                    <span class="truncate font-medium">{{ $match->venue_name }}</span>
                </div>
            @endif
            @if($match->location_display)
                <div class="flex items-center gap-1.5 text-stone-500">
                    <svg class="size-3.5 text-stone-300 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6.75V15m6-6v8.25m.503 3.498 4.875-2.437c.381-.19.622-.58.622-1.006V4.82c0-.836-.88-1.38-1.628-1.006l-3.869 1.934c-.317.159-.69.159-1.006 0L9.503 3.252a1.125 1.125 0 0 0-1.006 0L3.622 5.689C3.24 5.88 3 6.27 3 6.695V19.18c0 .836.88 1.38 1.628 1.006l3.869-1.934c.317-.159.69-.159 1.006 0l4.994 2.497c.317.158.69.158 1.006 0Z" /></svg>
                    <span class="truncate">{{ $match->location_display }}</span>
                </div>
            @elseif(!$match->venue_name)
                <div class="flex items-center gap-1.5 text-stone-400">
                    <svg class="size-3.5 text-stone-300 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 0 1 15 0Z" /></svg>
                    <span>Venue TBC</span>
                </div>
            @endif
            {{-- Match Director --}}
            @if($match->director_name)
                <div class="flex items-center gap-1.5 text-stone-500">
                    <svg class="size-3.5 text-stone-300 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" /></svg>
                    <span class="truncate">MD: {{ $match->director_name }}</span>
                </div>
            @endif
        </div>

        {{-- Tag row --}}
        <div class="flex flex-wrap gap-1.5 mb-4">
            <x-discipline-chip :discipline="$match->match_type" />
            <x-level-chip :level="$match->series_level" :match-name="$match->name" />
            @if($match->status !== 'completed')
                <x-status-chip :status="$regStatus" :close-date="$match->registration_close_date" />
            @else
                <x-status-chip status="completed" />
            @endif
        </div>

        {{-- Podium preview for past matches --}}
        @if($showPodium && $match->status === 'completed' && $podiumScores->isNotEmpty())
            <div class="border-t border-stone-100 pt-3 mb-3">
                <p class="text-[10px] font-bold uppercase tracking-wider text-stone-400 mb-2">Podium</p>
                <div class="space-y-1.5">
                    @foreach($podiumScores->take(3) as $score)
                        @php $medals = ['text-amber-500', 'text-stone-400', 'text-amber-700']; @endphp
                        {{-- Use $loop->iteration so the podium always numbers 1/2/3 even
                             when scores were imported without a placement column set. --}}
                        <div class="flex items-center gap-2.5">
                            <span class="text-xs font-bold w-4 text-right {{ $medals[$loop->index] ?? 'text-stone-300' }}">{{ $loop->iteration }}</span>
                            <span class="text-xs text-stone-700 font-medium truncate flex-1">{{ $score->shooter_name }}</span>
                            {{-- Phase 2.3: PRS and PR22 are impact-count disciplines; render as integer. --}}
                            <span class="text-[11px] text-stone-400 font-medium tabular-nums">{{ \App\Support\ScoreFormat::format($score->raw_score, $match->match_type, $match->series) }}</span>
                        </div>
                    @endforeach
                </div>

                {{-- Phase 2.4: compact "Division winners" line underneath the overall podium.
                     Only renders when at least one division has a winner, so matches with
                     no division data (legacy imports) still look clean. --}}
                @if($divisionWinners->isNotEmpty())
                    <div class="mt-3 pt-3 border-t border-dashed border-stone-100">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-stone-400 mb-1.5">Division winners</p>
                        <ul class="space-y-1 text-[11px] text-stone-500">
                            @foreach($divisionWinners as $winner)
                                <li class="flex items-center gap-2">
                                    <span class="font-semibold text-stone-700 truncate">{{ $winner->division?->name }}:</span>
                                    <span class="truncate flex-1">{{ $winner->shooter_name }}</span>
                                    <span class="tabular-nums text-stone-400">{{ \App\Support\ScoreFormat::format($winner->raw_score, $match->match_type, $match->series) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif

        {{-- Phase 2.5: when this card is a 2-day national that generated a Day-1
             provincial sibling, surface the paired event so the viewer knows the
             scores feed two different leaderboards. Linked, not duplicated. --}}
        @if($match->provincialDay1Match)
            <div class="mb-3 flex items-center gap-2 rounded-md bg-violet-50/60 px-2.5 py-1.5 text-[11px] text-violet-700 ring-1 ring-inset ring-violet-200">
                <svg class="size-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244" />
                </svg>
                <span class="truncate">
                    Day 1 also counts as
                    <a href="{{ url('/events/'.$match->provincialDay1Match->id) }}" class="font-semibold underline underline-offset-2 hover:text-violet-900">
                        {{ $match->provincialDay1Match->name }}
                    </a>
                </span>
            </div>
        @endif

        {{-- Entry count (confirmed + pending); progress bar only when a cap is set.
             Only shown while entries are actively being taken — a pre-open or
             closed match surfaces its status in the CTA area instead. --}}
        @if($showEntryCount)
            @php
                $filled = $match->confirmedRegistrationCount();
                $hasCap = (bool) $match->max_competitors;
                $pct = $hasCap ? min(100, round(($filled / $match->max_competitors) * 100)) : null;
            @endphp
            <div class="mb-3">
                <div class="flex items-center justify-between text-[11px] text-stone-400 mb-1">
                    <span>
                        @if($hasCap)
                            {{ $filled }}/{{ $match->max_competitors }} entries
                        @else
                            {{ $filled }} {{ \Illuminate\Support\Str::plural('entry', $filled) }}
                        @endif
                    </span>
                    @if($match->available_slots !== null && $match->available_slots <= 5 && $match->available_slots > 0)
                        <span class="text-red-500 font-semibold">{{ $match->available_slots }} left</span>
                    @endif
                </div>
                @if($hasCap)
                    <div class="h-1.5 bg-stone-100 rounded-full overflow-hidden">
                        <div class="h-full rounded-full transition-all duration-500 {{ $pct >= 90 ? 'bg-red-500' : ($pct >= 70 ? 'bg-amber-500' : 'bg-emerald-500') }}" style="width: {{ $pct }}%"></div>
                    </div>
                @endif
            </div>
        @endif

        {{-- Spacer to push CTA to bottom --}}
        <div class="mt-auto"></div>

        {{-- Pricing --}}
        @if($match->status !== 'completed' && $regStatus !== 'closed' && $match->active_member_fee > 0)
            @php
                // Club and provincial matches advertise the match-director-set
                // club price (or the member fee when no club price is set)
                // instead of the surcharge-inflated non-member fee.
                $showClubEntry = $match->supportsClubEntry();
                $clubEntryFee = $showClubEntry
                    ? ($match->club_entry_fee !== null
                        ? (float) $match->club_entry_fee
                        : (float) $match->active_member_fee)
                    : null;
            @endphp
            <div class="flex items-center gap-3 text-xs text-stone-500 mb-3">
                <span>Member <strong class="text-emerald-700">R{{ number_format($match->active_member_fee, 0) }}</strong></span>
                @if($showClubEntry && $clubEntryFee > 0 && $clubEntryFee != (float) $match->active_member_fee)
                    <span class="text-stone-300">|</span>
                    <span>Club entry <strong class="text-stone-700">R{{ number_format($clubEntryFee, 0) }}</strong></span>
                @elseif(! $showClubEntry && $match->non_member_fee > 0 && $match->non_member_fee != $match->active_member_fee)
                    <span class="text-stone-300">|</span>
                    <span>Non-member <strong class="text-stone-700">R{{ number_format($match->non_member_fee, 0) }}</strong></span>
                @endif
            </div>
        @endif

        {{-- CTA row. One authoritative state per card: an action button when
             the shooter can do something (enter, join waitlist, view entry,
             view results, live scores), otherwise a quiet line that says
             what's happening without duplicating the status chip above. --}}
        <div class="flex items-center gap-2">
            @if($userReg)
                <a href="{{ route('registrations.show', $userReg) }}"
                   class="flex-1 text-center px-4 py-2 rounded-xl bg-emerald-50 text-emerald-700 text-sm font-semibold ring-1 ring-inset ring-emerald-200 hover:bg-emerald-100 transition">
                    View My Entry
                </a>
            @elseif($regStatus === 'open')
                <a href="{{ auth()->check() ? url('/events/' . $match->id . '/register') : route('login', ['redirect' => url('/events/' . $match->id . '/register')]) }}"
                   class="flex-1 text-center px-4 py-2 rounded-xl bg-emerald-700 text-white text-sm font-semibold hover:bg-emerald-800 transition shadow-sm">
                    Enter match
                </a>
            @elseif($regStatus === 'waitlist')
                <a href="{{ auth()->check() ? url('/events/' . $match->id . '/register') : route('login') }}"
                   class="flex-1 text-center px-4 py-2 rounded-xl bg-amber-50 text-amber-700 text-sm font-semibold ring-1 ring-inset ring-amber-200 hover:bg-amber-100 transition">
                    Join waitlist
                </a>
            @elseif($match->isDueForImpactLiveSync())
                <a href="{{ url('/events/' . $match->id) }}"
                   class="flex-1 text-center px-4 py-2 rounded-xl bg-rose-50 text-rose-700 text-sm font-semibold ring-1 ring-inset ring-rose-200 hover:bg-rose-100 transition">
                    Live scores
                </a>
            @elseif($match->status === 'completed')
                <a href="{{ url('/events/' . $match->id) }}"
                   class="flex-1 text-center px-4 py-2 rounded-xl bg-stone-50 text-stone-600 text-sm font-semibold ring-1 ring-inset ring-stone-200 hover:bg-stone-100 transition">
                    View results
                </a>
            @elseif(in_array($regStatus, ['upcoming', 'setup_incomplete'], true))
                <span class="flex-1 text-center px-4 py-2 rounded-xl bg-stone-50 text-stone-500 text-sm font-medium ring-1 ring-inset ring-stone-200 cursor-default">
                    {{ $entriesOpenLine ?? 'Entries not open yet' }}
                </span>
            @elseif($regStatus === 'full')
                <span class="flex-1 text-center px-4 py-2 rounded-xl bg-stone-50 text-stone-500 text-sm font-medium ring-1 ring-inset ring-stone-200 cursor-default">
                    Full
                </span>
            @elseif($regStatus === 'cancelled')
                <span class="flex-1 text-center px-4 py-2 rounded-xl bg-stone-50 text-stone-500 text-sm font-medium ring-1 ring-inset ring-stone-200 cursor-default">
                    Cancelled
                </span>
            @else
                <span class="flex-1 text-center px-4 py-2 rounded-xl bg-stone-50 text-stone-500 text-sm font-medium ring-1 ring-inset ring-stone-200 cursor-default">
                    Entries closed
                </span>
            @endif

            @if(!$compact)
                <a href="{{ url('/events/' . $match->id) }}"
                   class="shrink-0 p-2 rounded-xl text-stone-400 hover:text-stone-700 hover:bg-stone-50 transition" title="View Details">
                    <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                </a>
            @endif
        </div>
    </div>
</div>
