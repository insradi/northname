{{-- The yearly income summary PDF (P54) for the shop's accountant. English like the admin: sums only, not tax advice. --}}
@php
    use App\Billing\Income\IncomeYear;
    use App\Support\Localization\LocaleFormat;

    $money = fn (int $cents): string => LocaleFormat::money($cents, 'EUR', 'en');
    $costs = $report->costByRegistry();
    $notes = $report->notes();
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ \App\Support\Brand::name() }} income summary {{ $report->year }}</title>
    <style>
        @font-face { font-family: 'Hanken'; src: url('{{ $fonts }}/hanken-grotesk-400.ttf') format('truetype'); font-weight: 400; }
        @font-face { font-family: 'Hanken'; src: url('{{ $fonts }}/hanken-grotesk-600.ttf') format('truetype'); font-weight: 600; }
        @font-face { font-family: 'Familjen'; src: url('{{ $fonts }}/familjen-grotesk-700.ttf') format('truetype'); font-weight: 700; }
        @page { margin: 20mm 18mm 22mm; }
        body { font-family: 'Hanken', 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #102029; line-height: 1.45; }
        h1 { font-family: 'Familjen', 'DejaVu Sans', sans-serif; font-size: 18pt; margin: 0 0 1.5mm; }
        h2 { font-family: 'Familjen', 'DejaVu Sans', sans-serif; font-size: 11pt; margin: 7mm 0 2mm; }
        p { margin: 0 0 2mm; }
        .muted { color: #56676C; }
        .head { width: 100%; margin-bottom: 4mm; }
        .head td { vertical-align: top; }
        .logo { height: 11mm; }
        table.figures { width: 100%; border-collapse: collapse; }
        table.figures th { text-align: left; font-size: 8pt; text-transform: uppercase; letter-spacing: .05em; color: #56676C; border-bottom: .4pt solid #CAD4D2; padding: 0 0 1.5mm; font-weight: 400; }
        table.figures td { padding: 1.4mm 0; border-bottom: .4pt solid #E4EAE8; }
        table.figures tfoot td { font-weight: 600; border-top: .6pt solid #102029; border-bottom: none; padding-top: 2mm; }
        table.small { width: 60%; }
        .right { text-align: right; }
        .note { margin-top: 3mm; padding: 2.5mm 3.5mm; background: #EDF1EF; }
        ul { margin: 0; padding-left: 4.5mm; }
        li { margin-bottom: 1.2mm; }
        footer { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 8pt; color: #56676C; }
    </style>
</head>
<body>
<table class="head">
    <tr>
        <td>
            @if (is_file($logo))
                <img class="logo" src="{{ $logo }}" alt="{{ \App\Support\Brand::name() }}">
            @else
                <h1>{{ \App\Support\Brand::name() }}</h1>
            @endif
        </td>
        <td class="right">
            <h1>Income summary {{ $report->year }}</h1>
            <div>{{ $report->period() }}{{ $report->complete ? '' : ' (the year is not over yet)' }}</div>
            <div class="muted">Generated {{ $generatedAt->format('j F Y, H:i') }} UTC</div>
        </td>
    </tr>
</table>

<h2>Month by month</h2>
<table class="figures">
    <thead>
        <tr>
            <th>Month</th>
            <th class="right">Sales</th>
            <th class="right">Refunds</th>
            <th class="right">Net sales</th>
            <th class="right">Wholesale cost</th>
            <th class="right">Gross margin</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($report->months as $month)
            <tr>
                <td>{{ $month->name() }}</td>
                <td class="right">{{ $money($month->salesCents) }}</td>
                <td class="right">{{ $money($month->refundsCents) }}</td>
                <td class="right">{{ $money($month->netSalesCents()) }}</td>
                <td class="right">{{ $money($month->costCents()) }}</td>
                <td class="right">{{ $money($month->marginCents()) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td>{{ $report->year }}</td>
            <td class="right">{{ $money($report->salesCents()) }}</td>
            <td class="right">{{ $money($report->refundsCents()) }}</td>
            <td class="right">{{ $money($report->netSalesCents()) }}</td>
            <td class="right">{{ $money($report->costCents()) }}</td>
            <td class="right">{{ $money($report->marginCents()) }}</td>
        </tr>
    </tfoot>
</table>

<h2>Wholesale cost by registry</h2>
<table class="figures small">
    <tbody>
        @foreach ($costs as $registry => $cents)
            <tr>
                <td>{{ IncomeYear::REGISTRIES[$registry] }}</td>
                <td class="right">{{ $money($cents) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td>Total</td>
            <td class="right">{{ $money($report->costCents()) }}</td>
        </tr>
    </tfoot>
</table>

<h2>Money received</h2>
<table class="figures small">
    <tbody>
        @foreach ($report->receivedByMethod as $method => $cents)
            <tr>
                <td>{{ IncomeYear::METHODS[$method] }}</td>
                <td class="right">{{ $money($cents) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td>Total</td>
            <td class="right">{{ $money($report->receivedCents()) }}</td>
        </tr>
    </tfoot>
</table>
<p class="note">
    Account credit top-ups and overpayments are included: they are money received, but not sales until the credit
    is spent. Gateway fees are not recorded here: PayPal's fees are on PayPal's own statements and bank
    charges on the bank statement. BTCPay Server takes no fee of its own.
</p>

<h2>Account credit</h2>
<table class="figures small">
    <tbody>
        <tr>
            <td>Held by customers on {{ $report->from->format('j F Y') }}</td>
            <td class="right">{{ $money($report->creditHeldAtStartCents) }}</td>
        </tr>
        <tr>
            <td>Held by customers on {{ $report->until->format('j F Y') }}</td>
            <td class="right">{{ $money($report->creditHeldAtEndCents) }}</td>
        </tr>
    </tbody>
</table>
<p class="muted">Paid in advance and not spent yet: customers can spend it on orders or have it paid out.</p>

<h2>Not in the sums above</h2>
@if ($notes === [])
    <p>Nothing: every paid order was delivered, and every refund decided was completed.</p>
@else
    <ul>
        @foreach ($notes as $note)
            <li>{{ $note }}</li>
        @endforeach
    </ul>
@endif

<h2>VAT</h2>
@if ($report->vatCents === 0)
    <p>No VAT was charged: the amounts above are without VAT.</p>
@else
    <p>VAT charged, from the invoices less credit notes: {{ $money($report->vatCents) }}. The amounts above include it.</p>
@endif
<p>
    Net sales are {{ $report->thresholdPercent() }} % of the {{ $money($report->thresholdCents) }} VAT registration
    threshold set in Settings → Billing.
</p>

<h2>How the figures are made</h2>
<p><strong>Sales</strong> are the domains in paid orders, on the day the order was paid. Account credit top-ups are not sales: they become sales when the credit is spent on an order.</p>
<p><strong>Refunds</strong> are completed refunds of those orders, to account credit, to the payment method or by bank transfer, on the day they completed, whichever year the order was paid in. Credit paid out on request and refunded top-ups give back prepayments, not sales.</p>
<p><strong>Wholesale cost</strong> is the registry's cost recorded at checkout, for what was delivered, in the month the order was paid. <strong>Gross margin</strong> is net sales less wholesale cost.</p>
<p class="note">Sums of the shop's own records, for the accountant. No tax is calculated here and nothing in this summary is tax advice. Dates are UTC, as on the invoices.</p>

<footer>{{ \App\Support\Brand::name() }} · Income summary {{ $report->year }} · {{ $report->period() }}</footer>
</body>
</html>
