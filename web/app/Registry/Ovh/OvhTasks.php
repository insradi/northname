<?php

namespace App\Registry\Ovh;

use App\Enums\RegistryOperationType;
use App\Models\Domain;
use App\Models\OvhTask;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Notifications\DomainReady;
use App\Orders\OrderItemProgress;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferState;
use App\Registry\Pipeline\CurrentOperation;
use App\Registry\Pipeline\OperationCompletion;
use App\Registry\RegistryError;
use App\Support\Audit;
use Filament\Notifications\Notification as StaffNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * OVH's asynchronous work (P28).
 *
 * An order is accepted straight away, but the registration itself is a **task** OVH runs afterwards, sometimes in
 * seconds and sometimes over days at the registry. The operation that asked for it is parked in the pipeline's
 * `waiting` status — not a failure, nothing is refunded — and `registry:poll-ovh-tasks` finishes it when the task
 * is done, exactly as the .ax queue finishes an operation when staff report the result.
 */
class OvhTasks
{
    public function __construct(
        private readonly OvhApi $api,
        private readonly OperationCompletion $completion,
        private readonly CurrentOperation $current,
    ) {}

    /**
     * Resolved when a finished task needs reading, not in the constructor: the backend records its tasks here, so
     * the two would otherwise depend on each other.
     */
    private function backend(): OvhBackend
    {
        return app(OvhBackend::class);
    }

    /**
     * Remembers a task OVH started and, if it has already finished, says so. The caller then either returns the
     * result or parks the operation.
     */
    public function record(string $domain, int $taskId, string $function, ?string $orderId = null): OvhTask
    {
        $operation = null;

        try {
            $operation = $this->current->get();
        } catch (RegistryError) {
            // A task started outside an operation (a staff tool, a test) is still worth remembering.
        }

        return OvhTask::query()->updateOrCreate(
            ['domain' => $domain, 'ovh_task_id' => $taskId],
            [
                'registry_operation_id' => $operation?->id,
                'function' => $function,
                'status' => 'todo',
                'order_id' => $orderId,
            ],
        );
    }

    /**
     * Asks OVH about every task that has not finished, and finishes the operations behind the ones that have.
     *
     * @return array{checked: int, finished: int, failed: int, stale: int}
     */
    public function poll(): array
    {
        $result = ['checked' => 0, 'finished' => 0, 'failed' => 0, 'stale' => 0];

        if (! $this->api->isConfigured()) {
            return $result;
        }

        $open = OvhTask::query()
            ->whereNotIn('status', [OvhTask::DONE, OvhTask::ERROR, OvhTask::CANCELLED])
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($open as $task) {
            $result['checked']++;
            $status = $this->refresh($task);

            if ($status === OvhTask::DONE) {
                $result['finished']++;
                $this->finish($task);
            } elseif ($status === OvhTask::ERROR || $status === OvhTask::CANCELLED) {
                $result['failed']++;
                $this->giveUp($task);
            } elseif ($this->isStale($task)) {
                $result['stale']++;
                $this->warnStaff($task);
            }
        }

        return $result;
    }

    /**
     * Reads one task's state from OVH. A task OVH no longer knows about is treated as done: it has fallen out of the
     * domain's history, which only happens once the work is behind it.
     */
    public function refresh(OvhTask $task): string
    {
        try {
            $payload = $this->api->get('/domain/'.rawurlencode($task->domain).'/task/'.$task->ovh_task_id);
        } catch (RegistryError $error) {
            if (! $error->isNotFound()) {
                throw $error;
            }

            $payload = ['status' => OvhTask::DONE];
        }

        $status = mb_strtolower((string) ($payload['status'] ?? 'todo'));
        $message = $payload['comment'] ?? $payload['lastUpdate'] ?? null;

        $task->update([
            'status' => $status,
            'last_message' => is_string($message) ? Str::limit($message, 250, '') : $task->last_message,
            'checked_at' => now(),
            'finished_at' => in_array($status, [OvhTask::DONE, OvhTask::ERROR, OvhTask::CANCELLED], true) ? now() : null,
        ]);

        return $status;
    }

