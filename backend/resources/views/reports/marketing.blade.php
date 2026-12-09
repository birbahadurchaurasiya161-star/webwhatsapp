<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Marketing report</title>
    <style>
        @page { margin: 28px 30px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        .muted { color: #64748b; }
        .kpis { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 12px -6px 6px; }
        .kpi { border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px; }
        .kpi .v { font-size: 15px; font-weight: bold; margin-top: 2px; }
        h2 { font-size: 11px; margin: 16px 0 4px; color: #047857; }
        table.t { width: 100%; border-collapse: collapse; page-break-inside: auto; }
        table.t th { text-align: left; background: #f1f5f9; color: #334155; font-weight: bold; padding: 4px 5px; border-bottom: 1px solid #cbd5e1; }
        table.t td { padding: 3px 5px; border-bottom: 1px solid #eef2f6; }
        table.t tr { page-break-inside: avoid; }
        td.n, th.n { text-align: right; }
        .note { margin-top: 14px; padding: 8px 10px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 6px; color: #78350f; }
        .empty { color: #94a3b8; font-style: italic; padding: 4px 0; }
    </style>
</head>
<body>
    @php($s = $report['summary'])
    <h1>Marketing report — {{ $business }}</h1>
    <div class="muted">
        {{ $report['range']['from'] }} to {{ $report['range']['to'] }} ({{ $report['range']['timezone'] }}) ·
        generated {{ \Carbon\CarbonImmutable::parse($report['generated_at'])->setTimezone($report['range']['timezone'])->format('d M Y, H:i') }} ·
        all numbers are from CRM records; nothing is estimated
    </div>

    <table class="kpis">
        <tr>
            <td class="kpi"><div class="muted">Leads</div><div class="v">{{ number_format($s['leads']) }}</div><div class="muted">previous period: {{ number_format($s['previous']['leads']) }}</div></td>
            <td class="kpi"><div class="muted">Converted</div><div class="v">{{ number_format($s['converted']) }}</div><div class="muted">previous period: {{ number_format($s['previous']['converted']) }}</div></td>
            <td class="kpi"><div class="muted">Conversion rate</div><div class="v">{{ $s['conversion_rate'] === null ? '—' : $s['conversion_rate'].'%' }}</div><div class="muted">of leads created in this period</div></td>
            <td class="kpi"><div class="muted">Converted value</div><div class="v">INR {{ number_format($s['converted_value'], 0) }}</div><div class="muted">&nbsp;</div></td>
        </tr>
    </table>

    @foreach (array_slice($sections, 1, -1) as [$title, $headers, $rows])
        <h2>{{ $title }}</h2>
        @if (count($rows) === 0)
            <div class="empty">No data in this period.</div>
        @else
            <table class="t">
                <thead>
                    <tr>
                        @foreach ($headers as $h)
                            <th class="{{ $loop->first ? '' : 'n' }}">{{ $h }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            @foreach ($row as $cell)
                                <td class="{{ is_int($cell) || is_float($cell) ? 'n' : '' }}">{{ is_float($cell) ? rtrim(rtrim(number_format($cell, 2), '0'), '.') : $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endforeach

    <div class="note">
        <strong>Not shown on purpose:</strong> ad spend, impressions, reach, clicks on ads, CTR and cost per lead for Facebook / Instagram,
        and YouTube views for this date range. {{ $report['not_available']['reason'] }}
    </div>
</body>
</html>
