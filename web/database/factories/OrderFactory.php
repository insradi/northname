<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Account;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'status' => OrderStatus::PendingPayment,
            'currency' => 'EUR',
            'subtotal_cents' => 0,
            'vat_cents' => 0,
            'total_cents' => 0,
            'placed_at' => now(),
        ];
    }
}
