<?php

namespace App\Api\Resources;

use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\RegistryOperation;

/**
 * Something done to a domain at its registry (Shapes: Change): a registry operation, or a change the account's delay holds for
 * its owners (P49). What a registry said when it refused stays with staff.
 */
final class ChangeResource
{
    /** The registry work customers hear about, and what it is called here. Checks we run by ourselves aren't among it. */
    public const OPERATIONS = [
        RegistryOperationType::Register->value => 'registration',
        RegistryOperationType::Renew->value => 'renewal',
        RegistryOperationType::Restore->value => 'restore',
        RegistryOperationType::Transfer->value => 'transfer',
        RegistryOperationType::SetNameservers->value => 'nameservers',
        RegistryOperationType::SetContacts->value => 'contacts',
        RegistryOperationType::AddDs->value => 'ds_added',
        RegistryOperationType::RemoveDs->value => 'ds_removed',
        RegistryOperationType::SetLock->value => 'lock',
        RegistryOperationType::AuthCode->value => 'transfer_key',
        RegistryOperationType::DenyTransferAway->value => 'transfer_denied',
        RegistryOperationType::ChangeHolder->value => 'holder',
        RegistryOperationType::SetPrivacy->value => 'privacy',
        RegistryOperationType::SetHold->value => 'suspension',
    ];

    public const KINDS = [
        'registration', 'renewal', 'restore', 'transfer', 'nameservers', 'contacts', 'ds_added', 'ds_removed', 'lock', 'unlock',
        'transfer_key', 'transfer_denied', 'holder', 'privacy', 'suspension', 'auto_renew',
    ];

    public const IN_PROGRESS = 'in_progress';

    public const BY_HAND = 'by_hand';

    public const WAITING_FOR_OWNERS = 'waiting_for_owners';

    public const RELEASED = 'released';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const UNCHANGED = 'unchanged';

    public const STATUSES = [
        self::IN_PROGRESS, self::BY_HAND, self::WAITING_FOR_OWNERS, self::RELEASED, self::DONE, self::FAILED, self::CANCELLED, self::UNCHANGED,
    ];

    /**
     * @return array<string, mixed>
     */
    public static function of(RegistryOperation $operation, Domain $domain): array
    {
        $request = $operation->getAttribute('request');
        $unlocks = $operation->type === RegistryOperationType::SetLock && is_array($request) && ($request['locked'] ?? null) === false;

        return self::shape($operation->uuid, $domain, $unlocks ? 'unlock' : self::OPERATIONS[$operation->type->value], match ($operation->status) {
            RegistryOperationStatus::Queued, RegistryOperationStatus::Running, RegistryOperationStatus::Retrying => self::IN_PROGRESS,
            RegistryOperationStatus::Waiting, RegistryOperationStatus::NeedsHuman => self::BY_HAND,
            RegistryOperationStatus::Succeeded => self::DONE,
            RegistryOperationStatus::Failed => self::FAILED,
            RegistryOperationStatus::Cancelled => self::CANCELLED,
        }, Moment::of($operation->getAttribute('created_at')), Moment::of($operation->getAttribute('finished_at')));
    }

    /**
     * @return array<string, mixed>
     */
    public static function held(DelayedChange $change, Domain $domain): array
    {
        $kind = match ($change->kind) {
            DelayedChangeKind::TransferCode => 'transfer_key',
            DelayedChangeKind::Unlock => 'unlock',
            DelayedChangeKind::Holder => 'holder',
            default => 'nameservers',
        };
        $status = match ($change->status) {
            DelayedChangeStatus::Waiting => self::WAITING_FOR_OWNERS,
            DelayedChangeStatus::Applied => self::RELEASED,
            DelayedChangeStatus::Cancelled => self::CANCELLED,
            DelayedChangeStatus::Failed => self::FAILED,
        };

        return self::shape(
            $change->uuid,
            $domain,
            $kind,
            $status,
            Moment::of($change->getAttribute('created_at')),
            Moment::of($change->getAttribute('applied_at') ?? $change->getAttribute('cancelled_at')),
            $status === self::WAITING_FOR_OWNERS ? Moment::of($change->getAttribute('effective_at')) : null,
        );
    }

    /**
     * Done on the spot, or nothing to do.
     *
     * @return array<string, mixed>
     */
    public static function settled(Domain $domain, string $kind, string $status = self::DONE): array
    {
        return self::shape(null, $domain, $kind, $status, Moment::now(), Moment::now());
    }

    /**
     * @return array<string, mixed>
     */
    private static function shape(?string $id, Domain $domain, string $kind, string $status, ?string $requested, ?string $finished, ?string $goesAhead = null): array
    {
        return [
            'id' => $id,
            'domain' => $domain->name,
            'kind' => $kind,
            'status' => $status,
            'requested_at' => $requested,
            'finished_at' => $finished,
            'goes_ahead_at' => $goesAhead,
        ];
    }
}
