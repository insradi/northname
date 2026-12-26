<?php

namespace App\Registry\Dynadot;

use App\Enums\RegistryBackend as BackendName;
use App\Models\Tld;
use App\Support\Audit;

/**
 * Brings every ending Dynadot sells into the catalogue (P29).
 *
 * Northname offers all of them, which is several hundred, so they are read from Dynadot's own
 * price list rather than typed in. New endings arrive **active**, with the registry facts Dynadot gives: the
 * periods it sells, the grace and redemption days, and whether the ending takes international characters.
 *
 * **Nothing already in the catalogue is overwritten.** An ending set up by hand keeps its settings; only
 * genuinely new ones are created. Prices are not this class's business: `dynadot:sync-prices` fills the costs
 * afterwards, and an ending with no active markup rule shows "Price soon" and cannot be bought, so importing
 * hundreds of endings can never sell anything by accident.
 */
class DynadotCatalogueImport
{
    public function __construct(private readonly DynadotApi $api) {}

    /**
     * @return array{added: int, updated: int, unchanged: int, endings: list<string>}
     */
    public function run(): array
    {
        $size = config()->integer('northname.dynadot.page_size');
        $existing = Tld::query()->pluck('backend', 'name');

        $added = 0;
        $updated = 0;
        $unchanged = 0;
        $endings = [];
        $page = 0;

        do {
            $payload = $this->api->call('tld_price', [
                'currency' => 'EUR',
                'count_per_page' => (string) $size,
                'page_index' => (string) $page,
            ]);

            $rows = is_array($payload['TldPrice'] ?? null) ? array_values($payload['TldPrice']) : [];

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $name = $this->name($row);

                if ($name === null) {
                    continue;
                }

                $endings[] = $name;

                if (! $existing->has($name)) {
                    Tld::query()->create($this->attributes($name, $row));
                    $added++;

                    continue;
                }

                // An ending that is already here keeps whatever it was given; only the facts still missing are
                // filled in, and only for endings Dynadot is actually the backend for.
                $tld = Tld::query()->where('name', $name)->first();

                if ($tld === null || $tld->backend !== BackendName::Dynadot) {
                    $unchanged++;

                    continue;
                }

                $this->fillGaps($tld, $row) ? $updated++ : $unchanged++;
            }

            $page++;
        } while (count($rows) === $size && $page < 200);

        $endings = array_values(array_unique($endings));

        Audit::record('catalogue.dynadot_import', null, [
            'offered_by_dynadot' => count($endings),
            'added' => $added,
            'updated' => $updated,
            'unchanged' => $unchanged,
        ]);

        return ['added' => $added, 'updated' => $updated, 'unchanged' => $unchanged, 'endings' => $endings];
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function name(array $row): ?string
    {
        $name = mb_strtolower(ltrim(trim((string) ($row['Tld'] ?? '')), '.'));

        // Only the endings themselves: letters, digits and hyphens, and dots for multi-part ones like `co.uk`.
        return preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*$/', $name) === 1 && mb_strlen($name) <= 63 ? $name : null;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<string, mixed>
     */
    private function attributes(string $name, array $row): array
    {
        $grace = is_array($row['GracePeriod'] ?? null) ? $row['GracePeriod'] : [];

        return [
            'name' => $name,
            'backend' => BackendName::Dynadot,
            // Every ending Dynadot sells is offered. Nothing can be bought until it is priced.
            'is_active' => true,
            'supports_idn' => mb_strtolower((string) ($row['IDN'] ?? 'no')) === 'yes',
            'allowed_years' => $this->periods($row),
            'grace_period_days' => is_numeric($grace['Renew'] ?? null) ? (int) $grace['Renew'] : null,
            'redemption_period_days' => is_numeric($grace['Restore'] ?? null) ? (int) $grace['Restore'] : null,
            'supports_privacy' => self::privacy($row),
        ];
    }

    /**
     * Whether an ending allows WHOIS privacy (P67), as Dynadot's price list says it: "Yes" for 597 endings and "No" for 111
     * on 2026-12-23. Its documentation shows a price there. A price would be news to us, so it counts as not known, and
     * the switch isn't offered.
     *
     * @param  array<array-key, mixed>  $row
     */
    public static function privacy(array $row): ?bool
    {
        return match (mb_strtolower(trim((string) ($row['Privacy'] ?? '')))) {
            'yes' => true,
            'no' => false,
            default => null,
        };
    }

    /**
     * Fills in facts the ending does not have yet. Returns whether anything changed.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function fillGaps(Tld $tld, array $row): bool
    {
        $grace = is_array($row['GracePeriod'] ?? null) ? $row['GracePeriod'] : [];
        $allowed = $tld->getAttribute('allowed_years');
        $changes = [];

        if (! is_array($allowed) || $allowed === []) {
            $changes['allowed_years'] = $this->periods($row);
        }

        if ($tld->getAttribute('grace_period_days') === null && is_numeric($grace['Renew'] ?? null)) {
            $changes['grace_period_days'] = (int) $grace['Renew'];
        }

        if ($tld->getAttribute('redemption_period_days') === null && is_numeric($grace['Restore'] ?? null)) {
            $changes['redemption_period_days'] = (int) $grace['Restore'];
        }

        if ($changes === []) {
            return false;
        }

        $tld->update($changes);

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return list<int>
     */
    private function periods(array $row): array
    {
        $min = max(1, (int) ($row['minDuration'] ?? 1));
        $max = min(10, max($min, (int) ($row['maxDuration'] ?? 1)));

        return range($min, $max);
    }
}
