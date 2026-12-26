<?php

namespace Database\Factories;

use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Account;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'gateway' => PaymentGateway::BankTransfer,
            'gateway_reference' => fake()->unique()->bothify('RF##########'),
            'status' => PaymentStatus::Completed,
            'amount_cents' => 1500,
            'currency' => 'EUR',
            'received_at' => now(),
        ];
    }
}
