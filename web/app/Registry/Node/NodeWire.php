<?php

namespace App\Registry\Node;

use App\Enums\RegistryBackend;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferState;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Registry data <-> JSON messages of the node protocol (protocol/commands.schema.json). The server encodes command
 * payloads and decodes results; the opposite direction exists for the simulated worker in tests and as a reference
 * for the real worker (P25/P26).
 */
final class NodeWire
{
    public const COMMANDS = [
        'domain.check', 'domain.create', 'domain.renew', 'domain.transfer', 'domain.transfer_status', 'domain.info',
        'domain.update_nameservers', 'domain.update_contacts', 'domain.change_holder', 'domain.add_ds', 'domain.remove_ds',
        'domain.set_lock', 'domain.auth_code', 'domain.list',
    ];

    /** Safe to hand out again when a lease runs out: they change nothing at the registry. */
    public const READ_ONLY_COMMANDS = ['domain.check', 'domain.info', 'domain.transfer_status', 'domain.list'];

    /**
     * @return array<string, mixed>
     */
    public static function contacts(ContactSet $contacts): array
    {
        return [
            'registrant' => self::contact($contacts->registrant),
            'admin' => $contacts->admin === null ? null : self::contact($contacts->admin),
            'tech' => $contacts->tech === null ? null : self::contact($contacts->tech),
            'billing' => $contacts->billing === null ? null : self::contact($contacts->billing),
        ];
    }

    /**
     * Includes the contact's registry-specific data (e.g. .fi identity fields), decrypted: the job payload is
     * encrypted at rest and removed once the command has run.
     *
     * @return array<string, mixed>
     */
    public static function contact(ContactData $contact): array
    {
        $model = $contact->contactId === null ? null : Contact::withTrashed()->find($contact->contactId);
        $registryData = $model?->getAttribute('registry_data');
        $handle = $contact->contactId === null ? null : ContactRegistryHandle::query()
            ->where('contact_id', $contact->contactId)
            ->where('backend', RegistryBackend::FiEpp->value)
            ->value('handle');
        $firstName = $model?->getAttribute('first_name');
        $lastName = $model?->getAttribute('last_name');

        return [
            'contact_id' => $contact->contactId,
            'type' => $contact->isOrganization ? 'organization' : 'person',
            'name' => $contact->name,
            // Traficom wants people's names split, and assigns its own contact IDs (P26).
            'first_name' => is_string($firstName) && $firstName !== '' ? $firstName : null,
            'last_name' => is_string($lastName) && $lastName !== '' ? $lastName : null,
            'registry_handle' => is_string($handle) && $handle !== '' ? $handle : null,
            'organization' => $contact->organization,
            'registration_number' => $contact->registrationNumber,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'address' => [
                'line1' => $contact->addressLine1,
                'line2' => $contact->addressLine2,
                'city' => $contact->city,
                'postal_code' => $contact->postalCode,
                'state' => $contact->state,
                'country_code' => $contact->countryCode,
            ],
            'registry_data' => is_array($registryData) ? $registryData : [],
        ];
    }

