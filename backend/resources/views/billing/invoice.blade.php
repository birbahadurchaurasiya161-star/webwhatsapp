@php
    /** @var \App\Models\Invoice $invoice */
    $money = fn ($v) => '₹'.number_format((float) $v, 2);
    $seller = $invoice->seller;
    $buyer = $invoice->buyer;
    // Business के workspace timezone में (default Asia/Kolkata) — server UTC नहीं
    $tz = \App\Models\Tenant::query()->whereKey($invoice->tenant_id)->value('timezone') ?: 'Asia/Kolkata';
    $payment = $invoice->payment;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->number }}</title>
    <style>
        @page { margin: 32px 36px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0f172a; }
        h1 { font-size: 20px; margin: 0; }
        .muted { color: #64748b; }
        .row { width: 100%; }
        .row td { vertical-align: top; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 18px; }
        table.items th { text-align: left; background: #f1f5f9; padding: 7px 8px; font-size: 9px; text-transform: uppercase; color: #475569; }
        table.items td { padding: 8px; border-bottom: 1px solid #e2e8f0; }
        .right { text-align: right; }
        .totals { width: 45%; margin-left: 55%; margin-top: 10px; border-collapse: collapse; }
        .totals td { padding: 4px 8px; }
        .totals .grand td { border-top: 1px solid #0f172a; font-weight: bold; font-size: 12px; }
        .box { border: 1px solid #e2e8f0; padding: 10px; margin-top: 18px; }
        .watermark { position: fixed; top: 38%; left: 6%; font-size: 54px; color: #fecaca; transform: rotate(-24deg); }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 8px; background: #dcfce7; color: #166534; font-weight: bold; }
    </style>
</head>
<body>
@if ($invoice->mode === 'test')
    <div class="watermark">TEST MODE — NOT VALID</div>
@endif

<table class="row">
    <tr>
        <td>
            <h1>{{ $invoice->mode === 'test' ? 'Test invoice' : 'Invoice' }}</h1>
            <div class="muted">{{ $invoice->number }}</div>
        </td>
        <td class="right">
            <strong>{{ $seller['name'] ?? '' }}</strong><br>
            @if (! empty($seller['address']))
                {!! nl2br(e($seller['address'])) !!}<br>
            @endif
            @if (! empty($seller['gstin']))
                GSTIN: {{ $seller['gstin'] }}<br>
            @endif
            @if (! empty($seller['email']))
                {{ $seller['email'] }}
            @endif
        </td>
    </tr>
</table>

<table class="row" style="margin-top: 22px;">
    <tr>
        <td>
            <div class="muted">Billed to</div>
            <strong>{{ $buyer['name'] ?? '' }}</strong><br>
            @if (! empty($buyer['email'])) {{ $buyer['email'] }}<br> @endif
            @if (! empty($buyer['phone'])) {{ $buyer['phone'] }} @endif
        </td>
        <td class="right">
            <div class="muted">Invoice date</div>
            <strong>{{ $invoice->issued_at->timezone($tz)->format('d M Y') }}</strong><br>
            <span class="muted">Payment request</span> {{ $invoice->order?->number }}<br>
            <span class="badge">Paid</span>
        </td>
    </tr>
</table>

<table class="items">
    <thead>
    <tr><th>Description</th><th>Period</th><th class="right">Amount</th></tr>
    </thead>
    <tbody>
    @foreach ($invoice->items as $item)
        <tr>
            <td>{{ $item['description'] }}</td>
            <td>
                @if (! empty($item['period_start']))
                    {{ \Illuminate\Support\Carbon::parse($item['period_start'])->format('d M Y') }} –
                    {{ \Illuminate\Support\Carbon::parse($item['period_end'])->format('d M Y') }}
                @else
                    —
                @endif
            </td>
            <td class="right">{{ $money($item['amount']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="totals">
    <tr><td>Subtotal</td><td class="right">{{ $money($invoice->subtotal) }}</td></tr>
    @if ((float) $invoice->credit > 0)
        <tr><td>Credit for unused days</td><td class="right">− {{ $money($invoice->credit) }}</td></tr>
    @endif
    <tr class="grand"><td>Total paid ({{ $invoice->currency }})</td><td class="right">{{ $money($invoice->total) }}</td></tr>
</table>

<div class="box">
    <strong>Payment</strong><br>
    @if ($payment)
        Method: {{ $payment->gateway === 'websikhpay' ? 'UPI (online)' : str_replace('_', ' ', ucfirst((string) $payment->method)) }}<br>
        Reference: {{ $payment->reference ?? '—' }}<br>
        Paid on: {{ $payment->paid_at?->timezone($tz)->format('d M Y, h:i A') ?? '—' }}
        @if ((float) $payment->refunded_amount > 0 && $payment->refund_status === 'processed')
            <br><strong>Refunded: {{ $money($payment->refunded_amount) }}</strong> ({{ $payment->refunded_at?->timezone($tz)->format('d M Y') }}, ref {{ $payment->refund_reference }})
        @endif
    @endif
</div>

<p class="muted" style="margin-top: 22px;">
    This is a computer-generated invoice and does not need a signature.
    @if (empty($seller['gstin']))
        No GST has been charged on this invoice.
    @endif
</p>
</body>
</html>
