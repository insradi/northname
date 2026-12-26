<?php

namespace App\Security;

use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Enums\TransferAwayStatus;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\TransferAwayRequest;
use App\Models\User;
use App\Registry\Data\TransferAwayList;
use App\Registry\Data\TransferAwayState;
use App\Registry\Pipeline\OperationQueue;
use App\Support\Audit;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Requests to move a domain to another registrar (P49). Once an hour the registries that report them are asked about
 * every unlocked domain and every request still open; a new pending request alerts the account's owners and
 * technical members with a link to deny it. Denying queues the registry's deny and locks the domain again.
 *
 * Only registries in `northname.security.transfer_away_backends` are asked (Dynadot: gTLDs wait five days at the
 * losing registrar). .fi and .ax move only with a transfer key, so for them revealing the key is the alert.
 */
class TransfersAwayWatch
{
    public function __construct(
        private readonly OperationQueue $operations,
        private readonly SecurityAlerts $alerts,
    ) {}

    /**
     * @return array{checked: int}
     */
    public function poll(): array
    {
        $backends = array_values(array_filter(config()->array('northname.security.transfer_away_backends'), is_string(...)));
        $open = array_map(fn (TransferAwayStatus $status): string => $status->value, TransferAwayStatus::open());

        // A locked gTLD can't be asked for, so only unlocked domains are polled, and any with a request still open.
        $domains = Domain::query()
            ->with('tld')
            ->whereHas('tld', fn ($query) => $query->whereIn('backend', $backends))
            ->where(fn ($query) => $query
                ->where(fn ($unlocked) => $unlocked->where('status', DomainStatus::Active->value)->where('transfer_lock', false))
                ->orWhereHas('transferAwayRequests', fn ($requests) => $requests->whereIn('status', $open)))
            ->get();

        foreach ($domains as $domain) {
            $tld = $domain->tld;

            if ($tld === null) {
                continue;
            }

            $this->operations->queue(
                $tld->backend,
                RegistryOperationType::TransferAwayStatus,
                ['domain' => $domain->name],
                $domain,
                null,
                // One look an hour per domain, however often the poll runs.
                'transfer_away_poll:'.$domain->id.':'.now()->format('Y-m-d-H'),
            );
        }

        return ['checked' => $domains->count()];
    }

    /**
     * What the registry said: new requests are recorded and alerted once, known ones follow the registry, and ones it
     * no longer lists have ended. A domain gone from the account after a request has moved away.
     */
    public function record(Domain $domain, TransferAwayList $list): void
    {
        $seen = [];
        $alert = [];

        foreach ($list->transfers as $transfer) {
            $seen[] = $transfer->reference;
            $request = TransferAwayRequest::query()->firstOrNew(['domain_id' => $domain->id, 'reference' => $transfer->reference]);
            $isNew = ! $request->exists;
            $status = $this->statusFor($transfer->state, $isNew ? null : $request->status);

            $request->fill([
                'account_id' => $domain->account_id,
                'registry_status' => Str::limit($transfer->registryStatus, 60, ''),
                'status' => $status,
            ]);

            if ($isNew) {
                $request->setAttribute('detected_at', now());
            }

            if (! in_array($status, TransferAwayStatus::open(), true) && $request->getAttribute('closed_at') === null) {
                $request->setAttribute('closed_at', now());
            }

            $request->save();

            if ($isNew && $status === TransferAwayStatus::Pending) {
                $alert[] = $request;
            }
        }

        $vanished = $domain->transferAwayRequests()
            ->whereIn('status', array_map(fn (TransferAwayStatus $status): string => $status->value, TransferAwayStatus::open()))
            ->whereNotIn('reference', $seen)
            ->get();

        foreach ($vanished as $request) {
            $status = match (true) {
                ! $list->inAccount => TransferAwayStatus::Completed,
                $request->status === TransferAwayStatus::Denying => TransferAwayStatus::Denied,
                default => TransferAwayStatus::Closed,
            };

            $request->update([
                'status' => $status,
                'closed_at' => now(),
                'denied_at' => $status === TransferAwayStatus::Denied ? now() : $request->getAttribute('denied_at'),
            ]);
        }

        foreach ($alert as $request) {
            Audit::record('domain.transfer_away_requested', null, ['domain' => $domain->name, 'reference' => $request->reference], $domain->account_id);
            $this->alerts->transferAwayRequested($domain, $request);
        }

        if (! $list->inAccount) {
            $this->leftAccount($domain, $list->transfers !== [] || $vanished->isNotEmpty());
        }
    }

