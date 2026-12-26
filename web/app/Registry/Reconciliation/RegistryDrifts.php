<?php

namespace App\Registry\Reconciliation;

use App\Dns\DnsZones;
use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Enums\DriftStatus;
use App\Models\Domain;
use App\Models\DomainNameserver;
use App\Models\RegistryDrift;
use App\Models\User;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use App\Registry\RegistryError;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * What staff do with a difference reconciliation found (P43), both audited:
 *
 * - **Accept the registry's value:** Northname's record is changed to what the registry says. Nothing is sent to the
 *   registry. A domain missing from the account is recorded as moved away (which alerts its owners, P49) or deleted.
 * - **Dismiss:** kept for the record with a note, and not raised again while it stays the same.
 *
 * A name Northname doesn't know can only be dismissed (there is no import), and so can a registry renewing a domain on
 * its own: that is switched off at the registry, and the next check sees it gone.
 */
class RegistryDrifts
{
    /** What staff can say happened to a domain the registry no longer has. */
    public const MOVED_AWAY = 'transferred_out';

    public const DELETED = 'deleted';

    public function __construct(private readonly DnsZones $zones) {}

    /**
     * @param  string|null  $outcome  For a missing domain: MOVED_AWAY or DELETED
     *
     * @throws LogicException When the drift is no longer open or can't be accepted
     * @throws InvalidArgumentException When a missing domain's outcome isn't given
     */
    public function accept(RegistryDrift $drift, User $staff, ?string $outcome = null): void
    {
        DB::transaction(function () use ($drift, $staff, $outcome): void {
            $drift = $this->lock($drift);

            if (! $drift->field->acceptable()) {
                throw new LogicException('This difference can only be dismissed.');
            }

            $domain = $drift->domain()->first();

            if (! $domain instanceof Domain) {
                throw new LogicException('The domain is no longer in Northname.');
            }

            $partner = $this->partner($drift, lock: true);

            // The expiry date first, so the status lands on a domain that already has the registry's date.
            if ($partner !== null && $partner->field === DriftField::Expiry) {
                $this->acceptLocked($partner, $domain, $staff, null);
            }

            $this->acceptLocked($drift, $domain, $staff, $outcome);

            if ($partner !== null && $partner->field === DriftField::Status) {
                $this->acceptLocked($partner, $domain, $staff, null);
            }
        });
    }

    /**
     * The open difference that goes with this one. A new expiry date and a new status are one event at the registry
     * (renewed there, or lapsed there), so they are accepted together: accepting only the status would let the
     * calendar (P42) mark a renewed domain expired again within the hour, and only the date would leave it expired
     * with next year's date, which the renewal emails would then talk about.
     */
    public function partner(RegistryDrift $drift, bool $lock = false): ?RegistryDrift
    {
        $other = match ($drift->field) {
            DriftField::Expiry => DriftField::Status,
            DriftField::Status => DriftField::Expiry,
            default => null,
        };

        if ($other === null || $drift->getAttribute('domain_id') === null) {
            return null;
        }

        return RegistryDrift::query()
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->where('domain_id', $drift->getAttribute('domain_id'))
            ->where('backend', $drift->backend->value)
            ->where('field', $other->value)
            ->where('status', DriftStatus::Open->value)
            ->latest('id')
            ->first();
    }

    private function acceptLocked(RegistryDrift $drift, Domain $domain, User $staff, ?string $outcome): void
    {
        $theirs = $drift->getAttribute('theirs');
        $before = $this->apply($domain, $drift->field, $theirs, $outcome);

        $drift->update([
            'status' => DriftStatus::Accepted,
            'closed_at' => now(),
            'closed_by' => $staff->id,
            'note' => $drift->field === DriftField::Missing ? "Recorded as {$outcome}" : null,
        ]);

        Audit::record('registry_drift.accepted', $staff, [
            'drift' => $drift->uuid,
            'domain' => $domain->name,
            'field' => $drift->field->value,
            'before' => $before,
            'after' => $drift->field === DriftField::Missing ? $outcome : $theirs,
        ], $domain->account_id);
    }

    /**
     * @throws LogicException When the drift is no longer open
     * @throws InvalidArgumentException When there is no note
     */
    public function dismiss(RegistryDrift $drift, User $staff, string $note): void
    {
        $note = trim($note);

        if ($note === '') {
            throw new InvalidArgumentException('Say why the difference doesn\'t matter.');
        }

        DB::transaction(function () use ($drift, $staff, $note): void {
            $drift = $this->lock($drift);

            $drift->update([
                'status' => DriftStatus::Dismissed,
                'closed_at' => now(),
                'closed_by' => $staff->id,
                'note' => mb_substr($note, 0, 500),
            ]);

            Audit::record('registry_drift.dismissed', $staff, [
                'drift' => $drift->uuid,
                'domain' => $drift->domain_name,
                'field' => $drift->field->value,
                'note' => mb_substr($note, 0, 200),
            ], $drift->domain()->first()?->account_id);
        });
    }

