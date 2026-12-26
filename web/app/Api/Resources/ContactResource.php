<?php

namespace App\Api\Resources;

use App\Models\Contact;

/**
 * A holder (Shapes: Contact). Never the identity code or date of birth .fi asks for: only whether we have it.
 */
final class ContactResource
{
    /**
     * @return array<string, mixed>
     */
    public static function of(Contact $contact): array
    {
        $data = $contact->getAttribute('registry_data');
        $data = is_array($data) ? $data : [];

        return [
            'id' => $contact->id,
            'type' => $contact->type->value,
            'first_name' => (string) $contact->first_name,
            'last_name' => $contact->last_name,
            'organization' => $contact->organization,
            'registration_number' => $contact->registration_number,
            'email' => (string) $contact->email,
            'phone' => (string) $contact->phone,
            'address_line1' => (string) $contact->address_line1,
            'address_line2' => $contact->address_line2,
            'postal_code' => (string) $contact->postal_code,
            'city' => (string) $contact->city,
            'state' => $contact->state,
            'country_code' => (string) $contact->country_code,
            'identity_on_file' => isset($data['fi_identity']) || isset($data['fi_birth_date']),
            'default' => (bool) $contact->getAttribute('is_default'),
        ];
    }
}
