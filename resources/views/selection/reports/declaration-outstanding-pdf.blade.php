<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $cycle->series }} {{ $cycle->season }} declarations outstanding</title>
    <style>
        @page { margin: 28px 32px 40px 32px; }
        body {
            font-family: DejaVu Sans, Helvetica, Arial, sans-serif;
            color: #1c1917;
            font-size: 9px;
            line-height: 1.35;
            margin: 0;
        }
        .mast { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .mast td { vertical-align: middle; }
        .brands { border-collapse: collapse; }
        .brands td { vertical-align: middle; padding: 0 4mm 0 0; }
        .brands img.saprf { height: 14mm; }
        .brands img.series { height: 13mm; }
        .brands img.iprf { width: 42mm; }
        .brands .mark {
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 1.5px;
            color: #92400e;
            margin: 0;
        }
        .title-cell { padding-left: 2mm; }
        .kicker {
            font-size: 8px;
            letter-spacing: 1.4px;
            text-transform: uppercase;
            color: #92400e;
            font-weight: 700;
            margin: 0;
        }
        h1 {
            font-size: 18px;
            margin: 1px 0 2px;
            color: #1c1917;
            letter-spacing: -0.2px;
        }
        .meta { font-size: 8px; color: #57534e; margin: 0; }
        .rule { border: none; border-top: 3px solid #92400e; margin: 0 0 12px; }
        .summary { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 0 12px; }
        .summary td {
            width: 33%;
            background: #fffbeb;
            border: 1px solid #fde68a;
            padding: 7px 8px;
        }
        .summary .label {
            font-size: 7px;
            font-weight: 700;
            letter-spacing: 0.6px;
            text-transform: uppercase;
            color: #92400e;
            margin: 0;
        }
        .summary .value { font-size: 16px; font-weight: 700; margin: 1px 0 0; color: #78350f; }
        .intro { font-size: 8px; color: #44403c; margin: 0 0 12px; }
        h2 {
            font-size: 13px;
            margin: 14px 0 4px;
            color: #92400e;
            border-bottom: 1px solid #d6d3d1;
            padding-bottom: 2px;
        }
        table.rank { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        table.rank th {
            text-align: left;
            font-size: 7px;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            color: #78716c;
            border-bottom: 1px solid #a8a29e;
            padding: 4px 4px;
        }
        table.rank td {
            padding: 4px 4px;
            border-bottom: 1px solid #e7e5e4;
            vertical-align: top;
        }
        table.rank tr.alt td { background: #fafaf9; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .rank-no { font-weight: 700; color: #92400e; }
        .who { font-weight: 700; }
        .subline { color: #78716c; font-size: 7.5px; }
        .empty { color: #a8a29e; font-style: italic; }
        .footer {
            margin-top: 10px;
            font-size: 7px;
            color: #a8a29e;
        }
    </style>
</head>
<body>
    <table class="mast">
        <tr>
            <td>
                <table class="brands">
                    <tr>
                        <td>
                            @if ($logo)
                                <img class="saprf" src="{{ $logo }}" alt="SAPRF">
                            @else
                                <p class="mark">SAPRF</p>
                            @endif
                        </td>
                        <td>
                            @if ($seriesLogo)
                                <img class="series" src="{{ $seriesLogo }}" alt="{{ $cycle->series }}">
                            @else
                                <p class="mark">{{ $cycle->series }}</p>
                            @endif
                        </td>
                        <td>
                            @if ($iprfLogo)
                                <img class="iprf" src="{{ $iprfLogo }}" alt="International Precision Rifle Federation">
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
            <td class="title-cell">
                <p class="kicker">South African Precision Rifle Federation</p>
                <h1>{{ $cycle->series }} {{ $cycle->season }} · declarations outstanding</h1>
                <p class="meta">
                    {{ $cycle->championship_name }}
                    · Qualifying {{ $cycle->qualifying_period_start?->format('j M Y') }} – {{ $cycle->qualifying_period_end?->format('j M Y') }}
                    · Declaration deadline {{ $cycle->declaration_deadline?->format('j M Y') }}
                    · Prepared {{ $generatedAt->timezone(config('app.timezone'))->format('j M Y H:i') }}
                </p>
            </td>
        </tr>
    </table>
    <hr class="rule">

    <table class="summary">
        <tr>
            <td>
                <p class="label">Declarations outstanding</p>
                <p class="value">{{ $report['summary']['declaration_outstanding'] }}</p>
            </td>
            <td>
                <p class="label">Divisions affected</p>
                <p class="value">{{ $report['summary']['divisions'] }}</p>
            </td>
            <td>
                <p class="label">Declaration deadline</p>
                <p class="value">{{ $cycle->declaration_deadline?->format('j M Y') ?? '—' }}</p>
            </td>
        </tr>
    </table>

    <p class="intro">
        Every shooter listed below has met every eligibility and participation criterion for selection in this cycle, but has not yet submitted the Eligibility to Compete declaration. They are placed in the division their counted matches were shot in and ranked by the published selection formula so you can see who matters most to chase before the deadline.
    </p>

    @forelse ($report['divisions'] as $division)
        <h2>{{ $division['name'] }}</h2>
        <table class="rank">
            <thead>
                <tr>
                    <th style="width: 28px;">Rank</th>
                    <th>Shooter</th>
                    <th>Email</th>
                    <th>Club</th>
                    <th>SAPRF #</th>
                    <th class="num">Weighted</th>
                    <th class="num">Selection %</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($division['shooters'] as $index => $shooter)
                    <tr class="{{ $index % 2 === 1 ? 'alt' : '' }}">
                        <td class="rank-no">{{ $shooter['rank'] }}</td>
                        <td>
                            <div class="who">{{ $shooter['name'] }}</div>
                            <div class="subline">{{ $shooter['province'] ?: '—' }}</div>
                        </td>
                        <td>{{ $shooter['email'] ?: '—' }}</td>
                        <td>{{ $shooter['club'] ?: '—' }}</td>
                        <td>{{ $shooter['saprf_number'] ?: '—' }}</td>
                        <td class="num">{{ number_format($shooter['raw_weighted_pct'], 2) }}</td>
                        <td class="num">{{ number_format($shooter['division_pct'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @empty
        <p class="empty">No shooter is currently waiting only on the Eligibility to Compete declaration.</p>
    @endforelse

    <p class="footer">
        SAPRF selector working paper · {{ $cycle->series }} {{ $cycle->season }} · Policy v{{ $cycle->activePolicy?->version ?? '—' }}
        · Only shooters with every other criterion met are listed.
    </p>
</body>
</html>
