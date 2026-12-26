<?php

namespace App\Registry\Pipeline;

use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Staff actions on an operation that is waiting (queued, retrying or needs a human). Both are audited.
 */
class OperationControl
{
    /**
     * Work that a person may have done at the registry by hand, where nothing we can read there would tell us so. For the
     * others "Retry now" finds out by itself.
     */
    private const DONE_BY_HAND = [RegistryOperationType::ChangeHolder];

    public function __construct(
        private readonly OperationQueue $queue,
        private readonly OperationCompletion $completion,
    ) {}

    public function canRetry(RegistryOperation $operation): bool
    {
        return $operation->status->isOpen();
    }

    public function canCancel(RegistryOperation $operation): bool
    {
        return $operation->status->isOpen();
    }

    /**
     * Run it again now. The attempt counter keeps counting, so the run checks the registry before repeating a change.
     */
    public function retry(RegistryOperation $operation, User $staff): void
    {
        $open = [
            RegistryOperationStatus::Queued->value,
            RegistryOperationStatus::Retrying->value,
            RegistryOperationStatus::NeedsHuman->value,
            RegistryOperationStatus::Waiting->value,
        ];

        $updated = RegistryOperation::query()
            ->whereKey($operation->id)
            ->whereIn('status', $open)
            ->update(['status' => RegistryOperationStatus::Retrying->value, 'available_at' => now()]);

        if ($updated === 0) {
            throw new LogicException('This operation is no longer waiting, so it cannot be retried.');
        }

        Audit::record('registry_operation.retried', $staff, [
            'operation' => $operation->uuid,
            'type' => $operation->type->value,
            'attempts' => $operation->attempts,
        ]);

        $this->queue->dispatch($operation);
    }

    /**
     * Parked for a person, and of a kind whose result only that person knows. Work in the .ax queue is reported there.
     */
    public function canFinishByHand(RegistryOperation $operation): bool
    {
        return $operation->status === RegistryOperationStatus::NeedsHuman && in_array($operation->type, self::DONE_BY_HAND, true);
    }

    /**
     * A person has done it in the registry's own panel (P66): it ends as if the registry had answered.
     */
    public function finishByHand(RegistryOperation $operation, User $staff): void
    {
        DB::transaction(function () use ($operation, $staff): void {
            $locked = RegistryOperation::query()->lockForUpdate()->findOrFail($operation->id);

            if (! $this->canFinishByHand($locked)) {
                throw new LogicException('This operation is no longer waiting for a person.');
            }

            $this->completion->succeeded($locked, null);

            Audit::record('registry_operation.done_by_hand', $staff, [
                'operation' => $locked->uuid,
                'type' => $locked->type->value,
                'domain' => $locked->domain?->name,
            ], $locked->domain?->account_id);
        });
    }

    /**
     * Stop it for good. A linked order item is marked failed and refunded.
     */
    public function cancel(RegistryOperation $operation, User $staff, string $reason): void
    {
        DB::transaction(function () use ($operation, $staff, $reason): void {
            $locked = RegistryOperation::query()->lockForUpdate()->findOrFail($operation->id);

            if (! $this->canCancel($locked)) {
                throw new LogicException('This operation is no longer waiting, so it cannot be cancelled.');
            }

            $this->completion->cancelled($locked, $reason);

            Audit::record('registry_operation.cancelled', $staff, [
                'operation' => $locked->uuid,
                'type' => $locked->type->value,
                'reason' => Str::limit($reason, 200),
            ]);
        });
    }
}
