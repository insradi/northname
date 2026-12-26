<?php

namespace App\Api\Spec;

use App\Api\Resources\ChangeResource;
use App\Enums\AccountRole;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Enums\ContactType;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Enums\DnssecState;
use App\Enums\DnsTemplateCategory;
use App\Enums\DomainStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\RefundMethod;
use App\Enums\WebhookEventType;
use App\Renewals\NoticeKind;

/**
 * What the API's answers look like (P74), by name. App\Api\Resources makes them; the tests hold every answer to these, and
 * the webhooks send the same things.
 */
final class Shapes
{
    private const MONEY = 'In cents.';

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            'Error' => self::error(),
            'Account' => self::account(),
            'Domain' => self::domain(),
            'DomainDetail' => self::domainDetail(),
            'Nameserver' => self::nameserver(),
            'DsRecord' => self::dsRecord(),
            'Change' => self::change(),
            'TransferKey' => Shape::thing('What moves a domain to another registrar. Keep it like a password.', [
                'domain' => self::domainName(),
                'transfer_key' => Shape::text('The key.', 'q8-EXAMPLE-4711'),
            ]),
            'Contact' => self::contact(),
            'Ending' => self::ending(),
            'Price' => Shape::thing('What something costs for a number of years, all of them together.', [
                'years' => Shape::whole('For how many years.', 1),
                'price_cents' => Shape::whole(self::MONEY, 1199),
            ]),
            'Availability' => self::availability(),
            'Agreement' => self::agreement(),
            'Order' => self::order(),
            'OrderItem' => self::orderItem(),
            'Zone' => self::zone(),
            'Record' => self::record(),
            'RecordData' => self::recordData(),
            'ZoneChange' => self::zoneChange(),
            'Template' => self::template(),
            'TemplateResult' => self::templateResult(),
            'Credit' => Shape::thing('The account’s credit.', [
                'balance_cents' => Shape::whole(self::MONEY, 5000),
                'currency' => self::currency(),
            ]),
            'LedgerEntry' => self::ledgerEntry(),
            'Invoice' => self::invoice(),
            'InvoiceLine' => self::invoiceLine(),
            'Payment' => self::payment(),
            'Refund' => self::refund(),
        ];
    }

    /**
     * The data of each webhook event, by its type.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function events(): array
    {
        $domain = ['domain' => Shape::named('Domain')];
        $order = ['order_id' => Shape::orNull(Shape::text('The order it belongs to.', self::ORDER_ID))];

        return [
            WebhookEventType::OrderPaid->value => Shape::thing('', ['order' => Shape::named('Order')]),
            WebhookEventType::DomainRegistered->value => Shape::thing('', $domain + $order),
            WebhookEventType::DomainRenewed->value => Shape::thing('', $domain + $order),
            WebhookEventType::DomainTransferred->value => Shape::thing('', $domain + $order),
            WebhookEventType::RegistrationFailed->value => Shape::thing('', ['name' => self::domainName()] + $order),
            WebhookEventType::RenewalFailed->value => Shape::thing('', ['name' => self::domainName()] + $order),
            WebhookEventType::TransferFailed->value => Shape::thing('', ['name' => self::domainName()] + $order),
            WebhookEventType::DomainExpiring->value => Shape::thing('', $domain + [
                'notice' => Shape::choice('Which reminder it is.', self::notices(), 'before_30'),
                'days_left' => Shape::whole('Days until it expires; negative once it has.', 30),
            ]),
            WebhookEventType::DnsChanged->value => Shape::thing('', ['name' => self::domainName(), 'change' => Shape::named('ZoneChange')]),
            WebhookEventType::PaymentReceived->value => Shape::thing('', ['payment' => Shape::named('Payment')]),
            WebhookEventType::RefundCompleted->value => Shape::thing('', ['refund' => Shape::named('Refund')]),
            WebhookEventType::Test->value => Shape::thing('', ['message' => Shape::text('A greeting.', 'Your webhook works.')]),
        ];
    }

    /**
     * The body of a delivery.
     *
     * @return array<string, mixed>
     */
    public static function delivery(WebhookEventType $type): array
    {
        return Shape::thing($type->about(), [
            'id' => Shape::text('The event, the same at every try. Remember the ones you have handled.', '0199a7c4-2f5e-7c31-9b1d-5d1f6d2c8a10'),
            'type' => Shape::choice('What happened.', [$type->value]),
            'timestamp' => Shape::moment('When it happened.'),
            'data' => self::events()[$type->value],
        ]);
    }

    /**
     * A shape with every named one in it written out.
     *
     * @param  array<array-key, mixed>  $shape
     * @return array<array-key, mixed>
     */
    public static function writtenOut(array $shape): array
    {
        if (is_string($shape['$ref'] ?? null)) {
            $name = substr($shape['$ref'], strlen('#/components/schemas/'));

            return self::writtenOut(self::all()[$name]);
        }

        return array_map(fn (mixed $part): mixed => is_array($part) ? self::writtenOut($part) : $part, $shape);
    }

    private const ORDER_ID = '0199a7c4-1b20-7a55-8d3e-4f0a6c1b2d3e';

    /**
     * @return array<string, mixed>
     */
    private static function error(): array
    {
        return Shape::thing('Every refusal looks like this.', [
            'error' => Shape::thing('', [
                'code' => Shape::oneOf('What went wrong. This is what your program should look at; codes never change their meaning.', ApiErrorCode::cases(), ApiErrorCode::ValidationFailed),
                'message' => Shape::text('The same in English, for a person. It may be worded differently tomorrow.', 'nameservers: It has to have at least 2 of them.'),
                'fields' => ['type' => ['object', 'null'], 'description' => 'What is wrong with each field, when the code is `validation_failed`. `domains.0.name` is the name of the first domain.', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                'details' => ['type' => ['object', 'null'], 'description' => 'More about it, where a code says so.', 'additionalProperties' => true],
                'request_id' => Shape::text('The call, also in the `X-Request-Id` header. Give it to us when you ask about it.', '0199a7c4-0000-7000-8000-000000000000'),
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function account(): array
    {
        return Shape::thing('The account a token works in, and the token itself.', [
            'name' => Shape::text('', 'Example Ltd'),
            'frozen' => Shape::flag('Frozen after a payment was reversed: nothing can be unlocked or moved away.', false),
            'change_delay' => Shape::flag('Sensitive changes wait for the owners (`waiting_for_owners`).', false),
            'role' => Shape::oneOf('What the token’s owner is in the account.', AccountRole::cases()),
            'token' => Shape::thing('', [
                'name' => Shape::text('', 'Deployment'),
                'scopes' => Shape::many('', Shape::oneOf('', ApiScope::cases())),
                'expires_at' => Shape::orNull(Shape::moment('Null: it doesn’t expire.')),
                'allowed_addresses' => Shape::orNull(Shape::many('Where it works from. Null: anywhere.', Shape::text('', '203.0.113.0/24'))),
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function domain(): array
    {
        return Shape::thing('A domain in the account.', self::domainProperties());
    }

    /**
     * @return array<string, mixed>
     */
    private static function domainDetail(): array
    {
        return Shape::thing('A domain in the account, with what it costs to renew and what is happening to it.', self::domainProperties() + [
            'renewal_prices' => Shape::many('What it can be renewed for now. Empty when it can’t be.', Shape::named('Price')),
            'currency' => self::currency(),
            'changes_under_way' => Shape::many('Changes that aren’t finished yet.', Shape::named('Change')),
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function domainProperties(): array
    {
        return [
            'name' => self::domainName(),
            'unicode_name' => Shape::text('The name as people read it.', 'example.com'),
            'status' => Shape::oneOf('Where it stands.', DomainStatus::cases(), DomainStatus::Active),
            'suspended' => Shape::flag('On hold because of a report of abuse, so nothing can be changed.', false),
            'registered_at' => Shape::orNull(Shape::moment('', '2026-01-31T09:30:00Z')),
            'expires_at' => Shape::orNull(Shape::moment('')),
            'auto_renew' => Shape::flag('We renew it before it expires, from the account’s credit.', true),
            'locked' => Shape::orNull(Shape::flag('Locked against moving to another registrar. Null for endings that have no lock, such as .fi.', true)),
            'holder_hidden' => Shape::orNull(Shape::flag('Whether the public record (WHOIS) hides the holder. Null where there is nothing to switch, or it isn’t known.', true)),
            'holder' => Shape::orNull(Shape::thing('Who holds it.', [
                'contact_id' => Shape::whole('', 1204),
                'name' => Shape::text('', 'Example Ltd'),
            ])),
            'nameservers' => Shape::many('', Shape::named('Nameserver')),
            'ds_records' => Shape::many('What the registry publishes for DNSSEC.', Shape::named('DsRecord')),
            'dns_zone' => Shape::flag('Its DNS zone is hosted here: see `/zones/{domain}`.', true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function nameserver(): array
    {
        return Shape::thing('', [
            'host' => Shape::text('', 'ns1.example.net'),
            'addresses' => Shape::many('Only for a nameserver inside the domain itself.', Shape::text('', '203.0.113.10')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function dsRecord(): array
    {
        return Shape::thing('', [
            'id' => Shape::whole('', 88),
            'key_tag' => Shape::whole('', 10768),
            'algorithm' => Shape::whole('', 13),
            'digest_type' => Shape::whole('', 2),
            'digest' => Shape::text('Hexadecimal.', '3f5b1c9e7a2d4086b1c3d5e7f90123456789abcdef0123456789abcdef012345'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function change(): array
    {
        return Shape::thing('Something that is done, or being done, to a domain at its registry. Most are over within a minute; look at it again until it is.', [
            'id' => Shape::orNull(Shape::text('Null when there was nothing to wait for.', '0199a7c4-3c4d-7e5f-8a9b-0c1d2e3f4a5b')),
            'domain' => self::domainName(),
            'kind' => Shape::choice('', ChangeResource::KINDS, 'nameservers'),
            'status' => Shape::choice('`in_progress`: on its way to the registry. `by_hand`: a person at our end is doing it, which can take a day. `waiting_for_owners`: the account delays such changes, and its owners have been emailed; `goes_ahead_at` says until when. `released`: the owners let it through, and it went on as a change of its own. `unchanged`: it was like that already.', ChangeResource::STATUSES, 'in_progress'),
            'requested_at' => Shape::moment(''),
            'finished_at' => Shape::orNull(Shape::moment('')),
            'goes_ahead_at' => Shape::orNull(Shape::moment('Only while it waits for the owners.')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function contact(): array
    {
        return Shape::thing('A person or an organisation that holds domains.', [
            'id' => Shape::whole('', 1204),
            'type' => Shape::oneOf('', ContactType::cases(), ContactType::Organization),
            'first_name' => Shape::text('For an organisation, whom to ask for.', 'Anna'),
            'last_name' => Shape::orNull(Shape::text('', 'Example')),
            'organization' => Shape::orNull(Shape::text('', 'Example Ltd')),
            'registration_number' => Shape::orNull(Shape::text('The organisation’s business ID.', '1234567-1')),
            'email' => Shape::text('', 'anna@example.com'),
            'phone' => Shape::text('', '+442071234567'),
            'address_line1' => Shape::text('', '1 Example Street'),
            'address_line2' => Shape::orNull(Shape::text('', 'Floor 2')),
            'postal_code' => Shape::text('', 'SW1A 1AA'),
            'city' => Shape::text('', 'London'),
            'state' => Shape::orNull(Shape::text('', 'London')),
            'country_code' => Shape::text('Two letters.', 'GB'),
            'identity_on_file' => Shape::flag('We have the identity code or date of birth that .fi asks of people. It is never shown.', false),
            'default' => Shape::flag('The holder that is offered first.', true),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function ending(): array
    {
        $prices = Shape::many('For each number of years that can be ordered.', Shape::named('Price'));

        return Shape::thing('An ending we sell, with today’s prices.', [
            'name' => Shape::text('Without the dot, in ASCII.', 'com'),
            'register' => Shape::many('For each number of years that can be ordered. Empty where no new names are given out any more.', Shape::named('Price')),
            'renew' => $prices,
            'transfer_cents' => Shape::orNull(Shape::whole('Moving a domain to us. '.self::MONEY, 1199)),
            'transfer_years' => Shape::orNull(Shape::whole('Years a transfer adds. Null where it adds none.', 1)),
            'restore_cents' => Shape::orNull(Shape::whole('Bringing a domain back from redemption, with a year’s renewal, which is done in the client area. '.self::MONEY, 9900)),
            'currency' => self::currency(),
            'dnssec' => Shape::flag('', true),
            'holder_privacy' => Shape::orNull(Shape::flag('Whether the public record can hide the holder. Null where the registry has rules of its own.', true)),
            'most_nameservers' => Shape::whole('', 13),
            'other_characters' => Shape::orNull(Shape::text('Letters besides a to z that a name may have.', 'åäö')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function availability(): array
    {
        return Shape::thing('Whether a name can be registered.', [
            'domain' => Shape::text('As you asked for it, in ASCII when it is a name we can look for.', 'example.com'),
            'status' => Shape::choice('`checking`: the registry hasn’t answered yet, so ask again in a second or two. `unknown`: it won’t say now; try later. `premium`: free, but sold at a price of its own, and not here. `not_sold`: an ending we don’t have, or a name it doesn’t allow.', ['available', 'taken', 'premium', 'checking', 'unknown', 'not_sold'], 'available'),
            'register_cents' => Shape::orNull(Shape::whole('The first year, when it is available. '.self::MONEY, 1199)),
            'renew_cents' => Shape::orNull(Shape::whole('Each year after that. '.self::MONEY, 1399)),
            'currency' => self::currency(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function agreement(): array
    {
        return Shape::thing('Something an order has to accept.', [
            'key' => Shape::text('What to put in `accept`.', 'our_terms'),
            'title' => Shape::text('', 'our terms of service'),
            'url' => Shape::text('Where to read it.', 'https://example.com/en/terms'),
            'version' => Shape::text('', '2026-12-22'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function order(): array
    {
        return Shape::thing('An order and how far it is.', [
            'id' => Shape::text('', self::ORDER_ID),
            'number' => Shape::text('What people call it.', '6C1B2D3E'),
            'status' => Shape::oneOf('`provisioning`: paid, and on its way at the registries.', OrderStatus::cases(), OrderStatus::Provisioning),
            'being_checked' => Shape::flag('Paid, but a person looks at it before anything is registered.', false),
            'total_cents' => Shape::whole(self::MONEY, 1199),
            'discount_cents' => Shape::whole('What promo codes have taken off the total already. '.self::MONEY, 0),
            'currency' => self::currency(),
            'contact_id' => Shape::orNull(Shape::whole('Who holds the new domains.', 1204)),
            'placed_at' => Shape::orNull(Shape::moment('')),
            'paid_at' => Shape::orNull(Shape::moment('')),
            'items' => Shape::many('', Shape::named('OrderItem')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function orderItem(): array
    {
        return Shape::thing('', [
            'type' => Shape::oneOf('', OrderItemType::cases()),
            'domain' => Shape::orNull(self::domainName()),
            'years' => Shape::orNull(Shape::whole('Null for a transfer that adds none, and for added credit.', 1)),
            'price_cents' => Shape::whole(self::MONEY, 1199),
            'discount_cents' => Shape::whole('What promo codes have taken off the price already. '.self::MONEY, 0),
            'promo_codes' => Shape::many('Those codes.', Shape::text('', 'SPRING')),
            'status' => Shape::oneOf('`failed`: it came to nothing, and what you paid for it is back in your account credit.', OrderItemStatus::cases(), OrderItemStatus::Provisioning),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function zone(): array
    {
        return Shape::thing('A domain’s DNS zone on our nameservers.', [
            'domain' => self::domainName(),
            'status' => Shape::choice('`publishing`: the nameservers get the latest changes within a minute or two.', ['published', 'publishing', 'deleting']),
            'in_use' => Shape::flag('The domain’s nameservers are ours, so this is what the world sees.', true),
            'nameservers' => Shape::many('What the domain’s nameservers must be for that.', Shape::text('', 'ns1.example.net')),
            'dnssec' => Shape::oneOf('`signing`, `publishing` and `unpublishing` are steps on the way and take an hour or two, switching off two days.', DnssecState::cases(), DnssecState::On),
            'records' => Shape::whole('How many it has.', 7),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function record(): array
    {
        return Shape::thing('A record in a zone.', ['id' => Shape::whole('', 5521)] + self::recordProperties());
    }

    /**
     * @return array<string, mixed>
     */
    private static function recordData(): array
    {
        return Shape::thing('A record as it was, or would be.', self::recordProperties());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function recordProperties(): array
    {
        return [
            'name' => Shape::text('Within the domain; `@` is the domain itself.', 'www'),
            'type' => Shape::oneOf('', DnsRecordType::cases()),
            'value' => Shape::text('As the nameservers give it out: host names in full with a final dot, text in quotes.', '203.0.113.10'),
            'ttl' => Shape::whole('In seconds.', 3600),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function zoneChange(): array
    {
        $records = Shape::many('', Shape::named('RecordData'));
        $forwards = Shape::many('Web forwarding that ended or began with it.', Shape::thing('', [
            'name' => Shape::text('', 'www'),
            'target' => Shape::text('', 'https://example.org/'),
        ]));

        return Shape::thing('A change in a zone’s history.', [
            'id' => Shape::text('', '0199a7c4-4d5e-7f60-9a0b-1c2d3e4f5a6b'),
            'kind' => Shape::oneOf('', DnsChangeKind::cases(), DnsChangeKind::RecordAdded),
            'at' => Shape::moment(''),
            'by' => Shape::orNull(Shape::text('Who made it. Null: we did.', 'Anna Example')),
            'service' => Shape::orNull(Shape::text('The service whose template it was.', 'Google Workspace')),
            'removed' => $records,
            'added' => $records,
            'forwarding_ended' => $forwards,
            'forwarding_begun' => $forwards,
            'undoes' => Shape::orNull(Shape::text('The change this one undid.', '0199a7c4-4d5e-7f60-9a0b-1c2d3e4f5a6b')),
            'undone' => Shape::flag('It has been undone itself.', false),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        return Shape::thing('The records a service needs, ready to be applied to a zone.', [
            'id' => Shape::text('', 'google-workspace'),
            'name' => Shape::text('', 'Google Workspace'),
            'category' => Shape::oneOf('', DnsTemplateCategory::cases()),
            'about' => Shape::text('', 'Email for the domain with Google Workspace.'),
            'docs_url' => Shape::orNull(Shape::text('Where the service explains it.', 'https://support.google.com/a/answer/174125')),
            'needs_host' => Shape::flag('It goes on a name below the domain, such as `www`.', false),
            'variables' => Shape::many('What it wants from you.', Shape::thing('', [
                'name' => Shape::text('The key in `values`.', 'verification'),
                'label' => Shape::text('', 'Verification code'),
                'optional' => Shape::flag('Leave it out, and the records that need it are left out too.', true),
                'options' => Shape::many('The only values it takes; empty when anything goes.', Shape::text('', 'reject')),
                'example' => Shape::orNull(Shape::text('', 'abc123')),
            ])),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function templateResult(): array
    {
        $records = Shape::many('', Shape::named('RecordData'));

        return Shape::thing('What a template changed in the zone, or would change.', [
            'applied' => Shape::flag('False for a preview.', true),
            'added' => $records,
            'removed' => $records,
            'unchanged' => $records,
            'fingerprint' => Shape::text('Exactly these changes. Send it when you apply the template, and it is refused if the zone has changed since.', '9f2c0c5d'),
            'change_id' => Shape::orNull(Shape::text('The change in the zone’s history, which can be undone there.', '0199a7c4-4d5e-7f60-9a0b-1c2d3e4f5a6b')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function ledgerEntry(): array
    {
        return Shape::thing('Something that changed the account’s credit.', [
            'id' => Shape::whole('', 3311),
            'at' => Shape::moment(''),
            'type' => Shape::oneOf('', LedgerEntryType::cases(), LedgerEntryType::OrderPayment),
            'amount_cents' => Shape::whole('Negative when credit was spent. '.self::MONEY, -1199),
            'balance_cents' => Shape::whole('What was left after it. '.self::MONEY, 5000),
            'currency' => self::currency(),
            'description' => Shape::text('', 'Order paid from account credit'),
            'order_id' => Shape::orNull(Shape::text('', self::ORDER_ID)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function invoice(): array
    {
        return Shape::thing('An invoice. There is one for every paid order.', [
            'number' => Shape::text('', 'NN-2026-000123'),
            'status' => Shape::oneOf('`credited`: a credit note took all of it back.', InvoiceStatus::cases()),
            'issued_at' => Shape::orNull(Shape::moment('')),
            'subtotal_cents' => Shape::whole('Without VAT. '.self::MONEY, 1199),
            'vat_cents' => Shape::whole(self::MONEY, 0),
            'total_cents' => Shape::whole(self::MONEY, 1199),
            'currency' => self::currency(),
            'order_id' => Shape::orNull(Shape::text('', self::ORDER_ID)),
            'lines' => Shape::many('', Shape::named('InvoiceLine')),
            'pdf_url' => Shape::text('The invoice as a PDF, with the same token.', 'https://example.com/api/v1/invoices/NN-2026-000123/pdf'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function invoiceLine(): array
    {
        return Shape::thing('', [
            'description' => Shape::text('', 'example.com, registration, 1 year'),
            'quantity' => Shape::whole('', 1),
            'unit_price_cents' => Shape::whole(self::MONEY, 1199),
            'vat_percent' => ['type' => 'number', 'description' => 'The VAT rate.', 'examples' => [0]],
            'vat_cents' => Shape::whole(self::MONEY, 0),
            'total_cents' => Shape::whole(self::MONEY, 1199),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payment(): array
    {
        return Shape::thing('Money that has arrived.', [
            'id' => Shape::text('', '0199a7c4-5e6f-7a71-8b1c-2d3e4f5a6b7c'),
            'method' => Shape::oneOf('', [PaymentGateway::PayPal, PaymentGateway::Btcpay, PaymentGateway::BankTransfer], PaymentGateway::BankTransfer),
            'amount_cents' => Shape::whole(self::MONEY, 1199),
            'currency' => self::currency(),
            'received_at' => Shape::orNull(Shape::moment('')),
            'order_id' => Shape::orNull(Shape::text('', self::ORDER_ID)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function refund(): array
    {
        return Shape::thing('Money that has gone back to you.', [
            'id' => Shape::text('', '0199a7c4-6f70-7b82-9c2d-3e4f5a6b7c8d'),
            'method' => Shape::oneOf('`original_method`: to where it came from. `credit_withdrawal`: account credit paid out to your bank.', RefundMethod::cases()),
            'amount_cents' => Shape::whole(self::MONEY, 1199),
            'currency' => self::currency(),
            'completed_at' => Shape::orNull(Shape::moment('')),
            'order_id' => Shape::orNull(Shape::text('', self::ORDER_ID)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function domainName(): array
    {
        return Shape::text('The name in ASCII, as the registries have it.', 'example.com');
    }

    /**
     * @return array<string, mixed>
     */
    private static function currency(): array
    {
        return Shape::choice('', ['EUR']);
    }

    /**
     * The reminders of P42, in the order they come.
     *
     * @return list<string>
     */
    private static function notices(): array
    {
        $days = array_map(intval(...), config()->array('northname.renewals.reminder_days'));
        rsort($days);

        return [...array_map(NoticeKind::before(...), $days), NoticeKind::EXPIRED, NoticeKind::REDEMPTION, NoticeKind::LAST_CHANCE, NoticeKind::DELETED];
    }
}
