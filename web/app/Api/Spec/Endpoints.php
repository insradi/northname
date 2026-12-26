<?php

namespace App\Api\Spec;

use App\Dns\Records\RecordInput;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Enums\ContactType;
use App\Enums\DnsRecordType;
use App\Enums\DomainStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\AccountDomainController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\CatalogueController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DomainController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\RecordController;
use App\Http\Controllers\Api\ZoneController;
use App\Promotions\PromoCodes;
use Illuminate\Support\Str;
use LogicException;

/**
 * Every call of the customer API (P74), written once: routes/api.php makes the routes from it, CheckApiCall holds calls to it,
 * OpenApi describes it, and /developers shows it. A call that isn't here doesn't exist, and one that is can't go undocumented.
 */
final class Endpoints
{
    /** The groups, in the order the documentation has them. */
    public const GROUPS = [
        'account' => 'Account',
        'domains' => 'Domains',
        'contacts' => 'Contacts',
        'orders' => 'Names, prices and orders',
        'dns' => 'DNS',
        'billing' => 'Billing',
    ];

    /**
     * @return list<Endpoint>
     */
    public static function all(): array
    {
        return [...self::account(), ...self::domains(), ...self::contacts(), ...self::orders(), ...self::dns(), ...self::billing()];
    }

    /**
     * @return list<Endpoint>
     */
    public static function in(string $group): array
    {
        return array_values(array_filter(self::all(), fn (Endpoint $endpoint): bool => $endpoint->group === $group));
    }

    /**
     * The one a route was made from.
     */
    public static function of(?string $route): Endpoint
    {
        $id = Str::after((string) $route, 'api.v1.');

        return array_find(self::all(), fn (Endpoint $endpoint): bool => $endpoint->id === $id)
            ?? throw new LogicException("The route {$route} isn’t made from an endpoint of the API.");
    }

    /**
     * @return list<Endpoint>
     */
    private static function account(): array
    {
        return [
            new Endpoint('GET', '/account', [AccountController::class, 'show'], 'getAccount', 'account',
                summary: 'See the account and the token',
                about: 'Which account the token works in and what it may do. Every token may ask this, so it is a good first call.',
                scopes: [],
                answers: [200 => 'Account'],
            ),
        ];
    }

