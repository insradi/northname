<?php

namespace App\Registry\Ax;

use App\Enums\RegistryOperationType;
use App\Models\AxTask;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Pipeline\OperationRequest;
use App\Registry\RegistryError;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;

/**
 * What a person has to do at portal.whois.ax for one task, and the exact data to enter. Admin-facing: English only.
 *
 * The steps say what to do rather than name the portal's menus, so a change in the portal's layout doesn't make
 * them wrong. Everything the registry asks for is in the data block, so nobody has to dig it out of the database.
 */
class AxTaskInstructions
{
    /** What the "Mark as done" form has to collect for each kind of work. */
    public const NEEDS_NOTHING = 'nothing';

    public const NEEDS_EXPIRY = 'expiry';

    public const NEEDS_AUTH_CODE = 'auth_code';

    public function title(AxTask $task): string
    {
        $operation = $task->registryOperation;
        $domain = $operation?->domain;
        $name = $domain === null ? 'an .ax domain' : LocaleFormat::domain($domain->name);

        return match ($operation?->type) {
            RegistryOperationType::Register => sprintf('Register %s for %d year(s)', $name, $this->years($operation)),
            RegistryOperationType::Renew => sprintf('Renew %s for %d year(s)', $name, $this->years($operation)),
            RegistryOperationType::Restore => "Restore {$name} from redemption, with a year's renewal",
            RegistryOperationType::Transfer => "Transfer {$name} to Northname",
            RegistryOperationType::SetNameservers => "Change the nameservers of {$name}",
            RegistryOperationType::SetContacts => "Change the holder details of {$name}",
            RegistryOperationType::ChangeHolder => "Give {$name} to a new holder",
            RegistryOperationType::AddDs => "Publish a DNSSEC key for {$name}",
            RegistryOperationType::RemoveDs => "Remove the DNSSEC key of {$name}",
            RegistryOperationType::SetLock => sprintf('%s the registry lock of %s', $this->locked($operation) ? 'Turn on' : 'Turn off', $name),
            RegistryOperationType::AuthCode => "Fetch the transfer key of {$name}",
            default => "Manual .ax work for {$name}",
        };
    }

    /**
     * What the person has to report back when the work is done.
     */
    public function needs(AxTask $task): string
    {
        return match ($task->registryOperation?->type) {
            RegistryOperationType::Register, RegistryOperationType::Renew, RegistryOperationType::Restore, RegistryOperationType::Transfer => self::NEEDS_EXPIRY,
            RegistryOperationType::AuthCode => self::NEEDS_AUTH_CODE,
            default => self::NEEDS_NOTHING,
        };
    }

