<?php

namespace App\Registry\Pipeline;

use App\Abuse\DomainSuspensions;
use App\Dns\DnsZones;
use App\Enums\DomainStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AbuseReport;
use App\Models\Domain;
use App\Models\DomainNameserver;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Orders\OrderItemProgress;
use App\Portfolio\HolderChanges;
use App\Registry\Data\Availability;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\TransferAwayList;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferState;
use App\Registry\RegistryError;
use App\Security\SecurityAlerts;
use App\Security\TransfersAwayWatch;
use App\Whois\WhoisPrivacy;
use Illuminate\Support\Facades\DB;

/**
 * Final states of an operation and their effects on the domain, the order item and the order. Changes that could
 * hand a domain to someone else also alert its owners and technical members (P49): new nameservers or holder
 * details, whether made through us or seen at the registry, and what happens to transfers away.
 */
class OperationCompletion
{
    /** Operations that deliver an order item when they succeed. */
    private const DELIVERING_TYPES = [
        RegistryOperationType::Register,
        RegistryOperationType::Renew,
        RegistryOperationType::Restore,
        RegistryOperationType::Transfer,
        RegistryOperationType::TransferStatus,
    ];

    /** Operations whose failure means the order item can't be delivered (and is refunded). */
    private const FAILING_TYPES = [
        RegistryOperationType::Register,
        RegistryOperationType::Renew,
        RegistryOperationType::Restore,
        RegistryOperationType::Transfer,
    ];

    public function __construct(
        private readonly OrderItemProgress $orders,
        private readonly SecurityAlerts $alerts,
        private readonly TransfersAwayWatch $transfersAway,
        private readonly DnsZones $zones,
        private readonly DomainSuspensions $suspensions,
        private readonly HolderChanges $holders,
        private readonly OperationQueue $operations,
        private readonly WhoisPrivacy $privacy,
    ) {}

    /**
     * @param  DomainInfo|TransferInfo|TransferAwayList|HolderChangeState|array<string, Availability>|string|null  $result
     */
    public function succeeded(RegistryOperation $operation, DomainInfo|TransferInfo|TransferAwayList|HolderChangeState|array|string|null $result): void
    {
        DB::transaction(function () use ($operation, $result): void {
            $summary = $this->apply($operation, $result);

            $operation->update([
                'status' => RegistryOperationStatus::Succeeded,
                'response' => $summary,
                'error_code' => null,
                'error_message' => null,
                'available_at' => null,
                'finished_at' => now(),
            ]);
        });
    }

    public function failed(RegistryOperation $operation, RegistryError $error): void
    {
        DB::transaction(function () use ($operation, $error): void {
            $operation->update([
                'status' => RegistryOperationStatus::Failed,
                'error_code' => $error->errorCode,
                'error_message' => $error->getMessage(),
                'available_at' => null,
                'finished_at' => now(),
            ]);

            $this->failOrderItem($operation, $error->getMessage());
            $this->denyFailed($operation, $error, final: true);

            if ($operation->type === RegistryOperationType::ChangeHolder) {
                $this->holders->refused($operation, $error->errorCode);
            } elseif ($operation->type === RegistryOperationType::SetPrivacy && $operation->domain !== null) {
                $this->privacy->refused($operation->domain);
            }
        });
    }

    /**
     * Handed to a person to do by hand (the .ax queue). Not a failure and not finished: the task's result ends it.
     * The message says where the work is, because `error_message` is the only place staff see on the operation.
     */
    public function waiting(RegistryOperation $operation, RegistryError $error): void
    {
        $operation->update([
            'status' => RegistryOperationStatus::Waiting,
            'error_code' => $error->errorCode,
            'error_message' => $error->getMessage(),
            'available_at' => null,
            'started_at' => null,
        ]);
    }

    /**
     * Parked for staff, who retry or cancel it. No refund: the registry may still act on a retry.
     */
    public function needsHuman(RegistryOperation $operation, RegistryError $error, ?string $note = null): void
    {
        $operation->update([
            'status' => RegistryOperationStatus::NeedsHuman,
            'error_code' => $error->errorCode,
            'error_message' => trim(($note ?? '').' '.$error->getMessage()),
            'available_at' => null,
        ]);

        $this->denyFailed($operation, $error, final: false);
    }