    /**
     * @return list<Endpoint>
     */
    private static function domains(): array
    {
        $domain = ['domain' => self::domainInPath()];
        $change = [200 => 'Change', 202 => 'Change'];
        $blocked = [ApiErrorCode::DomainNotActive, ApiErrorCode::DomainSuspended, ApiErrorCode::ChangePending];

        return [
            new Endpoint('GET', '/domains', [DomainController::class, 'index'], 'listDomains', 'domains',
                summary: 'List the domains',
                about: 'In alphabetical order. Without `status` you get every domain that is with us, or on its way to us, and none that has left.',
                scopes: [ApiScope::DomainsRead],
                answers: [200 => 'Domain[]'],
                query: [
                    'status' => Shape::oneOf('Only domains that stand like this.', DomainStatus::cases(), DomainStatus::Active),
                    'search' => Shape::text('Only names with this in them.', 'shop', 1, 100),
                    'expires_before' => Shape::text('Only domains that expire before this day.', '2027-03-01', format: 'date'),
                ] + self::paging(),
            ),
            new Endpoint('GET', '/domains/{domain}', [DomainController::class, 'show'], 'getDomain', 'domains',
                summary: 'See a domain',
                about: 'With what it costs to renew, and the changes that aren’t finished yet.',
                scopes: [ApiScope::DomainsRead],
                answers: [200 => 'DomainDetail'],
                path: $domain,
            ),
            new Endpoint('GET', '/domains/{domain}/changes', [DomainController::class, 'changes'], 'listChanges', 'domains',
                summary: 'List the changes to a domain',
                about: 'What was done to the domain at its registry, the latest first.',
                scopes: [ApiScope::DomainsRead],
                answers: [200 => 'Change[]'],
                path: $domain,
                query: self::paging(),
            ),
            new Endpoint('GET', '/domains/{domain}/changes/{change}', [DomainController::class, 'change'], 'getChange', 'domains',
                summary: 'See how a change is getting on',
                about: 'Ask every few seconds until `finished_at` is there. When the status is `by_hand` or `waiting_for_owners`, once an hour will do.',
                scopes: [ApiScope::DomainsRead, ApiScope::DomainsWrite],
                answers: [200 => 'Change'],
                path: $domain + ['change' => Shape::text('The `id` of the change.', '0199a7c4-3c4d-7e5f-8a9b-0c1d2e3f4a5b')],
            ),
            new Endpoint('PUT', '/domains/{domain}/nameservers', [DomainController::class, 'nameservers'], 'setNameservers', 'domains',
                summary: 'Change the nameservers',
                about: 'All of them at once: the ones you leave out are removed. The registry makes the change, usually within a minute.',
                scopes: [ApiScope::DomainsWrite],
                answers: $change,
                refuses: [...$blocked, ApiErrorCode::DnssecInUse],
                path: $domain,
                body: Shape::input([
                    'nameservers' => Shape::many('At least two, in the order you want them. An ending says how many it takes (`most_nameservers`).', Shape::input([
                        'host' => Shape::text('', 'ns1.example.net', 1, 255, '^\S+$'),
                        'addresses' => Shape::many('Its public IP addresses, which only a nameserver inside the domain itself has.', Shape::text('', '203.0.113.10', 1, 45, '^\S+$'), max: 4),
                    ], ['host']), 2, 13),
                ], ['nameservers']),
                sample: ['nameservers' => [['host' => 'ns1.example.net'], ['host' => 'ns2.example.net']]],
            ),
            new Endpoint('POST', '/domains/{domain}/ds-records', [DomainController::class, 'addDs'], 'addDsRecord', 'domains',
                summary: 'Add a DS record',
                about: 'For DNSSEC, when the domain’s DNS is hosted elsewhere. For a zone hosted here, switch DNSSEC on there instead.',
                scopes: [ApiScope::DomainsWrite],
                answers: $change,
                refuses: [...$blocked, ApiErrorCode::DnssecNotSupported, ApiErrorCode::DnssecManagedByZone, ApiErrorCode::TooManyDsRecords],
                path: $domain,
                body: Shape::input([
                    'key_tag' => Shape::whole('', 10768, 0, 65535),
                    'algorithm' => Shape::choice('', array_keys(AccountDomainController::DS_ALGORITHMS), 13),
                    'digest_type' => Shape::choice('', array_keys(AccountDomainController::DS_DIGESTS), 2),
                    'digest' => Shape::text('In hexadecimal: 64 characters for type 2, 96 for type 4.', '3f5b1c9e7a2d4086b1c3d5e7f90123456789abcdef0123456789abcdef012345', 64, 96, '^[0-9a-fA-F]+$'),
                ], ['key_tag', 'algorithm', 'digest_type', 'digest']),
                sample: ['key_tag' => 10768, 'algorithm' => 13, 'digest_type' => 2, 'digest' => '3f5b1c9e7a2d4086b1c3d5e7f90123456789abcdef0123456789abcdef012345'],
            ),
            new Endpoint('DELETE', '/domains/{domain}/ds-records/{record}', [DomainController::class, 'removeDs'], 'removeDsRecord', 'domains',
                summary: 'Remove a DS record',
                about: 'Do this before you change to nameservers that don’t sign the domain, and wait until it is done: otherwise the domain stops working for everybody who checks DNSSEC.',
                scopes: [ApiScope::DomainsWrite],
                answers: [202 => 'Change'],
                refuses: [...$blocked, ApiErrorCode::DnssecManagedByZone],
                path: $domain + ['record' => Shape::whole('The `id` of the DS record.', 88)],
            ),
            new Endpoint('PUT', '/domains/{domain}/lock', [DomainController::class, 'lock'], 'setLock', 'domains',
                summary: 'Lock or unlock transfers',
                about: 'A locked domain can’t be moved to another registrar. A .fi domain has no lock: locking it takes back its transfer key, and there is nothing to unlock.',
                scopes: [ApiScope::DomainsWrite],
                answers: $change,
                refuses: [...$blocked, ApiErrorCode::LockNotSupported, ApiErrorCode::AccountFrozen],
                path: $domain,
                body: Shape::input(['locked' => Shape::flag('', true)], ['locked']),
                sample: ['locked' => true],
            ),
            new Endpoint('PUT', '/domains/{domain}/auto-renew', [DomainController::class, 'autoRenew'], 'setAutoRenew', 'domains',
                summary: 'Switch automatic renewal on or off',
                about: 'When it is on, we renew the domain before it expires, from the account’s credit.',
                scopes: [ApiScope::DomainsWrite],
                answers: [200 => 'Change'],
                path: $domain,
                body: Shape::input(['auto_renew' => Shape::flag('', true)], ['auto_renew']),
                sample: ['auto_renew' => true],
            ),
            new Endpoint('PUT', '/domains/{domain}/privacy', [DomainController::class, 'privacy'], 'setPrivacy', 'domains',
                summary: 'Hide or show the holder in the public record',
                about: 'WHOIS privacy, for endings that have it (`holder_privacy`). What has once been public can’t be called back, so only an owner’s token can show the holder, and only with their agreement.',
                scopes: [ApiScope::DomainsWrite],
                answers: $change,
                refuses: [...$blocked, ApiErrorCode::PrivacyNotSupported, ApiErrorCode::HolderConsentRequired],
                path: $domain,
                body: Shape::input([
                    'hidden' => Shape::flag('', true),
                    'holder_agrees' => Shape::flag('The holder has said yes to being shown. Needed when `hidden` is false.', true),
                ], ['hidden']),
                sample: ['hidden' => true],
            ),
            new Endpoint('POST', '/domains/{domain}/transfer-key', [DomainController::class, 'askForTransferKey'], 'requestTransferKey', 'domains',
                summary: 'Ask for a transfer key',
                about: 'The registry makes the key (also called an auth code or EPP code) that moves the domain to another registrar. For .fi a new key replaces the one before. Read it once the change is done.',
                scopes: [ApiScope::TransferKey],
                answers: [202 => 'Change'],
                refuses: [...$blocked, ApiErrorCode::AccountFrozen],
                path: $domain,
            ),
            new Endpoint('GET', '/domains/{domain}/transfer-key', [DomainController::class, 'transferKey'], 'getTransferKey', 'domains',
                summary: 'Read the transfer key',
                about: 'Whoever has the key can take the domain away, so each time it is read the account’s owners get an email.',
                scopes: [ApiScope::TransferKey],
                answers: [200 => 'TransferKey'],
                refuses: [ApiErrorCode::RoleForbidden, ApiErrorCode::TransferKeyNotReady, ApiErrorCode::AccountFrozen, ApiErrorCode::DomainSuspended],
                path: $domain,
                budget: 'transfer_keys',
            ),
        ];
    }

