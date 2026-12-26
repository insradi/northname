<?php

namespace App\Registry\Data;

use App\Enums\DomainContactRole;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\DomainContact;
use App\Registry\RegistryError;

final readonly class ContactSet
{
    public function __construct(
        public ContactData $registrant,
        public ?ContactData $admin = null,
        public ?ContactData $tech = null,
        public ?ContactData $billing = null,
    ) {}

    /**
     * The domain's contacts by role. A domain without a registrant can't be registered: staff must add one.
     */
    public static function fromDomain(Domain $domain): self
    {
        return self::forDomain($domain) ?? throw RegistryError::needsHuman(
            RegistryError::MISSING_CONTACT,
            "{$domain->name} has no registrant contact.",
        );
    }

    public static function forDomain(Domain $domain): ?self
    {
        $assignments = DomainContact::query()->where('domain_id', $domain->id)->get();
        $contacts = Contact::withTrashed()->whereIn('id', $assignments->pluck('contact_id'))->get()->keyBy('id');

        /** @var array<string, ContactData> $byRole */
        $byRole = [];

        foreach ($assignments as $assignment) {
            $contact = $contacts->get($assignment->contact_id);

            if ($contact instanceof Contact) {
                $byRole[$assignment->role->value] = ContactData::fromContact($contact);
            }
        }

        if (! isset($byRole[DomainContactRole::Registrant->value])) {
            return null;
        }

        return new self(
            $byRole[DomainContactRole::Registrant->value],
            $byRole[DomainContactRole::Admin->value] ?? null,
            $byRole[DomainContactRole::Tech->value] ?? null,
            $byRole[DomainContactRole::Billing->value] ?? null,
        );
    }
}
