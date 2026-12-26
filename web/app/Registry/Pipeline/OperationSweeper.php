<?php

namespace App\Registry\Pipeline;

use App\Enums\RegistryOperationStatus;
use App\Jobs\RunRegistryOperation;
use App\Models\RegistryOperation;

/**
 * Runs every minute (`registry:sweep`). Makes the pipeline independent of the queue keeping every job: due
 * operations whose job went missing are dispatched again, and operations whose worker died are retried.
 */
class OperationSweeper
{
    /** Longer than any job may run (RunRegistryOperation::$timeout). */
    public const STALLED_AFTER_MINUTES = 15;

    /** How long a due operation may wait in the queue before it gets another job. */
    public const REDISPATCH_AFTER_MINUTES = 5;

    /**
     * @return array{recovered: int, dispatched: int}
     */
    public function sweep(): array
    {
        $recovered = 0;

        $stalled = RegistryOperation::query()
            ->where('status', RegistryOperationStatus::Running->value)
            ->where('started_at', '<', now()->subMinutes(self::STALLED_AFTER_MINUTES))
            ->pluck('id');

        foreach ($stalled as $id) {
            // The registry may or may not have acted. Retrying is safe: a repeated attempt checks the registry first.
            $updated = RegistryOperation::query()
                ->whereKey($id)
                ->where('status', RegistryOperationStatus::Running->value)
                ->update([
                    'status' => RegistryOperationStatus::Retrying->value,
                    'error_code' => 'worker_lost',
                    'error_message' => 'The worker stopped before the operation finished.',
                    'available_at' => now(),
                    'started_at' => null,
                ]);

            if ($updated > 0) {
                RunRegistryOperation::dispatch((int) $id);
                $recovered++;
            }
        }

        $due = RegistryOperation::query()
            ->whereIn('status', [RegistryOperationStatus::Queued->value, RegistryOperationStatus::Retrying->value])
            ->where('available_at', '<=', now())
            ->where('updated_at', '<=', now()->subMinutes(self::REDISPATCH_AFTER_MINUTES))
            ->orderBy('id')
            ->limit(200)
            ->pluck('id');

        foreach ($due as $id) {
            RegistryOperation::query()->whereKey($id)->update(['updated_at' => now()]);
            RunRegistryOperation::dispatch((int) $id);
        }

        return ['recovered' => $recovered, 'dispatched' => $due->count()];
    }
}