    /**
     * @return list<Endpoint>
     */
    private static function contacts(): array
    {
        $contact = ['contact' => Shape::whole('The `id` of the contact.', 1204)];
        $address = [
            'phone' => Shape::text('With the country code.', '+442071234567', 1, 40),
            'address_line1' => Shape::text('', '1 Example Street', 1, 255),
            'address_line2' => Shape::orNull(Shape::text('', 'Floor 2', max: 255)),
            'postal_code' => Shape::text('', 'SW1A 1AA', 1, 20),
            'city' => Shape::text('', 'London', 1, 100),
            'state' => Shape::orNull(Shape::text('Where addresses have one.', 'London', max: 100)),
        ];

        return [
            new Endpoint('GET', '/contacts', [ContactController::class, 'index'], 'listContacts', 'contacts',
                summary: 'List the contacts',
                about: 'The people and organisations you can register domains to.',
                scopes: [ApiScope::DomainsRead],
                answers: [200 => 'Contact[]'],
                query: self::paging(),
            ),
            new Endpoint('GET', '/contacts/{contact}', [ContactController::class, 'show'], 'getContact', 'contacts',
                summary: 'See a contact',
                about: '',
                scopes: [ApiScope::DomainsRead],
                answers: [200 => 'Contact'],
                path: $contact,
            ),
            new Endpoint('POST', '/contacts', [ContactController::class, 'store'], 'createContact', 'contacts',
                summary: 'Add a contact',
                about: 'Name the endings you want it for in `endings`, and it is checked now against what their registries ask for, instead of when you order. A .fi domain wants a Finnish identity code of people in Finland, a date of birth of people elsewhere, and a business ID of organisations.',
                scopes: [ApiScope::DomainsWrite],
                answers: [201 => 'Contact'],
                body: Shape::input([
                    'type' => Shape::oneOf('', ContactType::cases(), ContactType::Organization),
                    'first_name' => Shape::text('For an organisation, whom to ask for.', 'Anna', 1, 100),
                    'last_name' => Shape::text('Needed for a person.', 'Example', max: 100),
                    'organization' => Shape::text('Needed for an organisation.', 'Example Ltd', max: 255),
                    'registration_number' => Shape::text('The organisation’s business ID.', '1234567-1', max: 100),
                    'email' => Shape::text('', 'anna@example.com', 1, 255),
                    ...$address,
                    'country_code' => Shape::text('Two letters.', 'GB', 2, 2, '^[A-Za-z]{2}$'),
                    'fi_identity' => Shape::text('For .fi: the identity code of a person in Finland. It is kept encrypted, sent to the registry and never shown.', '131052-308T', max: 20),
                    'fi_birth_date' => Shape::text('For .fi: the date of birth of a person elsewhere.', '1990-05-17', format: 'date'),
                    'fi_holder_type' => Shape::choice('For .fi: what kind of organisation it is. 1 company, 2 association, 3 institution, 4 political party, 5 municipality, 6 government, 7 public community.', [1, 2, 3, 4, 5, 6, 7]),
                    'endings' => Shape::many('The endings it is meant for.', Shape::text('', 'fi', 1, 63), max: 20, unique: true),
                ], ['type', 'first_name', 'email', 'phone', 'address_line1', 'postal_code', 'city', 'country_code']),
                sample: [
                    'type' => 'organization', 'first_name' => 'Anna', 'last_name' => 'Example', 'organization' => 'Example Ltd', 'email' => 'anna@example.com', 'phone' => '+442071234567',
                    'address_line1' => '1 Example Street', 'postal_code' => 'SW1A 1AA', 'city' => 'London', 'country_code' => 'GB', 'endings' => ['com'],
                ],
            ),
            new Endpoint('PATCH', '/contacts/{contact}', [ContactController::class, 'update'], 'updateContact', 'contacts',
                summary: 'Correct a contact’s address or phone',
                about: 'Only what you send changes, and it goes to the registries of all the contact’s domains. Needs an owner’s token. For another name, email address or country write to us; for another person or organisation add a contact, and change the domain’s holder in the client area.',
                scopes: [ApiScope::DomainsWrite],
                answers: [200 => 'Contact'],
                refuses: [ApiErrorCode::DomainSuspended],
                path: $contact,
                body: Shape::input($address),
                sample: ['address_line1' => '2 Example Street', 'postal_code' => 'SW1A 2AA'],
            ),
        ];
    }

