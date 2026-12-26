<?php

namespace App\Checkout;

use App\Enums\ContactType;
use App\Enums\RegistryBackend;
use DateTimeImmutable;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Throwable;

/**
 * What the registrant contact must hold for the endings in an order, checked before the order is placed. Traficom is
 * the strict one (tested 2026-09-16, docs/node-protocol.md §6): Finnish people need a personal identity code, people
 * elsewhere a birth date, organisations a business ID, and Finnish postcodes five digits. Dynadot and .ax need the
 * usual name, address, email and phone.
 */
class ContactRules
{
    /**
     * @param  array<string, mixed>  $input  Contact form fields, plus fi_identity, fi_birth_date and fi_holder_type
     * @param  list<RegistryBackend>  $backends  Registries the order goes to
     * @param  array<string, mixed>  $registryData  What the contact already holds in registry_data
     * @return array{attributes: array<string, mixed>, errors: array<string, string>}
     */
    public function check(array $input, array $backends, array $registryData = []): array
    {
        $text = static fn (string $key): ?string => is_string($input[$key] ?? null) && trim($input[$key]) !== '' ? trim($input[$key]) : null;
        $errors = [];

        $type = ContactType::tryFrom((string) ($input['type'] ?? ''));
        $country = strtoupper((string) $text('country_code'));
        $fi = in_array(RegistryBackend::FiEpp, $backends, true);

        if ($type === null) {
            $errors['type'] = __('Choose whether the holder is a person or an organisation.');
        }

        $firstName = $text('first_name');
        $lastName = $text('last_name');
        $organization = $text('organization');

        if ($firstName === null || mb_strlen($firstName) > 100) {
            $errors['first_name'] = __('Enter a first name.');
        }

        if ($type === ContactType::Person && ($lastName === null || mb_strlen($lastName) > 100)) {
            $errors['last_name'] = __('Enter a last name.');
        }

        if ($type === ContactType::Organization && ($organization === null || mb_strlen($organization) < 2 || mb_strlen($organization) > 255)) {
            $errors['organization'] = __('Enter the organisation’s name.');
        }

        $email = $text('email');

        if ($email === null || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = __('Enter a valid email address.');
        }

        $phone = $this->phone($text('phone'), $country);

        if ($phone === null) {
            $errors['phone'] = __('Enter a phone number with its country code, e.g. +358 40 123 4567.');
        }

        $street = $text('address_line1');

        if ($street === null || mb_strlen($street) < 2 || mb_strlen($street) > 255) {
            $errors['address_line1'] = __('Enter a street address.');
        }

        $city = $text('city');

        if ($city === null || mb_strlen($city) < 2 || mb_strlen($city) > 100) {
            $errors['city'] = __('Enter a city.');
        }

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            $errors['country_code'] = __('Choose a country.');
        }

        $postalCode = strtoupper((string) $text('postal_code'));

        if ($country === 'FI' && preg_match('/^\d{5}$/', $postalCode) !== 1) {
            $errors['postal_code'] = __('A Finnish postcode has five digits.');
        } elseif ($postalCode === '' || strlen($postalCode) > 20 || ($fi && preg_match('/^[0-9A-Z ]{2,16}$/', $postalCode) !== 1)) {
            $errors['postal_code'] = __('Enter a postcode.');
        }

        // What nothing else looks at still has to fit where it is kept (P51).
        foreach (['address_line2' => 255, 'state' => 100, 'registration_number' => 50] as $field => $most) {
            if (mb_strlen((string) $text($field)) > $most) {
                $errors[$field] = __('It can have at most :count characters.', ['count' => $most]);
            }
        }

        $registrationNumber = $text('registration_number');

        if ($type === ContactType::Organization && $fi && $registrationNumber === null) {
            $errors['registration_number'] = __('A .fi domain needs the organisation’s business ID.');
        } elseif ($type === ContactType::Organization && $fi && $country === 'FI' && ! FinnishIds::isBusinessId((string) $registrationNumber)) {
            $errors['registration_number'] = __('That is not a valid Finnish business ID (e.g. 1234567-8).');
        }

        if ($fi && $type === ContactType::Person) {
            if ($country === 'FI') {
                $identity = strtoupper((string) $text('fi_identity'));

                if (! FinnishIds::isPersonalIdentityCode($identity)) {
                    $errors['fi_identity'] = __('A .fi domain for a person in Finland needs a valid personal identity code.');
                } else {
                    $registryData['fi_identity'] = $identity;
                    unset($registryData['fi_birth_date']);
                }
            } else {
                $birthDate = $this->birthDate($text('fi_birth_date'));

                if ($birthDate === null) {
                    $errors['fi_birth_date'] = __('A .fi domain for a person outside Finland needs a date of birth.');
                } else {
                    $registryData['fi_birth_date'] = $birthDate;
                    unset($registryData['fi_identity']);
                }
            }
        }

        if ($fi && $type === ContactType::Organization) {
            $holderType = is_numeric($input['fi_holder_type'] ?? null) ? (int) $input['fi_holder_type'] : 1;

            if ($holderType < 1 || $holderType > 7) {
                $errors['fi_holder_type'] = __('Choose what kind of organisation the holder is.');
            } else {
                $registryData['fi_holder_type'] = $holderType;
            }
        }

        return [
            'attributes' => [
                'type' => $type,
                'first_name' => (string) $firstName,
                'last_name' => $lastName,
                'organization' => $type === ContactType::Organization ? $organization : null,
                'registration_number' => $type === ContactType::Organization ? $registrationNumber : null,
                'email' => $email,
                'phone' => $phone,
                'address_line1' => $street,
                'address_line2' => $text('address_line2'),
                'city' => $city,
                'postal_code' => $postalCode,
                'state' => $text('state'),
                'country_code' => $country,
                'registry_data' => $registryData,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Organisation types Traficom knows (the holder type of a .fi registrant).
     *
     * @return array<int, string>
     */
    public static function holderTypes(): array
    {
        return [
            1 => __('Company'),
            2 => __('Association'),
            3 => __('Institution'),
            4 => __('Political party'),
            5 => __('Municipality'),
            6 => __('Government'),
            7 => __('Public community'),
        ];
    }

    private function phone(?string $value, string $country): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $number = $util->parse($value, preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null);

            return $util->isValidNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : null;
        } catch (NumberParseException) {
            return null;
        }
    }

    private function birthDate(?string $value): ?string
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }

        return $date->format('Y-m-d') === $value && $date < new DateTimeImmutable && $date > new DateTimeImmutable('1900-01-01') ? $value : null;
    }
}
