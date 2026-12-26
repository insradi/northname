<?php

namespace App\Api\Resources;

use App\ClientArea\DomainActions;
use App\ClientArea\DomainRenewals;
use App\Enums\DelayedChangeStatus;
use App\Enums\DomainContactRole;
use App\Enums\RegistryBackend;
use App\Models\Contact;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\DomainContact;
use App\Models\DomainDsRecord;
use App\Models\DomainNameserver;
use App\Models\RegistryOperation;
use App\Pricing\Quote;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * A domain, as the API and the webhooks show it (Shapes: Domain and DomainDetail).
 */
final class DomainResource
{
    /**
     * What to load with a list of domains.
     *
     * @return array<int|string, mixed>
     */
    public static function relations(): array
    {
        return ['tld', 'nameservers', 'dsRecords', 'dnsZone', 'contacts' => fn (Relation $contacts) => $contacts->where('domain_contacts.role', DomainContactRole::Registrant->value)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function of(Domain $domain): array
    {
        $domain->loadMissing(self::relations());
        $holder = $domain->contacts->first(function (Contact $contact): bool {
            $link = $contact->getRelationValue('pivot');

            return $link instanceof DomainContact && $link->role === DomainContactRole::Registrant;
        });

        return [
            'name' => $domain->name,
            'unicode_name' => (string) $domain->unicode_name,
            'status' => $domain->status->value,
            'suspended' => $domain->isSuspended(),
            'registered_at' => Moment::of($domain->registered_at),
            'expires_at' => Moment::of($domain->expires_at),
            'auto_renew' => (bool) $domain->auto_renew,
            // A .fi domain moves with a key, not by being unlocked.
            'locked' => $domain->tld?->backend === RegistryBackend::FiEpp ? null : (bool) $domain->transfer_lock,
            'holder_hidden' => $domain->tld?->supports_privacy === true ? $domain->whois_privacy : null,
            'holder' => $holder === null ? null : ['contact_id' => $holder->id, 'name' => $holder->displayName()],
            'nameservers' => $domain->nameservers->map(fn (DomainNameserver $nameserver): array => [
                'host' => $nameserver->hostname,
                'addresses' => array_values(array_filter([$nameserver->ipv4, $nameserver->ipv6])),
            ])->values()->all(),
            'ds_records' => $domain->dsRecords->map(fn (DomainDsRecord $record): array => [
                'id' => $record->id,
                'key_tag' => $record->key_tag,
                'algorithm' => $record->algorithm,
                'digest_type' => $record->digest_type,
                'digest' => (string) $record->digest,
            ])->values()->all(),
            'dns_zone' => $domain->dnsZone !== null,
        ];
    }

    /**
     * With what it costs to renew, and what is happening to it.
     *
     * @return array<string, mixed>
     */
    public static function detail(Domain $domain): array
    {
        $prices = app(DomainRenewals::class)->options($domain);
        $operations = $domain->registryOperations()
            ->whereIn('type', array_keys(ChangeResource::OPERATIONS))
            ->whereIn('status', array_map(fn ($status): string => $status->value, DomainActions::OPEN))
            ->oldest('id')->get();
        $held = $domain->delayedChanges()->where('status', DelayedChangeStatus::Waiting->value)->oldest('id')->get();

        return self::of($domain) + [
            'renewal_prices' => self::prices($prices),
            'currency' => 'EUR',
            'changes_under_way' => [
                ...$held->map(fn (DelayedChange $change): array => ChangeResource::held($change, $domain))->all(),
                ...$operations->map(fn (RegistryOperation $operation): array => ChangeResource::of($operation, $domain))->all(),
            ],
        ];
    }

    /**
     * @param  array<int, Quote>  $quotes  By years
     * @return list<array{years: int, price_cents: int}>
     */
    public static function prices(array $quotes): array
    {
        ksort($quotes);

        return array_map(fn (int $years, Quote $quote): array => ['years' => $years, 'price_cents' => $quote->priceCents], array_keys($quotes), array_values($quotes));
    }
}