    /**
     * @return list<string>
     */
    public function steps(AxTask $task): array
    {
        $operation = $task->registryOperation;
        $domain = $operation?->domain;
        $name = $domain === null ? 'the domain' : $domain->name;
        $portal = config()->string('northname.ax.portal_url');
        $first = "Sign in at {$portal} with the Northname registrar account.";

        $work = match ($operation?->type) {
            RegistryOperationType::Register => [
                "Start a new registration for {$name}.",
                'Enter the holder details below exactly as they are, without correcting them.',
                'Enter the nameservers below.',
                sprintf('Choose a registration period of %d year(s).', $this->years($operation)),
                'Send the registration and wait for the registry to confirm it.',
            ],
            RegistryOperationType::Renew => [
                "Open {$name} and renew it.",
                sprintf('Choose %d year(s). The domain expires %s now, so it should expire %s afterwards.', $this->years($operation), $this->currentExpiry($operation) ?? 'on the date the registry shows', $this->renewedUntil($operation) ?? 'that many years later'),
            ],
            RegistryOperationType::Restore => [
                "Open {$name}: its registration has lapsed. Restore it, or renew it if the portal still allows that.",
                sprintf('It expired %s, so it should expire %s afterwards.', $this->currentExpiry($operation) ?? 'on the date the registry shows', $this->renewedUntil($operation) ?? 'a year later'),
                'If the portal no longer has the domain, report that you could not do it: the customer gets their money back.',
            ],
            RegistryOperationType::Transfer => [
                "Start a transfer of {$name} to Northname.",
                'Use the transfer key below. It is a secret: do not paste it anywhere else.',
                'Enter the holder details below if the registry asks for them.',
                'The transfer finishes only when the losing registrar or the holder approves it. If it is still pending, leave this task open and come back to it.',
            ],
            RegistryOperationType::SetNameservers => [
                "Open {$name} and replace its nameservers with the ones below.",
                'Remove any nameserver that is not in the list.',
            ],
            RegistryOperationType::SetContacts => [
                "Open {$name} and change the holder details to the ones below.",
                'Change nothing else.',
            ],
            RegistryOperationType::ChangeHolder => [
                'This gives the domain to somebody else. Check first that the present holder agrees: ask them at the email address below, and keep their answer in a support request (docs/runbooks/holder-requests.md, section 4).',
                "Open {$name} and transfer it to the new holder below. If the registry sends the present holder a key, ask them for it.",
                'Once you have the key, the registry\'s rules give us five working days.',
            ],
            RegistryOperationType::AddDs => [
                "Open the DNSSEC settings of {$name}.",
                'Add the DS record below exactly: a wrong digest breaks the domain everywhere.',
            ],
            RegistryOperationType::RemoveDs => [
                "Open the DNSSEC settings of {$name}.",
                'Remove the DS record below. Leave any other record alone.',
            ],
            RegistryOperationType::SetLock => [
                sprintf('Open %s and %s its registry lock.', $name, $this->locked($operation) ? 'turn on' : 'turn off'),
            ],
            RegistryOperationType::AuthCode => [
                "Open {$name} and ask the registry for its transfer key.",
                'Copy the key into the "Mark as done" form here. It is stored encrypted and never shown again.',
            ],
            default => ['Do what the operation asks at the registry.'],
        };

        return array_merge(
            [$first],
            $work,
            ['Come back here and either mark the task as done, or say what stopped you.'],
        );
    }

    /**
     * The data to enter at the registry, label => value. Secrets (the transfer key) are not here: they are shown
     * once, on purpose, by a separate action.
     *
     * @return array<string, string>
     */
    public function data(AxTask $task): array
    {
        $operation = $task->registryOperation;

        if ($operation === null) {
            return [];
        }

        $domain = $operation->domain;
        $data = ['Domain' => $domain === null ? '-' : $domain->name];

        if ($domain !== null && $domain->unicode_name !== $domain->name) {
            $data['Domain (as written)'] = (string) $domain->unicode_name;
        }

        $data += match ($operation->type) {
            RegistryOperationType::Register, RegistryOperationType::Renew, RegistryOperationType::Restore => ['Years' => (string) $this->years($operation)],
            default => [],
        };

        if (in_array($operation->type, [RegistryOperationType::Renew, RegistryOperationType::Restore], true) && $this->currentExpiry($operation) !== null) {
            $data['Expires now'] = (string) $this->currentExpiry($operation);
            $data['Should expire after the renewal'] = (string) $this->renewedUntil($operation);
        }

        if (in_array($operation->type, [RegistryOperationType::Register, RegistryOperationType::Transfer, RegistryOperationType::SetContacts], true) && $domain !== null) {
            $contacts = ContactSet::forDomain($domain);

            if ($contacts !== null) {
                $data['Holder'] = $this->contact($contacts->registrant);

                if ($contacts->admin !== null) {
                    $data['Administrative contact'] = $this->contact($contacts->admin);
                }

                if ($contacts->tech !== null) {
                    $data['Technical contact'] = $this->contact($contacts->tech);
                }
            } else {
                $data['Holder'] = 'Missing: this domain has no registrant contact. Add one before doing this task.';
            }
        }

        if ($operation->type === RegistryOperationType::ChangeHolder && $domain !== null) {
            $present = ContactSet::forDomain($domain);
            $data['Present holder'] = $present === null ? 'Not on file.' : $this->contact($present->registrant);

            try {
                $data['New holder'] = $this->contact(OperationRequest::of($operation)->holderChange()->contacts()->registrant);
            } catch (RegistryError) {
                $data['New holder'] = 'Missing from the request.';
            }
        }

        if (in_array($operation->type, [RegistryOperationType::Register, RegistryOperationType::SetNameservers], true)) {
            $nameservers = $this->nameservers($operation, $domain);
            $data['Nameservers'] = $nameservers === [] ? 'None; leave the registry\'s own choice.' : implode("\n", $nameservers);
        }

        if (in_array($operation->type, [RegistryOperationType::AddDs, RegistryOperationType::RemoveDs], true)) {
            $data['DS record'] = $this->ds($operation);
        }

        if ($operation->type === RegistryOperationType::SetLock) {
            $data['Registry lock'] = $this->locked($operation) ? 'on' : 'off';
        }

        if ($operation->type === RegistryOperationType::Transfer) {
            $data['Transfer key'] = 'Stored encrypted. Use "Show the transfer key" above; showing it is written to the audit log.';
        }

        return $data;
    }

