<?php

namespace App\Registry\Ovh;

use App\Enums\CostSource;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend as BackendName;
use App\Models\Tld;
use App\Pricing\MarginAlerts;
use App\Settings\Groups\RegistrySettings;
use App\Support\Audit;

/**
 * Nightly wholesale cost sync for OVH endings (`ovh:sync-prices`), the same idea as Dynadot's.
 *
 * OVH publishes a catalogue per subsidiary: every ending it sells, with a price per action and per period. Only the
 * endings already in Northname's catalogue are written, because OVH sells hundreds and the shop chooses. Prices are
 * whole-period amounts, exactly as `tld_costs` stores them, and the margin check runs afterwards so a wholesale
 * rise is noticed the same night.
 */
class OvhPriceSync
{
    /**
     * OVH quotes prices in micro-units: one euro is 100 000 000 of them, so 199 000 000 is €1.99.
     */
    private const MICRO_PER_CENT = 1000000;

    /** The pricing modes that are the standard fee. Premium and aftermarket prices are per name, not per ending. */
    private const MODES = [
        'create-default' => PriceAction::Register,
        'transfer-default' => PriceAction::Transfer,
        'restore-default' => PriceAction::Restore,
    ];

    public function __construct(
        private readonly OvhApi $api,
        private readonly RegistrySettings $settings,
        private readonly MarginAlerts $alerts,
    ) {}

    /**
     * @return array{endings: int, costs: int, missing: list<string>}
     */
    public function run(): array
    {
        $tlds = Tld::query()->where('backend', BackendName::Ovh->value)->get()->keyBy('name');

        if ($tlds->isEmpty()) {
            return ['endings' => 0, 'costs' => 0, 'missing' => []];
        }

        $catalogue = $this->api->get('/order/catalog/public/domain?ovhSubsidiary='.rawurlencode($this->settings->ovhSubsidiary()));
        $plans = is_array($catalogue['plans'] ?? null) ? $catalogue['plans'] : [];

        $seen = [];
        $costs = 0;

        foreach ($plans as $plan) {
            if (! is_array($plan)) {
                continue;
            }

            $name = mb_strtolower(ltrim((string) ($plan['planCode'] ?? ''), '.'));
            $tld = $tlds->get($name);

            if (! $tld instanceof Tld) {
                continue;
            }

            $seen[] = $name;
            $costs += $this->costs($tld, is_array($plan['pricings'] ?? null) ? $plan['pricings'] : []);
        }

        $seen = array_values(array_unique($seen));
        $missing = array_values(array_diff($tlds->keys()->all(), $seen));

        Audit::record('catalogue.ovh_price_sync', null, [
            'endings' => count($seen),
            'costs' => $costs,
            'not_offered_by_ovh' => $missing,
        ]);

        $this->alerts->check();

        return ['endings' => count($seen), 'costs' => $costs, 'missing' => $missing];
    }

    /**
     * OVH's catalogue puts **registration and renewal under the same `create-default` mode**, and tells them apart by
     * the phase: phase 0 is what the first period costs, phase 1 what every period after it costs. For .ovh those
     * differ — €1.99 to register, €2.99 to renew — so reading the mode alone would price renewals wrongly.
     *
     * OVH publishes only a one-year price for most endings, but Northname sells longer periods, so the missing ones
     * are worked out the way a registry charges them: **the first year at the creation price and every year after it
     * at the renewal price.** An explicit multi-year price from OVH always wins over the calculation.
     *
     * @param  array<array-key, mixed>  $pricings
     */
    private function costs(Tld $tld, array $pricings): int
    {
        /** @var array<string, array<int, int>> $found Action => years => cents */
        $found = [];

        foreach ($pricings as $pricing) {
            if (! is_array($pricing)) {
                continue;
            }

            $action = self::MODES[mb_strtolower((string) ($pricing['mode'] ?? ''))] ?? null;
            $years = $this->years($pricing);
            $price = $pricing['price'] ?? null;

            if ($action === null || $years === null || ! is_numeric($price)) {
                continue;
            }

            // A later phase of the creation price is the renewal price.
            if ($action === PriceAction::Register && (int) ($pricing['phase'] ?? 0) > 0) {
                $action = PriceAction::Renew;
            }

            $found[$action->value][$years] = (int) round(((float) $price) / self::MICRO_PER_CENT);
        }

        return $this->write($tld, $found);
    }

    /**
     * @param  array<string, array<int, int>>  $found
     */
    private function write(Tld $tld, array $found): int
    {
        $createOneYear = $found[PriceAction::Register->value][1] ?? null;
        $renewOneYear = $found[PriceAction::Renew->value][1] ?? null;
        $written = 0;

        foreach ($this->periods($tld) as $years) {
            foreach ([PriceAction::Register, PriceAction::Renew] as $action) {
                $cents = $found[$action->value][$years] ?? $this->forPeriod($action, $years, $createOneYear, $renewOneYear);

                if ($cents !== null) {
                    $this->store($tld, $action, $years, $cents);
                    $written++;
                }
            }
        }

        // A transfer and a restore are one-off fees; only what OVH actually quotes is written.
        foreach ([PriceAction::Transfer, PriceAction::Restore] as $action) {
            foreach ($found[$action->value] ?? [] as $years => $cents) {
                $this->store($tld, $action, $years, $cents);
                $written++;
            }
        }

        return $written;
    }

    private function forPeriod(PriceAction $action, int $years, ?int $createOneYear, ?int $renewOneYear): ?int
    {
        if ($renewOneYear === null) {
            return null;
        }

        if ($action === PriceAction::Renew) {
            return $renewOneYear * $years;
        }

        return $createOneYear === null ? null : $createOneYear + ($years - 1) * $renewOneYear;
    }

    private function store(Tld $tld, PriceAction $action, int $years, int $cents): void
    {
        $tld->costs()->updateOrCreate(
            ['action' => $action, 'years' => $years],
            [
                'cost_cents' => $cents,
                'currency' => 'EUR',
                'source' => CostSource::OvhSync,
                'synced_at' => now(),
            ],
        );
    }

    /**
     * The periods this ending is sold for; without a list, a year is all that can be priced.
     *
     * @return list<int>
     */
    private function periods(Tld $tld): array
    {
        $allowed = $tld->getAttribute('allowed_years');

        return is_array($allowed) && $allowed !== [] ? array_values(array_map(intval(...), $allowed)) : [1];
    }

    /**
     * How long one period is. OVH gives it as an interval and a unit (12 months, or 1 year); anything that is not a
     * whole number of years is skipped, because `tld_costs` counts in years.
     *
     * @param  array<array-key, mixed>  $pricing
     */
    private function years(array $pricing): ?int
    {
        $interval = (int) ($pricing['interval'] ?? 0);
        $unit = mb_strtolower((string) ($pricing['intervalUnit'] ?? 'month'));

        if ($interval <= 0) {
            return null;
        }

        if ($unit === 'year') {
            return $interval;
        }

        return $unit === 'month' && $interval % 12 === 0 ? intdiv($interval, 12) : null;
    }
}
