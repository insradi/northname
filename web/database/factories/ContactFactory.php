<?php

namespace Database\Factories;

use App\Enums\ContactType;
use App\Models\Account;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'type' => ContactType::Person,
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->safeEmail(),
            'phone' => '+358401234567',
            'address_line1' => fake()->streetAddress(),
            'city' => fake()->city(),
            'postal_code' => fake()->postcode(),
            'country_code' => 'FI',
            'is_default' => false,
        ];
    }

    public function organization(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ContactType::Organization,
            'organization' => fake()->company(),
            'registration_number' => fake()->numerify('#######-#'),
        ]);
    }
}