    /**
     * The task is done: the operation that was waiting for it gets the result it would have had straight away.
     */
    private function finish(OvhTask $task): void
    {
        $operation = $task->registryOperation()->first();

        if (! $operation instanceof RegistryOperation || ! $operation->status->isOpen()) {
            return;
        }

        try {
            $result = $this->resultFor($operation, $task);
        } catch (RegistryError $error) {
            // The domain is not readable yet; the next poll tries again rather than failing a finished order.
            $task->update(['status' => 'todo', 'finished_at' => null, 'last_message' => Str::limit($error->getMessage(), 250, '')]);

            return;
        }

        $this->completion->succeeded($operation, $result);

        Audit::record('ovh_task.finished', null, [
            'operation' => $operation->uuid,
            'domain' => $task->domain,
            'task' => $task->ovh_task_id,
            'function' => $task->function,
        ], $operation->domain?->account_id);

        // The last domain of an order is told of with the order (OrderFinished).
        if (in_array($operation->type, [RegistryOperationType::Register, RegistryOperationType::Transfer], true) && ! OrderItemProgress::isToldWithOrder($operation->orderItem)) {
            $this->tellCustomer($operation, $result instanceof DomainInfo ? $result->expiresAt?->toDateString() : null);
        }
    }

    /**
     * OVH gave up on the task. The operation fails, which refunds a paid order item.
     */
    private function giveUp(OvhTask $task): void
    {
        $operation = $task->registryOperation()->first();

        if (! $operation instanceof RegistryOperation || ! $operation->status->isOpen()) {
            return;
        }

        $this->completion->failed($operation, RegistryError::permanent(
            'ovh_task_failed',
            sprintf('OVH could not finish %s for %s: %s', $task->function, $task->domain, $task->last_message ?? $task->status),
        ));

        Audit::record('ovh_task.failed', null, [
            'operation' => $operation->uuid,
            'domain' => $task->domain,
            'task' => $task->ovh_task_id,
            'status' => $task->status,
        ], $operation->domain?->account_id);
    }

    private function resultFor(RegistryOperation $operation, OvhTask $task): DomainInfo|TransferInfo|null
    {
        return match ($operation->type) {
            RegistryOperationType::Register, RegistryOperationType::Renew,
            RegistryOperationType::Info, RegistryOperationType::Sync => $this->backend()->info($task->domain),
            RegistryOperationType::Transfer, RegistryOperationType::TransferStatus => new TransferInfo(
                $task->domain,
                TransferState::Completed,
                $this->backend()->info($task->domain)->expiresAt,
                $task->order_id,
            ),
            default => null,
        };
    }

    private function isStale(OvhTask $task): bool
    {
        $hours = config()->integer('northname.ovh.task_stale_hours');

        return $task->created_at !== null && $task->created_at->lt(now()->subHours($hours));
    }

    private function warnStaff(OvhTask $task): void
    {
        // Warn once: after the first warning the task is old news until it finishes or fails.
        if ($task->last_message === 'stale') {
            return;
        }

        $task->update(['last_message' => 'stale']);
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty()) {
            return;
        }

        StaffNotification::make()
            ->warning()
            ->title('An OVH task is taking a long time')
            ->body(sprintf('%s for %s has been running since %s. Check it in the OVH control panel.', $task->function, $task->domain, $task->created_at?->toDateTimeString() ?? 'a while'))
            ->sendToDatabase($staff);
    }

    private function tellCustomer(RegistryOperation $operation, ?string $expiresOn): void
    {
        $domain = $operation->domain;

        if (! $domain instanceof Domain) {
            return;
        }

        $users = $domain->account?->users()->get();

        if ($users === null || $users->isEmpty()) {
            return;
        }

        Notification::send($users, new DomainReady(
            (string) $domain->unicode_name,
            $operation->type->value,
            $expiresOn,
        ));
    }
}