    public function cancelled(RegistryOperation $operation, string $reason): void
    {
        DB::transaction(function () use ($operation, $reason): void {
            $operation->update([
                'status' => RegistryOperationStatus::Cancelled,
                'error_code' => 'cancelled',
                'error_message' => $reason,
                'available_at' => null,
                'finished_at' => now(),
            ]);

            $this->failOrderItem($operation, "Cancelled by staff: {$reason}");

            if ($operation->type === RegistryOperationType::ChangeHolder) {
                $this->holders->refused($operation, 'cancelled');
            }
        });
    }

    /**
     * @param  DomainInfo|TransferInfo|TransferAwayList|HolderChangeState|array<string, Availability>|string|null  $result
     * @return array<string, mixed> Summary for `registry_operations.response`, never secrets
     */
    private function apply(RegistryOperation $operation, DomainInfo|TransferInfo|TransferAwayList|HolderChangeState|array|string|null $result): array
    {
        $domain = $operation->domain;

        // No answer at all: a person has done it by hand.
        if ($operation->type === RegistryOperationType::ChangeHolder) {
            $state = $result instanceof HolderChangeState ? $result : HolderChangeState::Done;
            $this->holders->answered($operation, $state);

            return ['state' => $state->value];
        }

        if ($result instanceof HolderChangeState) {
            return ['state' => $result->value];
        }

        if ($result instanceof TransferAwayList) {
            if ($domain !== null) {
                $this->transfersAway->record($domain, $result);
            }

            return $result->toSummary();
        }

        if ($result instanceof DomainInfo) {
            if ($domain !== null) {
                $this->syncDomain($domain, $result, $operation->type);

                // Who the public record shows is settled as soon as the domain is there (P67).
                if ($operation->type === RegistryOperationType::Register) {
                    $this->privacy->settle($domain, $operation->orderItem);
                }
            }

            $this->deliverOrderItem($operation);

            return $result->toSummary();
        }

        if ($result instanceof TransferInfo) {
            if ($domain !== null) {
                $this->applyTransfer($operation, $domain, $result);
            }

            return $result->toSummary();
        }

        if (is_string($result)) {
            $domain?->update(['auth_code' => $result]);

            return ['auth_code' => 'stored encrypted on the domain'];
        }

        if (is_array($result)) {
            $results = [];
            foreach ($result as $availability) {
                $results[] = $availability->toSummary();
            }

            return ['results' => $results];
        }

        if ($domain !== null) {
            $this->applyChange($operation, $domain);
        }

        return ['done' => true];
    }

    private function syncDomain(Domain $domain, DomainInfo $info, RegistryOperationType $type): void
    {
        $attributes = [
            'registry_id' => $info->registryId ?? $domain->getAttribute('registry_id'),
            'expires_at' => $info->expiresAt ?? $domain->getAttribute('expires_at'),
            'transfer_lock' => $info->transferLocked ?? $domain->getAttribute('transfer_lock'),
            'whois_privacy' => $info->hidden ?? $domain->whois_privacy,
            'last_synced_at' => now(),
        ];

        if ($type === RegistryOperationType::Register) {
            $attributes['status'] = DomainStatus::Active;
            $attributes['registered_at'] = $info->createdAt ?? now();
        } elseif ($info->createdAt !== null && ($domain->registered_at === null || $info->createdAt->lt($domain->registered_at))) {
            // One that came from another registrar was registered long before we had it (P66).
            $attributes['registered_at'] = $info->createdAt;
        }

        // Renewed in its grace period or restored from redemption (P42): the registry's answer brings the domain back.
        if (in_array($type, [RegistryOperationType::Renew, RegistryOperationType::Restore], true)
            && in_array($domain->status, [DomainStatus::Expired, DomainStatus::Redemption], true)) {
            $attributes['status'] = DomainStatus::Active;
        }

        $domain->update($attributes);

        if ($info->nameservers !== [] || $type === RegistryOperationType::Info || $type === RegistryOperationType::Sync) {
            $before = $this->replaceNameservers($domain, $info->nameservers);
            $after = $this->hostnames($info->nameservers);

            // A look at the registry that finds other nameservers than ours: changed there, not through us.
            if (($type === RegistryOperationType::Info || $type === RegistryOperationType::Sync) && $before !== [] && $this->differ($before, $after)) {
                $this->alerts->nameserversChanged($domain, $before, $after, 'registry');
            }

            $this->adoptZone($domain);
        }
    }

