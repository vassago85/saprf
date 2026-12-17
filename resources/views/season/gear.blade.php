<x-layouts.public
    forcePublic
    :title="$detail['brand'].' · '.$detail['category_label'].' · '.$detail['year'].' - SAPRF'"
    current="season"
    :canonical="route('season.equipment.year', $detail['year'])"
>
    <div class="min-h-screen bg-stone-50">
        <div class="mx-auto max-w-3xl px-4 py-8 sm:px-6">
            <p class="text-sm text-stone-500">
                <a href="{{ route('season.equipment.year', array_filter([
                    'year' => $detail['year'],
                    'series' => $detail['series'] === 'centrefire' ? null : $detail['series'],
                    'scope' => $detail['scope'] === 'all' ? null : $detail['scope'],
                    'division' => $detail['division_id'],
                ])) }}" class="font-semibold text-emerald-800 hover:underline">{{ $detail['year'] }} Season Insights</a>
            </p>
            <p class="mt-4 text-xs font-semibold uppercase tracking-wider text-emerald-700">{{ $detail['series_label'] }} · {{ $detail['scope_label'] }}</p>
            <h1 class="mt-1 font-heading text-3xl font-bold text-stone-900">{{ $detail['brand'] }}</h1>
            <p class="mt-1 text-sm text-stone-500">{{ $detail['category_label'] }} listed on a public rifle.</p>

            @if($detail['shooters'] === [])
                <p class="mt-6 text-sm text-stone-600">Nobody in this selection listed {{ $detail['brand'] }}.</p>
            @else
                <div class="mt-6 overflow-hidden rounded-xl border border-stone-200 bg-white">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-stone-200 text-xs uppercase tracking-wide text-stone-500">
                            <tr>
                                <th class="px-4 py-3 font-semibold">Shooter</th>
                                <th class="px-4 py-3 text-right font-semibold">Place</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($detail['shooters'] as $shooter)
                                <tr class="border-b border-stone-100 last:border-0">
                                    <td class="px-4 py-3"><a href="{{ $shooter['url'] }}" class="font-medium text-emerald-800 hover:underline">{{ $shooter['name'] }}</a></td>
                                    <td class="px-4 py-3 text-right tabular-nums text-stone-700">{{ $shooter['place'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-layouts.public>
