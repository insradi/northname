<?php

namespace Database\Factories;

use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tld;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'type' => OrderItemType::Register,
            'tld_id' => Tld::factory(),
            'domain_name' => fake()->unique()->lexify('??????????').'.example',
            'years' => 1,
            'amount_cents' => 1500,
            'cost_cents' => 1200,
            'status' => OrderItemStatus::Pending,
        ];
    }
}