    private function applyTransfer(RegistryOperation $operation, Domain $domain, TransferInfo $info): void
    {
        if ($info->state === TransferState::Pending) {
            // Only touch the domain when something changed, so "waiting since" stays true for the transfer poller.
            if ($domain->status !== DomainStatus::TransferPending) {
                $domain->update(['status' => DomainStatus::TransferPending]);
            }

            return;
        }

        if ($info->state === TransferState::Completed) {
            $arrived = $domain->status !== DomainStatus::Active;

            $domain->update([
                'status' => DomainStatus::Active,
                'registry_id' => $info->registryId ?? $domain->getAttribute('registry_id'),
                'expires_at' => $info->expiresAt ?? $domain->getAttribute('expires_at'),
                'registered_at' => $domain->getAttribute('registered_at') ?? now(),
                'last_synced_at' => now(),
                // It was the code of the registrar the domain has left.
                'auth_code' => $arrived ? null : $domain->getAttribute('auth_code'),
            ]);
            $item = $operation->orderItem ?? $this->transferItem($domain);
            $this->deliverOrderItem($operation, $domain);

            if ($arrived) {
                $this->settleIn($domain, $item);
            }

            return;
        }

        $domain->update(['status' => DomainStatus::Failed, 'auth_code' => null]);
        $item = $operation->orderItem ?? $this->transferItem($domain);

        if ($item !== null) {
            $this->orders->failed($item, "The transfer of {$domain->name} was {$info->state->value}.");
        }
    }

    /**
     * A domain has arrived from another registrar (P66): its nameservers, DS records and lock are read from the registry,
     * so that we know them. For .fi the holder there is still the one the other registrar recorded, whoever our customer
     * says it is: the same one gets our record without further ado, another one needs the present holder's key.
     */
    private function settleIn(Domain $domain, ?OrderItem $item): void
    {
        $backend = $domain->tld()->firstOrFail()->backend;
        $this->privacy->settle($domain, $item);
        $this->operations->queue($backend, RegistryOperationType::Sync, ['domain' => $domain->name], $domain);

        if ($backend === RegistryBackend::FiEpp) {
            $this->holders->afterTransfer($domain);
        }
    }

    /**
     * The order a transfer belongs to: `registry:poll-transfers` asks about the domain, not about the order.
     */
    private function transferItem(Domain $domain): ?OrderItem
    {
        return OrderItem::query()
            ->where('domain_id', $domain->id)
            ->where('type', OrderItemType::Transfer->value)
            ->where('status', OrderItemStatus::Provisioning->value)
            ->latest('id')
            ->first();
    }

    private function applyChange(RegistryOperation $operation, Domain $domain): void
    {
        $request = OperationRequest::of($operation);

        if ($operation->type === RegistryOperationType::SetNameservers) {
            $before = $this->replaceNameservers($domain, $request->nameservers());
            $after = $this->hostnames($request->nameservers());

            // One of many domains changed together (P66): the owners have had one alert for all of them.
            if ($this->differ($before, $after) && ! $request->isBulk()) {
                $this->alerts->nameserversChanged($domain, $before, $after, 'northname');
            }

            $this->adoptZone($domain);
        } elseif ($operation->type === RegistryOperationType::SetLock) {
            $domain->update(['transfer_lock' => $request->locked()]);
        } elseif ($operation->type === RegistryOperationType::AddDs) {
            $domain->dsRecords()->firstOrCreate($request->ds()->toArray());
        } elseif ($operation->type === RegistryOperationType::RemoveDs) {
            $domain->dsRecords()->where($request->ds()->toArray())->delete();
        } elseif ($operation->type === RegistryOperationType::SetContacts) {
            $this->alerts->registrantChanged($domain, 'northname');
        } elseif ($operation->type === RegistryOperationType::SetPrivacy) {
            $this->privacy->applied($domain, $request->hidden());
        } elseif ($operation->type === RegistryOperationType::DenyTransferAway) {
            $this->transfersAway->denied($domain, $request->reference());
        } elseif ($operation->type === RegistryOperationType::SetHold) {
            $data = $operation->getAttribute('request');
            $report = is_array($data) && is_string($data['report'] ?? null)
                ? AbuseReport::query()->where('uuid', $data['report'])->first()
                : null;

            $this->suspensions->applied($domain, $request->held(), $report);
        }
    }

