@php
    $participation = $page['participation'];
    $profileUrl = auth()->check() ? route('rifle-configurations.index') : route('login');
    $profileLabel = auth()->check() ? 'Update my profile' : 'Log in to update my profile';
@endphp

<x-layouts.public
    forcePublic
    :title="($page['year'] ? $page['year'].' Season Insights' : 'Season Insights').' - SAPRF'"
    description="Participation and member-reported equipment statistics for the SAPRF competition season."
    current="season"
    :canonical="$page['year'] ? route('season.equipment.year', $page['year']) : route('season.equipment')"
>
    <div class="bg-stone-50 min-h-screen text-stone-900">
        <p class="border-b border-amber-200 bg-amber-50 py-1.5 text-center text-xs text-amber-950">
            Development preview. The public season page is unchanged.
        </p>

        @if(! $page['year'])
            <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6">
                <p class="text-stone-600">No scored season is on the books yet.</p>
            </div>
        @else
            <div
                class="mx-auto max-w-7xl px-4 pb-16 sm:px-6"
                x-data="{
                    discipline: 'centrefire',
                    population: 'all',
                    showEmpty: {{ $page['show_empty'] ? 'true' : 'false' }},
                    current: 'overview',
                    coverage: {
                        centrefire: { all: {{ (int) $page['groups']['centrefire']['shared'] }}, top: {{ (int) $page['groups']['centrefire_top']['shared'] }} },
                        rimfire: { all: {{ (int) $page['groups']['rimfire']['shared'] }}, top: {{ (int) $page['groups']['rimfire_top']['shared'] }} },
                    },
                    init() {
                        const observer = new IntersectionObserver((entries) => {
                            entries.forEach((entry) => {
                                if (entry.isIntersecting) this.current = entry.target.id;
                            });
                        }, { rootMargin: '-20% 0px -65% 0px' });
                        ['overview', 'participation', 'equipment', 'methodology'].forEach((id) => {
                            const el = document.getElementById(id);
                            if (el) observer.observe(el);
                        });
                    },
                }"
            >
                <div id="overview" class="scroll-mt-24 pt-6">
                    <nav aria-label="Breadcrumb" class="text-sm text-stone-500">
                        <a href="{{ route('home') }}" class="hover:text-stone-800">Home</a>
                        <span aria-hidden="true"> / </span>
                        <a href="{{ route('season.equipment') }}" class="hover:text-stone-800">Season</a>
                        <span aria-hidden="true"> / </span>
                        <span class="text-stone-700">{{ $page['year'] }}</span>
                    </nav>

                    <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-emerald-700">Season report</p>
                            <h1 class="mt-1 font-heading text-3xl font-bold tracking-tight text-stone-900">{{ $page['year'] }} Season Insights</h1>
                            <p class="mt-1 max-w-2xl text-sm text-stone-500">Participation and member-reported equipment statistics.</p>
                        </div>
                        <div class="flex flex-wrap gap-2" aria-label="Season">
                            @foreach($page['years'] as $seasonYear)
                                <a href="{{ route('season.preview.year', $seasonYear) }}"
                                   @class([
                                       'inline-flex min-h-11 items-center rounded-md border px-4 text-sm font-semibold',
                                       'border-emerald-700 bg-emerald-700 text-white' => $seasonYear === $page['year'],
                                       'border-stone-200 bg-white text-stone-800 hover:bg-stone-50' => $seasonYear !== $page['year'],
                                   ])
                                   @if($seasonYear === $page['year']) aria-current="page" @endif>
                                    {{ $seasonYear }}
                                </a>
                            @endforeach
                        </div>
                    </div>

                    <dl class="mt-6 grid grid-cols-2 overflow-hidden rounded-xl border border-stone-200 bg-white lg:grid-cols-4">
                        @foreach([
                            'unique' => 'Unique competitors',
                            'centrefire' => 'Centrefire',
                            'rimfire' => 'Rimfire',
                            'both' => 'Both disciplines',
                        ] as $stat => $label)
                            <div @class([
                                'border-stone-200 px-4 py-4 sm:px-5',
                                'border-r border-b lg:border-b-0' => $stat === 'unique',
                                'border-b lg:border-r lg:border-b-0' => $stat === 'centrefire',
                                'border-r lg:border-r' => $stat === 'rimfire',
                            ])>
                                <dd class="font-heading text-3xl font-bold leading-none tracking-tight text-stone-900" data-stat="{{ $stat }}">{{ number_format($participation[$stat]) }}</dd>
                                <dt class="mt-1 text-sm text-stone-500">{{ $label }}</dt>
                            </div>
                        @endforeach
                    </dl>
                </div>

                <nav aria-label="On this page" class="sticky top-16 z-40 -mx-4 mt-6 border-b border-stone-200 bg-stone-50/95 px-4 backdrop-blur sm:-mx-6 sm:px-6">
                    <div class="flex gap-6 overflow-x-auto">
                        @foreach(['overview' => 'Overview', 'participation' => 'Participation', 'equipment' => 'Equipment', 'methodology' => 'Methodology'] as $id => $label)
                            <a href="#{{ $id }}"
                               class="shrink-0 border-b-2 py-3 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700"
                               :class="current === '{{ $id }}' ? 'border-emerald-700 text-emerald-800' : 'border-transparent text-stone-500 hover:text-stone-800'">
                                {{ $label }}
                            </a>
                        @endforeach
                    </div>
                </nav>

                <section id="participation" class="scroll-mt-24 pt-8">
                    <h2 class="font-heading text-2xl font-bold text-stone-900">Participation overview</h2>
                    <p class="mt-1 text-sm text-stone-500">Competitors with a scored {{ $page['year'] }} PRS or PR22 match.</p>

                    @php
                        $unique = max(1, (int) $participation['unique']);
                        $centrefireOnly = max(0, $participation['centrefire'] - $participation['both']);
                        $rimfireOnly = max(0, $participation['rimfire'] - $participation['both']);
                        $share = fn (int $count) => $participation['unique'] === 0 ? 0 : round($count / $unique * 100, 2);
                    @endphp

                    <div class="mt-4 grid gap-4 lg:grid-cols-2">
                        <div class="rounded-xl border border-stone-200 bg-white p-5">
                            <h3 class="text-sm font-semibold text-stone-900">Discipline participation</h3>
                            <div class="mt-4 flex items-baseline justify-between gap-3 text-sm">
                                <span>Centrefire</span>
                                <span class="font-semibold tabular-nums">{{ number_format($participation['centrefire']) }} / {{ number_format($participation['unique']) }}</span>
                            </div>
                            <div class="mt-1.5 h-2 rounded-sm bg-stone-100" role="img" aria-label="Centrefire {{ $participation['centrefire'] }} of {{ $participation['unique'] }} unique competitors">
                                <div class="h-2 rounded-sm bg-emerald-700" style="width: {{ $share($participation['centrefire']) }}%"></div>
                            </div>
                            <div class="mt-4 flex items-baseline justify-between gap-3 text-sm">
                                <span>Rimfire</span>
                                <span class="font-semibold tabular-nums">{{ number_format($participation['rimfire']) }} / {{ number_format($participation['unique']) }}</span>
                            </div>
                            <div class="mt-1.5 h-2 rounded-sm bg-stone-100" role="img" aria-label="Rimfire {{ $participation['rimfire'] }} of {{ $participation['unique'] }} unique competitors">
                                <div class="h-2 rounded-sm bg-emerald-400" style="width: {{ $share($participation['rimfire']) }}%"></div>
                            </div>
                            <p class="mt-3 text-xs text-stone-500">Competitors may participate in both disciplines.</p>
                        </div>

                        <div class="rounded-xl border border-stone-200 bg-white p-5">
                            <h3 class="text-sm font-semibold text-stone-900">Unique competitor breakdown</h3>
                            <div class="mt-5 flex h-5 overflow-hidden rounded-sm" role="img" aria-label="Centrefire only {{ $centrefireOnly }}, rimfire only {{ $rimfireOnly }}, both {{ $participation['both'] }}">
                                <div class="bg-emerald-700" style="width: {{ $share($centrefireOnly) }}%"></div>
                                <div class="bg-emerald-300" style="width: {{ $share($rimfireOnly) }}%"></div>
                                <div class="bg-stone-300" style="width: {{ $share($participation['both']) }}%"></div>
                            </div>
                            <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-stone-600">
                                <li class="inline-flex items-center gap-1.5"><span class="size-2 bg-emerald-700" aria-hidden="true"></span>Centrefire only · {{ number_format($centrefireOnly) }}</li>
                                <li class="inline-flex items-center gap-1.5"><span class="size-2 bg-emerald-300" aria-hidden="true"></span>Rimfire only · {{ number_format($rimfireOnly) }}</li>
                                <li class="inline-flex items-center gap-1.5"><span class="size-2 bg-stone-300" aria-hidden="true"></span>Both · {{ number_format($participation['both']) }}</li>
                            </ul>
                        </div>
                    </div>
                </section>

                <section id="equipment" class="scroll-mt-24 pt-8">
                    <h2 class="font-heading text-2xl font-bold text-stone-900">Equipment insights</h2>
                    <p class="mt-1 text-sm text-stone-500">Voluntary profile responses, by discipline and population.</p>

                    <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                        <div class="inline-flex overflow-hidden rounded-md border border-stone-200 bg-white" role="group" aria-label="Discipline">
                            <button type="button" @click="discipline = 'centrefire'" :aria-pressed="discipline === 'centrefire' ? 'true' : 'false'"
                                    :class="discipline === 'centrefire' ? 'bg-emerald-700 text-white' : 'bg-white text-stone-700'"
                                    class="px-4 py-2 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700">Centrefire</button>
                            <button type="button" @click="discipline = 'rimfire'" :aria-pressed="discipline === 'rimfire' ? 'true' : 'false'"
                                    :class="discipline === 'rimfire' ? 'bg-emerald-700 text-white' : 'bg-white text-stone-700'"
                                    class="border-l border-stone-200 px-4 py-2 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700">Rimfire</button>
                        </div>
                        <div class="inline-flex overflow-hidden rounded-md border border-stone-200 bg-white" role="group" aria-label="Population">
                            <button type="button" @click="population = 'all'" :aria-pressed="population === 'all' ? 'true' : 'false'"
                                    :class="population === 'all' ? 'bg-emerald-700 text-white' : 'bg-white text-stone-700'"
                                    class="px-4 py-2 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700">All competitors</button>
                            <button type="button" @click="population = 'top'" :aria-pressed="population === 'top' ? 'true' : 'false'"
                                    :class="population === 'top' ? 'bg-emerald-700 text-white' : 'bg-white text-stone-700'"
                                    class="border-l border-stone-200 px-4 py-2 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700">Top 10</button>
                        </div>
                    </div>

                    @foreach([
                        'centrefire' => ['all' => 'centrefire', 'top' => 'centrefire_top'],
                        'rimfire' => ['all' => 'rimfire', 'top' => 'rimfire_top'],
                    ] as $discipline => $populations)
                        @foreach($populations as $population => $groupKey)
                            @php
                                $group = $page['groups'][$groupKey];
                                $covered = (int) $group['shared'];
                                $eligible = (int) $group['size'];
                                $coverage = $eligible > 0 ? round($covered / $eligible * 100, 1) : 0;
                            @endphp
                            <div class="mt-4 flex flex-col gap-4 rounded-md border border-emerald-100 bg-emerald-50/60 p-4 sm:flex-row sm:items-center sm:justify-between"
                                 x-show="discipline === '{{ $discipline }}' && population === '{{ $population }}'"
                                 @if(! ($discipline === 'centrefire' && $population === 'all')) x-cloak @endif>
                                <div>
                                    <p class="text-sm font-semibold text-stone-900">Profile coverage</p>
                                    @if(! $group['published'])
                                        <p class="mt-1 text-sm text-stone-600">Standings are not published yet.</p>
                                    @else
                                        <p class="mt-1 text-sm text-stone-700">{{ number_format($covered) }} of {{ number_format($eligible) }} competitors listed a public rifle · {{ number_format($coverage, 1) }}%</p>
                                        <div class="mt-2 h-2 max-w-lg rounded-sm bg-white" role="img" aria-label="{{ $covered }} of {{ $eligible }} listed a public rifle">
                                            <div class="h-2 rounded-sm bg-emerald-700" style="width: {{ min(100, $coverage) }}%"></div>
                                        </div>
                                    @endif
                                    <p class="mt-2 text-xs text-stone-500">Voluntary responses are not representative of the entire field. Each category counts only the people who filled that field.</p>
                                </div>
                                <a href="{{ $profileUrl }}" class="inline-flex shrink-0 items-center justify-center rounded-md bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700">{{ $profileLabel }}</a>
                            </div>
                        @endforeach
                    @endforeach

                    <div class="mt-4 grid gap-4 lg:grid-cols-2">
                        @foreach($page['lines'] as $line)
                            @php
                                $flags = [];
                                foreach (['centrefire' => ['all' => 'centrefire', 'top' => 'centrefire_top'], 'rimfire' => ['all' => 'rimfire', 'top' => 'rimfire_top']] as $discipline => $populations) {
                                    foreach ($populations as $population => $groupKey) {
                                        $block = $line['groups'][$groupKey];
                                        $flags[$discipline.($population === 'top' ? 'Top' : 'All')] = $block['rows'] !== []
                                            ? '1'
                                            : ($page['groups'][$groupKey]['published'] ? '0' : 'x');
                                    }
                                }
                            @endphp
                            <article
                                class="rounded-xl border border-stone-200 bg-white p-5"
                                data-line="{{ $line['key'] }}"
                                data-centrefire-all="{{ $flags['centrefireAll'] }}"
                                data-centrefire-top="{{ $flags['centrefireTop'] }}"
                                data-rimfire-all="{{ $flags['rimfireAll'] }}"
                                data-rimfire-top="{{ $flags['rimfireTop'] }}"
                                x-show="$el.dataset[discipline + (population === 'top' ? 'Top' : 'All')] === '1' || (showEmpty && $el.dataset[discipline + (population === 'top' ? 'Top' : 'All')] === '0')"
                                @if(! $line['filled']) x-cloak @endif
                            >
                                <h3 class="font-heading text-lg font-bold text-stone-900">{{ $line['label'] }}</h3>
                                @foreach(['centrefire' => ['all' => 'centrefire', 'top' => 'centrefire_top'], 'rimfire' => ['all' => 'rimfire', 'top' => 'rimfire_top']] as $discipline => $populations)
                                    @foreach($populations as $population => $groupKey)
                                        @php
                                            $group = $page['groups'][$groupKey];
                                            $block = $line['groups'][$groupKey];
                                            $max = $block['rows'] === [] ? 1 : max(array_column($block['rows'], 'count'));
                                        @endphp
                                        <div data-group="{{ $groupKey }}"
                                             x-show="discipline === '{{ $discipline }}' && population === '{{ $population }}'"
                                             @if(! ($discipline === 'centrefire' && $population === 'all')) x-cloak @endif>
                                            @if(! $group['published'])
                                                <p class="mt-3 text-sm text-stone-500">Standings are not published yet.</p>
                                            @elseif($block['rows'] === [])
                                                <p class="mt-3 text-sm text-stone-500">Nothing listed.</p>
                                            @else
                                                <p class="mt-1 text-xs text-stone-500">{{ number_format($block['shared']) }} of {{ number_format($block['size']) }} listed this</p>
                                                <ol class="mt-4 space-y-3">
                                                    @foreach($block['rows'] as $index => $row)
                                                        @php $percent = $block['shared'] > 0 ? round($row['count'] / $block['shared'] * 100) : 0; @endphp
                                                        <li class="flex items-center gap-3 text-sm">
                                                            <span class="min-w-0 flex-1 break-words font-medium text-stone-800"><span class="mr-1.5 tabular-nums text-stone-400">{{ $index + 1 }}</span>{{ $row['label'] }}</span>
                                                            <div class="h-2 w-32 shrink-0 rounded-sm bg-stone-100" aria-hidden="true">
                                                                <div class="h-2 rounded-sm bg-emerald-700" style="width: {{ max(8, (int) round($row['count'] / $max * 100)) }}%"></div>
                                                            </div>
                                                            <b class="w-10 text-right tabular-nums text-stone-800">{{ $percent }}%</b>
                                                        </li>
                                                    @endforeach
                                                </ol>
                                                <details class="mt-4 border-t border-stone-200 pt-3 text-sm">
                                                    <summary class="cursor-pointer font-semibold text-emerald-800">View response counts</summary>
                                                    <ul class="mt-2 space-y-1">
                                                        @foreach($block['rows'] as $row)
                                                            <li class="flex items-baseline justify-between gap-3">
                                                                <span class="min-w-0 break-words text-stone-700">{{ $row['label'] }}</span>
                                                                <span class="tabular-nums font-semibold text-stone-900">{{ $row['count'] }}</span>
                                                            </li>
                                                        @endforeach
                                                    </ul>
                                                </details>
                                            @endif
                                        </div>
                                    @endforeach
                                @endforeach
                            </article>
                        @endforeach
                    </div>
                    @if($page['lines'] === [])
                        <p class="mt-4 text-sm text-stone-600" x-text="coverage[discipline][population] > 0 ? 'A public rifle is listed, but none of these fields are filled in.' : 'Nobody who shot in {{ $page['year'] }} has listed gear on a public rifle yet.'">
                            @if((int) $page['groups']['centrefire']['shared'] > 0)
                                A public rifle is listed, but none of these fields are filled in.
                            @else
                                Nobody who shot in {{ $page['year'] }} has listed gear on a public rifle yet.
                            @endif
                        </p>
                    @endif

                    <p class="mt-4 text-sm">
                        @if($page['show_empty'])
                            <a href="{{ route('season.preview.year', $page['year']) }}" class="text-emerald-800 underline underline-offset-2">Hide empty categories</a>
                        @else
                            <a href="{{ route('season.preview.year', ['year' => $page['year'], 'empty' => 1]) }}" class="text-emerald-800 underline underline-offset-2">Show categories with no responses</a>
                        @endif
                    </p>
                </section>

                <section id="methodology" class="scroll-mt-24 pt-8">
                    <div class="rounded-xl border border-stone-200 bg-white p-5">
                        <h2 class="font-heading text-2xl font-bold text-stone-900">Data and methodology</h2>
                        <div class="mt-3 space-y-2 text-sm text-stone-600">
                            <p>A unique competitor is one person with a linked score in {{ $page['year'] }} on a PRS or PR22 match. Pending, lapsed and non-member scores count. The same person is not counted twice.</p>
                            <p>Centrefire is a PRS score. Rimfire is a PR22 score. Someone who shot both is included in each discipline total, in Both disciplines, and once in the unique total.</p>
                            <p>Equipment comes from rifles the shooter chose to show on their public profile, marked for that series. One rifle per person per series is used, the most recently updated. Private rifles are ignored. Kit is voluntary, so coverage is not the whole field.</p>
                            <p>A category percentage is that value divided by the people who filled that category, not by every competitor. The bar shows the value against the most listed one in the category.</p>
                            <p>All competitors means everyone who scored in that discipline. Top 10 is the published overall standing for that series and season, including a tie at rank 10. Province and division standings are not used.</p>
                            @if($participation['updated_at'])
                                <p class="text-xs text-stone-500">Newest scored change in this season: {{ $participation['updated_at'] }}. Figures are read from current records when the page opens.</p>
                            @else
                                <p class="text-xs text-stone-500">Figures are read from current records when the page opens.</p>
                            @endif
                        </div>
                    </div>
                </section>
            </div>
        @endif
    </div>
</x-layouts.public>
