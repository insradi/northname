<?php

namespace Database\Factories;

use App\Enums\CostSource;
use App\Enums\PriceAction;
use App\Models\Tld;
use App\Models\TldCost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TldCost>
 */
class TldCostFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tld_id' => Tld::factory(),
            'action' => PriceAction::Register,
            'years' => 1,
            'cost_cents' => fake()->numberBetween(500, 5000),
            'currency' => 'EUR',
            'source' => CostSource::Manual,
        ];
    }
}
