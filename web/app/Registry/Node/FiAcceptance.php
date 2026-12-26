<?php

namespace App\Registry\Node;

use App\Enums\ContactType;
use App\Enums\RegistryBackend;
use App\Models\Account;
use App\Models\Contact;
use App\Models\NodeStatus;
use App\Registry\BackendManager;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\TransferRequest;
use App\Registry\RegistryBackend as Backend;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use App\Support\Brand;
use Closure;
use LogicException;

/**
 * A repeatable readiness run for .fi (P27): Traficom's own use cases (EPP_interface.pdf §7) and every command the
 * app sends, from this app through node to Traficom's TEST registry, each step with the outcome it must have.
 *
 * Traficom asked for no acceptance test in 2026, so this is for us: run it after changing
 * the worker or before going live. It refuses to run anywhere but the test environment, and it uses test data only:
 * the sample company and person from Traficom's documentation, and names starting with "northname-acc-".
 */
class FiAcceptance
{
    /** @var list<array{scenario: string, step: string, expected: string, actual: string, passed: bool, seconds: float}> */
    private array $steps = [];

    private string $scenario = '';

    public function __construct(
        private readonly BackendManager $backends,
        private readonly RegistrySettings $settings,
    ) {}

    /**
     * @throws LogicException When this could reach Traficom's production registry
     */
    public function guard(): void
    {
        if (app()->environment('production')) {
            throw new LogicException('The .fi acceptance run never runs in the production app.');
        }

        if (! $this->settings->fiEppSandbox()) {
            throw new LogicException('Settings → Registries does not use the Traficom EPP sandbox; the acceptance run only talks to the test registry.');
        }

        $node = NodeStatus::current();

        if ($node !== null && $node->environment !== null && $node->environment !== 'test') {
            throw new LogicException("The EPP worker on node reports the {$node->environment} environment; the acceptance run needs the test environment.");
        }
    }

