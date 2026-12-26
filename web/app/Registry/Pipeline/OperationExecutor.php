<?php

namespace App\Registry\Pipeline;

use App\Enums\RegistryOperationType;
use App\Models\RegistryOperation;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\TransferAwayList;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferRequest;
use App\Registry\Data\TransferState;
use App\Registry\HidesHolders;
use App\Registry\HoldsDomains;
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use App\Registry\TransfersAway;
use App\Whois\WhoisPrivacy;

/**
 * Turns an operation into backend calls. On a repeated attempt (attempts > 1) register, renew and transfer first
 * ask the registry whether an earlier attempt already went through, so a lost answer never causes a second
 * registration, a second renewal period or a second transfer request.
 */
class OperationExecutor
{
    /**
     * A string result is an auth code (secret); null means a change without data.
     *
     * @return DomainInfo|TransferInfo|TransferAwayList|HolderChangeState|array<string, Availability>|string|null
     */
    public function execute(RegistryOperation $operation, RegistryBackend $backend): DomainInfo|TransferInfo|TransferAwayList|HolderChangeState|array|string|null
    {
        $request = OperationRequest::of($operation);

        return match ($operation->type) {
            RegistryOperationType::Check => $backend->check($request->domains()),
            RegistryOperationType::Register => $this->register($operation, $request, $backend),
            RegistryOperationType::Renew => $this->renew($operation, $request, $backend),
            RegistryOperationType::Transfer => $this->transfer($operation, $request, $backend),
            RegistryOperationType::TransferStatus => $backend->transferStatus($request->domain()->name),
            RegistryOperationType::Info, RegistryOperationType::Sync => $backend->info($request->domain()->name),
            RegistryOperationType::SetNameservers => $this->setNameservers($request, $backend),
            RegistryOperationType::SetContacts => $this->setContacts($request, $backend),
            RegistryOperationType::AddDs => $this->addDs($request, $backend),
            RegistryOperationType::RemoveDs => $this->removeDs($request, $backend),
            RegistryOperationType::SetLock => $this->setLock($request, $backend),
            RegistryOperationType::AuthCode => $backend->authCode($request->domain()->name),
            RegistryOperationType::TransferAwayStatus => $this->transfersAway($backend)->transfersAway($request->domain()->name),
            RegistryOperationType::DenyTransferAway => $this->denyTransferAway($request, $backend),
            RegistryOperationType::Restore => $this->restore($operation, $request, $backend),
            RegistryOperationType::SetHold => $this->setHold($request, $backend),
            RegistryOperationType::ChangeHolder => $this->changeHolder($request, $backend),
            RegistryOperationType::SetPrivacy => $this->setPrivacy($request->domain()->name, $request->hidden(), $backend),
        };
    }

    /**
     * Safe to repeat: a registry that has the new holder already says so. A person who gets a domain whose holder was public
     * is hidden first (P67), so that not even a failure in between shows them.
     */
    private function changeHolder(OperationRequest $request, RegistryBackend $backend): HolderChangeState
    {
        $domain = $request->domain();
        $change = $request->holderChange();

        if (WhoisPrivacy::hidesFirst($domain, $change->contact()->firstOrFail())) {
            $this->setPrivacy($domain->name, true, $backend);
        }

        return $backend->changeHolder($domain->name, $change->contacts(), $change->holder_key);
    }

    /**
     * Only for registries that leave it to us (P67). The others get no such operation, so reaching one here is a mistake.
     */
    private function setPrivacy(string $domain, bool $hidden, RegistryBackend $backend): null
    {
        if (! $backend instanceof HidesHolders) {
            throw RegistryError::permanent(RegistryError::NOT_SUPPORTED, 'This registry decides by itself what the public record shows.');
        }

        $backend->setPrivacy($domain, $hidden);

        return null;
    }

    /**
     * Only registries that let the registrar hold a domain get this operation (P48); the others are suspended by staff
     * in the registry's own panel, so reaching one here is a mistake, not a retry.
     */
    private function setHold(OperationRequest $request, RegistryBackend $backend): null
    {
        if (! $backend instanceof HoldsDomains) {
            throw RegistryError::permanent(RegistryError::NOT_SUPPORTED, 'This registry does not let Northname put a domain on hold.');
        }

        $backend->setHold($request->domain()->name, $request->held());

        return null;
    }

