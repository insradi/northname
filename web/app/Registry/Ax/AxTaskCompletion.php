<?php

namespace App\Registry\Ax;

use App\Enums\AxTaskStatus;
use App\Enums\RegistryOperationType;
use App\Models\AxTask;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Notifications\DomainReady;
use App\Notifications\DomainRequestFailed;
use App\Orders\OrderItemProgress;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\Nameserver;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferState;
use App\Registry\Pipeline\OperationCompletion;
use App\Registry\Pipeline\OperationRequest;
use App\Registry\RegistryError;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * What staff report back about a manual .ax task. The task's result is the operation's result: the pipeline then
 * updates the domain, the order item and the order exactly as it would for a registry that answered by itself.
 */
class AxTaskCompletion
{
    /** Work the customer asked for, so they hear about it either way. */
    private const CUSTOMER_TYPES = [
        RegistryOperationType::Register,
        RegistryOperationType::Renew,
        RegistryOperationType::Restore,
        RegistryOperationType::Transfer,
    ];

    public function __construct(private readonly OperationCompletion $completion) {}

    public function take(AxTask $task, User $staff): void
    {
        $task->update(['status' => AxTaskStatus::InProgress, 'assigned_to' => $staff->id]);
    }

    /**
     * The work is done at the registry.
     *
     * @param  array{expires_at?: mixed, registry_id?: mixed, auth_code?: mixed, note?: mixed}  $reported
     *
     * @throws LogicException When the task is no longer open
     */
    public function done(AxTask $task, User $staff, array $reported): void
    {
        $operation = $this->claim($task, $staff);
        $expiresAt = $this->date($reported['expires_at'] ?? null);
        $registryId = $this->text($reported['registry_id'] ?? null);
        $authCode = $this->text($reported['auth_code'] ?? null);

        $this->completion->succeeded($operation, $this->result($operation, $expiresAt, $registryId, $authCode));

        $task->update([
            'status' => AxTaskStatus::Done,
            'completed_at' => now(),
            // Never the auth code: it belongs only in the domain's encrypted column.
            'result' => array_filter([
                'expires_at' => $expiresAt?->toDateString(),
                'registry_id' => $registryId,
                'auth_code' => $authCode === null ? null : 'stored encrypted on the domain',
                'note' => $this->text($reported['note'] ?? null),
            ]),
        ]);

        Audit::record('ax_task.done', $staff, [
            'task' => $task->id,
            'operation' => $operation->uuid,
            'type' => $operation->type->value,
            'domain' => $operation->domain?->name,
        ], $operation->domain?->account_id);

        // The last domain of an order is told of with the order (OrderFinished).
        if (in_array($operation->type, self::CUSTOMER_TYPES, true) && ! OrderItemProgress::isToldWithOrder($operation->orderItem)) {
            $this->tell($operation, new DomainReady(
                (string) $operation->domain?->unicode_name,
                $operation->type->value,
                $expiresAt?->toDateString(),
            ));
        }
    }

    /**
     * The work could not be done. The operation fails, which refunds a paid order item.
     *
     * @throws LogicException When the task is no longer open
     */
    public function failed(AxTask $task, User $staff, string $reason): void
    {
        $operation = $this->claim($task, $staff);

        $this->completion->failed($operation, RegistryError::permanent('ax_manual_failed', $reason));

        $task->update([
            'status' => AxTaskStatus::Failed,
            'completed_at' => now(),
            'result' => ['reason' => $reason],
        ]);

        Audit::record('ax_task.failed', $staff, [
            'task' => $task->id,
            'operation' => $operation->uuid,
            'type' => $operation->type->value,
            'domain' => $operation->domain?->name,
            'reason' => Str::limit($reason, 200),
        ], $operation->domain?->account_id);

        $this->tell($operation, new DomainRequestFailed(
            (string) $operation->domain?->unicode_name,
            $operation->type->value,
            $reason,
        ));
    }

    /**
     * Takes the task under a lock, so two people reporting the same task at once can't complete the operation twice.
     */
    private function claim(AxTask $task, User $staff): RegistryOperation
    {
        return DB::transaction(function () use ($task, $staff): RegistryOperation {
            $locked = AxTask::query()->lockForUpdate()->findOrFail($task->id);

            if (! $locked->isOpen()) {
                throw new LogicException('This task has already been reported.');
            }

            $operation = $locked->registryOperation;

            if (! $operation instanceof RegistryOperation || ! $operation->status->isOpen()) {
                throw new LogicException('The operation behind this task is no longer waiting.');
            }

            $locked->update(['assigned_to' => $locked->getAttribute('assigned_to') ?? $staff->id]);

            return $operation;
        });
    }

    /**
     * The same result the registry would have given, so the pipeline can finish the operation in the usual way.
     */
    private function result(RegistryOperation $operation, ?CarbonImmutable $expiresAt, ?string $registryId, ?string $authCode): DomainInfo|TransferInfo|string|null
    {
        $domain = $operation->domain;
        $name = $domain === null ? '' : $domain->name;

        return match ($operation->type) {
            RegistryOperationType::Register => new DomainInfo(
                domain: $name,
                registryId: $registryId,
                createdAt: CarbonImmutable::now(),
                expiresAt: $expiresAt,
                nameservers: $this->nameservers($operation),
                transferLocked: (bool) $domain?->getAttribute('transfer_lock'),
                statuses: ['registered'],
            ),
            RegistryOperationType::Renew, RegistryOperationType::Restore, RegistryOperationType::Info, RegistryOperationType::Sync => new DomainInfo(
                domain: $name,
                registryId: $registryId,
                createdAt: null,
                expiresAt: $expiresAt,
                transferLocked: (bool) $domain?->getAttribute('transfer_lock'),
                statuses: ['registered'],
            ),
            RegistryOperationType::Transfer, RegistryOperationType::TransferStatus => new TransferInfo(
                $name,
                TransferState::Completed,
                $expiresAt,
                $registryId,
            ),
            RegistryOperationType::AuthCode => $authCode ?? '',
            default => null,
        };
    }

    /**
     * @return list<Nameserver>
     */
    private function nameservers(RegistryOperation $operation): array
    {
        try {
            return OperationRequest::of($operation)->nameservers();
        } catch (RegistryError) {
            return [];
        }
    }

    private function tell(RegistryOperation $operation, DomainReady|DomainRequestFailed $notification): void
    {
        $domain = $operation->domain;
        $account = $domain instanceof Domain ? $domain->account : null;

        if ($account === null) {
            return;
        }

        $users = $account->users()->get();

        if ($users->isNotEmpty()) {
            Notification::send($users, $notification);
        }
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
