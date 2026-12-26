<?php

namespace App\Observers;

use App\Enums\AxTaskStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Models\RegistryOperation;
use App\Registry\Ax\AxTaskQueue;

/**
 * An .ax operation can also end without its task being reported: staff cancel it, or a retry succeeds another way.
 * The queue then closes the task, so nobody does work that is no longer wanted.
 */
class RegistryOperationObserver
{
    public function __construct(private readonly AxTaskQueue $tasks) {}

    public function updated(RegistryOperation $operation): void
    {
        if ($operation->backend !== RegistryBackend::AxManual || ! $operation->status->isFinished()) {
            return;
        }

        if (! array_key_exists('status', $operation->getChanges())) {
            return;
        }

        $this->tasks->closeFor(
            $operation,
            $operation->status === RegistryOperationStatus::Succeeded ? AxTaskStatus::Done : AxTaskStatus::Failed,
            'The operation ended as '.$operation->status->value.'.',
        );
    }
}