    /**
     * Keeps the registry's contact IDs the worker reports (domain.create and domain.update_contacts results), so the
     * next job for the same contact reuses its record instead of creating another.
     */
    public static function storeContactHandles(mixed $result): void
    {
        $handles = is_array($result) ? ($result['contact_handles'] ?? null) : null;

        foreach (is_array($handles) ? $handles : [] as $entry) {
            $contactId = is_array($entry) ? ($entry['contact_id'] ?? null) : null;
            $handle = is_array($entry) ? ($entry['handle'] ?? null) : null;

            if (! is_int($contactId) || ! is_string($handle) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $handle) !== 1 || ! Contact::withTrashed()->whereKey($contactId)->exists()) {
                continue;
            }

            ContactRegistryHandle::query()->updateOrCreate(
                ['contact_id' => $contactId, 'backend' => RegistryBackend::FiEpp],
                ['handle' => $handle, 'synced_at' => now()],
            );
        }
    }

    /**
     * @param  list<Nameserver>  $nameservers
     * @return list<array{hostname: string, addresses: list<string>}>
     */
    public static function nameservers(array $nameservers): array
    {
        $wire = [];
        foreach ($nameservers as $nameserver) {
            $wire[] = $nameserver->toArray();
        }

        return $wire;
    }

    public static function domainInfo(mixed $data): DomainInfo
    {
        if (! is_array($data) || ! is_string($data['domain'] ?? null)) {
            throw self::bad('domain info');
        }

        try {
            $nameservers = [];
            foreach (self::listOf($data['nameservers'] ?? []) as $nameserver) {
                $nameservers[] = Nameserver::fromMixed($nameserver);
            }

            $dsRecords = [];
            foreach (self::listOf($data['ds_records'] ?? []) as $record) {
                $dsRecords[] = DsData::fromMixed($record);
            }
        } catch (RegistryError) {
            throw self::bad('nameserver or DS record');
        }

        $statuses = [];
        foreach (self::listOf($data['statuses'] ?? []) as $status) {
            if (is_string($status)) {
                $statuses[] = $status;
            }
        }

        return new DomainInfo(
            domain: $data['domain'],
            registryId: is_string($data['registry_id'] ?? null) ? $data['registry_id'] : null,
            createdAt: self::date($data['created_at'] ?? null),
            expiresAt: self::date($data['expires_at'] ?? null),
            nameservers: $nameservers,
            transferLocked: ($data['transfer_locked'] ?? false) === true,
            dsRecords: $dsRecords,
            statuses: $statuses,
        );
    }

    public static function transferInfo(mixed $data): TransferInfo
    {
        $state = is_array($data) && is_string($data['state'] ?? null) ? TransferState::tryFrom($data['state']) : null;

        if (! is_array($data) || ! is_string($data['domain'] ?? null) || $state === null) {
            throw self::bad('transfer status');
        }

        return new TransferInfo(
            $data['domain'],
            $state,
            self::date($data['expires_at'] ?? null),
            is_string($data['registry_id'] ?? null) ? $data['registry_id'] : null,
        );
    }

    public static function holderChange(mixed $data): HolderChangeState
    {
        $state = is_array($data) && is_string($data['state'] ?? null) ? HolderChangeState::tryFrom($data['state']) : null;

        return $state ?? throw self::bad('answer to a change of holder');
    }

    /**
     * @return array<string, Availability>
     */
    public static function availability(mixed $data): array
    {
        $results = [];

        foreach (self::listOf(is_array($data) ? ($data['results'] ?? null) : null) as $row) {
            if (! is_array($row) || ! is_string($row['domain'] ?? null) || ! is_bool($row['available'] ?? null)) {
                throw self::bad('availability result');
            }

            $results[$row['domain']] = new Availability(
                $row['domain'],
                $row['available'],
                ($row['premium'] ?? false) === true,
                is_string($row['reason'] ?? null) ? $row['reason'] : null,
            );
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public static function domainInfoToWire(DomainInfo $info): array
    {
        $dsRecords = [];
        foreach ($info->dsRecords as $record) {
            $dsRecords[] = $record->toArray();
        }

        return [
            'domain' => $info->domain,
            'registry_id' => $info->registryId,
            'created_at' => $info->createdAt?->toIso8601String(),
            'expires_at' => $info->expiresAt?->toIso8601String(),
            'nameservers' => self::nameservers($info->nameservers),
            'transfer_locked' => $info->transferLocked === true,
            'ds_records' => $dsRecords,
            'statuses' => $info->statuses,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function transferInfoToWire(TransferInfo $info): array
    {
        return [
            'domain' => $info->domain,
            'state' => $info->state->value,
            'expires_at' => $info->expiresAt?->toIso8601String(),
            'registry_id' => $info->registryId,
        ];
    }

    /**
     * @param  array<string, Availability>  $results
     * @return array{results: list<array<string, mixed>>}
     */
    public static function availabilityToWire(array $results): array
    {
        $rows = [];
        foreach ($results as $availability) {
            $rows[] = $availability->toSummary();
        }

        return ['results' => $rows];
    }

    public static function contactSetFromWire(mixed $data): ContactSet
    {
        if (! is_array($data) || ! is_array($data['registrant'] ?? null)) {
            throw self::bad('contact set');
        }

        return new ContactSet(
            self::contactFromWire($data['registrant']),
            is_array($data['admin'] ?? null) ? self::contactFromWire($data['admin']) : null,
            is_array($data['tech'] ?? null) ? self::contactFromWire($data['tech']) : null,
            is_array($data['billing'] ?? null) ? self::contactFromWire($data['billing']) : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function contactFromWire(array $data): ContactData
    {
        $address = is_array($data['address'] ?? null) ? $data['address'] : [];
        $text = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return new ContactData(
            contactId: is_int($data['contact_id'] ?? null) ? $data['contact_id'] : null,
            isOrganization: ($data['type'] ?? null) === 'organization',
            name: (string) $text($data['name'] ?? null),
            organization: $text($data['organization'] ?? null),
            registrationNumber: $text($data['registration_number'] ?? null),
            email: (string) $text($data['email'] ?? null),
            phone: $text($data['phone'] ?? null),
            addressLine1: (string) $text($address['line1'] ?? null),
            addressLine2: $text($address['line2'] ?? null),
            city: (string) $text($address['city'] ?? null),
            postalCode: $text($address['postal_code'] ?? null),
            state: $text($address['state'] ?? null),
            countryCode: (string) $text($address['country_code'] ?? null),
        );
    }

    /**
     * @return list<Nameserver>
     */
    public static function nameserversFromWire(mixed $data): array
    {
        $nameservers = [];
        foreach (self::listOf($data) as $nameserver) {
            $nameservers[] = Nameserver::fromMixed($nameserver);
        }

        return $nameservers;
    }

    /**
     * @return list<mixed>
     */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw self::bad('date');
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw self::bad('date');
        }
    }

    private static function bad(string $what): RegistryError
    {
        return RegistryError::needsHuman('node_bad_result', "The EPP worker on node returned an invalid {$what}.");
    }
}
