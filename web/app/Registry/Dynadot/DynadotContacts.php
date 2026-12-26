<?php

namespace App\Registry\Dynadot;

use App\Enums\RegistryBackend as BackendName;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\RegistryError;
use Carbon\CarbonInterface;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Northname contacts as Dynadot contact records. The first time a contact is used its record is created at Dynadot
 * and the returned ID is kept in `contact_registry_handles`, so later orders reuse it and whois shows the customer,
 * not the Northname account.
 */
class DynadotContacts
{
    public function __construct(private readonly DynadotApi $api) {}

    /**
     * Dynadot contact IDs for a domain's contacts. Roles that aren't filled in reuse the registrant.
     *
     * @return array<string, string>
     */
    public function handles(ContactSet $contacts): array
    {
        $registrant = $this->handle($contacts->registrant);

        return [
            'registrant_contact' => $registrant,
            'admin_contact' => $contacts->admin === null ? $registrant : $this->handle($contacts->admin),
            'technical_contact' => $contacts->tech === null ? $registrant : $this->handle($contacts->tech),
            'billing_contact' => $contacts->billing === null ? $registrant : $this->handle($contacts->billing),
        ];
    }

    public function handle(ContactData $contact): string
    {
        $model = $contact->contactId === null ? null : Contact::withTrashed()->find($contact->contactId);

        if ($model === null) {
            throw RegistryError::needsHuman(
                RegistryError::MISSING_CONTACT,
                'This order has a contact that is no longer in the database, so it cannot be sent to Dynadot.',
            );
        }

        $stored = ContactRegistryHandle::query()
            ->where('contact_id', $model->id)
            ->where('backend', BackendName::Dynadot->value)
            ->first();

        if ($stored !== null) {
            // Corrected since Dynadot last had it (P53): edit_contact takes the whole record, not just what changed.
            $updated = $model->getAttribute('updated_at');
            $synced = $stored->getAttribute('synced_at');

            if ($updated instanceof CarbonInterface && (! $synced instanceof CarbonInterface || $updated->greaterThan($synced))) {
                $this->api->call('edit_contact', ['contact_id' => $stored->handle] + $this->params($contact));
                $stored->update(['synced_at' => now()]);
            }

            return $stored->handle;
        }

        $payload = $this->api->call('create_contact', $this->params($contact));
        $id = $payload['CreateContactContent']['ContactId'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw RegistryError::needsHuman('dynadot_bad_response', 'Dynadot created a contact but returned no contact ID.');
        }

        ContactRegistryHandle::create([
            'contact_id' => $model->id,
            'backend' => BackendName::Dynadot,
            'handle' => (string) $id,
            'synced_at' => now(),
        ]);

        return (string) $id;
    }

    /**
     * @return array<string, string>
     */
    private function params(ContactData $contact): array
    {
        [$countryCode, $number] = $this->phone($contact);

        $params = [
            'organization' => $contact->isOrganization ? ($contact->organization ?? $contact->name) : null,
            'name' => $contact->name,
            'email' => $contact->email,
            'phonecc' => $countryCode,
            'phonenum' => $number,
            'address1' => $contact->addressLine1,
            'address2' => $contact->addressLine2,
            'city' => $contact->city,
            'state' => $contact->state,
            'zip' => $contact->postalCode,
            'country' => $contact->countryCode,
        ];

        return array_filter($params, fn (?string $value): bool => is_string($value) && $value !== '');
    }

    /**
     * Dynadot wants the calling code and the rest of the number separately.
     *
     * @return array{0: string, 1: string}
     */
    private function phone(ContactData $contact): array
    {
        $phone = $contact->phone ?? '';

        try {
            $parsed = PhoneNumberUtil::getInstance()->parse($phone, $contact->countryCode);
        } catch (NumberParseException) {
            throw RegistryError::needsHuman(
                'contact_phone_invalid',
                "Dynadot needs a phone number it can read; “{$phone}” is not one (use the international form, e.g. +358401234567).",
            );
        }

        return [(string) $parsed->getCountryCode(), (string) $parsed->getNationalNumber()];
    }
}
