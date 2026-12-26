<?php

namespace Database\Seeders;

use App\Billing\Ledger;
use App\Demo\Demo;
use App\Demo\DemoRegistry;
use App\Demo\DemoShop;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\CostSource;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\LedgerEntryType;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Enums\RoundingMode;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\PriceRule;
use App\Models\Tld;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Support\Brand;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What a demo starts with (P76, App\Demo\DemoShop): endings with example prices, a seller, and a customer whose domains are
 * in every state. Runs again without harm.
 */
class DemoSeeder extends Seeder
{
    /** Ending => example costs in cents: first year, every other year, restoring a deleted one. */
    private const ENDINGS = [
        'com' => [950, 1050, 8000], 'net' => [1150, 1250, 8000], 'org' => [900, 1150, 8000], 'eu' => [550, 650, 2500], 'se' => [1200, 1500, 4000],
        'de' => [500, 600, 4000], 'io' => [3300, 4200, 9000], 'app' => [1300, 1500, 9000], 'shop' => [250, 2900, 9000], 'blog' => [400, 2400, 9000],
    ];

    /** Name => days until it runs out, whether it renews by itself. */
    private const DOMAINS = [
        'demo-bakery.com' => [212, true], 'demo-cabin.fi' => [6, false], 'demo-harbour.net' => [-9, false], 'demo-kite.org' => [-41, false],
    ];

    public function run(DemoRegistry $registry, SettingsRepository $settings, Ledger $ledger): void
    {
        if (! Demo::on()) {
            throw new RuntimeException('DemoSeeder is for demos only.');
        }

        $this->call(CatalogueSeeder::class);
        // The registry of a demo sells these too.
        Tld::query()->whereIn('name', ['fi', 'ax'])->update(['is_active' => true]);

        foreach (self::ENDINGS as $name => [$first, $next, $restore]) {
            $tld = Tld::query()->updateOrCreate(['name' => $name], [
                'backend' => RegistryBackend::Dynadot, 'is_active' => true, 'supports_idn' => false, 'allowed_years' => [1, 2, 3, 4, 5],
                'supports_dnssec' => true, 'supports_privacy' => in_array($name, ['eu', 'se', 'de'], true) ? null : true,
                'grace_period_days' => 30, 'redemption_period_days' => 30,
            ]);

            foreach ([1, 2, 3, 4, 5] as $years) {
                $this->cost($tld, PriceAction::Register, $years, $first + ($years - 1) * $next);
                $this->cost($tld, PriceAction::Renew, $years, $years * $next);
            }

            $this->cost($tld, PriceAction::Transfer, 1, $next);
            $this->cost($tld, PriceAction::Restore, 1, $restore);
        }

        PriceRule::query()->updateOrCreate(['tld_id' => null, 'action' => null, 'priority' => 0], [
            'markup_percent_bp' => 2500, 'markup_fixed_cents' => 0, 'minimum_margin_cents' => 100, 'rounding' => RoundingMode::EndsIn99, 'is_active' => true,
        ]);

        // The fraud checks would hold the orders of whoever tries the shop twice with the same made-up details.
        foreach ([
            'seller_name' => Brand::name().' (demo)', 'seller_address' => "Example Street 1\n00100 Example Town", 'seller_email' => 'shop@demo.example', 'seller_phone' => '+358 00 000 000',
            'fraud_screening_enabled' => false,
        ] as $key => $value) {
            if (! $settings->has('billing', $key)) {
                $settings->set('billing', $key, $value, null);
            }
        }

        $this->customer($registry, $ledger);
    }

    private function customer(DemoRegistry $registry, Ledger $ledger): void
    {
        if (User::query()->where('email', DemoShop::CUSTOMER)->exists()) {
            return;
        }

        $user = User::query()->create(['name' => 'Demo Customer', 'email' => DemoShop::CUSTOMER, 'password' => Hash::make(DemoShop::PASSWORD)]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $account = Account::query()->create(['name' => 'Demo Customer']);
        $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);

        $holder = Contact::query()->create([
            'account_id' => $account->id, 'type' => ContactType::Person, 'first_name' => 'Demo', 'last_name' => 'Customer', 'email' => DemoShop::CUSTOMER,
            'phone' => '+358401234567', 'address_line1' => 'Example Street 2', 'postal_code' => '00100', 'city' => 'Helsinki', 'country_code' => 'FI', 'is_default' => true,
        ]);

        foreach (self::DOMAINS as $name => [$days, $renews]) {
            $tld = Tld::query()->where('name', Str::after($name, '.'))->sole();
            $expires = CarbonImmutable::now()->startOfSecond()->addDays($days);
            $gone = $days < -(int) $tld->grace_period_days;
            $registry->hold($name, $expires, $gone);

            $domain = Domain::query()->create([
                'account_id' => $account->id, 'tld_id' => $tld->id, 'name' => $name, 'unicode_name' => $name,
                'status' => match (true) {
                    $days > 0 => DomainStatus::Active,
                    $gone => DomainStatus::Redemption,
                    default => DomainStatus::Expired,
                },
                'registered_at' => $expires->subYears(2), 'expires_at' => $expires, 'auto_renew' => $renews, 'transfer_lock' => false,
            ]);
            $domain->contacts()->syncWithPivotValues([$holder->id], ['role' => DomainContactRole::Registrant->value]);

            foreach (array_values(Brand::nameservers()) as $position => $hostname) {
                $domain->nameservers()->create(['hostname' => $hostname, 'position' => $position + 1]);
            }
        }

        // Enough to renew something without paying first.
        $ledger->credit($account, 5000, LedgerEntryType::Bonus, 'Something to try the demo with');
    }

    private function cost(Tld $tld, PriceAction $action, int $years, int $cents): void
    {
        $tld->costs()->updateOrCreate(['action' => $action, 'years' => $years], ['cost_cents' => $cents, 'currency' => 'EUR', 'source' => CostSource::Manual]);
    }
}
