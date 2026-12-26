<?php

namespace Database\Factories;

use App\Enums\RegistryBackend;
use App\Models\Tld;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tld>
 */
class TldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->lexify('???'),
            'backend' => RegistryBackend::Dynadot,
            'is_active' => true,
            'supports_idn' => false,
            'allowed_years' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
            'supports_dnssec' => true,
        ];
    }

    public function fi(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'fi',
            'backend' => RegistryBackend::FiEpp,
            'supports_idn' => true,
            'idn_characters' => 'åäö',
            'allowed_years' => [1, 2, 3, 4, 5],
            'grace_period_days' => 30,
            'redemption_period_days' => 0,
        ]);
    }

    public function ax(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'ax',
            'backend' => RegistryBackend::AxManual,
            'allowed_years' => [1, 3, 5],
            'supports_dnssec' => false,
            'grace_period_days' => 30,
            'redemption_period_days' => 0,
        ]);
    }
}
