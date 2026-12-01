<x-layouts.public title="Events - SAPRF" description="Browse upcoming SAPRF PRS and PR22 matches and past results. Register for events and view official scores across South Africa." current="events" sponsor-placement="landing_section">
    <div class="bg-stone-50 min-h-screen">
        {{-- Page Header --}}
        <div class="bg-white border-b border-stone-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 py-8 sm:py-10">
                <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
                    <div>
                        <h1 class="font-heading text-3xl sm:text-4xl font-bold text-stone-900 tracking-tight">Events</h1>
                        <p class="mt-1.5 text-stone-500">Browse upcoming matches and past results across the PRS and PR22 season.</p>
                    </div>
                    <div class="flex items-center gap-2 text-sm text-stone-500">
                        <span class="font-medium text-stone-900">{{ $events->total() }}</span>
                        {{ Str::plural('event', $events->total()) }} found
                    </div>
                </div>
            </div>
        </div>

        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-6">
            {{-- Tab + View Toggle Row --}}
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
                {{-- Tabs: Upcoming / Results --}}
                <div class="flex w-full rounded-xl border border-stone-200 bg-white p-1 shadow-sm sm:w-fit" role="tablist" aria-label="Event tabs">
                    <a wire:navigate href="{{ url('/events') }}?tab=upcoming&view={{ $view }}" role="tab" aria-selected="{{ $tab === 'upcoming' ? 'true' : 'false' }}"
                       class="inline-flex min-h-11 flex-1 items-center justify-center rounded-lg px-3 py-2 text-sm font-semibold transition sm:flex-none sm:min-h-0 sm:px-5 {{ $tab === 'upcoming' ? 'bg-emerald-700 text-white shadow-sm' : 'text-stone-600 hover:text-stone-900 hover:bg-stone-50' }}">
                        Upcoming
                        <span class="ml-1 inline-flex items-center justify-center rounded-full text-[10px] font-bold {{ $tab === 'upcoming' ? 'bg-emerald-600 text-emerald-50' : 'bg-stone-100 text-stone-500' }} min-w-[20px] h-5 px-1">{{ $upcomingCount }}</span>
                    </a>
                    <a wire:navigate href="{{ url('/events') }}?tab=results&view={{ $view }}&season={{ $season }}" role="tab" aria-selected="{{ $tab === 'results' ? 'true' : 'false' }}"
                       class="inline-flex min-h-11 flex-1 items-center justify-center rounded-lg px-3 py-2 text-sm font-semibold transition sm:flex-none sm:min-h-0 sm:px-5 {{ $tab === 'results' ? 'bg-emerald-700 text-white shadow-sm' : 'text-stone-600 hover:text-stone-900 hover:bg-stone-50' }}">
                        Results
                        <span class="ml-1 inline-flex items-center justify-center rounded-full text-[10px] font-bold {{ $tab === 'results' ? 'bg-emerald-600 text-emerald-50' : 'bg-stone-100 text-stone-500' }} min-w-[20px] h-5 px-1">{{ $pastCount }}</span>
                    </a>
                </div>

                {{-- View Toggle --}}
                <div class="flex w-full items-center gap-1 rounded-xl border border-stone-200 bg-white p-1 shadow-sm sm:w-fit" role="group" aria-label="View mode">
                    <a wire:navigate href="{{ request()->fullUrlWithQuery(['view' => 'list']) }}" aria-pressed="{{ $view === 'list' ? 'true' : 'false' }}"
                       class="inline-flex min-h-11 flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold transition sm:min-h-0 sm:flex-none {{ $view === 'list' ? 'bg-stone-900 text-white shadow-sm' : 'text-stone-500 hover:text-stone-700' }}">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25a2.25 2.25 0 0 1-2.25-2.25v-2.25Z" /></svg>
                        <span class="hidden sm:inline">Cards</span>
                        <span class="sr-only sm:hidden">Cards</span>
                    </a>
                    <a wire:navigate href="{{ request()->fullUrlWithQuery(['view' => 'table']) }}" aria-pressed="{{ $view === 'table' ? 'true' : 'false' }}"
                       class="inline-flex min-h-11 flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold transition sm:min-h-0 sm:flex-none {{ $view === 'table' ? 'bg-stone-900 text-white shadow-sm' : 'text-stone-500 hover:text-stone-700' }}">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3.375 19.5h17.25m-17.25 0a1.125 1.125 0 0 1-1.125-1.125M3.375 19.5h7.5c.621 0 1.125-.504 1.125-1.125m-9.75 0V5.625m0 12.75v-1.5c0-.621.504-1.125 1.125-1.125m18.375 2.625V5.625m0 12.75c0 .621-.504 1.125-1.125 1.125m1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125m0 3.75h-7.5A1.125 1.125 0 0 1 12 18.375m9.75-12.75c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125m19.5 0v1.5c0 .621-.504 1.125-1.125 1.125M2.25 5.625v1.5c0 .621.504 1.125 1.125 1.125m0 0h17.25m-17.25 0h7.5c.621 0 1.125.504 1.125 1.125M3.375 8.25c.621 0 1.125.504 1.125 1.125v1.5c0 .621-.504 1.125-1.125 1.125m17.25-3.75h-7.5c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125m-9.75 0h.008v.008h-.008v-.008Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm-.375 5.25h.008v.008h-.008v-.008Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" /></svg>
                        <span class="hidden sm:inline">Table</span>
                        <span class="sr-only sm:hidden">Table</span>
                    </a>
                    <a wire:navigate href="{{ request()->fullUrlWithQuery(['view' => 'calendar']) }}" aria-pressed="{{ $view === 'calendar' ? 'true' : 'false' }}"
                       class="inline-flex min-h-11 flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold transition sm:min-h-0 sm:flex-none {{ $view === 'calendar' ? 'bg-stone-900 text-white shadow-sm' : 'text-stone-500 hover:text-stone-700' }}">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" /></svg>
                        <span class="hidden sm:inline">Calendar</span>
                        <span class="sr-only sm:hidden">Calendar</span>
                    </a>
                </div>
            </div>

            {{-- Filter Bar --}}
            <h2 class="sr-only">Filters</h2>
            <form method="GET" action="{{ url('/events') }}" id="filterForm"
                  class="bg-white rounded-2xl border border-stone-200 shadow-sm p-4 mb-6" aria-label="Event filters">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <input type="hidden" name="view" value="{{ $view }}">
                <input type="hidden" name="sort" value="{{ $sort }}">

                <div class="flex flex-wrap items-end gap-3">
                    {{-- Discipline --}}
                    <div class="w-full sm:w-auto">
                        <label for="events_discipline" class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400 mb-1">Discipline</label>
                        <select id="events_discipline" name="discipline" onchange="document.getElementById('filterForm').submit()"
                                class="w-full min-h-11 rounded-lg border-stone-300 bg-white py-2.5 pl-3 pr-8 text-base focus:border-emerald-500 focus:ring-emerald-500 sm:min-h-0 sm:w-auto sm:py-2 sm:text-sm">
                            <option value="">All</option>
                            <option value="PRS" @selected($discipline === 'PRS')>PRS</option>
                            <option value="PR22" @selected($discipline === 'PR22')>PR22</option>
                        </select>
                    </div>

                    {{-- Match Type --}}
                    <div class="w-full sm:w-auto">
                        <label for="events_type" class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400 mb-1">Type</label>
                        <select id="events_type" name="type" onchange="document.getElementById('filterForm').submit()"
                                class="w-full min-h-11 rounded-lg border-stone-300 bg-white py-2.5 pl-3 pr-8 text-base focus:border-emerald-500 focus:ring-emerald-500 sm:min-h-0 sm:w-auto sm:py-2 sm:text-sm">
                            <option value="">All Types</option>
                            <option value="club_only" @selected($type === 'club_only')>Club only</option>
                            <option value="club_provincial" @selected($type === 'club_provincial')>Club / Provincial</option>
                            <option value="provincial" @selected($type === 'provincial')>Provincial</option>
                            <option value="national" @selected($type === 'national')>National</option>
                            <option value="final" @selected($type === 'final')>Final</option>
                            <option value="open" @selected($type === 'open')>Open</option>
                        </select>
                    </div>

                    {{-- Province --}}
                    <div class="w-full sm:w-auto">
                        <label for="events_province" class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400 mb-1">Province</label>
                        <select id="events_province" name="province_id" onchange="document.getElementById('filterForm').submit()"
                                class="w-full min-h-11 rounded-lg border-stone-300 bg-white py-2.5 pl-3 pr-8 text-base focus:border-emerald-500 focus:ring-emerald-500 sm:min-h-0 sm:w-auto sm:py-2 sm:text-sm">
                            <option value="">All Provinces</option>
                            @foreach($provinces as $p)
                                <option value="{{ $p->id }}" @selected($provinceId == $p->id)>{{ $p->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if($tab === 'upcoming')
                        {{-- Date Range --}}
                        <div class="w-full sm:w-auto">
                            <label for="events_date_range" class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400 mb-1">When</label>
                            <select id="events_date_range" name="date_range" onchange="document.getElementById('filterForm').submit()"
                                    class="w-full min-h-11 rounded-lg border-stone-300 bg-white py-2.5 pl-3 pr-8 text-base focus:border-emerald-500 focus:ring-emerald-500 sm:min-h-0 sm:w-auto sm:py-2 sm:text-sm">
                                <option value="">All Upcoming</option>
                                <option value="this_month" @selected($dateRange === 'this_month')>This Month</option>
                                <option value="next_3_months" @selected($dateRange === 'next_3_months')>Next 3 Months</option>
                            </select>
                        </div>
                    @else
                        {{-- Season --}}
                        <div class="w-full sm:w-auto">
                            <label for="events_season" class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400 mb-1">Season</label>
                            <select id="events_season" name="season" onchange="document.getElementById('filterForm').submit()"
                                    class="w-full min-h-11 rounded-lg border-stone-300 bg-white py-2.5 pl-3 pr-8 text-base focus:border-emerald-500 focus:ring-emerald-500 sm:min-h-0 sm:w-auto sm:py-2 sm:text-sm">
                                @foreach($seasons as $s)
                                    <option value="{{ $s }}" @selected($season === $s)>{{ $s }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    {{-- Search --}}
                    <div class="flex-1 min-w-[200px]">
                        <label for="events_search" class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400 mb-1">Search</label>
                        <div class="relative">
                            <input type="search" id="events_search" name="search" value="{{ $search }}" placeholder="Event name, venue, city..."
                                   class="w-full min-h-11 rounded-lg border-stone-300 bg-white py-2.5 pl-9 pr-3 text-base focus:border-emerald-500 focus:ring-emerald-500 sm:min-h-0 sm:py-2 sm:text-sm">
                            <svg class="absolute left-3 top-1/2 -translate-y-1/2 size-4 text-stone-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                        </div>
                    </div>

                    {{-- Sort --}}
                    <div class="w-full sm:w-auto">
                        <label for="events_sort" class="block text-[11px] font-semibold uppercase tracking-wider text-stone-400 mb-1">Sort</label>
                        <select id="events_sort" name="sort" onchange="document.getElementById('filterForm').submit()"
                                class="w-full min-h-11 rounded-lg border-stone-300 bg-white py-2.5 pl-3 pr-8 text-base focus:border-emerald-500 focus:ring-emerald-500 sm:min-h-0 sm:w-auto sm:py-2 sm:text-sm">
                            <option value="date_asc" @selected($sort === 'date_asc')>Date (earliest)</option>
                            <option value="date_desc" @selected($sort === 'date_desc')>Date (latest)</option>
                            <option value="province" @selected($sort === 'province')>Province</option>
                            @if($tab === 'upcoming')
                                <option value="closing_soon" @selected($sort === 'closing_soon')>Closing soon</option>
                            @endif
                        </select>
                    </div>

                    <button type="submit" class="min-h-11 w-full rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-800 sm:min-h-0 sm:w-auto">
                        Filter
                    </button>

                    @if(!empty($activeFilters))
                        <a wire:navigate href="{{ url('/events') }}?tab={{ $tab }}&view={{ $view }}"
                           class="rounded-lg px-3 py-2 text-sm font-medium text-stone-500 hover:text-stone-700 hover:bg-stone-50 transition">
                            Clear all
                        </a>
                    @endif
                </div>

                {{-- Active filter pills --}}
                @if(!empty($activeFilters))
                    <div class="flex flex-wrap gap-2 mt-3 pt-3 border-t border-stone-100">
                        @foreach($activeFilters as $key => $value)
                            @php
                                $removeParams = request()->except([$key]);
                                $label = match($key) {
                                    'discipline' => $value,
                                    'type' => ucfirst($value),
                                    'province_id' => $provinces->firstWhere('id', $value)?->name ?? $value,
                                    'status' => ucfirst($value),
                                    'date_range' => str_replace('_', ' ', ucfirst($value)),
                                    'search' => '"' . $value . '"',
                                    default => $value,
                                };
                            @endphp
                            <a wire:navigate href="{{ url('/events') }}?{{ http_build_query($removeParams) }}"
                               class="inline-flex items-center gap-1 rounded-full bg-emerald-50 text-emerald-700 px-3 py-1 text-xs font-medium ring-1 ring-inset ring-emerald-200 hover:bg-emerald-100 transition">
                                {{ $label }}
                                <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                            </a>
                        @endforeach
                    </div>
                @endif
            </form>

            {{-- Content Area --}}
            <h2 class="sr-only">{{ $tab === 'upcoming' ? 'Upcoming events' : 'Past results' }}</h2>
            @if($view === 'calendar')
                {{-- Calendar View --}}
                <x-events-calendar :discipline="$discipline" :province-id="$provinceId" :type="$type" />
            @elseif($view === 'table')
                {{-- Table View --}}
                @if($events->isEmpty())
                    <div class="text-center py-20">
                        <div class="inline-flex items-center justify-center size-16 rounded-2xl bg-stone-100 mb-4">
                            <svg class="size-8 text-stone-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" /></svg>
                        </div>
                        <h3 class="text-lg font-semibold text-stone-700">No events found</h3>
                        <p class="mt-1 text-sm text-stone-400">
                            @if(!empty($activeFilters))Try adjusting your filters.@else Check back soon for new events.@endif
                        </p>
                    </div>
                @else
                    @php
                        // Only show the Spots column if at least one event on this page has capacity set.
                        $showSpotsColumn = $events->getCollection()->contains(fn($m) => (int) $m->max_competitors > 0);
                    @endphp
                    <div class="rounded-2xl border border-stone-200 bg-white shadow-sm overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-stone-50 border-b border-stone-200">
                                    <tr>
                                        <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-stone-500">Date</th>
                                        <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-stone-500">Match</th>
                                        <th class="hidden px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-stone-500 sm:table-cell">Discipline</th>
                                        <th class="hidden px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-stone-500 md:table-cell">Type</th>
                                        <th class="hidden px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-stone-500 sm:table-cell">Province</th>
                                        <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-stone-500 hidden lg:table-cell">Venue</th>
                                        @if($showSpotsColumn)
                                            <th class="px-4 py-3 text-right text-[11px] font-semibold uppercase tracking-wider text-stone-500 hidden md:table-cell">Spots</th>
                                        @endif
                                        <th class="hidden px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-stone-500 sm:table-cell">Status</th>
                                        <th class="px-4 py-3 text-right text-[11px] font-semibold uppercase tracking-wider text-stone-500"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-stone-100">
                                    @foreach($events as $match)
                                        <tr class="hover:bg-stone-50 transition-colors">
                                            <td class="whitespace-nowrap px-3 py-3 font-medium text-stone-900 sm:px-4">
                                                <span class="sm:hidden">{{ $match->match_date?->format('d M') ?? '—' }}</span>
                                                <span class="hidden sm:inline">{{ $match->match_date?->format('d M Y') ?? '—' }}</span>
                                            </td>
                                            <td class="max-w-[9rem] px-3 py-3 sm:max-w-none sm:px-4">
                                                <a href="{{ url('/events/' . $match->id) }}" class="block truncate font-semibold text-stone-900 hover:text-emerald-700 sm:whitespace-normal">{{ $match->name }}</a>
                                                <p class="mt-0.5 truncate text-[11px] text-stone-400 sm:hidden">{{ $match->match_type }} · {{ $match->province?->abbreviation ?? '—' }}</p>
                                            </td>
                                            <td class="hidden px-4 py-3 sm:table-cell">
                                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset {{ $match->match_type === 'PRS' ? 'bg-emerald-100 text-emerald-800 ring-emerald-600/20' : 'bg-sky-100 text-sky-800 ring-sky-600/20' }}">
                                                    {{ $match->match_type }}
                                                </span>
                                            </td>
                                            <td class="hidden px-4 py-3 capitalize text-stone-600 md:table-cell">{{ $match->series_level ?? '—' }}</td>
                                            <td class="hidden px-4 py-3 text-stone-600 sm:table-cell">{{ $match->province?->abbreviation ?? '—' }}</td>
                                            <td class="px-4 py-3 text-stone-600 hidden lg:table-cell">
                                                {{-- Phase 2.6: coalesce venue → city → venue_location, treating empty strings
                                                     as missing so "" never slips through to render as a blank cell. --}}
                                                @php
                                                    $venueCell = collect([$match->venue_name, $match->city, $match->venue_location])
                                                        ->map(fn ($v) => is_string($v) ? trim($v) : $v)
                                                        ->first(fn ($v) => filled($v));
                                                @endphp
                                                <div class="max-w-[200px] truncate">{{ $venueCell ?: '—' }}</div>
                                            </td>
                                            @if($showSpotsColumn)
                                                <td class="px-4 py-3 text-right whitespace-nowrap hidden md:table-cell">
                                                    {{-- The entry count only means something while entries
                                                         are being taken. Suppress it for pre-open rows so
                                                         the table matches the card. --}}
                                                    @if(in_array($match->registration_status, ['upcoming', 'setup_incomplete'], true))
                                                        <span class="font-mono text-stone-300">—</span>
                                                    @elseif($match->max_competitors)
                                                        <span class="font-mono text-stone-700">{{ $match->confirmedRegistrationCount() }}/{{ $match->max_competitors }}</span>
                                                    @else
                                                        <span class="font-mono text-stone-700">{{ $match->confirmedRegistrationCount() }}</span>
                                                    @endif
                                                </td>
                                            @endif
                                            <td class="hidden px-4 py-3 sm:table-cell">
                                                {{-- Use the same registration-status chip the cards render, so
                                                     the Table and Cards views don't disagree about whether a
                                                     match is open, pre-open, closed, or completed. --}}
                                                @if($match->status !== 'completed')
                                                    <x-status-chip :status="$match->registration_status" :close-date="$match->registration_close_date" />
                                                @else
                                                    <x-status-chip status="completed" />
                                                @endif
                                            </td>
                                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                                <a href="{{ url('/events/' . $match->id) }}" class="text-emerald-700 hover:text-emerald-900 font-semibold text-xs">
                                                    {{ $match->registration_status === 'open' ? 'Enter' : 'View' }} &rarr;
                                                </a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="mt-8">
                        {{ $events->links() }}
                    </div>
                @endif
            @else
                {{-- Card Grid View --}}
                @if($events->isEmpty())
                    <div class="text-center py-20">
                        <div class="inline-flex items-center justify-center size-16 rounded-2xl bg-stone-100 mb-4">
                            <svg class="size-8 text-stone-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" /></svg>
                        </div>
                        <h3 class="text-lg font-semibold text-stone-700">No events found</h3>
                        <p class="mt-1 text-sm text-stone-400">
                            @if(!empty($activeFilters))
                                Try adjusting your filters.
                            @else
                                Check back soon for new events.
                            @endif
                        </p>
                    </div>
                @else
                    <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
                        @foreach($events as $match)
                            <x-event-card
                                :match="$match"
                                :showPodium="$tab === 'results'" />
                        @endforeach
                    </div>

                    <div class="mt-8">
                        {{ $events->links() }}
                    </div>
                @endif
            @endif
        </div>
    </div>

</x-layouts.public>
