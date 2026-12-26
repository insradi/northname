<?php

namespace App\Registry\Pipeline;

use App\Enums\RegistryBackend as BackendName;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Jobs\RunRegistryOperation;
use App\Models\Domain;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only way to start registry work (besides the synchronous storefront search).
 */
class OperationQueue
{
    /**
     * Create an operation and dispatch its job once the surrounding transaction (if any) has committed. With an
     * idempotency key, asking again returns the first operation instead of creating a second one.
     *
     * @param  array<string, mixed>  $request  Summary shown to staff and read by the job: never secrets or auth codes
     */
    public function queue(
        BackendName $backend,
        RegistryOperationType $type,
        array $request = [],
        ?Domain $domain = null,
        ?OrderItem $orderItem = null,
        ?string $idempotencyKey = null,
    ): RegistryOperation {
        // A frozen account (chargeback, P32) keeps its domains locked and gets no transfer key.
        $unlocks = $type === RegistryOperationType::AuthCode || ($type === RegistryOperationType::SetLock && ($request['locked'] ?? null) === false);

        if ($unlocks && $domain !== null && $domain->account()->first()?->isFrozen()) {
            throw new LogicException("{$domain->name} belongs to a frozen account: it can't be unlocked or given a transfer key.");
        }

        // Nor does a domain suspended for abuse (P48), so it can't be moved out of reach. It can't get another holder either.
        if (($unlocks || $type === RegistryOperationType::ChangeHolder) && $domain !== null && $domain->isSuspended()) {
            throw new LogicException("{$domain->name} is suspended for abuse: it can't be unlocked, given a transfer key or another holder.");
        }

        if ($idempotencyKey !== null) {
            $existing = RegistryOperation::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        try {
            $operation = RegistryOperation::create([
                'idempotency_key' => $idempotencyKey,
                'domain_id' => $domain?->id,
                'order_item_id' => $orderItem?->id,
                'backend' => $backend,
                'type' => $type,
                'status' => RegistryOperationStatus::Queued,
                'request' => $request === [] ? null : $request,
                'available_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey === null) {
                throw $exception;
            }

            return RegistryOperation::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();
        }

        $this->dispatch($operation);

        return $operation;
    }

    public function dispatch(RegistryOperation $operation): void
    {
        $id = $operation->id;

        DB::afterCommit(function () use ($id): void {
            RunRegistryOperation::dispatch($id);
        });
    }
}
