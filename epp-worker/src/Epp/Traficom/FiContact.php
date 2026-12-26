<?php

namespace Northname\EppWorker\Epp\Traficom;

use Northname\EppWorker\Epp\Xml;
use Northname\EppWorker\JobFailure;

/**
 * A contact as Traficom wants it (EPP_interface.pdf §5.3, tried against the test registry on 2026-09-16).
 *
 * - role 5 = registrant (holder); a contact has one role for life. The worker only creates registrants: Traficom
 *   requires no other contact.
 * - type 0 = person, 1 = company, 2 association, 3 institution, 4 political party, 5 municipality, 6 government,
 *   7 public community.
 * - A Finnish person needs a personal identity code, a person from elsewhere a birth date, and every organisation a
 *   register number (validated when Finnish).
 * - Postcode: five digits in Finland; elsewhere 2–16 of 0-9, A-Z and space.
 *
 * Problems are found here, before anything reaches the registry, and named without the personal data itself.
 */
final readonly class FiContact
{
    public const ROLE_REGISTRANT = 5;

    /**
     * @param  list<string>  $streets
     */
    private function __construct(
        public ?int $contactId,
        public int $type,
        public bool $finnish,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $organization,
        public ?string $identity,
        public ?string $birthDate,
        public ?string $registerNumber,
        public array $streets,
        public string $city,
        public ?string $state,
        public string $postalCode,
        public string $countryCode,
        public ?string $phone,
        public string $email,
    ) {}

    /**
     * @param  array<array-key, mixed>  $wire  One contact from the node protocol (commands.schema.json#/$defs/contact)
     *
     * @throws JobFailure needs_human `contact_incomplete` when Traficom would refuse the contact
     */
    public static function fromWire(array $wire): self
    {
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $address = is_array($wire['address'] ?? null) ? $wire['address'] : [];
        $registry = is_array($wire['registry_data'] ?? null) ? $wire['registry_data'] : [];
        $missing = [];

        $countryCode = strtoupper((string) $text($address['country_code'] ?? null));
        $organization = ($wire['type'] ?? null) === 'organization';
        $type = is_int($registry['fi_holder_type'] ?? null) ? $registry['fi_holder_type'] : ($organization ? 1 : 0);
        $finnish = is_bool($registry['fi_is_finnish'] ?? null) ? $registry['fi_is_finnish'] : $countryCode === 'FI';

        if ($type < 0 || $type > 7) {
            $missing[] = 'a holder type between 0 and 7';
        }

        $firstName = $text($wire['first_name'] ?? null);
        $lastName = $text($wire['last_name'] ?? null);
        $orgName = $text($wire['organization'] ?? null);
        $identity = null;
        $birthDate = null;
        $registerNumber = null;

        if ($type === 0) {
            if ($firstName === null || $lastName === null) {
                // Older contacts carry only a display name: split at the last space.
                $name = (string) $text($wire['name'] ?? null);
                $split = strrpos($name, ' ');
                $firstName ??= $split === false ? null : substr($name, 0, $split);
                $lastName ??= $split === false ? null : substr($name, $split + 1);
            }

            if ($firstName === null || $lastName === null) {
                $missing[] = 'a first and a last name';
            }

            if ($finnish) {
                $identity = $text($registry['fi_identity'] ?? null);

                if ($identity === null) {
                    $missing[] = 'a Finnish personal identity code';
                }
            } else {
                $birthDate = $text($registry['fi_birth_date'] ?? null);

                if ($birthDate === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDate) !== 1) {
                    $missing[] = 'a birth date (people outside Finland)';
                }
            }
        } else {
            if ($orgName === null || mb_strlen($orgName) < 2 || mb_strlen($orgName) > 255) {
                $missing[] = 'an organisation name of 2–255 characters';
            }

            $registerNumber = $text($wire['registration_number'] ?? null);

            if ($registerNumber === null) {
                $missing[] = 'a register number (business ID)';
            }
        }

        $streets = array_values(array_filter([$text($address['line1'] ?? null), $text($address['line2'] ?? null)]));
        $city = (string) $text($address['city'] ?? null);
        $postalCode = strtoupper((string) $text($address['postal_code'] ?? null));

        foreach ($streets as $street) {
            if (mb_strlen($street) < 2 || mb_strlen($street) > 255) {
                $missing[] = 'street lines of 2–255 characters';
            }
        }

        if ($streets === []) {
            $missing[] = 'a street address';
        }

        if (mb_strlen($city) < 2 || mb_strlen($city) > 128) {
            $missing[] = 'a city of 2–128 characters';
        }

        if (preg_match('/^[A-Z]{2}$/', $countryCode) !== 1) {
            $missing[] = 'a two-letter country code';
        }

        if ($countryCode === 'FI') {
            if (preg_match('/^\d{5}$/', $postalCode) !== 1) {
                $missing[] = 'a five-digit Finnish postcode';
            }
        } elseif (preg_match('/^[0-9A-Z ]{2,16}$/', $postalCode) !== 1) {
            $missing[] = 'a postcode of 2–16 letters and digits';
        }

        $phone = $text($wire['phone'] ?? null);
        $phone = $phone === null ? null : preg_replace('/[^\d+]/', '', $phone);

        if ($phone !== null && preg_match('/^\+\d{6,15}$/', $phone) !== 1) {
            $missing[] = 'a phone number in international form (+358…)';
        }

        $email = (string) $text($wire['email'] ?? null);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $missing[] = 'a valid email address';
        }

        if ($missing !== []) {
            throw JobFailure::needsHuman('contact_incomplete', 'The registrant contact cannot be sent to Traficom yet. It needs '.implode(', ', array_unique($missing)).'. Complete the contact and retry.');
        }

        return new self(
            contactId: is_int($wire['contact_id'] ?? null) ? $wire['contact_id'] : null,
            type: $type,
            finnish: $finnish,
            firstName: $type === 0 ? $firstName : null,
            lastName: $type === 0 ? $lastName : null,
            organization: $type === 0 ? null : $orgName,
            identity: $identity,
            birthDate: $birthDate,
            registerNumber: $registerNumber,
            streets: array_slice($streets, 0, 3),
            city: $city,
            state: $text($address['state'] ?? null),
            postalCode: $postalCode,
            countryCode: $countryCode,
            phone: $phone,
            email: $email,
        );
    }

    /**
     * Changes when anything Traficom stores changes: decides whether an existing record needs an update.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode(get_object_vars($this)));
    }

    /**
     * The inner elements of <contact:create> after the ID, or of <contact:chg>.
     */
    public function xml(bool $withRole): string
    {
        $e = static fn (string $name, ?string $value): string => $value === null ? '' : "<contact:{$name}>".Xml::escape($value)."</contact:{$name}>";

        $postal = $e('isfinnish', $this->finnish ? '1' : '0')
            .$e('firstname', $this->firstName)
            .$e('lastname', $this->lastName)
            .$e('org', $this->organization)
            .$e('birthDate', $this->birthDate)
            .$e('identity', $this->identity)
            .$e('registernumber', $this->registerNumber)
            .'<contact:addr>'
            .implode('', array_map(fn (string $street): string => $e('street', $street), $this->streets))
            .$e('city', $this->city)
            .$e('sp', $this->state)
            .$e('pc', $this->postalCode)
            .$e('cc', $this->countryCode)
            .'</contact:addr>';

        return ($withRole ? $e('role', (string) self::ROLE_REGISTRANT) : '')
            .$e('type', (string) $this->type)
            .'<contact:postalInfo type="loc">'.$postal.'</contact:postalInfo>'
            .$e('voice', $this->phone)
            .$e('email', $this->email)
            .$e('legalemail', $this->email);
    }
}