    private function contact(ContactData $contact): string
    {
        $lines = array_filter([
            $contact->name,
            $contact->isOrganization ? $contact->organization : null,
            $contact->registrationNumber === null ? null : 'Business ID '.$contact->registrationNumber,
            $contact->addressLine1,
            $contact->addressLine2,
            trim(($contact->postalCode ?? '').' '.$contact->city),
            $contact->state,
            $contact->countryCode,
            $contact->email,
            $contact->phone,
        ], fn (?string $line): bool => $line !== null && trim($line) !== '');

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function nameservers(RegistryOperation $operation, ?Domain $domain): array
    {
        $lines = [];
        $requested = $this->request($operation)['nameservers'] ?? [];

        foreach (is_array($requested) ? $requested : [] as $entry) {
            if (is_string($entry) && $entry !== '') {
                $lines[] = $entry;
            } elseif (is_array($entry) && is_string($entry['hostname'] ?? null)) {
                $addresses = array_filter((array) ($entry['addresses'] ?? []), 'is_string');
                $lines[] = $entry['hostname'].($addresses === [] ? '' : ' ('.implode(', ', $addresses).')');
            }
        }

        if ($lines === [] && $domain !== null) {
            foreach ($domain->nameservers as $nameserver) {
                $lines[] = (string) $nameserver->getAttribute('hostname');
            }
        }

        return $lines;
    }

    private function ds(RegistryOperation $operation): string
    {
        $ds = $this->request($operation)['ds'] ?? null;

        if (! is_array($ds)) {
            return 'Missing from the request.';
        }

        return sprintf(
            "key tag %s, algorithm %s, digest type %s\ndigest %s",
            (string) ($ds['key_tag'] ?? '?'),
            (string) ($ds['algorithm'] ?? '?'),
            (string) ($ds['digest_type'] ?? '?'),
            is_string($ds['digest'] ?? null) ? strtoupper($ds['digest']) : '?',
        );
    }

    private function years(?RegistryOperation $operation): int
    {
        $years = $operation === null ? null : ($this->request($operation)['years'] ?? null);

        return is_int($years) && $years > 0 ? $years : 1;
    }

    private function locked(?RegistryOperation $operation): bool
    {
        return $operation !== null && ($this->request($operation)['locked'] ?? null) === true;
    }

    private function currentExpiry(?RegistryOperation $operation): ?string
    {
        $value = $operation === null ? null : ($this->request($operation)['current_expiry'] ?? null);

        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }

    private function renewedUntil(?RegistryOperation $operation): ?string
    {
        $current = $this->currentExpiry($operation);

        if ($current === null || $operation === null) {
            return null;
        }

        return CarbonImmutable::parse($current)->addYearsNoOverflow($this->years($operation))->toDateString();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function request(RegistryOperation $operation): array
    {
        $request = $operation->getAttribute('request');

        return is_array($request) ? $request : [];
    }
}
