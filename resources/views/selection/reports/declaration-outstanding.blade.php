<x-layouts.app :title="'Declarations outstanding · '.$cycle->series.' '.$cycle->season">
    <div class="space-y-6">
        <x-page-header
            :title="$cycle->series . ' ' . $cycle->season . ' · Declarations outstanding'"
            subtitle="Shooters who have met every eligibility and participation criterion but have not yet submitted the Eligibility to Compete declaration.">
            <x-slot:breadcrumb>
                <a href="{{ route('selection.cycles.show', $cycle) }}" class="hover:text-stone-700">{{ $cycle->series }} {{ $cycle->season }}</a>
                · Declarations outstanding
            </x-slot:breadcrumb>
            <x-slot:actions>
                <a href="{{ route('selection.cycles.declarations-outstanding.pdf', $cycle) }}" class="rounded-lg border border-stone-300 bg-white px-4 py-2 text-sm font-medium text-stone-700 hover:bg-stone-50">Download PDF</a>
                @can('create', App\Models\SelectionAthlete::class)
                    <form method="POST" action="{{ route('selection.cycles.athletes.declaration-reminders', $cycle) }}">
                        @csrf
                        <button type="submit" onclick="return confirm('Email every shooter on this list a reminder to submit the Eligibility to Compete declaration?')" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Email reminders to everyone listed</button>
                    </form>
                @endcan
            </x-slot:actions>
        </x-page-header>

        @if (session('success'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ session('error') }}</div>
        @endif

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
                <div class="text-xs font-semibold uppercase tracking-widest text-amber-800">Declarations outstanding</div>
                <div class="mt-1 text-3xl font-bold text-amber-900">{{ $report['summary']['declaration_outstanding'] }}</div>
                <div class="text-xs text-amber-800/80">met everything except the declaration</div>
            </div>
            <div class="rounded-xl border border-stone-200 bg-white p-4">
                <div class="text-xs font-semibold uppercase tracking-widest text-stone-500">Divisions affected</div>
                <div class="mt-1 text-3xl font-bold text-stone-900">{{ $report['summary']['divisions'] }}</div>
            </div>
            <div class="rounded-xl border border-stone-200 bg-white p-4">
                <div class="text-xs font-semibold uppercase tracking-widest text-stone-500">Declaration deadline</div>
                <div class="mt-1 text-lg font-semibold text-stone-900">{{ $cycle->declaration_deadline?->timezone(config('app.timezone'))->format('j M Y H:i') ?? '—' }}</div>
                <div class="text-xs text-stone-500">Generated {{ $generatedAt->timezone(config('app.timezone'))->format('j M Y H:i') }}</div>
            </div>
        </div>

        @forelse ($report['divisions'] as $division)
            <div class="rounded-xl border border-stone-200 bg-white shadow-sm">
                <div class="border-b border-stone-200 bg-stone-50 px-5 py-3">
                    <h2 class="text-sm font-semibold text-stone-800">{{ $division['name'] }}</h2>
                    <p class="text-xs text-stone-500">{{ count($division['shooters']) }} {{ count($division['shooters']) === 1 ? 'shooter' : 'shooters' }} ranked by weighted score</p>
                </div>
                <x-admin-table>
                    <table class="min-w-full divide-y divide-stone-200">
                        <thead class="bg-white">
                            <tr>
                                <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Rank</th>
                                <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Shooter</th>
                                <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Club / province</th>
                                <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">SAPRF #</th>
                                <th class="px-5 py-2 text-right text-xs font-semibold uppercase tracking-wider text-stone-500">Weighted</th>
                                <th class="px-5 py-2 text-right text-xs font-semibold uppercase tracking-wider text-stone-500">Selection %</th>
                                <th class="px-5 py-2 text-right"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100">
                            @foreach ($division['shooters'] as $shooter)
                                <tr>
                                    <td class="px-5 py-2 text-sm font-semibold text-emerald-800">{{ $shooter['rank'] }}</td>
                                    <td class="px-5 py-2 text-sm">
                                        <div class="font-medium text-stone-900">{{ $shooter['name'] }}</div>
                                        @if ($shooter['email'])
                                            <a href="mailto:{{ $shooter['email'] }}?subject={{ urlencode($cycle->series.' '.$cycle->season.' Eligibility to Compete declaration still outstanding') }}" class="text-xs text-emerald-700 hover:text-emerald-900">{{ $shooter['email'] }}</a>
                                        @else
                                            <span class="text-xs text-stone-400">No email on file</span>
                                        @endif
                                    </td>
                                    <td class="px-5 py-2 text-sm text-stone-700">
                                        {{ $shooter['club'] ?: '—' }}
                                        <div class="text-xs text-stone-500">{{ $shooter['province'] ?: '—' }}</div>
                                    </td>
                                    <td class="px-5 py-2 text-sm font-mono text-stone-600">{{ $shooter['saprf_number'] ?: '—' }}</td>
                                    <td class="px-5 py-2 text-right text-sm tabular-nums text-stone-700">{{ number_format($shooter['raw_weighted_pct'], 2) }}</td>
                                    <td class="px-5 py-2 text-right text-sm tabular-nums font-semibold text-stone-900">{{ number_format($shooter['division_pct'], 2) }}</td>
                                    <td class="px-5 py-2 text-right text-sm">
                                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">Declaration due</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-admin-table>
            </div>
        @empty
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-8 text-center">
                <div class="text-sm font-semibold text-emerald-900">Nothing to chase.</div>
                <p class="mt-1 text-sm text-emerald-800">No shooter is currently waiting only on the Eligibility to Compete declaration.</p>
            </div>
        @endforelse

        @if ($report['divisions'] !== [])
            <div class="rounded-xl border border-stone-200 bg-white p-4 text-xs text-stone-500">
                Ranking follows the published selection formula inside the division the counted matches were shot in.
                Policy v{{ $cycle->activePolicy?->version ?? '—' }} · {{ $cycle->series }} {{ $cycle->season }}.
            </div>
        @endif
    </div>
</x-layouts.app>
