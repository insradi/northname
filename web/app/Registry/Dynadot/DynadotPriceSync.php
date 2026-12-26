<?php

namespace App\Registry\Dynadot;

use App\Enums\CostSource;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend as BackendName;
use App\Models\Tld;
use App\Pricing\MarginAlerts;
use App\Support\Audit;

/**
 * Nightly wholesale cost sync (`dynadot:sync-prices`). Costs are stored in EUR for the endings already in the
 * catalogue: Dynadot sells hundreds, and the shop decides which ones it offers. Registry facts that are still
 * empty (grace and redemption periods, IDN support, periods offered) are filled in as well, but never overwritten.
 * Whether an ending allows WHOIS privacy (P67) follows Dynadot's answer every night, because only Dynadot knows it.
 * The margin check runs afterwards, so a wholesale price rise is noticed the same night.
 */
class DynadotPriceSync
{
    /** Dynadot prices are per year; costs are per whole period. */
    private const ACTIONS = [
        'Register' => PriceAction::Register,
        'Renew' => PriceAction::Renew,
        'Transfer' => PriceAction::Transfer,
        'Restore' => PriceAction::Restore,
    ];

    public function __construct(
        private readonly DynadotApi $api,
        private readonly MarginAlerts $alerts,
    ) {}

    /**
     * @return array{endings: int, costs: int, missing: list<string>}
     */
    public function run(): array
    {
        $tlds = Tld::query()->where('backend', BackendName::Dynadot->value)->get()->keyBy('name');

        if ($tlds->isEmpty()) {
            return ['endings' => 0, 'costs' => 0, 'missing' => []];
        }

        $size = config()->integer('northname.dynadot.page_size');
        $seen = [];
        $costs = 0;
        $changed = 0;
        $prices = [];
        $privacy = [];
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

                $name = mb_strtolower(ltrim((string) ($row['Tld'] ?? ''), '.'));
                $tld = $tlds->get($name);

                if (! $tld instanceof Tld) {
                    continue;
                }

                $seen[] = $name;
                $result = $this->costs($tld, $row);
                $costs += $result['written'];
                $changed += $result['changed'];

                if ($result['prices'] !== []) {
                    $prices[$name] = $result['prices'];
                }

                $this->facts($tld, $row);
                $allowed = DynadotCatalogueImport::privacy($row);

                if (array_key_exists('Privacy', $row) && $tld->supports_privacy !== $allowed) {
                    // Quietly, like the costs.
                    $tld->forceFill(['supports_privacy' => $allowed])->saveQuietly();
                    $privacy[$name] = $allowed;
                }
            }

            $page++;
        } while (count($rows) === $size && $page < 100);

        $missing = array_values(array_diff($tlds->keys()->all(), $seen));

        // One entry for the whole sync: one for each cost buried everything else in the log.
        Audit::record('catalogue.dynadot_price_sync', null, [
            'endings' => count($seen),
            'costs' => $costs,
            'costs_changed' => $changed,
            'prices' => $prices,
            'privacy' => $privacy,
            'not_offered_by_dynadot' => $missing,
        ]);

        $this->alerts->check();

        return ['endings' => count($seen), 'costs' => $costs, 'missing' => $missing];
    }

    /**
     * Writes the costs of one ending. `prices` holds the changes: per action, what its shortest period cost before (null
     * when it is new) and costs now, in cents. Longer periods follow from it.
     *
     * @param  array<array-key, mixed>  $row
     * @return array{written: int, changed: int, prices: array<string, array{int|null, int}>}
     */
    private function costs(Tld $tld, array $row): array
    {
        $quoted = is_array($row['Price'] ?? null) ? $row['Price'] : [];
        $written = 0;
        $changed = 0;
        $prices = [];

        foreach (self::ACTIONS as $key => $action) {
            $price = $quoted[$key] ?? null;

            if (! is_numeric($price)) {
                continue;
            }

            $perYear = (int) round(((float) $price) * 100);

            // A restore is a one-off fee; the others are quoted per year and cost that many years.
            $periods = $action === PriceAction::Restore ? [1] : $this->periods($tld, $row);

            foreach ($periods as $years) {
                $cost = $tld->costs()->firstOrNew(['action' => $action, 'years' => $years]);
                $before = $cost->exists ? $cost->cost_cents : null;

                $cost->fill([
                    'cost_cents' => $action === PriceAction::Restore ? $perYear : $perYear * $years,
                    'currency' => 'EUR',
                    'source' => CostSource::DynadotSync,
                    'synced_at' => now(),
                ]);
                // Quietly: the sync has an audit entry of its own.
                $cost->saveQuietly();
                $written++;

                if ($before === $cost->cost_cents) {
                    continue;
                }

                $changed++;

                if ($years === $periods[0]) {
                    $prices[$action->value] = [$before, $cost->cost_cents];
                }
            }
        }

        return ['written' => $written, 'changed' => $changed, 'prices' => $prices];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return list<int>
     */
    private function periods(Tld $tld, array $row): array
    {
        $allowed = $tld->getAttribute('allowed_years');

        if (is_array($allowed) && $allowed !== []) {
            return array_values(array_map(intval(...), $allowed));
        }

        $min = max(1, (int) ($row['minDuration'] ?? 1));
        $max = min(10, max($min, (int) ($row['maxDuration'] ?? 1)));

        return range($min, $max);
    }

    /**
     * Fills in registry facts we don't have yet; never overwrites what staff set.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function facts(Tld $tld, array $row): void
    {
        $grace = is_array($row['GracePeriod'] ?? null) ? $row['GracePeriod'] : [];
        $changes = [];

        if ($tld->getAttribute('grace_period_days') === null && is_numeric($grace['Renew'] ?? null)) {
            $changes['grace_period_days'] = (int) $grace['Renew'];
        }

        if ($tld->getAttribute('redemption_period_days') === null && is_numeric($grace['Restore'] ?? null)) {
            $changes['redemption_period_days'] = (int) $grace['Restore'];
        }

        $allowed = $tld->getAttribute('allowed_years');

        if (! is_array($allowed) || $allowed === []) {
            $changes['allowed_years'] = $this->periods($tld, $row);
        }

        if ($changes !== []) {
            $tld->update($changes);
        }
    }
}