    /**
     * An active domain now on Northname's nameservers without a zone gets one (P41), so ns1 and ns2 answer for it
     * instead of refusing: OVH puts them on new domains, and customers can type them in.
     */
    private function adoptZone(Domain $domain): void
    {
        if ($domain->status === DomainStatus::Active) {
            $this->zones->adopt($domain);
        }
    }

    /**
     * A deny of a transfer away that didn't go through: staff must act before the registry lets it pass.
     */
    private function denyFailed(RegistryOperation $operation, RegistryError $error, bool $final): void
    {
        $domain = $operation->domain;

        if ($operation->type !== RegistryOperationType::DenyTransferAway || $domain === null) {
            return;
        }

        try {
            $reference = OperationRequest::of($operation)->reference();
        } catch (RegistryError) {
            return;
        }

        $this->transfersAway->denyFailed($domain, $reference, $error->getMessage(), $final);
    }

    /**
     * @param  list<Nameserver>  $nameservers
     * @return list<string>
     */
    private function hostnames(array $nameservers): array
    {
        return array_map(fn (Nameserver $nameserver): string => $nameserver->hostname, $nameservers);
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private function differ(array $before, array $after): bool
    {
        sort($before);
        sort($after);

        return $before !== $after;
    }

    /**
     * @param  list<Nameserver>  $nameservers
     * @return list<string> The hostnames there were before
     */
    private function replaceNameservers(Domain $domain, array $nameservers): array
    {
        $before = [];

        foreach (DomainNameserver::query()->where('domain_id', $domain->id)->orderBy('position')->pluck('hostname') as $hostname) {
            if (is_string($hostname)) {
                $before[] = $hostname;
            }
        }

        DomainNameserver::query()->where('domain_id', $domain->id)->delete();

        // Each once, whatever a registry says: Dynadot's sandbox lists one of its own twice.
        foreach (array_values(array_column($nameservers, null, 'hostname')) as $index => $nameserver) {
            DomainNameserver::create([
                'domain_id' => $domain->id,
                'hostname' => $nameserver->hostname,
                'position' => $index + 1,
                'ipv4' => $this->firstAddress($nameserver, FILTER_FLAG_IPV4),
                'ipv6' => $this->firstAddress($nameserver, FILTER_FLAG_IPV6),
            ]);
        }

        return $before;
    }

    private function firstAddress(Nameserver $nameserver, int $family): ?string
    {
        foreach ($nameserver->addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, $family) !== false) {
                return $address;
            }
        }

        return null;
    }

    private function deliverOrderItem(RegistryOperation $operation, ?Domain $transferred = null): void
    {
        $item = $operation->orderItem ?? ($transferred === null ? null : $this->transferItem($transferred));

        if ($item !== null && in_array($operation->type, self::DELIVERING_TYPES, true)) {
            $this->orders->completed($item);
        }
    }

    private function failOrderItem(RegistryOperation $operation, string $reason): void
    {
        $item = $operation->orderItem;

        if ($item === null || ! in_array($operation->type, self::FAILING_TYPES, true)) {
            return;
        }

        $domain = $operation->domain;
        $undelivered = [DomainStatus::PendingPayment, DomainStatus::Provisioning, DomainStatus::TransferPending];

        $keepsItsName = [RegistryOperationType::Renew, RegistryOperationType::Restore];

        if ($domain !== null && ! in_array($operation->type, $keepsItsName, true) && in_array($domain->status, $undelivered, true)) {
            $domain->update(['status' => DomainStatus::Failed, 'auth_code' => null]);
        }

        $this->orders->failed($item, $reason);
    }
}