    /**
     * @return list<Endpoint>
     */
    private static function orders(): array
    {
        $most = config()->integer('northname.api.domains_per_order');
        $cannotOrder = [ApiErrorCode::AgreementsRequired, ApiErrorCode::PriceChanged, ApiErrorCode::InsufficientCredit, ApiErrorCode::PromoCodeNotValid];
        $accept = Shape::many('The keys of what you accept. `/agreements` has them, with where to read them. Accepting `start_now` asks us to begin at once and gives up the right of withdrawal once it is done.', Shape::text('', 'our_terms', 1, 60), 1, 20, true);
        $total = Shape::whole('What you expect to pay, with what the promo codes take off. If it costs something else now, nothing is ordered.', 1199, 0);
        $promos = Shape::many('Promo codes, if you have any. If one of them can’t be used for the order, nothing is ordered.', Shape::text('', 'SPRING', 1, 40), 1, PromoCodes::MOST, true);
        $holder = [
            'contact_id' => Shape::whole('Who will hold the domains.', 1204, 1),
            'hide_holder' => Shape::flag('Whether the public record is to hide the holder, where the ending allows it. If you leave it out, a person is hidden and an organisation isn’t.', true),
            'holder_agrees' => Shape::flag('A person has said yes to being shown. Needed when `hide_holder` is false for one.', true),
        ];

        return [
            new Endpoint('GET', '/availability', [CatalogueController::class, 'availability'], 'checkAvailability', 'orders',
                summary: 'Check whether names are free',
                about: 'Some registries answer one name a second. Names that have no answer yet are `checking`: ask for those again.',
                scopes: [ApiScope::DomainsRead, ApiScope::OrdersWrite],
                answers: [200 => 'Availability[]'],
                query: ['domains' => Shape::text('Names with their endings, separated by commas, '.config()->integer('northname.storefront.search_page_size').' at most.', 'example.com,example.net', 1, 3000)],
                needs: ['domains'],
                budget: 'availability',
            ),
            new Endpoint('GET', '/endings', [CatalogueController::class, 'endings'], 'listEndings', 'orders',
                summary: 'List the endings and their prices',
                about: 'In alphabetical order.',
                scopes: [ApiScope::DomainsRead, ApiScope::OrdersWrite],
                answers: [200 => 'Ending[]'],
                query: self::paging(),
            ),
            new Endpoint('GET', '/endings/{ending}', [CatalogueController::class, 'ending'], 'getEnding', 'orders',
                summary: 'See an ending and its prices',
                about: '',
                scopes: [ApiScope::DomainsRead, ApiScope::OrdersWrite],
                answers: [200 => 'Ending'],
                path: ['ending' => Shape::text('Without the dot.', 'com')],
            ),
            new Endpoint('GET', '/agreements', [CatalogueController::class, 'agreements'], 'listAgreements', 'orders',
                summary: 'See what an order has to accept',
                about: 'Read them before you accept them. The keys stay the same when a text changes; `version` tells.',
                scopes: [ApiScope::DomainsRead, ApiScope::OrdersWrite],
                answers: [200 => 'Agreement[]'],
                query: ['endings' => Shape::text('For new domains and transfers: the endings, separated by commas. Leave it out for renewals.', 'com,fi', 1, 1000)],
            ),
            new Endpoint('GET', '/orders', [OrderController::class, 'index'], 'listOrders', 'orders',
                summary: 'List the orders',
                about: 'All of the account’s, however they were placed, the latest first.',
                scopes: [ApiScope::OrdersWrite, ApiScope::BillingRead],
                answers: [200 => 'Order[]'],
                query: ['status' => Shape::oneOf('Only orders that stand like this.', OrderStatus::cases(), OrderStatus::Completed)] + self::paging(),
            ),
            new Endpoint('GET', '/orders/{order}', [OrderController::class, 'show'], 'getOrder', 'orders',
                summary: 'See how an order is getting on',
                about: 'Or let a webhook tell you.',
                scopes: [ApiScope::OrdersWrite, ApiScope::BillingRead],
                answers: [200 => 'Order'],
                path: ['order' => Shape::text('The `id` of the order.', '0199a7c4-1b20-7a55-8d3e-4f0a6c1b2d3e')],
            ),
            new Endpoint('POST', '/orders/register', [OrderController::class, 'register'], 'registerDomains', 'orders',
                summary: 'Register domains',
                about: 'Paid from the account’s credit at once. The registries are asked again whether each name is free, so this can take up to a minute; then the domains are registered one by one, and the order says how far it is. If one of them can’t be ordered, nothing is.',
                scopes: [ApiScope::OrdersWrite],
                answers: [201 => 'Order'],
                refuses: [...$cannotOrder, ApiErrorCode::OrdersClosed, ApiErrorCode::NotForSale, ApiErrorCode::DomainNotAvailable, ApiErrorCode::DomainAlreadyHere, ApiErrorCode::HolderIncomplete, ApiErrorCode::HolderConsentRequired, ApiErrorCode::RegistryUnavailable],
                body: Shape::input([
                    'domains' => Shape::many('', Shape::input([
                        'name' => Shape::text('', 'example.com', 1, 255),
                        'years' => Shape::whole('1 if you leave it out.', 1, 1, 10),
                    ], ['name']), 1, $most),
                    ...$holder,
                    'promo_codes' => $promos,
                    'accept' => $accept,
                    'total_cents' => $total,
                ], ['domains', 'contact_id', 'accept', 'total_cents']),
                buys: true,
                budget: 'orders',
                sample: [
                    'domains' => [['name' => 'example.com', 'years' => 1]], 'contact_id' => 1204,
                    'accept' => ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], 'total_cents' => 1199,
                ],
            ),
            new Endpoint('POST', '/orders/renew', [OrderController::class, 'renew'], 'renewDomains', 'orders',
                summary: 'Renew domains',
                about: 'Paid from the account’s credit at once. `/domains/{domain}` says what each costs. If one of them can’t be renewed, nothing is.',
                scopes: [ApiScope::OrdersWrite],
                answers: [201 => 'Order'],
                refuses: [...$cannotOrder, ApiErrorCode::NotRenewable, ApiErrorCode::ChangePending],
                body: Shape::input([
                    'domains' => Shape::many('Names of domains in the account.', Shape::text('', 'example.com', 1, 255), 1, $most, true),
                    'years' => Shape::whole('For how many years, each of them. 1 if you leave it out.', 1, 1, 10),
                    'promo_codes' => $promos,
                    'accept' => $accept,
                    'total_cents' => $total,
                ], ['domains', 'accept', 'total_cents']),
                buys: true,
                budget: 'orders',
                sample: ['domains' => ['example.com'], 'years' => 1, 'accept' => ['our_terms', 'start_now'], 'total_cents' => 1399],
            ),
            new Endpoint('POST', '/orders/transfer', [OrderController::class, 'transfer'], 'transferDomains', 'orders',
                summary: 'Move domains here from another registrar',
                about: 'Unlock them there and get a transfer key for each. Some registries take no money for a transfer and add no year; then the total is 0. A transfer can take five days, until the other registrar lets go.',
                scopes: [ApiScope::OrdersWrite],
                answers: [201 => 'Order'],
                refuses: [...$cannotOrder, ApiErrorCode::OrdersClosed, ApiErrorCode::NotForSale, ApiErrorCode::DomainAlreadyHere, ApiErrorCode::DomainNotRegistered, ApiErrorCode::HolderIncomplete, ApiErrorCode::HolderConsentRequired],
                body: Shape::input([
                    'domains' => Shape::many('', Shape::input([
                        'name' => Shape::text('', 'example.com', 1, 255),
                        'transfer_key' => Shape::text('From the registrar it is with now.', 'q8-EXAMPLE-4711', 1, 200, '^\S+$'),
                    ], ['name', 'transfer_key']), 1, $most),
                    ...$holder,
                    'promo_codes' => $promos,
                    'accept' => $accept,
                    'total_cents' => $total,
                ], ['domains', 'contact_id', 'accept', 'total_cents']),
                buys: true,
                budget: 'orders',
                sample: [
                    'domains' => [['name' => 'example.com', 'transfer_key' => 'q8-EXAMPLE-4711']], 'contact_id' => 1204,
                    'accept' => ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], 'total_cents' => 1199,
                ],
            ),
        ];
    }

    /**
     * @return list<Endpoint>
     */
    private static function dns(): array
    {
        $zone = ['domain' => self::domainInPath()];
        $record = $zone + ['record' => Shape::whole('The `id` of the record.', 5521)];
        $blocked = [ApiErrorCode::DomainNotActive, ApiErrorCode::ZoneBeingDeleted];
        $fields = [
            'name' => Shape::text('Within the domain, such as `www`; `@` is the domain itself.', 'www', 1, 253),
            'type' => Shape::oneOf('', DnsRecordType::cases()),
            'value' => Shape::text('As you would type it into a form: `203.0.113.10`, `10 mail.example.com`, `v=spf1 -all`. Host names in full.', '203.0.113.10', 1, 5000),
            'ttl' => Shape::choice('In seconds. Records of one name and type share it.', RecordInput::ttls(), config()->integer('northname.dns.default_ttl')),
        ];

        return [
            new Endpoint('GET', '/zones', [ZoneController::class, 'index'], 'listZones', 'dns',
                summary: 'List the DNS zones',
                about: 'Those hosted on our nameservers.',
                scopes: [ApiScope::DnsRead],
                answers: [200 => 'Zone[]'],
                query: self::paging(),
            ),
            new Endpoint('POST', '/zones', [ZoneController::class, 'store'], 'createZone', 'dns',
                summary: 'Host a domain’s DNS here',
                about: 'Makes the zone, with records that say the domain has no email yet. Nothing changes for the domain until its nameservers are ours: add its records first, then set the nameservers. If the zone is there already, you get it as it is.',
                scopes: [ApiScope::DnsWrite],
                answers: [200 => 'Zone', 201 => 'Zone'],
                refuses: $blocked,
                body: Shape::input(['domain' => Shape::text('A domain in the account.', 'example.com', 1, 255)], ['domain']),
                sample: ['domain' => 'example.com'],
            ),
            new Endpoint('GET', '/zones/{domain}', [ZoneController::class, 'show'], 'getZone', 'dns',
                summary: 'See a zone',
                about: '',
                scopes: [ApiScope::DnsRead],
                answers: [200 => 'Zone'],
                path: $zone,
            ),
            new Endpoint('DELETE', '/zones/{domain}', [ZoneController::class, 'destroy'], 'deleteZone', 'dns',
                summary: 'Stop hosting a domain’s DNS here',
                about: 'With all its records. Only once the domain has other nameservers and DNSSEC is off.',
                scopes: [ApiScope::DnsWrite],
                answers: [202 => 'Zone'],
                refuses: [ApiErrorCode::ZoneInUse],
                path: $zone,
            ),
            new Endpoint('PUT', '/zones/{domain}/dnssec', [ZoneController::class, 'dnssec'], 'setDnssec', 'dns',
                summary: 'Switch DNSSEC on or off',
                about: 'On: the zone is signed first, and its DS record goes to the registry once our nameservers serve the key, within an hour or two. Off: the DS record goes first, and the zone stays signed for two days, so that nobody is caught out.',
                scopes: [ApiScope::DnsWrite],
                answers: [200 => 'Zone', 202 => 'Zone'],
                refuses: [...$blocked, ApiErrorCode::DnssecNotSupported, ApiErrorCode::ChangePending, ApiErrorCode::Refused],
                path: $zone,
                body: Shape::input(['on' => Shape::flag('', true)], ['on']),
                sample: ['on' => true],
            ),
            new Endpoint('GET', '/zones/{domain}/records', [RecordController::class, 'index'], 'listRecords', 'dns',
                summary: 'List a zone’s records',
                about: 'The NS records of our own nameservers aren’t among them: we publish those by ourselves.',
                scopes: [ApiScope::DnsRead],
                answers: [200 => 'Record[]'],
                path: $zone,
                query: [
                    'type' => Shape::oneOf('Only this type.', DnsRecordType::cases()),
                    'name' => Shape::text('Only this name, such as `www` or `@`.', 'www', 1, 253),
                ] + self::paging(),
            ),
            new Endpoint('POST', '/zones/{domain}/records', [RecordController::class, 'store'], 'createRecord', 'dns',
                summary: 'Add a record',
                about: 'The nameservers have it within a minute or two.',
                scopes: [ApiScope::DnsWrite],
                answers: [201 => 'Record'],
                refuses: [...$blocked, ApiErrorCode::RecordConflict, ApiErrorCode::TooManyRecords],
                path: $zone,
                body: Shape::input($fields, ['name', 'type', 'value']),
                sample: ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.10', 'ttl' => 3600],
            ),
            new Endpoint('GET', '/zones/{domain}/records/{record}', [RecordController::class, 'show'], 'getRecord', 'dns',
                summary: 'See a record',
                about: '',
                scopes: [ApiScope::DnsRead],
                answers: [200 => 'Record'],
                path: $record,
            ),
            new Endpoint('PUT', '/zones/{domain}/records/{record}', [RecordController::class, 'update'], 'updateRecord', 'dns',
                summary: 'Change a record',
                about: 'Send the whole record as it should be.',
                scopes: [ApiScope::DnsWrite],
                answers: [200 => 'Record'],
                refuses: [...$blocked, ApiErrorCode::RecordConflict],
                path: $record,
                body: Shape::input($fields, ['name', 'type', 'value', 'ttl']),
                sample: ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.11', 'ttl' => 3600],
            ),
            new Endpoint('DELETE', '/zones/{domain}/records/{record}', [RecordController::class, 'destroy'], 'deleteRecord', 'dns',
                summary: 'Remove a record',
                about: 'Answers with the record as it was.',
                scopes: [ApiScope::DnsWrite],
                answers: [200 => 'Record'],
                refuses: $blocked,
                path: $record,
            ),
            new Endpoint('GET', '/dns-templates', [ZoneController::class, 'templates'], 'listTemplates', 'dns',
                summary: 'List the DNS templates',
                about: 'The records that common services need: email, websites, verification.',
                scopes: [ApiScope::DnsRead],
                answers: [200 => 'Template[]'],
            ),
            new Endpoint('GET', '/dns-templates/{template}', [ZoneController::class, 'template'], 'getTemplate', 'dns',
                summary: 'See a DNS template',
                about: '',
                scopes: [ApiScope::DnsRead],
                answers: [200 => 'Template'],
                path: ['template' => Shape::text('The `id` of the template.', 'google-workspace')],
            ),
            new Endpoint('POST', '/zones/{domain}/templates/{template}', [ZoneController::class, 'applyTemplate'], 'applyTemplate', 'dns',
                summary: 'Set up a service with a template',
                about: 'Adds the records the service needs, and removes those that would be in their way. With `preview` nothing changes, and you see what would. It is one change in the zone’s history, and can be undone there.',
                scopes: [ApiScope::DnsWrite],
                answers: [200 => 'TemplateResult'],
                refuses: [...$blocked, ApiErrorCode::NothingToChange, ApiErrorCode::ZoneChanged, ApiErrorCode::RecordConflict, ApiErrorCode::TooManyRecords],
                path: $zone + ['template' => Shape::text('The `id` of the template.', 'google-workspace')],
                body: Shape::input([
                    'values' => ['type' => 'object', 'description' => 'What the template wants from you, by the names of its `variables`.', 'additionalProperties' => ['type' => 'string', 'maxLength' => 5000]],
                    'host' => Shape::text('The name below the domain it goes on, such as `www`. Leave it out for the domain itself.', 'www', max: 253),
                    'preview' => Shape::flag('Only show what would change.', false),
                    'fingerprint' => Shape::text('From the preview: applies the template only if it would still do exactly that.', '9f2c0c5d', max: 64),
                ]),
                sample: ['values' => ['verification' => 'abc123'], 'preview' => true],
            ),
            new Endpoint('GET', '/zones/{domain}/history', [ZoneController::class, 'history'], 'listZoneChanges', 'dns',
                summary: 'See a zone’s history',
                about: 'Every change of the last '.config()->integer('northname.dns.history_months').' months, the latest first: who made it, and what it removed and added.',
                scopes: [ApiScope::DnsRead],
                answers: [200 => 'ZoneChange[]'],
                path: $zone,
                query: self::paging(),
            ),
            new Endpoint('POST', '/zones/{domain}/history/{change}/undo', [ZoneController::class, 'undo'], 'undoZoneChange', 'dns',
                summary: 'Undo a change to a zone',
                about: 'Takes out what the change added and puts back what it removed. Undoing is a change too, which is what you get, and it can be undone as well.',
                scopes: [ApiScope::DnsWrite],
                answers: [200 => 'ZoneChange'],
                refuses: [...$blocked, ApiErrorCode::CannotUndo],
                path: $zone + ['change' => Shape::text('The `id` of the change.', '0199a7c4-4d5e-7f60-9a0b-1c2d3e4f5a6b')],
            ),
        ];
    }

    /**
     * @return list<Endpoint>
     */
    private static function billing(): array
    {
        $invoice = ['invoice' => Shape::text('The number of the invoice.', 'NN-2026-000123')];

        return [
            new Endpoint('GET', '/credit', [BillingController::class, 'credit'], 'getCredit', 'billing',
                summary: 'See the account’s credit',
                about: 'Orders placed here and automatic renewals are paid from it. Add credit in the client area.',
                scopes: [ApiScope::BillingRead, ApiScope::OrdersWrite],
                answers: [200 => 'Credit'],
            ),
            new Endpoint('GET', '/credit/entries', [BillingController::class, 'entries'], 'listCreditEntries', 'billing',
                summary: 'See what changed the credit',
                about: 'The latest first.',
                scopes: [ApiScope::BillingRead],
                answers: [200 => 'LedgerEntry[]'],
                query: self::paging(),
            ),
            new Endpoint('GET', '/invoices', [BillingController::class, 'invoices'], 'listInvoices', 'billing',
                summary: 'List the invoices',
                about: 'The latest first.',
                scopes: [ApiScope::BillingRead],
                answers: [200 => 'Invoice[]'],
                query: self::paging(),
            ),
            new Endpoint('GET', '/invoices/{invoice}', [BillingController::class, 'invoice'], 'getInvoice', 'billing',
                summary: 'See an invoice',
                about: '',
                scopes: [ApiScope::BillingRead],
                answers: [200 => 'Invoice'],
                path: $invoice,
            ),
            new Endpoint('GET', '/invoices/{invoice}/pdf', [BillingController::class, 'pdf'], 'downloadInvoice', 'billing',
                summary: 'Download an invoice as a PDF',
                about: '',
                scopes: [ApiScope::BillingRead],
                answers: [200 => null],
                path: $invoice,
                pdf: true,
            ),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function paging(): array
    {
        return [
            'limit' => Shape::whole('How many at most; '.config()->integer('northname.api.page_size').' if you leave it out.', 50, 1, config()->integer('northname.api.max_page_size')),
            'cursor' => Shape::text('`next_cursor` of the page before.', max: 1000),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function domainInPath(): array
    {
        return Shape::text('The name of a domain in the account, in ASCII or as people write it.', 'example.com');
    }
}
