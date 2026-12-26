<?php

namespace App\Billing\Vat;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Checks an EU VAT ID with the Commission's VIES service (P35). A confirmed ID is what allows a zero-rated
 * reverse-charge sale, so the answer is kept as evidence on the invoice.
 *
 * VIES is often down for one country or another. An unreachable service never turns into a zero-rated sale: the
 * customer is charged their own country's VAT instead, which is the safe direction.
 */
class Vies
{
    public const URL = 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms';

    public function check(string $vatId): ViesResult
    {
        $country = substr($vatId, 0, 2);
        $number = substr($vatId, 2);
        $key = 'vies:'.$vatId;

        /** @var array<string, mixed>|null $cached */
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return ViesResult::fromArray($cached);
        }

        try {
            $response = Http::timeout(15)
                ->acceptJson()
                ->get(sprintf('%s/%s/vat/%s', self::URL, rawurlencode($country), rawurlencode($number)));
        } catch (ConnectionException) {
            return ViesResult::unreachable($vatId, 'could not reach VIES');
        }

        if (! $response->successful()) {
            Log::warning('VIES refused a VAT ID check.', ['status' => $response->status()]);

            return ViesResult::unreachable($vatId, 'VIES answered HTTP '.$response->status());
        }

        $result = new ViesResult(
            vatId: $vatId,
            valid: $response->json('isValid') === true,
            reachable: true,
            name: is_string($response->json('name')) ? trim((string) $response->json('name')) : null,
            address: is_string($response->json('address')) ? trim((string) $response->json('address')) : null,
            checkedAt: now()->toIso8601String(),
            requestIdentifier: is_string($response->json('requestIdentifier')) ? $response->json('requestIdentifier') : null,
        );

        // Valid answers are cached for a day, refusals for an hour: a new registration should not wait a day.
        Cache::put($key, $result->toArray(), $result->valid ? 86400 : 3600);

        return $result;
    }
}
