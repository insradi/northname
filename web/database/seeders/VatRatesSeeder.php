<?php

namespace Database\Seeders;

use App\Models\VatRate;
use Illuminate\Database\Seeder;

/**
 * EU standard VAT rates (P35), as they stood when this was written (2026-09). Idempotent.
 *
 * **Rates change.** They are data, not code: staff keep them in Admin → Billing → VAT rates, and each row has a
 * validity period, so an old invoice can still be explained. Check them before switching VAT on.
 */
class VatRatesSeeder extends Seeder
{
    /** Country => standard rate in basis points (2550 = 25.5 %). */
    public const STANDARD = [
        'AT' => 2000, 'BE' => 2100, 'BG' => 2000, 'CY' => 1900, 'CZ' => 2100, 'DE' => 1900, 'DK' => 2500,
        'EE' => 2400, 'ES' => 2100, 'FI' => 2550, 'FR' => 2000, 'GR' => 2400, 'HR' => 2500, 'HU' => 2700,
        'IE' => 2300, 'IT' => 2200, 'LT' => 2100, 'LU' => 1700, 'LV' => 2100, 'MT' => 1800, 'NL' => 2100,
        'PL' => 2300, 'PT' => 2300, 'RO' => 2100, 'SE' => 2500, 'SI' => 2200, 'SK' => 2300,
    ];

    public function run(): void
    {
        foreach (self::STANDARD as $country => $rateBp) {
            VatRate::query()->updateOrCreate(
                ['country_code' => $country, 'type' => 'standard', 'valid_from' => '2025-01-01'],
                ['rate_bp' => $rateBp, 'valid_to' => null],
            );
        }
    }
}