    /**
     * @return list<array{scenario: string, step: string, expected: string, actual: string, passed: bool, seconds: float}>
     */
    public function run(): array
    {
        $this->guard();
        $this->steps = [];

        $fi = $this->backends->for(RegistryBackend::FiEpp);
        [$company, $companyMoved, $person, $incomplete] = $this->contacts();
        $suffix = bin2hex(random_bytes(3));
        $domain = "northname-acc-{$suffix}.fi";
        $personDomain = "northname-acc-{$suffix}-h.fi";
        ['ns1' => $ns1, 'ns2' => $ns2] = Brand::nameservers();
        $ns = [new Nameserver($ns1), new Nameserver($ns2)];
        $ds = new DsData(10768, 13, 2, 'caedb841fb0c65448809922fa471f05feda3048262f4d53ab15fb272c0074bd2');

        $this->scenario = '1. Register a domain for a Finnish company (§7.1)';
        $this->step('name is free', 'available', fn () => $this->availability($fi, $domain));
        $this->step('register for 1 year with nameservers', 'ok', fn () => $fi->register(new RegisterRequest($domain, 1, $this->set($company), $ns)));
        $this->step('name is now taken', 'taken', fn () => $this->availability($fi, $domain));
        $this->step('info: nameservers', "{$ns1} {$ns2}", fn () => $this->nameservers($fi, $domain));
        $this->step('info: transfer locked (no key)', 'yes', fn () => $fi->info($domain)->transferLocked ? 'yes' : 'no');
        $this->step('the same name cannot be registered again', 'permanent domain_not_available', fn () => $fi->register(new RegisterRequest($domain, 1, $this->set($company), $ns)));

        $this->scenario = '2. Register a domain for a Finnish person, without nameservers (§7.1)';
        $this->step('register with the identity code', 'ok', fn () => $fi->register(new RegisterRequest($personDomain, 1, $this->set($person), [])));
        $this->step('a person without an identity code is stopped before Traficom', 'needs_human contact_incomplete', fn () => $fi->register(new RegisterRequest("northname-acc-{$suffix}-x.fi", 1, $this->set($incomplete), [])));

        $this->scenario = '3. Renew';
        $expiry = null;
        $this->step('renew 1 year from the current expiry', 'ok', function () use ($fi, $domain, &$expiry) {
            $expiry = $fi->info($domain)->expiresAt;

            return $expiry === null ? 'no expiry date' : $fi->renew($domain, 1, $expiry);
        });
        $this->step('expiry moved one year', 'yes', fn () => $expiry !== null && $fi->info($domain)->expiresAt?->toDateString() === $expiry->addYear()->toDateString() ? 'yes' : 'no');
        $this->step('a renewal with the old expiry date is refused', 'needs_human expiry_mismatch', fn () => $expiry === null ? 'no expiry date' : $fi->renew($domain, 1, $expiry));

        $this->scenario = '4. Nameservers and DNSSEC';
        $glue = [new Nameserver($ns1), new Nameserver("ns1.{$domain}", ['192.0.2.10', '2001:db8::10'])];
        $this->step('a nameserver inside the domain needs its addresses', 'needs_human glue_required', fn () => $fi->setNameservers($domain, [new Nameserver($ns1), new Nameserver("ns1.{$domain}")]));
        $this->step('replace ns2 with a nameserver inside the domain, with glue', 'ok', fn () => $fi->setNameservers($domain, $glue));
        $this->step('the same nameservers again change nothing', 'ok', fn () => $fi->setNameservers($domain, $glue));
        $this->step('info: nameservers', "{$ns1} ns1.{$domain}", fn () => $this->nameservers($fi, $domain));
        $this->step('add a DS record', 'ok', fn () => $fi->addDs($domain, $ds));
        $this->step('add the same DS record again', 'ok', fn () => $fi->addDs($domain, $ds));
        $this->step('info: one DS record', '1', fn () => (string) count($fi->info($domain)->dsRecords));
        $this->step('remove the DS record', 'ok', fn () => $fi->removeDs($domain, $ds));
        $this->step('remove it again', 'ok', fn () => $fi->removeDs($domain, $ds));
        $this->step('info: no DS records', '0', fn () => (string) count($fi->info($domain)->dsRecords));

        $this->scenario = '5. Registrar change: transfer key (§7.2)';
        $this->step('create a transfer key', 'ok', fn () => strlen($fi->authCode($domain)) >= 8 ? null : 'key too short');
        $this->step('info: transfer allowed now', 'no', fn () => $fi->info($domain)->transferLocked ? 'yes' : 'no');
        $this->step('our own domain cannot be transferred to us', 'permanent auth_code_invalid', fn () => $fi->transfer(new TransferRequest($domain, 'Wrong-Key-2026!x', 1, null)));
        $this->step('lock: remove the transfer key', 'ok', fn () => $fi->setLock($domain, true));
        $this->step('info: transfer locked again', 'yes', fn () => $fi->info($domain)->transferLocked ? 'yes' : 'no');
        $this->step('a name nobody holds cannot be transferred', 'permanent object_not_found', fn () => $fi->transfer(new TransferRequest("northname-acc-{$suffix}-none.fi", 'Wrong-Key-2026!x', 1, null)));
        $this->step('transfer status of our domain', 'completed', fn () => $fi->transferStatus($domain)->state->value);

        $this->scenario = '6. Registrant change (§7.3)';
        $this->step('change to another record with the same business ID', 'ok', fn () => $fi->setContacts($domain, $this->set($companyMoved)));
        $this->step('change to a different holder needs the key Traficom emails', 'needs_human registrant_change_needs_key', fn () => $fi->setContacts($domain, $this->set($person)));

        $this->scenario = '7. Another holder, with the key Traficom emails to the present one (§7.3, P66)';
        $this->step('another record of the same company goes through at once', 'done', fn () => $fi->changeHolder($domain, $this->set($company))->value);
        $this->step('a different holder: Traficom emails a key to the present one', 'key_sent', fn () => $fi->changeHolder($domain, $this->set($person))->value);
        $this->step('a wrong key is refused', 'permanent holder_key_invalid', fn () => $fi->changeHolder($domain, $this->set($person), 'Wrong-Key-2026!x'));
        $this->step('the domain is still the company’s', 'done', fn () => $fi->changeHolder($domain, $this->set($companyMoved))->value);

        $this->scenario = '8. Domains that are not ours';
        $this->step('info of a name nobody holds', 'permanent object_not_found', fn () => $fi->info("northname-acc-{$suffix}-none.fi"));

        return $this->steps;
    }

