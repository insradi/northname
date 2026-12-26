<?php

namespace Database\Seeders;

use App\Enums\CostSource;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Enums\RoundingMode;
use App\Models\PriceRule;
use App\Models\Tld;
use Illuminate\Database\Seeder;

/**
 * The first endings of a catalogue. Safe to run again: facts and costs are written anew, and what staff have decided since, which
 * endings the shop sells, stays.
 *
 * **A new shop starts with nothing on sale that it can't deliver** (P73): .fi only where there is a worker for it, which somebody who
 * is a registrar at Traficom asks for (NODE_V4 in infra/hosts.conf). .ax needs a registrar's agreement with the Government of Åland, and
 * .ovh gives out no new names (OVH's own page, read 2026-12-23), so both wait until staff switch them on. The site calls the shop a
 * registrar for exactly those of its own that are on (App\Storefront\Registrars).
 *
 * Seeds only what is known for certain:
 * .fi (Traficom, €12/year) and .ax (registry fees 1y €20, 3y €55, 5y €85), and their expiry rules, which the law sets
 * for both (Act 917/2014 §§ 163, 169): a month in which an expired domain can still be renewed, and no redemption.
 * Neither registry takes anything for a change of registrar: their fees are for registrations and renewals only (Traficom's
 * registrar guide 1.1.1, whois.ax's price list; read 2026-12-23), so a transfer costs 0 and adds no time.
 * Restore costs and .ax IDN/DNSSEC support are left empty on purpose.
 * The default price rule is created INACTIVE with no markup: the shop sets the real markup in the admin panel.
 */
class CatalogueSeeder extends Seeder
{
    public function run(): void
    {
        $fi = $this->ending('fi', ['is_active' => config()->boolean('northname.node_api.in_use')], [
            'backend' => RegistryBackend::FiEpp,
            'supports_idn' => true,
            'idn_characters' => 'åäö',
            'allowed_years' => [1, 2, 3, 4, 5],
            'supports_dnssec' => true,
            'grace_period_days' => 30,
            'redemption_period_days' => 0,
        ]);

        foreach ([PriceAction::Register, PriceAction::Renew] as $action) {
            foreach ([1, 2, 3, 4, 5] as $years) {
                $fi->costs()->updateOrCreate(
                    ['action' => $action, 'years' => $years],
                    ['cost_cents' => 1200 * $years, 'currency' => 'EUR', 'source' => CostSource::Manual],
                );
            }
        }

        $ax = $this->ending('ax', ['is_active' => false], [
            'backend' => RegistryBackend::AxManual,
            'supports_idn' => false,
            'allowed_years' => [1, 3, 5],
            'supports_dnssec' => false,
            'grace_period_days' => 30,
            'redemption_period_days' => 0,
        ]);

        foreach ([PriceAction::Register, PriceAction::Renew] as $action) {
            foreach ([1 => 2000, 3 => 5500, 5 => 8500] as $years => $cents) {
                $ax->costs()->updateOrCreate(
                    ['action' => $action, 'years' => $years],
                    ['cost_cents' => $cents, 'currency' => 'EUR', 'source' => CostSource::Manual],
                );
            }
        }

        // .ovh, bought from OVH. Its own catalogue (subsidiary FR, checked 2026-09-24) says **€1.99 to register and
        // €2.99 to renew** — a renewal costs more than the first year, so the two are seeded apart. Like every
        // ending it needs an active markup rule before it can be sold, and `ovh:sync-prices` keeps the costs current.
        $ovh = $this->ending('ovh', ['is_active' => false, 'new_registrations' => false], [
            'backend' => RegistryBackend::Ovh,
            'supports_idn' => true,
            'idn_characters' => 'åäö',
            'allowed_years' => [1, 2, 3, 4, 5],
            'supports_dnssec' => true,
        ]);

        // A longer registration is the first year at the creation price and the rest at the renewal price.
        foreach ([1, 2, 3, 4, 5] as $years) {
            foreach ([
                PriceAction::Register->value => 199 + ($years - 1) * 299,
                PriceAction::Renew->value => 299 * $years,
            ] as $action => $cents) {
                $ovh->costs()->updateOrCreate(
                    ['action' => PriceAction::from($action), 'years' => $years],
                    ['cost_cents' => $cents, 'currency' => 'EUR', 'source' => CostSource::Manual],
                );
            }
        }

        foreach ([$fi, $ax] as $tld) {
            $tld->costs()->updateOrCreate(
                ['action' => PriceAction::Transfer, 'years' => 1],
                ['cost_cents' => 0, 'currency' => 'EUR', 'source' => CostSource::Manual],
            );
        }

        PriceRule::query()->firstOrCreate(
            ['tld_id' => null, 'action' => null, 'priority' => 0],
            [
                'markup_percent_bp' => 0,
                'markup_fixed_cents' => 0,
                'minimum_margin_cents' => 0,
                'rounding' => RoundingMode::None,
                'is_active' => false,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $start  How a new shop begins; from then on it is for its staff to say
     * @param  array<string, mixed>  $facts
     */
    private function ending(string $name, array $start, array $facts): Tld
    {
        $tld = Tld::query()->firstOrNew(['name' => $name], $start);
        $tld->fill($facts)->save();

        return $tld;
    }
}
