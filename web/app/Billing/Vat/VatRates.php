<?php

namespace App\Billing\Vat;

use App\Models\VatRate;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Standard VAT rates per country, from the `vat_rates` table (Admin → Billing → VAT rates), which is seeded with
 * the rates that applied when P35 was built and maintained by staff afterwards. Rates change: each row has a
 * validity period, so an old invoice can still be explained.
 */
class VatRates
{
    /** The EU countries whose VAT can apply to a Northname sale. */
    public const EU = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT',
        'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    public static function isEuCountry(string $countryCode): bool
    {
        return in_array(strtoupper($countryCode), self::EU, true);
    }

    /**
     * The standard rate in basis points (2550 = 25.5 %) for a country on a date.
     */
    public function standardBp(string $countryCode, ?Carbon $on = null): int
    {
        $country = strtoupper($countryCode);
        $date = ($on ?? now())->toDateString();

        $rate = VatRate::query()
            ->where('country_code', $country)
            ->where('type', 'standard')
            ->whereDate('valid_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->orderByDesc('valid_from')
            ->first();

        if ($rate === null) {
            throw new RuntimeException("No VAT rate is on file for {$country} on {$date}. Add it in Admin → Billing → VAT rates.");
        }

        return (int) $rate->rate_bp;
    }
}
