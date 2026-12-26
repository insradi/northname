<?php

namespace App\Registry\Data;

use App\Enums\ContactType;
use App\Models\Contact;

/**
 * The contact details every backend needs. Registry-specific extras (e.g. .fi identity data) stay encrypted in
 * `contacts.registry_data`; adapters that need them load the contact by `contactId`.
 */
final readonly class ContactData
{
    public function __construct(
        public ?int $contactId,
        public bool $isOrganization,
        public string $name,
        public ?string $organization,
        public ?string $registrationNumber,
        public string $email,
        public ?string $phone,
        public string $addressLine1,
        public ?string $addressLine2,
        public string $city,
        public ?string $postalCode,
        public ?string $state,
        public string $countryCode,
    ) {}

    public static function fromContact(Contact $contact): self
    {
        return new self(
            contactId: $contact->id,
            isOrganization: $contact->type === ContactType::Organization,
            name: $contact->displayName(),
            organization: self::optional($contact, 'organization'),
            registrationNumber: self::optional($contact, 'registration_number'),
            email: (string) self::optional($contact, 'email'),
            phone: self::optional($contact, 'phone'),
            addressLine1: (string) self::optional($contact, 'address_line1'),
            addressLine2: self::optional($contact, 'address_line2'),
            city: (string) self::optional($contact, 'city'),
            postalCode: self::optional($contact, 'postal_code'),
            state: self::optional($contact, 'state'),
            countryCode: strtoupper((string) self::optional($contact, 'country_code')),
        );
    }

    private static function optional(Contact $contact, string $attribute): ?string
    {
        $value = $contact->getAttribute($attribute);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
