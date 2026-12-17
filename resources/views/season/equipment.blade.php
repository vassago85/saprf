<x-layouts.public
    :title="($page['year'] ? $page['year'].' season gear' : 'Season gear').' - SAPRF'"
    description="What SAPRF shooters saved on the rifles they show publicly, counted separately for centrefire and rimfire."
    current="season"
>
    <div class="bg-stone-50 min-h-screen">
        <div class="bg-white border-b border-stone-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 py-8 sm:py-10">
                <p class="text-xs font-semibold uppercase tracking-wider text-emerald-700">Season gear</p>
                <h1 class="mt-2 font-heading text-3xl sm:text-4xl font-bold text-stone-900 tracking-tight">
                    {{ $page['year'] ? $page['year'].' kit' : 'No season yet' }}
                </h1>
                <p class="mt-2 max-w-2xl text-stone-500">
                    Centrefire and rimfire are counted apart. A rifle only counts for the series it is saved under, even when the make matches.
                    Names stay on their own profile.
                </p>

                @if($page['year'])
                    <div class="mt-6 flex flex-wrap items-center gap-2" aria-label="Season">
                        @foreach($page['years'] as $seasonYear)
                            <a href="{{ route('season.equipment.year', $seasonYear) }}"
                               @class([
                                   'inline-flex min-h-11 items-center rounded-full px-4 text-sm font-semibold transition',
                                   'bg-emerald-700 text-white' => $seasonYear === $page['year'],
                                   'bg-stone-100 text-stone-700 hover:bg-stone-200' => $seasonYear !== $page['year'],
                               ])
                               @if($seasonYear === $page['year']) aria-current="page" @endif>
                                {{ $seasonYear }}
                            </a>
                        @endforeach
                    </div>
                    <p class="mt-6 text-sm text-stone-500">{{ number_format($page['shooters']) }} shooters scored. Someone who shot both is counted in each series.</p>
                    <dl class="mt-3 grid grid-cols-2 gap-3 sm:max-w-xl">
                        @foreach($page['series'] as $seriesStat)
                            <div class="rounded-2xl border border-stone-200 bg-stone-50 px-4 py-3">
                                <dt class="text-xs font-medium uppercase tracking-wide text-stone-500">{{ $seriesStat['label'] }}</dt>
                                <dd class="mt-1 font-heading text-2xl font-bold text-stone-900">{{ number_format($seriesStat['shooters']) }}</dd>
                                <dd class="text-xs text-stone-500">{{ number_format($seriesStat['shared']) }} listed their rifle</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </div>
        </div>

        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-8">
            @if(! $page['year'])
                <p class="text-stone-600">No scored season is on the books yet.</p>
            @elseif($page['lines'] === [])
                <p class="text-stone-600">Nobody who shot in {{ $page['year'] }} has listed gear on a public rifle yet.</p>
            @else
                <div class="space-y-6">
                    @foreach($page['lines'] as $line)
                        <section class="rounded-2xl border border-stone-200 bg-white shadow-sm overflow-hidden" data-line="{{ $line['key'] }}">
                            <header class="border-b border-stone-100 px-5 py-4">
                                <h2 class="font-heading text-xl font-bold text-stone-900">{{ $line['label'] }}</h2>
                            </header>
                            <div class="grid lg:grid-cols-2 lg:divide-x lg:divide-stone-100">
                                @foreach([
                                    'centrefire' => ['title' => 'Centrefire', 'top' => 'centrefire_top', 'bar' => 'bg-emerald-700'],
                                    'rimfire' => ['title' => 'Rimfire', 'top' => 'rimfire_top', 'bar' => 'bg-sky-700'],
                                ] as $seriesKey => $series)
                                    <div class="px-5 py-4">
                                        <h3 class="font-heading text-base font-bold text-stone-900">{{ $series['title'] }}</h3>
                                        <div class="mt-3 grid gap-4 sm:grid-cols-2">
                                            @foreach([$seriesKey, $series['top']] as $groupKey)
                                                @php
                                                    $group = $page['groups'][$groupKey];
                                                    $block = $line['groups'][$groupKey];
                                                @endphp
                                                <div data-group="{{ $groupKey }}">
                                                    <h4 class="text-sm font-semibold text-stone-700">{{ $group['label'] }}</h4>
                                                    @if(! $group['published'])
                                                        <p class="mt-3 text-sm text-stone-500">Standings are not published yet.</p>
                                                    @elseif($block['rows'] === [])
                                                        <p class="mt-3 text-sm text-stone-500">Nothing listed.</p>
                                                    @else
                                                        @php $max = max(array_column($block['rows'], 'count')); @endphp
                                                        <ol class="mt-3 space-y-2.5">
                                                            @foreach($block['rows'] as $index => $row)
                                                                <li>
                                                                    <div class="flex items-baseline justify-between gap-3 text-sm">
                                                                        <span class="min-w-0 truncate font-medium text-stone-800">
                                                                            <span class="mr-1.5 tabular-nums text-stone-400">{{ $index + 1 }}</span>{{ $row['label'] }}
                                                                        </span>
                                                                        <span class="shrink-0 tabular-nums text-stone-500">{{ $row['count'] }}</span>
                                                                    </div>
                                                                    <div class="mt-1 h-1.5 rounded-full bg-stone-100">
                                                                        <div class="h-1.5 rounded-full {{ $series['bar'] }}" style="width: {{ max(8, (int) round($row['count'] / $max * 100)) }}%"></div>
                                                                    </div>
                                                                </li>
                                                            @endforeach
                                                        </ol>
                                                        <p class="mt-3 text-xs text-stone-500">
                                                            {{ $block['shared'] }} of {{ $block['size'] }} listed this
                                                        </p>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</x-layouts.public>
