@php
    $max = max(array_column($line['rows'], 'count'));
    $medals = ['bg-emerald-700 text-white', 'bg-stone-400 text-white', 'bg-amber-700 text-white'];
@endphp
<section class="rounded-xl border border-stone-200 bg-white p-5" data-line="{{ $line['key'] }}" data-group="{{ $page['group']['key'] }}">
    <h3 class="font-heading text-lg font-bold text-stone-900">{{ $line['label'] }}</h3>
    <ol class="mt-4 space-y-3">
        @foreach($line['rows'] as $index => $row)
            @php
                $podium = ! $row['other'] && $index < 3;
                $gearUrl = $row['other'] ? null : route('season.equipment.gear', array_filter([
                    'year' => $page['year'],
                    'category' => $line['key'],
                    'brand' => $row['label'],
                    'series' => $page['series'] === 'centrefire' ? null : $page['series'],
                    'scope' => $page['scope'] === 'all' ? null : $page['scope'],
                    'division' => $page['division_id'],
                ]));
            @endphp
            <li>
                <div class="flex items-baseline justify-between gap-3">
                    <span @class([
                        'inline-flex min-w-0 items-center gap-2',
                        'text-base font-bold text-emerald-900' => $index === 0 && $podium,
                        'text-sm font-semibold text-stone-800' => $podium && $index !== 0,
                        'text-sm font-medium text-stone-800' => ! $podium,
                    ])>
                        @if($podium)
                            <span class="inline-flex size-5 shrink-0 items-center justify-center rounded-full text-[10px] font-bold {{ $medals[$index] }}" aria-hidden="true">{{ $index + 1 }}</span>
                        @endif
                        @if($gearUrl)
                            <a href="{{ $gearUrl }}" class="min-w-0 break-words underline-offset-2 hover:underline">{{ $row['label'] }}</a>
                        @else
                            <span class="min-w-0 break-words">{{ $row['label'] }}</span>
                        @endif
                    </span>
                    <span class="shrink-0 tabular-nums text-stone-700">{{ $row['count'] }}</span>
                </div>
                <div class="mt-1.5 h-2 rounded-sm bg-stone-100" aria-hidden="true">
                    <div class="h-2 rounded-sm {{ $index === 0 && $podium ? 'bg-emerald-700' : 'bg-emerald-600' }}" style="width: {{ max(8, (int) round($row['count'] / $max * 100)) }}%"></div>
                </div>
            </li>
        @endforeach
    </ol>
</section>