    /**
     * Like a renewal: a repeated attempt first looks whether the domain is already restored (a person may have done it
     * in the registry's panel after the first attempt asked for them, P42).
     */
    private function restore(RegistryOperation $operation, OperationRequest $request, RegistryBackend $backend): DomainInfo
    {
        $name = $request->domain()->name;
        $currentExpiry = $request->currentExpiry();

        if ($operation->attempts > 1) {
            $info = $this->findInAccount($backend, $name);
            $restoredUntil = $currentExpiry->addYearNoOverflow()->toDateString();

            if ($info?->expiresAt !== null && $info->expiresAt->toDateString() >= $restoredUntil) {
                return $info;
            }
        }

        return $backend->restore($name, $currentExpiry);
    }

    private function denyTransferAway(OperationRequest $request, RegistryBackend $backend): null
    {
        $this->transfersAway($backend)->denyTransferAway($request->domain()->name, $request->reference());

        return null;
    }

    /**
     * Only some registries report and deny transfers away (P49); for the others this is a mistake, not a retry.
     */
    private function transfersAway(RegistryBackend $backend): TransfersAway
    {
        if (! $backend instanceof TransfersAway) {
            throw RegistryError::permanent(RegistryError::NOT_SUPPORTED, 'This registry does not report or deny transfers away.');
        }

        return $backend;
    }

    private function register(RegistryOperation $operation, OperationRequest $request, RegistryBackend $backend): DomainInfo
    {
        $domain = $request->domain();

        if ($operation->attempts > 1) {
            $existing = $this->findInAccount($backend, $domain->name);

            if ($existing !== null) {
                return $existing;
            }
        }

        return $backend->register(new RegisterRequest(
            $domain->name,
            $request->years(),
            ContactSet::fromDomain($domain),
            $request->nameservers(),
        ));
    }

    private function renew(RegistryOperation $operation, OperationRequest $request, RegistryBackend $backend): DomainInfo
    {
        $name = $request->domain()->name;
        $years = $request->years();
        $currentExpiry = $request->currentExpiry();

        if ($operation->attempts > 1) {
            $info = $this->findInAccount($backend, $name);
            $renewedUntil = $currentExpiry->addYearsNoOverflow($years)->toDateString();

            if ($info?->expiresAt !== null && $info->expiresAt->toDateString() >= $renewedUntil) {
                return $info;
            }
        }

        return $backend->renew($name, $years, $currentExpiry);
    }

    private function transfer(RegistryOperation $operation, OperationRequest $request, RegistryBackend $backend): TransferInfo
    {
        $domain = $request->domain();
        $authCode = $domain->getAttribute('auth_code');

        if (! is_string($authCode) || $authCode === '') {
            throw RegistryError::needsHuman(RegistryError::MISSING_AUTH_CODE, "No auth code is stored for {$domain->name}.");
        }

        if ($operation->attempts > 1) {
            try {
                $status = $backend->transferStatus($domain->name);

                if ($status->state === TransferState::Pending || $status->state === TransferState::Completed) {
                    return $status;
                }
            } catch (RegistryError $error) {
                if (! $error->isNotFound()) {
                    throw $error;
                }
            }
        }

        return $backend->transfer(new TransferRequest(
            $domain->name,
            $authCode,
            $request->years(),
            ContactSet::forDomain($domain),
        ));
    }

    private function setNameservers(OperationRequest $request, RegistryBackend $backend): null
    {
        $backend->setNameservers($request->domain()->name, $request->nameservers());

        return null;
    }

    private function setContacts(OperationRequest $request, RegistryBackend $backend): null
    {
        $domain = $request->domain();
        $backend->setContacts($domain->name, ContactSet::fromDomain($domain));

        return null;
    }

    private function addDs(OperationRequest $request, RegistryBackend $backend): null
    {
        $backend->addDs($request->domain()->name, $request->ds());

        return null;
    }

    private function removeDs(OperationRequest $request, RegistryBackend $backend): null
    {
        $backend->removeDs($request->domain()->name, $request->ds());

        return null;
    }

    private function setLock(OperationRequest $request, RegistryBackend $backend): null
    {
        $backend->setLock($request->domain()->name, $request->locked());

        return null;
    }

    private function findInAccount(RegistryBackend $backend, string $name): ?DomainInfo
    {
        try {
            return $backend->info($name);
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return null;
            }

            throw $error;
        }
    }
}
