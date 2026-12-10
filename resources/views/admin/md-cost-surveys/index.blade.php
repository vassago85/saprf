<x-layouts.app>
    <x-slot:title>Match Director Cost Surveys - SAPRF</x-slot:title>

    <div class="space-y-6">
        <x-page-header
            title="Match Director Cost Surveys"
            subtitle="Public submissions from match directors. The shareable link is /surveys/match-director-costs — admins can read and export responses here.">
            <x-slot:actions>
                <a href="{{ route('admin.md-cost-surveys.export.csv') }}"
                   class="inline-flex items-center gap-2 rounded-md border border-stone-300 bg-white px-3 py-2 text-sm font-semibold text-stone-700 hover:bg-stone-50">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/>
                    </svg>
                    Export CSV
                </a>
                <a href="{{ route('admin.md-cost-surveys.export.json') }}"
                   class="inline-flex items-center gap-2 rounded-md border border-stone-300 bg-white px-3 py-2 text-sm font-semibold text-stone-700 hover:bg-stone-50">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/>
                    </svg>
                    Export JSON
                </a>
                <a href="{{ route('surveys.md-cost.show') }}" target="_blank" rel="noopener"
                   class="inline-flex items-center gap-2 rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                    Open public link
                </a>
            </x-slot:actions>
        </x-page-header>

        <div class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-lg border border-stone-200 bg-white px-4 py-3 text-sm">
                <div class="text-xs uppercase tracking-wider text-stone-500">Survey close date</div>
                <div class="mt-1 font-semibold text-stone-900">
                    {{ $closesAt ? $closesAt->format('D j M Y, H:i') : 'Not configured — survey stays open' }}
                </div>
                <div class="mt-1 text-xs text-stone-500">Set it in Site Settings → MD cost survey.</div>
            </div>
            <div class="rounded-lg border border-stone-200 bg-white px-4 py-3 text-sm">
                <div class="text-xs uppercase tracking-wider text-stone-500">Notification email</div>
                <div class="mt-1 font-semibold text-stone-900">
                    {{ $notificationEmail ?: 'Not configured — no admin notifications sent' }}
                </div>
                <div class="mt-1 text-xs text-stone-500">Set it in Site Settings → MD cost survey.</div>
            </div>
        </div>

        <form method="GET" class="flex flex-wrap items-end gap-3 rounded-lg border border-stone-200 bg-white p-4">
            <div>
                <label for="province" class="block text-xs font-semibold text-stone-500 uppercase tracking-wider">Province</label>
                <select name="province" id="province"
                        class="mt-1 rounded-md border border-stone-300 bg-white text-sm py-2 px-3 focus:ring-emerald-500 focus:border-emerald-500">
                    <option value="">All provinces</option>
                    @foreach($provinces as $name)
                        <option value="{{ $name }}" @selected($provinceFilter === $name)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="disciplines" class="block text-xs font-semibold text-stone-500 uppercase tracking-wider">Disciplines</label>
                <select name="disciplines" id="disciplines"
                        class="mt-1 rounded-md border border-stone-300 bg-white text-sm py-2 px-3 focus:ring-emerald-500 focus:border-emerald-500">
                    <option value="">All</option>
                    <option value="CF" @selected($disciplineFilter === 'CF')>Centrefire (PRS) only</option>
                    <option value="PR22" @selected($disciplineFilter === 'PR22')>Rimfire (PR22) only</option>
                    <option value="both" @selected($disciplineFilter === 'both')>Both disciplines</option>
                </select>
            </div>
            <div class="flex items-end gap-2">
                <button type="submit"
                        class="inline-flex items-center rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                    Filter
                </button>
                @if($provinceFilter || $disciplineFilter)
                    <a href="{{ route('admin.md-cost-surveys.index') }}"
                       class="inline-flex items-center rounded-md border border-stone-300 bg-white px-3 py-2 text-sm font-semibold text-stone-700 hover:bg-stone-50">
                        Clear
                    </a>
                @endif
            </div>
        </form>

        @if($rows->isEmpty())
            <div class="rounded-xl border border-stone-200 bg-white shadow-sm p-12 text-center">
                <h3 class="text-lg font-semibold text-stone-900">No responses yet</h3>
                <p class="text-sm text-stone-500 mt-1">
                    Submissions from <code class="text-emerald-700">{{ route('surveys.md-cost.show') }}</code> will land here.
                </p>
            </div>
        @else
            <div class="rounded-xl border border-stone-200 bg-white shadow-sm overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-stone-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Respondent</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Club</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Province(s)</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Disciplines</th>
                                @foreach($formats as $format)
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">{{ $format['label'] }}</th>
                                @endforeach
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Costs</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Submitted</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-stone-500">Status</th>
                                <th class="px-4 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-200">
                            @foreach($rows as $row)
                                <tr class="hover:bg-stone-50">
                                    <td class="px-4 py-3 font-medium text-stone-900">{{ $row['name'] ?: '—' }}</td>
                                    <td class="px-4 py-3 text-stone-700">{{ $row['organisation'] ?: '—' }}</td>
                                    <td class="px-4 py-3 text-stone-700">
                                        {{ count($row['provinces']) ? implode(', ', $row['provinces']) : '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-stone-700">
                                        @switch($row['disciplines'])
                                            @case('both') CF + PR22 @break
                                            @case('PR22') PR22 @break
                                            @default CF
                                        @endswitch
                                    </td>
                                    @foreach($formats as $format)
                                        <td class="px-4 py-3 text-stone-700">
                                            @php
                                                $perFormat = $row['perFormat'][$format['id']] ?? [];
                                            @endphp
                                            @foreach($perFormat as $code => $label)
                                                <div class="whitespace-nowrap">
                                                    <span class="text-xs text-stone-500">{{ $code }}:</span>
                                                    <span @class([
                                                        'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold',
                                                        'bg-emerald-100 text-emerald-800' => $label === 'Actual',
                                                        'bg-sky-100 text-sky-800' => $label === 'Estimated',
                                                        'bg-stone-100 text-stone-700' => in_array($label, ['Not applicable', 'Not hosted'], true),
                                                        'bg-amber-100 text-amber-800' => $label === 'Draft',
                                                    ])>{{ $label }}</span>
                                                </div>
                                            @endforeach
                                        </td>
                                    @endforeach
                                    <td class="px-4 py-3">
                                        @if($row['has_incomplete_costs'])
                                            <span class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800"
                                                  title="At least one answered format is flagged costs-incomplete. Cash balances on this response are provisional.">
                                                <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.01M4.5 19.5h15a1.5 1.5 0 0 0 1.299-2.25l-7.5-13a1.5 1.5 0 0 0-2.598 0l-7.5 13A1.5 1.5 0 0 0 4.5 19.5z"/>
                                                </svg>
                                                Incomplete
                                            </span>
                                        @else
                                            <span class="inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-800">
                                                Complete
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-stone-700 whitespace-nowrap">
                                        {{ $row['submitted_at'] ? $row['submitted_at']->format('Y-m-d H:i') : 'Draft' }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span @class([
                                            'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold',
                                            'bg-emerald-100 text-emerald-800' => $row['status'] === 'submitted',
                                            'bg-amber-100 text-amber-800' => $row['status'] !== 'submitted',
                                        ])>{{ ucfirst($row['status']) }}</span>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <a href="{{ route('admin.md-cost-surveys.show', $row['id']) }}"
                                           class="text-sm font-semibold text-emerald-700 hover:text-emerald-800">Open</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-stone-200 bg-stone-50 px-4 py-3">
                    {{ $responses->links() }}
                </div>
            </div>
        @endif
    </div>
</x-layouts.app>
