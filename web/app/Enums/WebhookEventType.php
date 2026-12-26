<?php

namespace App\Enums;

/**
 * What a customer's webhook can hear about (P74, App\Api\Webhooks). The value is part of the API's contract.
 */
enum WebhookEventType: string
{
    case OrderPaid = 'order.paid';
    case DomainRegistered = 'domain.registered';
    case DomainRenewed = 'domain.renewed';
    case DomainTransferred = 'domain.transferred';
    case RegistrationFailed = 'domain.registration_failed';
    case RenewalFailed = 'domain.renewal_failed';
    case TransferFailed = 'domain.transfer_failed';
    case DomainExpiring = 'domain.expiring';
    case DnsChanged = 'dns.changed';
    case PaymentReceived = 'payment.received';
    case RefundCompleted = 'refund.completed';
    /** Only from the button in the client area; nobody subscribes to it. */
    case Test = 'webhook.test';

    /**
     * Those a customer can choose.
     *
     * @return list<self>
     */
    public static function choices(): array
    {
        return array_filter(self::cases(), fn (self $type): bool => $type !== self::Test);
    }

    /**
     * When it is sent, in the reader's language.
     */
    public function label(): string
    {
        return match ($this) {
            self::OrderPaid => __('An order has been paid'),
            self::DomainRegistered => __('A domain has been registered'),
            self::DomainRenewed => __('A domain has been renewed'),
            self::DomainTransferred => __('A domain has arrived from another registrar'),
            self::RegistrationFailed => __('A domain could not be registered'),
            self::RenewalFailed => __('A domain could not be renewed'),
            self::TransferFailed => __('A domain could not be moved here'),
            self::DomainExpiring => __('A domain is about to expire, or has expired'),
            self::DnsChanged => __('The DNS records of a domain have changed'),
            self::PaymentReceived => __('A payment has arrived'),
            self::RefundCompleted => __('Money has been refunded'),
            self::Test => __('A test from the client area'),
        };
    }

    /**
     * What it is about, for the API's documentation.
     */
    public function about(): string
    {
        return match ($this) {
            self::OrderPaid => 'An order has been paid, by any method. An order that fraud screening holds back is paid too, and waits for a person: `being_checked`.',
            self::DomainRegistered => 'The registry has registered a domain you ordered.',
            self::DomainRenewed => 'A domain has been renewed or restored, whether you ordered it or automatic renewal did.',
            self::DomainTransferred => 'A domain has arrived from another registrar.',
            self::RegistrationFailed => 'A registration you ordered came to nothing. What you paid for it is back in your account credit.',
            self::RenewalFailed => 'A renewal came to nothing. What was paid for it is back in your account credit.',
            self::TransferFailed => 'A transfer to us came to nothing: the other registrar or the holder refused it, or the key was wrong. What you paid for it is back in your account credit.',
            self::DomainExpiring => 'One of our reminders is due for a domain, on the same days as the emails: 60, 30, 7 and 1 days before it expires, and when it has expired, is in redemption, is about to be lost or has been deleted. `notice` says which.',
            self::DnsChanged => 'Records in one of your zones here have changed, whoever changed them.',
            self::PaymentReceived => 'Money has arrived by bank transfer, PayPal or bitcoin. Paying from account credit isn’t one of these.',
            self::RefundCompleted => 'Money has gone back to you, to your account credit or to where it came from.',
            self::Test => 'Sent by the “Send a test” button in the client area, whatever events the webhook listens to.',
        };
    }
}
