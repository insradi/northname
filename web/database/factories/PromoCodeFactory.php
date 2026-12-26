<?php

namespace Database\Factories;

use App\Enums\PriceAction;
use App\Models\PromoCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 20 % off the first year of any new domain, for everybody, until somebody switches it off.
 *
 * @extends Factory<PromoCode>
 */
class PromoCodeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'SPRING'.$this->faker->unique()->numberBetween(1, 99999),
            'percent_bp' => 2000,
            'amount_cents' => null,
            'every_year' => false,
            'actions' => [PriceAction::Register->value],
            'endings' => null,
            'combines' => false,
            'is_active' => true,
        ];
    }
}
