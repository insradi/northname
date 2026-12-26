<?php

namespace Database\Factories;

use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\RegistryOperation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RegistryOperation>
 */
class RegistryOperationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'backend' => RegistryBackend::Dynadot,
            'type' => RegistryOperationType::Register,
            'status' => RegistryOperationStatus::Queued,
            'attempts' => 0,
        ];
    }
}
