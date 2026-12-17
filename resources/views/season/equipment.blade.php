@php
    $profileUrl = auth()->check() ? route('rifle-configurations.index') : route('login');
    $profileLabel = auth()->check() ? 'Update your profile' : 'Log in to update your profile';
    $seasonUrl = function (array $overrides = []) use ($page) {
        $series = $overrides['series'] ?? $page['series'];
        $scope = $overrides['scope'] ?? $page['scope'];
        $division = array_key_exists('division', $overrides) ? $overrides['division'] : $page['division_id'];
        $chart = array_key_exists('chart', $overrides) ? $overrides['chart'] : ($page['chart']['selected'] ?? null);
        $params = ['year' => $overrides['year'] ?? $page['year']];
        if ($series !== 'centrefire') {
            $params['series'] = $series;
        }
        if ($scope !== 'all') {
            $params['scope'] = $scope;
        }
        if ($division) {
            $params['division'] = $division;
        }
        if (is_string($chart) && $chart !== ($page['chart']['default'] ?? null)) {
            $params['chart'] = $chart;
        }

        return route('season.equipment.year', $params);
    };
@endphp

<x-layouts.public
    forcePublic
    :title="($page['year'] ? $page['year'].' Season Insights' : 'Season Insights').' - SAPRF'"
    description="Participation and member-reported equipment for the SAPRF competition season."
    current="season"
    :canonical="$page['year'] ? route('season.equipment.year', $page['year']) : route('season.equipment')"