    /**
     * @param  list<array{scenario: string, step: string, expected: string, actual: string, passed: bool, seconds: float}>  $steps
     */
    public static function markdown(array $steps, string $title): string
    {
        $passed = count(array_filter($steps, fn (array $step): bool => $step['passed']));
        $lines = ["# {$title}", '', sprintf('%d of %d steps behaved as expected.', $passed, count($steps)), ''];
        $scenario = null;

        foreach ($steps as $step) {
            if ($step['scenario'] !== $scenario) {
                $scenario = $step['scenario'];
                array_push($lines, '', "## {$scenario}", '', '| Step | Expected | Got | Time | |', '|---|---|---|---|---|');
            }

            $lines[] = sprintf(
                '| %s | %s | %s | %.1f s | %s |',
                $step['step'],
                $step['expected'],
                str_replace('|', '\|', $step['actual']),
                $step['seconds'],
                $step['passed'] ? 'pass' : '**FAIL**',
            );
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  Closure(): mixed  $call  Returns the outcome as text; anything else (or nothing) counts as "ok"
     */
    private function step(string $label, string $expected, Closure $call): void
    {
        $started = microtime(true);

        try {
            $result = $call();
            $actual = is_string($result) ? $result : 'ok';
        } catch (RegistryError $error) {
            // Codes only: messages can name contact details.
            $actual = $error->kind->value.' '.$error->errorCode;
        }

        $this->steps[] = [
            'scenario' => $this->scenario,
            'step' => $label,
            'expected' => $expected,
            'actual' => $actual,
            'passed' => $actual === $expected,
            'seconds' => round(microtime(true) - $started, 1),
        ];
    }

    private function availability(Backend $fi, string $domain): string
    {
        $availability = $fi->check([$domain])[$domain] ?? null;

        return $availability === null ? 'no answer' : ($availability->available ? 'available' : 'taken');
    }

    private function nameservers(Backend $fi, string $domain): string
    {
        return implode(' ', array_map(fn (Nameserver $nameserver): string => $nameserver->hostname, $fi->info($domain)->nameservers));
    }

    private function set(Contact $contact): ContactSet
    {
        return new ContactSet(ContactData::fromContact($contact));
    }

    /**
     * Test holders from Traficom's EPP document, in an account of their own.
     *
     * @return array{0: Contact, 1: Contact, 2: Contact, 3: Contact}
     */
    private function contacts(): array
    {
        $account = Account::query()->firstOrCreate(['name' => 'Traficom acceptance (test registry)']);
        $common = ['account_id' => $account->id, 'email' => 'test@'.Brand::domain(), 'phone' => '+358401234567', 'city' => 'Helsinki', 'postal_code' => '00100', 'country_code' => 'FI'];

        $company = Contact::query()->updateOrCreate(
            ['account_id' => $account->id, 'organization' => 'Testi Oy', 'address_line1' => 'Testikatu 1'],
            $common + ['type' => ContactType::Organization, 'registration_number' => '2834721-7', 'first_name' => 'Testi', 'last_name' => 'Oy'],
        );
        $companyMoved = Contact::query()->updateOrCreate(
            ['account_id' => $account->id, 'organization' => 'Testi Oy', 'address_line1' => 'Uusikatu 5'],
            $common + ['type' => ContactType::Organization, 'registration_number' => '2834721-7', 'first_name' => 'Testi', 'last_name' => 'Oy', 'city' => 'Espoo', 'postal_code' => '02100'],
        );
        $person = Contact::query()->updateOrCreate(
            ['account_id' => $account->id, 'first_name' => 'Etunimi', 'last_name' => 'Sukunimi'],
            $common + ['type' => ContactType::Person, 'address_line1' => 'Testikatu 2', 'registry_data' => ['fi_identity' => '031294-311W']],
        );
        $incomplete = Contact::query()->updateOrCreate(
            ['account_id' => $account->id, 'first_name' => 'Puuttuva', 'last_name' => 'Tunnus'],
            $common + ['type' => ContactType::Person, 'address_line1' => 'Testikatu 3', 'registry_data' => []],
        );

        return [$company, $companyMoved, $person, $incomplete];
    }
}
