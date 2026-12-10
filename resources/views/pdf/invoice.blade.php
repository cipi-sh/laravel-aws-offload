<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->number }}</title>
    <style>
        @page { margin: 32px 40px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #1c1917; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        .muted { color: #78716c; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        th { text-align: left; font-weight: normal; color: #78716c; border-bottom: 1px solid #d6d3d1; padding: 4px 0; }
        td { padding: 4px 0; border-bottom: 1px solid #f5f5f4; }
        .right { text-align: right; }
        .total td { font-weight: bold; border-bottom: 0; padding-top: 8px; }
        .badge { margin-top: 24px; padding: 8px 10px; background: #fffbeb; border: 1px solid #fde68a; }
        .annex { page-break-before: always; }
    </style>
</head>
<body>
    <table style="margin-top: 0">
        <tr>
            <td style="border: 0">
                <h1>Invoice {{ $invoice->number }}</h1>
                <div class="muted">Issued {{ $invoice->issued_on->toFormattedDateString() }} · due {{ $invoice->due_on->toFormattedDateString() }}</div>
            </td>
            <td class="right" style="border: 0">
                <strong>{{ config('app.name') }}</strong><br>
                <span class="muted">A demo of Cipi Serverless</span>
            </td>
        </tr>
    </table>

    <p style="margin-top: 24px">
        <strong>Bill to</strong><br>
        {{ $invoice->customer?->name }}<br>
        <span class="muted">{{ $invoice->customer?->email }} · {{ $invoice->customer?->country }}</span>
    </p>

    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th class="right">Quantity</th>
                <th class="right">Unit</th>
                <th class="right">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice->lines as $line)
                <tr>
                    <td>{{ $line['item'] }}</td>
                    <td class="right">{{ $line['quantity'] }}</td>
                    <td class="right">{{ \App\Models\Invoice::money($line['unit_cents'], $invoice->currency) }}</td>
                    <td class="right">{{ \App\Models\Invoice::money($line['quantity'] * $line['unit_cents'], $invoice->currency) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="3" class="right">Total</td>
                <td class="right">{{ \App\Models\Invoice::money($invoice->total_cents, $invoice->currency) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="badge">
        @if ($runtime['where'] === 'lambda')
            Rendered on <strong>AWS Lambda</strong>: {{ $runtime['function'] }}, version {{ $runtime['version'] }},
            {{ $runtime['memory_mb'] }} MB, instance {{ $runtime['instance'] }}{{ $runtime['cold_start'] ? ' (cold start)' : '' }}.
        @else
            Rendered on <strong>the Cipi server</strong>: {{ $runtime['host'] }}, release {{ $runtime['release'] }}.
        @endif
        Status: {{ $invoice->status }}{{ $invoice->paid_at ? ', paid '.$invoice->paid_at->toDayDateTimeString() : '' }}.
    </div>

    @if (! empty($annex))
        <div class="annex">
            <h1 style="font-size: 16px">Usage annex</h1>
            <div class="muted">{{ count($annex) }} lines — the heavier render behind “30-page PDF”.</div>
            <table>
                <thead>
                    <tr>
                        <th>Day</th>
                        <th>Item</th>
                        <th class="right">Quantity</th>
                        <th class="right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($annex as $row)
                        <tr>
                            <td>{{ $row['day'] }}</td>
                            <td>{{ $row['item'] }}</td>
                            <td class="right">{{ $row['quantity'] }}</td>
                            <td class="right">{{ \App\Models\Invoice::money($row['cents'], $invoice->currency) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</body>
</html>
