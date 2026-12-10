@php
    use App\Services\Surveys\MatchDirectorCostCalculator;
    $results = is_array($response->results) ? $response->results : [];
    $answers = is_array($response->answers) ? $response->answers : [];
    $profileResults = is_array($results['profiles'] ?? null) ? $results['profiles'] : [];
    $activeDisciplines = $results['activeDisciplines'] ?? MatchDirectorCostCalculator::activeDisciplines((string) ($answers['respondent']['disciplines'] ?? 'CF'));
    $money = fn ($value) => $value === null ? '—' : 'R '.number_format((float) $value, 2);
    $statusLabel = fn ($basis) => match ($basis) {
        'actual' => 'Actual',
        'estimated' => 'Estimated',
        'na' => 'Not applicable',
        default => 'Not answered',
    };
@endphp

<x-layouts.app>
    <x-slot:title>Cost survey · {{ $response->respondent_name }} - SAPRF</x-slot:title>

    <div class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <a href="{{ route('admin.md-cost-surveys.index') }}" class="text-sm text-emerald-700 hover:text-emerald-800">← All responses</a>
                <h1 class="font-heading text-2xl font-bold text-stone-900 mt-1">
                    {{ $response->respondent_name ?: 'Unnamed respondent' }}
                </h1>
                <p class="text-sm text-stone-600 mt-1">
                    {{ $response->organisation ?: '—' }}
                    · {{ match ($response->disciplines) { 'both' => 'CF + PR22', 'PR22' => 'PR22', default => 'CF' } }}
                    · {{ $response->isSubmitted() ? 'Submitted ' . $response->submitted_at->format('Y-m-d H:i') : 'Draft' }}
                </p>
            </div>
            @if($response->isSubmitted() && $response->submission_uuid)
                <code class="text-xs text-stone-500 break-all">ref: {{ $response->submission_uuid }}</code>
            @endif
        </div>

        @php
            $selectedFormatIds = is_array($results['selectedFormats'] ?? null)
                ? $results['selectedFormats']
                : array_keys($profileResults);
            $visibleFormats = array_values(array_filter(
                \App\Services\Surveys\MatchDirectorCostCalculator::FORMATS,
                fn ($f) => in_array($f['id'], $selectedFormatIds, true),
            ));
        @endphp

        {{-- Per-format summary cards --}}
        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
            @foreach($visibleFormats as $format)
                <div class="rounded-lg border border-stone-200 bg-white p-4">
                    <div class="text-xs uppercase tracking-wider text-stone-500">{{ $format['label'] }}</div>
                    @foreach($activeDisciplines as $code)
                        @php
                            $data = $profileResults[$format['id']]['disciplines'][$code] ?? null;
                            $basis = is_array($data) ? ($data['basis'] ?? 'not_started') : 'not_started';
                        @endphp
                        <div class="mt-2">
                            <div class="flex items-center justify-between">
                                <span class="text-sm font-semibold text-stone-900">{{ $code }}</span>
                                <span @class([
                                    'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold',
                                    'bg-emerald-100 text-emerald-800' => $basis === 'actual',
                                    'bg-sky-100 text-sky-800' => $basis === 'estimated',
                                    'bg-stone-100 text-stone-700' => $basis === 'na',
                                    'bg-amber-100 text-amber-800' => in_array($basis, ['not_started', ''], true),
                                ])>{{ $statusLabel($basis) }}</span>
                            </div>
                            @if(is_array($data) && isset($data['reported']))
                                <div class="mt-1 text-xs text-stone-600">
                                    {{ $data['province'] ?? '—' }}
                                    · {{ $data['reported']['attendance'] ?? '—' }} att.
                                    · {{ $money($data['reported']['reportedCashBalance'] ?? null) }} balance
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>

        {{-- Per-format detail tables, mirroring the HTML prototype's
             printProfile() output. --}}
        @foreach($visibleFormats as $format)
            @foreach($activeDisciplines as $code)
                @php
                    $data = $profileResults[$format['id']]['disciplines'][$code] ?? null;
                    $answer = $answers['profiles'][$format['id']][$code] ?? [];
                @endphp
                @if(is_array($data) && isset($data['reported']))
                    <div class="rounded-xl border border-stone-200 bg-white shadow-sm overflow-hidden">
                        <div class="border-b border-stone-200 bg-stone-50 px-6 py-4">
                            <h2 class="font-heading text-lg font-bold text-stone-900">
                                {{ $format['label'] }} · {{ $code }}
                                <span class="ml-2 inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold bg-stone-200 text-stone-800">
                                    {{ $statusLabel($data['basis'] ?? '') }}
                                </span>
                            </h2>
                        </div>

                        <div class="px-6 py-4 grid gap-6 lg:grid-cols-2">
                            {{-- Reported totals --}}
                            <div>
                                <h3 class="text-sm font-semibold uppercase tracking-wider text-stone-500">Reported totals</h3>
                                <dl class="mt-2 text-sm divide-y divide-stone-200">
                                    @php
                                        $r = $data['reported'];
                                        $rows = [
                                            'Province' => $data['province'] ?? '—',
                                            'Event type' => $data['eventType'] ?? '—',
                                            'Attendance' => ($r['attendance'] ?? '—').' · '.($r['paid'] ?? 0).' paid / '.($r['free'] ?? 0).' free',
                                            'Entry fees collected' => $money($r['grossEntryRevenue'] ?? null),
                                            'Average paid entry fee' => $money($r['averagePaidEntryFee'] ?? null),
                                            'Operating cash cost' => $money($r['operatingCashCost'] ?? null),
                                            'Cost per attendee' => $money($r['operatingCostPerAttendee'] ?? null),
                                            'SAPRF/platform/payment fees paid' => $money($r['reportedDeductions'] ?? null),
                                            'Cash balance before capital' => $money($r['reportedCashBalance'] ?? null),
                                            'Capital — props and gongs' => $money($data['capital']['propsGongs'] ?? null),
                                            'Capital — other' => $money($data['capital']['other'] ?? null),
                                            'Cash balance after capital' => $money($r['cashBalanceAfterCapex'] ?? null),
                                            'Cash break-even fee' => $money($r['breakEvenFee'] ?? null),
                                            'Cash break-even attendance' => $r['breakEvenAttendance'] ?? '—',
                                        ];
                                    @endphp
                                    @foreach($rows as $label => $value)
                                        <div class="py-1.5 grid grid-cols-2 gap-2">
                                            <dt class="text-stone-500">{{ $label }}</dt>
                                            <dd class="text-stone-900 font-mono text-right">{{ $value }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </div>

                            {{-- Locked-rate fees. Shows the actual charges
                                 under the MD's selected directShare, plus a
                                 side-by-side comparison with the all-PayFast
                                 worst case so SAPRF can see what the match
                                 would have cost if every paid entry had
                                 settled through PayFast. --}}
                            <div>
                                <h3 class="text-sm font-semibold uppercase tracking-wider text-stone-500">Locked-rate fees</h3>
                                <p class="mt-1 text-xs text-stone-500">Provincial: R50 SAPRF + R50 Platform + PayFast. Club via PayFast: 3% + 3% + PayFast. Club self-managed: no fees.</p>
                                <dl class="mt-2 text-sm divide-y divide-stone-200">
                                    @php
                                        $s = $data['scenario'];
                                        $fees = is_array($data['fees'] ?? null) ? $data['fees'] : null;
                                        $withDirect = is_array($fees['withDirect'] ?? null) ? $fees['withDirect'] : null;
                                        $allPayFast = is_array($fees['allPayFast'] ?? null) ? $fees['allPayFast'] : null;
                                        $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 2).'%';
                                        $scenarioRows = [
                                            'Direct club payments' => ($data['scenario']['directClubSharePct'] ?? null) === null ? '—' : $data['scenario']['directClubSharePct'] . '%',
                                            'SAPRF' => $money($s['federation'] ?? null),
                                            'Platform' => $money($s['platform'] ?? null),
                                            'PayFast processing' => $money($s['gateway'] ?? null),
                                            'PayFast payout' => $money($s['payout'] ?? null),
                                            'Total fees' => $money($s['totalDeductions'] ?? null),
                                            'Cash balance after fees' => $money($s['cashBalance'] ?? null),
                                            'Scenario break-even fee' => $money($s['breakEvenFee'] ?? null),
                                            'Scenario break-even attendance' => $s['breakEvenAttendance'] ?? '—',
                                        ];
                                    @endphp
                                    @foreach($scenarioRows as $label => $value)
                                        <div class="py-1.5 grid grid-cols-2 gap-2">
                                            <dt class="text-stone-500">{{ $label }}</dt>
                                            <dd class="text-stone-900 font-mono text-right">{{ $value }}</dd>
                                        </div>
                                    @endforeach
                                </dl>

                                @if($allPayFast)
                                    <div class="mt-4 rounded-lg border border-stone-200 bg-stone-50 p-3">
                                        <div class="text-xs font-semibold uppercase tracking-wider text-stone-500">Fee routing comparison</div>
                                        <div class="mt-2 grid grid-cols-3 gap-2 text-xs text-stone-600">
                                            <div></div>
                                            <div class="text-right font-semibold">All through PayFast</div>
                                            <div class="text-right font-semibold">With direct club pmts</div>
                                        </div>
                                        @foreach([
                                            'SAPRF' => 'saprf',
                                            'Platform' => 'platform',
                                            'PayFast processing' => 'processing',
                                            'PayFast payout' => 'payout',
                                            'Total fees' => 'totalFees',
                                            'Cash balance after fees' => 'cashBalanceAfterFees',
                                        ] as $label => $key)
                                            <div class="mt-1 grid grid-cols-3 gap-2 text-sm">
                                                <div class="text-stone-500">{{ $label }}</div>
                                                <div class="font-mono text-right text-stone-900">{{ $money($allPayFast[$key] ?? null) }}</div>
                                                <div class="font-mono text-right text-stone-900">{{ $money(($withDirect ?? $allPayFast)[$key] ?? null) }}</div>
                                            </div>
                                        @endforeach
                                        <div class="mt-1 grid grid-cols-3 gap-2 text-sm">
                                            <div class="text-stone-500">% of paid revenue</div>
                                            <div class="font-mono text-right text-stone-900">{{ $pct($allPayFast['percentOfPaidRevenue'] ?? null) }}</div>
                                            <div class="font-mono text-right text-stone-900">{{ $pct(($withDirect ?? $allPayFast)['percentOfPaidRevenue'] ?? null) }}</div>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        </div>

                        {{-- Cost lines --}}
                        <div class="px-6 pb-6">
                            <h3 class="text-sm font-semibold uppercase tracking-wider text-stone-500 mb-2">Cost lines entered</h3>
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead class="bg-stone-50">
                                        <tr>
                                            <th class="px-3 py-2 text-left text-xs font-semibold text-stone-500 uppercase tracking-wider">Line</th>
                                            <th class="px-3 py-2 text-left text-xs font-semibold text-stone-500 uppercase tracking-wider">Once-off / qty×rate</th>
                                            <th class="px-3 py-2 text-left text-xs font-semibold text-stone-500 uppercase tracking-wider">Per day</th>
                                            <th class="px-3 py-2 text-left text-xs font-semibold text-stone-500 uppercase tracking-wider">Per attendee</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-stone-200">
                                        @php
                                            $expenses = is_array($answer['expenses'] ?? null) ? $answer['expenses'] : [];
                                            $allLabels = $personnelLabels
                                                + collect($costSections)->collapse()->all()
                                                + $deductionLabels;
                                            $deductionsAnswer = is_array($answer['deductions'] ?? null) ? $answer['deductions'] : [];
                                        @endphp
                                        @foreach($personnelLabels as $key => $label)
                                            @php $record = $expenses[$key] ?? []; @endphp
                                            @if(!empty(array_filter($record, fn($v) => $v !== '' && $v !== null)))
                                                <tr>
                                                    <td class="px-3 py-1.5 text-stone-900">{{ $label }}</td>
                                                    <td class="px-3 py-1.5 font-mono text-stone-700">
                                                        @if(!empty($record['quantity']) || !empty($record['unitPrice']))
                                                            {{ $record['quantity'] ?? '—' }} × {{ $money($record['unitPrice'] ?? null) }}
                                                            @if(!empty($record['paidDays']) && (int) $record['paidDays'] > 1)
                                                                × {{ $record['paidDays'] }} days
                                                            @endif
                                                        @else
                                                            {{ $money($record['fixed'] ?? null) }}
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['daily'] ?? null) }}</td>
                                                    <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['unit'] ?? null) }}</td>
                                                </tr>
                                            @endif
                                        @endforeach
                                        @foreach($costSections as $heading => $names)
                                            @foreach($names as $key => $label)
                                                @php $record = $expenses[$key] ?? []; @endphp
                                                @if(!empty(array_filter($record, fn($v) => $v !== '' && $v !== null)))
                                                    <tr>
                                                        <td class="px-3 py-1.5 text-stone-900">{{ $label }}</td>
                                                        <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['fixed'] ?? null) }}</td>
                                                        <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['daily'] ?? null) }}</td>
                                                        <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['unit'] ?? null) }}</td>
                                                    </tr>
                                                @endif
                                            @endforeach
                                        @endforeach
                                        @foreach($deductionLabels as $key => $label)
                                            @php $record = $deductionsAnswer[$key] ?? []; @endphp
                                            @if(!empty(array_filter($record, fn($v) => $v !== '' && $v !== null)))
                                                <tr class="bg-stone-50/60">
                                                    <td class="px-3 py-1.5 text-stone-900">Reported charge · {{ $label }}</td>
                                                    <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['fixed'] ?? null) }}</td>
                                                    <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['daily'] ?? null) }}</td>
                                                    <td class="px-3 py-1.5 font-mono text-stone-700">{{ $money($record['unit'] ?? null) }}</td>
                                                </tr>
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            @if(!empty($data['notes']))
                                <h3 class="text-sm font-semibold uppercase tracking-wider text-stone-500 mt-4 mb-2">Notes</h3>
                                <p class="text-sm text-stone-700 whitespace-pre-wrap">{{ $data['notes'] }}</p>
                            @endif

                            @php $picture = $data['fullCostPicture'] ?? []; @endphp
                            @if(is_array($picture) && array_filter($picture, fn($v) => $v !== null && $v !== ''))
                                <h3 class="text-sm font-semibold uppercase tracking-wider text-stone-500 mt-4 mb-2">Full cost picture (optional, MD-reported)</h3>
                                <dl class="text-sm divide-y divide-stone-200">
                                    @php
                                        $pictureRows = array_filter([
                                            'Volunteer hours' => $picture['volunteerHours'] !== null ? number_format($picture['volunteerHours'], 1) : null,
                                            'R per hour if paid' => $picture['volunteerRate'] !== null ? $money($picture['volunteerRate']) : null,
                                            'Implied volunteer cost' => $picture['volunteerCost'] !== null ? $money($picture['volunteerCost']) : null,
                                            'Donated items' => $picture['donatedValue'] !== null ? $money($picture['donatedValue']) : null,
                                            'Reusable equipment share' => $picture['reusableSharePct'] !== null ? number_format($picture['reusableSharePct'], 1).'%' : null,
                                        ], fn($v) => $v !== null);
                                    @endphp
                                    @foreach($pictureRows as $label => $value)
                                        <div class="py-1.5 grid grid-cols-2 gap-2">
                                            <dt class="text-stone-500">{{ $label }}</dt>
                                            <dd class="text-stone-900 font-mono text-right">{{ $value }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                                @if(!empty($picture['shooterReceived']))
                                    <p class="text-sm text-stone-500 mt-2">What shooters got with entry:</p>
                                    <p class="text-sm text-stone-700 whitespace-pre-wrap">{{ $picture['shooterReceived'] }}</p>
                                @endif
                            @endif
                        </div>
                    </div>
                @endif
            @endforeach
        @endforeach

        @if(!empty($answers['respondent']['notes']))
            <div class="rounded-xl border border-stone-200 bg-white shadow-sm p-6">
                <h3 class="text-sm font-semibold uppercase tracking-wider text-stone-500">Respondent notes</h3>
                <p class="mt-2 text-sm text-stone-700 whitespace-pre-wrap">{{ $answers['respondent']['notes'] }}</p>
            </div>
        @endif
    </div>
</x-layouts.app>