    private function lock(RegistryDrift $drift): RegistryDrift
    {
        $locked = RegistryDrift::query()->lockForUpdate()->findOrFail($drift->id);

        if (! $locked->isOpen()) {
            throw new LogicException('This difference has already been dealt with.');
        }

        return $locked;
    }

    /**
     * Changes Northname's record to the registry's value.
     *
     * @return mixed What the record said before
     */
    private function apply(Domain $domain, DriftField $field, mixed $theirs, ?string $outcome): mixed
    {
        switch ($field) {
            case DriftField::Expiry:
                $before = app(DriftDetector::class)->ours($domain, DriftField::Expiry);
                $current = $domain->getAttribute('expires_at');
                $date = $this->date($theirs);
                // Only dates are compared, so the time of day Northname has is kept.
                $domain->update(['expires_at' => $current instanceof CarbonInterface ? $date->setTimeFrom($current) : $date]);

                return $before;

            case DriftField::Status:
                $status = is_string($theirs) ? DomainStatus::tryFrom($theirs) : null;

                if ($status === null) {
                    throw new LogicException('The registry\'s status is not one Northname knows.');
                }

                $before = $domain->status->value;
                $domain->update(['status' => $status]);

                return $before;

            case DriftField::Missing:
                if (! in_array($outcome, [self::MOVED_AWAY, self::DELETED], true)) {
                    throw new InvalidArgumentException('Say whether the domain moved to another registrar or was deleted.');
                }

                $before = $domain->status->value;
                // Moving away alerts the owners and technical members through DomainObserver (P49).
                $domain->update(['status' => $outcome === self::MOVED_AWAY ? DomainStatus::TransferredOut : DomainStatus::Deleted]);

                return $before;

            case DriftField::Nameservers:
                $before = DriftDetector::hostnames(app(DriftDetector::class)->ours($domain, DriftField::Nameservers));
                DomainNameserver::query()->where('domain_id', $domain->id)->delete();

                foreach ($this->nameservers($theirs) as $index => $nameserver) {
                    DomainNameserver::create([
                        'domain_id' => $domain->id,
                        'hostname' => $nameserver->hostname,
                        'position' => $index + 1,
                        'ipv4' => $this->address($nameserver, FILTER_FLAG_IPV4),
                        'ipv6' => $this->address($nameserver, FILTER_FLAG_IPV6),
                    ]);
                }

                // An active domain that turns out to be on Northname DNS gets its zone, as after any nameserver change.
                if ($domain->status === DomainStatus::Active) {
                    $this->zones->adopt($domain->refresh());
                }

                return $before;

            case DriftField::Ds:
                $before = app(DriftDetector::class)->ours($domain, DriftField::Ds);
                $domain->dsRecords()->delete();

                foreach ($this->dsRecords($theirs) as $record) {
                    $domain->dsRecords()->create($record->toArray());
                }

                return $before;

            case DriftField::Lock:
                $before = (bool) $domain->getAttribute('transfer_lock');
                $domain->update(['transfer_lock' => $theirs === true]);

                return $before;

            case DriftField::Privacy:
                $before = $domain->whois_privacy;
                $domain->update(['whois_privacy' => $theirs === true]);

                return $before;

            default:
                throw new LogicException('This difference can only be dismissed.');
        }
    }

    private function date(mixed $value): CarbonImmutable
    {
        try {
            if (is_string($value) && $value !== '') {
                return CarbonImmutable::parse($value);
            }
        } catch (Throwable) {
            // Falls through to the error below.
        }

        throw new LogicException('The registry\'s expiry date is not a date.');
    }

    /**
     * @return list<Nameserver>
     */
    private function nameservers(mixed $value): array
    {
        $nameservers = [];

        foreach (is_array($value) ? $value : [] as $entry) {
            try {
                $nameservers[] = Nameserver::fromMixed($entry);
            } catch (RegistryError) {
                throw new LogicException('The registry\'s nameservers are not readable.');
            }
        }

        return $nameservers;
    }

    /**
     * @return list<DsData>
     */
    private function dsRecords(mixed $value): array
    {
        $records = [];

        foreach (is_array($value) ? $value : [] as $entry) {
            try {
                $records[] = DsData::fromMixed($entry);
            } catch (RegistryError) {
                throw new LogicException('The registry\'s DS records are not readable.');
            }
        }

        return $records;
    }

    private function address(Nameserver $nameserver, int $family): ?string
    {
        foreach ($nameserver->addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, $family) !== false) {
                return $address;
            }
        }

        return null;
    }
}
