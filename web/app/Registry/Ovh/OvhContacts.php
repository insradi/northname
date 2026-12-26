<?php

namespace App\Registry\Ovh;

use App\Enums\RegistryBackend as BackendName;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\RegistryError;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Northname contacts as OVH contact records (P28).
 *
 * OVH identifies a holder by the ID of a record under `/me/contact`. The first time a contact is used its record is
 * created and the ID kept in `contact_registry_handles`, exactly as for Dynadot, so whois shows the customer and not
 * the shop. The shop's own account handle is only ever used where OVH insists on an account for the admin or technical role.
 */
class OvhContacts
{
    public function __construct(private readonly OvhApi $api) {}

    /**
     * The OVH contact ID for the domain's holder.
     */
    public function ownerId(ContactSet $contacts): int
    {
        return $this->contactId($contacts->registrant);
    }

    public function contactId(ContactData $contact): int
    {
        $model = $contact->contactId === null ? null : Contact::withTrashed()->find($contact->contactId);

        if ($model === null) {
            throw RegistryError::needsHuman(
                RegistryError::MISSING_CONTACT,
                'This order has a contact that is no longer in the database, so it cannot be sent to OVH.',
            );
        }

        $stored = ContactRegistryHandle::query()
            ->where('contact_id', $model->id)
            ->where('backend', BackendName::Ovh->value)
            ->first();

        if ($stored !== null) {
            return (int) $stored->handle;
        }

        $payload = $this->api->post('/me/contact', $this->body($contact));
        $id = $payload['id'] ?? null;

        if (! is_numeric($id)) {
            throw RegistryError::needsHuman('ovh_bad_response', 'OVH created a contact but returned no contact ID.');
        }

        ContactRegistryHandle::create([
            'contact_id' => $model->id,
            'backend' => BackendName::Ovh,
            'handle' => (string) (int) $id,
            'synced_at' => now(),
        ]);

        return (int) $id;
    }

    /**
     * Keeps an OVH contact record in step with the customer's own details (P40 changes them).
     */
    public function refresh(int $ovhContactId, ContactData $contact): void
    {
        $this->api->put('/me/contact/'.$ovhContactId, $this->body($contact));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(ContactData $contact): array
    {
        [$firstName, $lastName] = $this->names($contact);

        $body = [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $contact->email,
            'phone' => $this->phone($contact),
            'address' => array_filter([
                'line1' => $contact->addressLine1,
                'line2' => $contact->addressLine2,
                'city' => $contact->city,
                'zip' => $contact->postalCode,
                'province' => $contact->state,
                'country' => strtoupper($contact->countryCode),
            ], fn (?string $value): bool => is_string($value) && $value !== ''),
            'language' => 'en_GB',
            'legalForm' => $contact->isOrganization ? 'corporation' : 'individual',
        ];

        if ($contact->isOrganization) {
            $body['organisationName'] = $contact->organization ?? $contact->name;

            if ($contact->registrationNumber !== null) {
                $body['companyNationalIdentificationNumber'] = $contact->registrationNumber;
            }
        }

        return $body;
    }

    /**
     * OVH wants the name in two parts. A single-word name is repeated, because OVH refuses an empty last name.
     *
     * @return array{0: string, 1: string}
     */
    private function names(ContactData $contact): array
    {
        $parts = preg_split('/\s+/', trim($contact->name)) ?: [];
        $parts = array_values(array_filter($parts, fn (string $part): bool => $part !== ''));

        if ($parts === []) {
            throw RegistryError::needsHuman(RegistryError::MISSING_CONTACT, 'OVH needs a holder name, and this contact has none.');
        }

        $last = array_pop($parts);

        return [$parts === [] ? $last : implode(' ', $parts), $last];
    }

    /**
     * OVH takes the international form, e.g. +358.401234567.
     */
    private function phone(ContactData $contact): string
    {
        $phone = $contact->phone ?? '';

        try {
            $parsed = PhoneNumberUtil::getInstance()->parse($phone, $contact->countryCode);
        } catch (NumberParseException) {
            throw RegistryError::needsHuman(
                'contact_phone_invalid',
                "OVH needs a phone number it can read; “{$phone}” is not one (use the international form, e.g. +358401234567).",
            );
        }

        return '+'.$parsed->getCountryCode().'.'.$parsed->getNationalNumber();
    }
}
