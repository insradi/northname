{{-- The invoice PDF (P35). Everything comes from the invoice's own stored data, so an old document prints as it was. --}}
@php
    use App\Support\Localization\LocaleFormat;

    $seller = $invoice->seller ?? [];
    $buyer = $invoice->buyer ?? [];
    $showsVat = $invoice->vat_cents > 0 || ($invoice->lines->first()?->vat_rate_bp ?? 0) > 0;
    $wording = \App\Billing\Invoices\InvoiceIssuer::wordingFor($invoice->vat_scheme);
    $money = fn (int $cents): string => LocaleFormat::money($cents, $invoice->currency, $invoice->locale);
@endphp
<!doctype html>
<html lang="{{ $invoice->locale }}">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->full_number }}</title>
    <style>
        @font-face { font-family: 'Hanken'; src: url('{{ $fonts }}/hanken-grotesk-400.ttf') format('truetype'); font-weight: 400; }
        @font-face { font-family: 'Hanken'; src: url('{{ $fonts }}/hanken-grotesk-600.ttf') format('truetype'); font-weight: 600; }
        @font-face { font-family: 'Familjen'; src: url('{{ $fonts }}/familjen-grotesk-700.ttf') format('truetype'); font-weight: 700; }
        @page { margin: 22mm 18mm 24mm; }
        body { font-family: 'Hanken', 'DejaVu Sans', sans-serif; font-size: 10.5pt; color: #102029; line-height: 1.5; }
        h1 { font-family: 'Familjen', 'DejaVu Sans', sans-serif; font-size: 20pt; margin: 0 0 2mm; }
        .muted { color: #56676C; }
        .head { width: 100%; margin-bottom: 10mm; }
        .head td { vertical-align: top; }
        .logo { height: 12mm; }
        .parties { width: 100%; margin-bottom: 8mm; }
        .parties td { vertical-align: top; width: 50%; padding-right: 8mm; }
        .label { font-size: 8.5pt; text-transform: uppercase; letter-spacing: .06em; color: #56676C; margin-bottom: 1.5mm; }
        table.lines { width: 100%; border-collapse: collapse; margin-top: 4mm; }
        table.lines th { text-align: left; font-size: 8.5pt; text-transform: uppercase; letter-spacing: .06em; color: #56676C; border-bottom: .4pt solid #CAD4D2; padding: 0 0 2mm; }
        table.lines td { padding: 2.5mm 0; border-bottom: .4pt solid #E4EAE8; }
        .right { text-align: right; }
        .totals { width: 62mm; margin-left: auto; margin-top: 4mm; border-collapse: collapse; }
        .totals td { padding: 1.2mm 0; }
        .totals tr.grand td { font-weight: 600; border-top: .6pt solid #102029; padding-top: 2mm; }
        .note { margin-top: 8mm; padding: 3mm 4mm; background: #EDF1EF; }
        footer { position: fixed; bottom: -14mm; left: 0; right: 0; font-size: 8.5pt; color: #56676C; }
        .demo { margin: 0 0 6mm; padding: 2.5mm 4mm; border: .6pt solid #9B4332; color: #9B4332; font-weight: 600; }
    </style>
</head>
<body>
@if (\App\Demo\Demo::on())
    <p class="demo">{{ __('Made by a demo. This is no invoice, and nobody has paid anything.') }}</p>
@endif
<table class="head">
    <tr>
        <td>
            @if (is_file($logo))
                <img class="logo" src="{{ $logo }}" alt="{{ $seller['name'] ?? '' }}">
            @else
                <h1>{{ $seller['name'] ?? '' }}</h1>
            @endif
        </td>
        <td class="right">
            <h1>{{ __('Invoice') }}</h1>
            <div>{{ $invoice->full_number }}</div>
            <div class="muted">{{ __('Date: :date', ['date' => LocaleFormat::date($invoice->issued_at, $invoice->locale)]) }}</div>
            <div class="muted">{{ __('Paid') }}</div>
        </td>
    </tr>
</table>

<table class="parties">
    <tr>
        <td>
            <div class="label">{{ __('Seller') }}</div>
            <div><strong>{{ $seller['name'] ?? '' }}</strong></div>
            @foreach (preg_split('/\r?\n/', (string) ($seller['address'] ?? '')) as $line)
                <div>{{ $line }}</div>
            @endforeach
            <div>{{ $seller['email'] ?? '' }}</div>
            @if (! empty($seller['business_id']))
                <div>{{ __('Business ID: :id', ['id' => $seller['business_id']]) }}</div>
            @endif
            @if (! empty($seller['vat_id']))
                <div>{{ __('VAT ID: :id', ['id' => $seller['vat_id']]) }}</div>
            @endif
        </td>
        <td>
            <div class="label">{{ __('Bill to') }}</div>
            @if (! empty($buyer['organization']))
                <div><strong>{{ $buyer['organization'] }}</strong></div>
            @endif
            <div>{{ $buyer['name'] ?? ($buyer['account'] ?? '') }}</div>
            @foreach ([$buyer['address_line1'] ?? null, $buyer['address_line2'] ?? null] as $line)
                @if ($line)
                    <div>{{ $line }}</div>
                @endif
            @endforeach
            <div>{{ trim(($buyer['postal_code'] ?? '').' '.($buyer['city'] ?? '')) }}</div>
            <div>{{ $buyer['country'] ?? '' }}</div>
            @if (! empty($buyer['vat_id']))
                <div>{{ __('VAT ID: :id', ['id' => $buyer['vat_id']]) }}</div>
            @endif
        </td>
    </tr>
</table>

<table class="lines">
    <thead>
        <tr>
            <th>{{ __('Description') }}</th>
            @if ($showsVat)
                <th class="right">{{ __('Net') }}</th>
                <th class="right">{{ __('VAT') }}</th>
            @endif
            <th class="right">{{ __('Amount') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($invoice->lines as $line)
            <tr>
                <td>{{ $line->description }}</td>
                @if ($showsVat)
                    <td class="right">{{ $money($line->unit_price_cents) }}</td>
                    <td class="right">{{ number_format($line->vat_rate_bp / 100, 1) }} % · {{ $money($line->vat_cents) }}</td>
                @endif
                <td class="right">{{ $money($line->total_cents) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals">
    @if ($showsVat)
        <tr><td>{{ __('Net total') }}</td><td class="right">{{ $money($invoice->subtotal_cents) }}</td></tr>
        <tr><td>{{ __('VAT') }}</td><td class="right">{{ $money($invoice->vat_cents) }}</td></tr>
    @endif
    <tr class="grand"><td>{{ __('Total') }}</td><td class="right">{{ $money($invoice->total_cents) }}</td></tr>
</table>

@if ($invoice->creditNotes->isNotEmpty())
    <div class="note">
        <div class="label">{{ __('Credit notes') }}</div>
        @foreach ($invoice->creditNotes as $note)
            <div>{{ $note->full_number }} · {{ LocaleFormat::date($note->issued_at, $invoice->locale) }} · {{ $money($note->amount_cents + $note->vat_cents) }} · {{ $note->reason }}</div>
        @endforeach
    </div>
@endif

@if ($wording || ! empty($seller['footer']))
    <div class="note">
        @if ($wording)
            <div>{{ $wording }}</div>
        @endif
        @if (! empty($seller['footer']))
            <div class="muted">{{ $seller['footer'] }}</div>
        @endif
    </div>
@endif

<footer>
    {{ $seller['name'] ?? '' }} · {{ $seller['email'] ?? '' }} · {{ $invoice->full_number }}
</footer>
</body>
</html>