>
    <div class="min-h-screen bg-stone-50 text-stone-900">
        <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6">
            @if(! $page['year'])
                <h1 class="font-heading text-3xl font-bold text-stone-900">Season Insights</h1>
                <p class="mt-3 text-stone-600">No scored season is on the books yet.</p>
            @else
                @php $headlines = $page['headlines']; @endphp
                <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-emerald-700">Season report</p>
                        <h1 class="mt-1 font-heading text-3xl font-bold tracking-tight text-stone-900">{{ $page['year'] }} Season Insights</h1>
                        <p class="mt-1 text-sm text-stone-500">Scored PRS and PR22 matches. Kit is what shooters chose to list on a public rifle.</p>
                    </div>
                    <label class="text-sm font-semibold text-stone-700">
                        Year
                        <select class="mt-1 block min-h-11 rounded-md border border-stone-200 bg-white px-3 text-sm font-semibold text-stone-900" onchange="if (this.value) window.location = this.value">
                            @foreach($page['years'] as $seasonYear)
                                <option value="{{ $seasonUrl(['year' => $seasonYear]) }}" @selected($seasonYear === $page['year'])>{{ $seasonYear }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>

                @php
                    $primary = [
                        ['stat' => 'shooters', 'value' => number_format($headlines['shooters']), 'label' => 'Shooters scored', 'hint' => 'Unique people with a score'],
                        ['stat' => 'matches', 'value' => number_format($headlines['matches']), 'label' => 'Matches held', 'hint' => 'PRS and PR22'],
                    ];
                    if ($headlines['stages'] !== null) {
                        $primary[] = ['stat' => 'stages', 'value' => number_format($headlines['stages']), 'label' => 'Stages shot', 'hint' => 'Stages stored on the score'];
                    }
                    if ($headlines['rounds'] !== null) {
                        $primary[] = ['stat' => 'rounds', 'value' => number_format($headlines['rounds']), 'label' => 'Rounds fired', 'hint' => 'Stage maximum times shooters on that stage'];
                    }
                    $average = $headlines['average_field'];
                    $averageText = $average === null ? '0' : rtrim(rtrim(number_format((float) $average, 1), '0'), '.');
                    $secondary = [];
                    if ($headlines['clubs'] !== null) {
                        $secondary[] = ['stat' => 'clubs', 'value' => number_format($headlines['clubs']), 'label' => 'Clubs that hosted', 'hint' => 'Matches with a host club'];
                    }
                    $secondary[] = ['stat' => 'provinces', 'value' => number_format($headlines['provinces']), 'label' => 'Provinces represented', 'hint' => 'Shooters with a province on their profile'];
                    if ($headlines['biggest']) {
                        $secondary[] = ['stat' => 'biggest', 'value' => number_format($headlines['biggest']['count']), 'label' => 'Biggest field', 'hint' => $headlines['biggest']['name']];
                    }
                    $secondary[] = ['stat' => 'average', 'value' => $averageText, 'label' => 'Average field size', 'hint' => 'Shooters per match'];
                @endphp

                <div class="mt-6 space-y-3">
                    @foreach([$primary, $secondary] as $row)
                        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                            @foreach($row as $tile)
                                <div class="rounded-xl border border-stone-200 bg-white px-4 py-4">
                                    <dd class="font-heading text-3xl font-bold leading-none tracking-tight text-stone-900" data-stat="{{ $tile['stat'] }}">{{ $tile['value'] }}</dd>
                                    <dt class="mt-2 text-sm font-medium text-stone-700">{{ $tile['label'] }}</dt>
                                    <p class="mt-1 text-xs text-stone-500">{{ $tile['hint'] }}</p>
                                </div>
                            @endforeach
                        </dl>
                    @endforeach
                </div>

                @if($page['winners']['centrefire'] !== [] || $page['winners']['rimfire'] !== [])
                    <section class="mt-6">
                        <h2 class="font-heading text-2xl font-bold text-stone-900">Series winners</h2>
                        <div class="mt-3 grid gap-4 lg:grid-cols-2">
                            @foreach(['centrefire' => 'Centrefire', 'rimfire' => 'Rimfire'] as $winnerKey => $winnerLabel)
                                @if($page['winners'][$winnerKey] !== [])
                                    <div class="rounded-xl border border-emerald-200 bg-white p-5">
                                        <p class="text-xs font-semibold uppercase tracking-wider text-emerald-700">{{ $winnerLabel }}</p>
                                        @foreach($page['winners'][$winnerKey] as $winner)
                                            <div @class(['mt-3', 'border-t border-stone-100 pt-3' => ! $loop->first])>
                                                <a href="{{ $winner['url'] }}" class="font-heading text-xl font-bold text-stone-900 hover:text-emerald-800">{{ $winner['name'] }}</a>
                                                <p class="text-xs text-stone-500">Place {{ $winner['place'] }}</p>
                                                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                                                    @foreach($winner['fields'] as $field)
                                                        <div>
                                                            <dt class="text-xs text-stone-500">{{ $field['label'] }}</dt>
                                                            <dd class="font-medium text-stone-800">{{ $field['value'] }}</dd>
                                                        </div>
                                                    @endforeach
                                                </dl>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </section>
                @endif

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                    <div class="inline-flex overflow-hidden rounded-md border border-stone-200 bg-white" role="group" aria-label="Series">
                        @foreach(['centrefire' => 'Centrefire', 'rimfire' => 'Rimfire'] as $seriesKey => $seriesLabel)
                            <a href="{{ $seasonUrl(['series' => $seriesKey]) }}"
                               @class([
                                   'px-4 py-2 text-sm font-semibold',
                                   'border-l border-stone-200' => $seriesKey === 'rimfire',
                                   'bg-emerald-700 text-white' => $page['series'] === $seriesKey,
                                   'bg-white text-stone-700 hover:bg-stone-50' => $page['series'] !== $seriesKey,
                               ])
                               @if($page['series'] === $seriesKey) aria-current="page" @endif>{{ $seriesLabel }}</a>
                        @endforeach
                    </div>
                    <div class="inline-flex overflow-x-auto rounded-md border border-stone-200 bg-white" role="group" aria-label="Field">
                        @foreach(['all' => 'All shooters', 'top25' => 'Top 25', 'top10' => 'Top 10', 'podium' => 'Podium'] as $scopeKey => $scopeLabel)
                            <a href="{{ $seasonUrl(['scope' => $scopeKey]) }}"
                               @class([
                                   'shrink-0 border-l border-stone-200 px-4 py-2 text-sm font-semibold first:border-l-0',
                                   'bg-emerald-700 text-white' => $page['scope'] === $scopeKey,
                                   'bg-white text-stone-700 hover:bg-stone-50' => $page['scope'] !== $scopeKey,
                               ])
                               @if($page['scope'] === $scopeKey) aria-current="page" @endif>{{ $scopeLabel }}</a>
                        @endforeach
                    </div>
                    @if($page['divisions'] !== [])
                        <label class="text-sm font-semibold text-stone-700">
                            Division
                            <select class="mt-1 block min-h-11 rounded-md border border-stone-200 bg-white px-3 text-sm" onchange="if (this.value) window.location = this.value">
                                <option value="{{ $seasonUrl(['division' => null]) }}" @selected(! $page['division_id'])>All divisions</option>
                                @foreach($page['divisions'] as $division)
                                    <option value="{{ $seasonUrl(['division' => $division['id']]) }}" @selected($page['division_id'] === $division['id'])>{{ $division['name'] }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                </div>

                <section class="mt-6">
                    <h2 class="font-heading text-2xl font-bold text-stone-900">Equipment</h2>
                    @if(! $page['group']['published'])
                        <p class="mt-3 text-sm text-stone-600">Standings are not published yet.</p>
                    @else
                        @if($page['group']['size'] > 0)
                            <p class="mt-3 rounded-md border border-emerald-100 bg-emerald-50 px-4 py-3 text-sm text-stone-700">
                                Profile completion: {{ $page['group']['completion'] }}%.
                                <a href="{{ $profileUrl }}" class="font-semibold text-emerald-800 underline underline-offset-2">{{ $profileLabel }}</a>
                                so your gear counts.
                            </p>
                        @endif

                        @if($page['chart']['segments'] !== [])
                            <div class="mt-4 rounded-xl border border-stone-200 bg-white p-5">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <h3 class="text-sm font-semibold text-stone-900">{{ $page['chart']['selected'] === 'cartridge' ? 'Cartridge' : 'Rifle brand' }} share</h3>
                                    @if(count($page['chart']['available']) > 1)
                                        <div class="inline-flex overflow-hidden rounded-md border border-stone-200" role="group" aria-label="Chart">
                                            @foreach(['cartridge' => 'By cartridge', 'brand' => 'By rifle brand'] as $chartKey => $chartLabel)
                                                @if(in_array($chartKey, $page['chart']['available'], true))
                                                    <a href="{{ $seasonUrl(['chart' => $chartKey]) }}"
                                                       @class([
                                                           'border-l border-stone-200 px-3 py-1.5 text-sm font-semibold first:border-l-0',
                                                           'bg-emerald-700 text-white' => $page['chart']['selected'] === $chartKey,
                                                           'bg-white text-stone-700' => $page['chart']['selected'] !== $chartKey,
                                                       ])>{{ $chartLabel }}</a>
                                                @endif
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                                <div class="mt-4 flex flex-col items-center gap-6 sm:flex-row sm:items-center">
                                    <svg viewBox="0 0 42 42" class="h-40 w-40" role="img" aria-label="{{ $page['chart']['selected'] === 'cartridge' ? 'Cartridge' : 'Rifle brand' }} share">
                                        @foreach($page['chart']['segments'] as $segment)
                                            <circle cx="21" cy="21" r="15.9155" fill="transparent" stroke="{{ $segment['color'] }}" stroke-width="5"
                                                stroke-dasharray="{{ $segment['pct'] }} {{ 100 - $segment['pct'] }}" stroke-dashoffset="{{ $segment['offset'] }}"></circle>
                                        @endforeach
                                    </svg>
                                    <ul class="w-full space-y-2 text-sm">
                                        @foreach($page['chart']['segments'] as $segment)
                                            <li class="flex items-center justify-between gap-3">
                                                <span class="inline-flex min-w-0 items-center gap-2">
                                                    <span class="size-2 shrink-0" style="background: {{ $segment['color'] }}" aria-hidden="true"></span>
                                                    <span class="truncate">{{ $segment['label'] }}</span>
                                                </span>
                                                <span class="shrink-0 tabular-nums text-stone-600">{{ rtrim(rtrim(number_format($segment['pct'], 1), '0'), '.') }}%</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            </div>
                        @endif

                        @if($page['promoted'] === [] && $page['more'] === [])
                            <p class="mt-4 text-sm text-stone-600">
                                @if($page['group']['shared'] > 0)
                                    A public rifle is listed, but none of these fields are filled in.
                                @else
                                    Nobody in this selection has listed gear on a public rifle yet.
                                @endif
                            </p>
                        @else
                            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                                @foreach($page['promoted'] as $line)
                                    @include('season._gear-panel', ['line' => $line, 'page' => $page])
                                @endforeach
                            </div>
                            @if($page['more'] !== [])
                                <details class="mt-4 rounded-xl border border-stone-200 bg-white p-5">
                                    <summary class="cursor-pointer font-semibold text-emerald-800">Full gear breakdown</summary>
                                    <div class="mt-4 grid gap-4 lg:grid-cols-2">
                                        @foreach($page['more'] as $line)
                                            @include('season._gear-panel', ['line' => $line, 'page' => $page])
                                        @endforeach
                                    </div>
                                </details>
                            @endif
                        @endif
                    @endif
                </section>
            @endif
        </div>
    </div>
</x-layouts.public>
