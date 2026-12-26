<?php

namespace Database\Factories;

use App\Enums\DomainStatus;
use App\Models\Account;
use App\Models\Domain;
use App\Models\Tld;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Domain>
 */
class DomainFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $label = fake()->unique()->lexify('??????????');

        return [
            'account_id' => Account::factory(),
            'tld_id' => Tld::factory(),
            'name' => $label.'.example',
            'unicode_name' => $label.'.example',
            'status' => DomainStatus::Active,
            'registered_at' => now()->subYear(),
            'expires_at' => now()->addYear(),
            'auto_renew' => true,
            'transfer_lock' => true,
        ];
    }
}
