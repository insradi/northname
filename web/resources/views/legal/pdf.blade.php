{{-- The terms and the instructions on withdrawal, attached to order confirmations (P50, App\Legal\LegalPdf). --}}
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ \App\Support\Brand::name() }} · {{ $documents[0]->title }}</title>
    <style>
        @font-face { font-family: 'Hanken'; src: url('{{ $fonts }}/hanken-grotesk-400.ttf') format('truetype'); font-weight: 400; }
        @font-face { font-family: 'Hanken'; src: url('{{ $fonts }}/hanken-grotesk-600.ttf') format('truetype'); font-weight: 600; }
        @font-face { font-family: 'Familjen'; src: url('{{ $fonts }}/familjen-grotesk-700.ttf') format('truetype'); font-weight: 700; }
        @page { margin: 20mm 18mm 22mm; }
        body { font-family: 'Hanken', 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #102029; line-height: 1.45; }
        h1 { font-family: 'Familjen', 'DejaVu Sans', sans-serif; font-size: 19pt; margin: 0 0 2mm; }
        h2 { font-family: 'Familjen', 'DejaVu Sans', sans-serif; font-size: 12pt; margin: 6mm 0 1.5mm; page-break-after: avoid; }
        h3 { font-size: 10pt; font-weight: 600; margin: 4mm 0 1mm; page-break-after: avoid; }
        p, ul, ol { margin: 0 0 2mm; }
        ul, ol { padding-left: 5mm; }
        li { margin-bottom: 1mm; }
        a { color: #1D5D8C; text-decoration: none; }
        strong { font-weight: 600; }
        table { width: 100%; border-collapse: collapse; margin: 2mm 0 3mm; }
        th, td { text-align: left; vertical-align: top; padding: 1.5mm 3mm 1.5mm 0; border-bottom: .4pt solid #CAD4D2; }
        th { font-weight: 600; }
        blockquote { margin: 2mm 0 3mm; padding: 3mm 4mm 1mm; background: #EDF1EF; }
        .muted { color: #56676C; }
        .draft { background: #DCE8F0; color: #1D5D8C; padding: 2mm 3mm; margin: 0 0 3mm; }
        .logo { height: 10mm; margin-bottom: 8mm; }
        .next { page-break-before: always; }
        footer { position: fixed; bottom: -13mm; left: 0; right: 0; font-size: 8pt; color: #56676C; }
        footer .page:after { content: counter(page); }
    </style>
</head>
<body>
<footer>{{ \App\Support\Brand::name() }} · {{ $documents[0]->version }} · <span class="page"></span></footer>
@if (is_file($logo))
    <img class="logo" src="{{ $logo }}" alt="{{ \App\Support\Brand::name() }}">
@endif
@if (\App\Demo\Demo::on())
    <p class="draft">{{ __('Made by a demo. Nothing in this document binds anybody.') }}</p>
@endif
@foreach ($documents as $text)
    <div @if (! $loop->first) class="next" @endif>
        <h1>{{ $text->title }}</h1>
        <p class="muted">{{ __('In force since :date.', ['date' => \App\Support\Localization\LocaleFormat::date(\Illuminate\Support\Carbon::parse($text->version))]) }}</p>
        @unless (\App\Legal\LegalDocuments::reviewed())
            <p class="draft">{{ __('This is a draft. A lawyer hasn’t checked it yet.') }}</p>
        @endunless
        {!! $text->html !!}
    </div>
@endforeach
</body>
</html>
