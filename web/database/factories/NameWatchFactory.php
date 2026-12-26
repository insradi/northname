<?php

namespace Database\Factories;

use App\Enums\WatchStage;
use App\Models\Account;
use App\Models\NameWatch;
use App\Models\Tld;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A name somebody has for another half a year, looked at last night.
 *
 * @extends Factory<NameWatch>
 */
class NameWatchFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'user_id' => User::factory(),
            'tld_id' => Tld::factory(),
            'domain' => fake()->unique()->lexify('??????????').'.example',
            'stage' => WatchStage::Taken,
            'stage_since' => now()->subMonth(),
            'expires_at' => now()->addMonths(6),
            'looked_at' => now()->subHours(3),
            'next_look_at' => now()->addHours(12),
            'ends_at' => now()->addMonths(11),
        ];
    }
}
