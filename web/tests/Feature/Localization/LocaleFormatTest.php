<?php

use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Blade;

/** ICU uses (narrow) no-break spaces as group and currency separators; compare with plain spaces. */
function plainSpaces(string $text): string
{
    return str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);
}

it('formats money for each language', function () {
    expect(plainSpaces(LocaleFormat::money(123450, 'EUR', 'en')))->toBe('€1,234.50')
        ->and(plainSpaces(LocaleFormat::money(123450, 'EUR', 'fi')))->toBe('1 234,50 €')
        ->and(plainSpaces(LocaleFormat::money(123450, 'EUR', 'sv')))->toBe('1 234,50 €')
        ->and(plainSpaces(LocaleFormat::money(1500, 'USD', 'fi')))->toContain('15,00');
});

it('formats dates for each language', function () {
    $date = CarbonImmutable::create(2026, 9, 16, 14, 30);

    // Exactly, because they stand in the middle of sentences: no weekday, and always the year.
    expect(LocaleFormat::date($date, 'en'))->toBe('16 September 2026')
        ->and(LocaleFormat::date($date, 'fi'))->toBe('16. syyskuuta 2026')
        ->and(LocaleFormat::date($date, 'sv'))->toBe('16 september 2026')
        ->and(LocaleFormat::dateTime($date, 'en'))->toBe('16 September 2026 14:30')
        ->and(LocaleFormat::dateTime($date, 'fi'))->toBe('16. syyskuuta 2026 klo 14.30')
        ->and(LocaleFormat::dateTime($date, 'sv'))->toBe('16 september 2026 kl. 14:30');
});

it('shows IDN domains in Unicode and stores them in ASCII', function () {
    $ascii = LocaleFormat::domainToAscii(' Pääkaupunki.FI. ');

    expect($ascii)->toStartWith('xn--')->toEndWith('.fi')
        ->and(LocaleFormat::domain((string) $ascii))->toBe('pääkaupunki.fi')
        ->and(LocaleFormat::domainToAscii('northname.example'))->toBe('northname.example')
        ->and(LocaleFormat::domain('northname.example'))->toBe('northname.example')
        ->and(LocaleFormat::domainToAscii(''))->toBeNull()
        ->and(LocaleFormat::domainToAscii('with space.fi'))->toBeNull();
});

it('offers Blade directives that follow the current language', function () {
    App::setLocale('fi');

    expect(plainSpaces(Blade::render('@money(1500)')))->toBe('15,00 €')
        ->and(Blade::render('@domain($name)', ['name' => (string) LocaleFormat::domainToAscii('äänekoski.fi')]))->toBe('äänekoski.fi');
});
