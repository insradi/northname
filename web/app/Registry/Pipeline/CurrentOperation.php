<?php

namespace App\Registry\Pipeline;

use App\Models\RegistryOperation;
use App\Registry\RegistryError;
use Closure;

/**
 * The operation the job is running right now. Backends get domain names and data, not the operation, but the .ax
 * queue (P23) has to attach its manual task to something, so the runner records the operation here for the length
 * of one run.
 */
class CurrentOperation
{
    private ?RegistryOperation $operation = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function during(RegistryOperation $operation, Closure $work): mixed
    {
        $previous = $this->operation;
        $this->operation = $operation;

        try {
            return $work();
        } finally {
            $this->operation = $previous;
        }
    }

    public function get(): RegistryOperation
    {
        return $this->operation ?? throw RegistryError::needsHuman(
            'no_operation',
            'This change has to go through a registry operation; it cannot be made directly.',
        );
    }
}