    /**
     * @throws SecurityProblem
     */
    public function deny(TransferAwayRequest $request, User $by): void
    {
        $domain = $request->domain()->firstOrFail();
        $account = $domain->account()->firstOrFail();

        if ($by->roleIn($account)?->managesDomains() !== true) {
            throw new SecurityProblem(__('Only the account’s owners and technical members can do this.'));
        }

        $claimed = DB::transaction(function () use ($request, $by): bool {
            $locked = TransferAwayRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($locked->status !== TransferAwayStatus::Pending) {
                return false;
            }

            $locked->update(['status' => TransferAwayStatus::Denying, 'deny_requested_at' => now(), 'deny_requested_by' => $by->id]);

            return true;
        });

        if (! $claimed) {
            throw new SecurityProblem(__('This transfer is no longer waiting, so it can’t be denied here. Contact us if it is still going ahead.'));
        }

        Audit::record('domain.transfer_away_deny_requested', $by, ['domain' => $domain->name, 'reference' => $request->reference], $account->id);

        $backend = $domain->tld()->firstOrFail()->backend;

        $this->operations->queue(
            $backend,
            RegistryOperationType::DenyTransferAway,
            ['domain' => $domain->name, 'reference' => $request->reference],
            $domain,
            null,
            'transfer_away_deny:'.$request->id,
        );

        // Locked again, so the other registrar can't simply ask once more.
        $this->operations->queue(
            $backend,
            RegistryOperationType::SetLock,
            ['domain' => $domain->name, 'locked' => true],
            $domain,
            null,
            'transfer_away_lock:'.$request->id,
        );
    }

    /**
     * The registry has denied it.
     */
    public function denied(Domain $domain, string $reference): void
    {
        $request = $domain->transferAwayRequests()->where('reference', $reference)->first();

        if ($request === null || $request->status === TransferAwayStatus::Denied) {
            return;
        }

        $request->update(['status' => TransferAwayStatus::Denied, 'denied_at' => now(), 'closed_at' => now()]);

        Audit::record('domain.transfer_away_denied', null, ['domain' => $domain->name, 'reference' => $reference], $domain->account_id);

        $this->alerts->transferAwayDenied($domain, $request->deniedBy()->first());
    }

    /**
     * The deny didn't go through. Staff must deny it in the registrar's own panel before the five days are over; a
     * refusal also lets the customer try the link again.
     */
    public function denyFailed(Domain $domain, string $reference, string $message, bool $final): void
    {
        $request = $domain->transferAwayRequests()->where('reference', $reference)->first();

        if ($final && $request !== null && $request->status === TransferAwayStatus::Denying) {
            $request->update(['status' => TransferAwayStatus::Pending]);
        }

        $this->tellStaff(
            'Denying a transfer away failed',
            sprintf('The transfer of %s to another registrar could not be denied: %s Deny it in the registrar\'s panel before it goes through, five days after it was asked for.', $domain->name, Str::limit($message, 200)),
        );
    }

    private function statusFor(TransferAwayState $state, ?TransferAwayStatus $current): TransferAwayStatus
    {
        // Finished here stays finished: the registry's list can lag behind a deny.
        if ($current !== null && ! in_array($current, TransferAwayStatus::open(), true)) {
            return $current;
        }

        return match ($state) {
            TransferAwayState::Pending => $current === TransferAwayStatus::Denying ? TransferAwayStatus::Denying : TransferAwayStatus::Pending,
            TransferAwayState::Approved => TransferAwayStatus::Approved,
            TransferAwayState::Completed => TransferAwayStatus::Completed,
            TransferAwayState::Closed => $current === TransferAwayStatus::Denying ? TransferAwayStatus::Denied : TransferAwayStatus::Closed,
        };
    }

    /**
     * Gone from the registrar account. After a transfer away it has moved (and the owners hear of it through the
     * domain's observer); without one nobody knows why, so staff look before anything is changed.
     */
    private function leftAccount(Domain $domain, bool $afterTransferAway): void
    {
        if ($domain->status === DomainStatus::TransferredOut) {
            return;
        }

        if ($afterTransferAway) {
            $domain->update(['status' => DomainStatus::TransferredOut]);
            Audit::record('domain.transferred_away', null, ['domain' => $domain->name], $domain->account_id);

            return;
        }

        $warnedToday = AuditLog::query()
            ->where('event', 'registry.domain_missing')
            ->where('account_id', $domain->account_id)
            ->where('created_at', '>=', now()->subDay())
            ->get()
            ->contains(function (AuditLog $log) use ($domain): bool {
                $context = $log->getAttribute('context');

                return is_array($context) && ($context['domain'] ?? null) === $domain->name;
            });

        if ($warnedToday) {
            return;
        }

        Audit::record('registry.domain_missing', null, ['domain' => $domain->name], $domain->account_id);
        $this->tellStaff(
            'A domain is missing from the registrar account',
            sprintf('%s is no longer in the registrar account, but no transfer away was seen. Check it at the registrar before changing anything here.', $domain->name),
        );
    }

    private function tellStaff(string $title, string $body): void
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()->danger()->title($title)->body($body)->sendToDatabase($staff);
        }
    }
}
