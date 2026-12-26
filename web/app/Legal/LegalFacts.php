<?php

namespace App\Legal;

use App\Forwarding\WebForwards;
use App\Invitations\Invitations;
use App\MailForwarding\EmailForwards;
use App\Privacy\Period;
use App\Settings\Groups\BillingSettings;
use App\Settings\Groups\ForwardingSettings;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The facts in the legal texts (P50), in the reader's language: who runs Northname (Settings → Billing) and the times
 * the app itself works by. A text names them as `:seller_name` or `:answer_time`.
 */
final class LegalFacts
{
    /** Shown while Settings → Billing lacks a detail. */
    private const MISSING = '–';

    public function __construct(
        private readonly BillingSettings $billing,
        private readonly ForwardingSettings $forwarding,
        private readonly Invitations $invitations,
    ) {}

    /**
     * @return array<string, string|HtmlString>
     */
    public function all(): array
    {
        $seller = $this->seller();
        $renewals = config()->array('northname.renewals.lead_days');

        return [
            'seller_name' => $seller['name'] ?? self::MISSING,
            'seller_address' => $seller['address'] ?? self::MISSING,
            'seller_email' => self::mail($seller['email']),
            'seller_contact' => new HtmlString(implode(', ', array_filter([
                e(self::mail($seller['email'])),
                $seller['phone'] === null ? null : e($seller['phone']),
            ]))),
            'vat_note' => $this->billing->vatEnabled()
                ? __('VAT is added where it applies, and you see it before you order.')
                : __('No VAT is charged, because we aren’t registered for it.'),
            'answer_time' => self::hours('northname.support.response_hours'),
            'reminder_days' => self::reminderDays(),
            'renew_lead' => Period::days(config()->integer('northname.renewals.default_lead_days')),
            'renew_lead_ax' => Period::days((int) ($renewals['ax_manual'] ?? 0)),
            'closed_account_time' => Period::days(config()->integer('northname.retention.closed_account_days')),
            'urgent_review_time' => self::hours('northname.abuse.review_hours.phishing'),
            'review_time' => self::hours('northname.abuse.review_hours.default'),
            'holder_reply_time' => self::hours('northname.abuse.holder_reply_hours'),
            'abuse_record_time' => Period::years(config()->integer('northname.retention.abuse_report_years')),
            'withdraw_url' => Str::after(route('withdraw'), '://'),
            // Only while there is something to get for bringing others (P71).
            'invitation_terms' => $this->invitations->offered()
                ? __('If somebody opens an account through your invitation link, both of you can get a bonus as account credit. The page “Invite others” in your account says how much and what it takes. There is none for inviting yourself, and a bonus goes when the account is closed. We may change the offer or end it, but not for accounts that have been opened already.')
                : '',
            // Only where there is a service box to do it (P61).
            'forwarding_note' => WebForwards::offered()
                ? __('The same goes for where you send your domains’ visitors. While a domain on our nameservers has no website, its visitors see a page of ours. You can change what it says, or switch it off, on the domain’s page.')
                : '',
            'visitors_note' => WebForwards::offered()
                ? __('We don’t log the visitors of domains whose web forwarding or page we run. What somebody writes to the owner of a domain that is for sale goes to the owner by email, with the writer’s name and address, and we keep no copy.')
                : '',
            // The same for email forwarding (P62).
            'mail_terms' => EmailForwards::offered()
                ? __('We forward email to the mailboxes you choose, at most :limit messages a day for each domain, and refuse clear spam. If a mailbox refuses it, or its reader marks it as spam, we stop until you have looked into it. We keep no copy, and we can’t promise that another company’s mail server takes every message.', ['limit' => $this->forwarding->messagesPerDomain()])
                : '',
            'mail_note' => EmailForwards::offered()
                ? __('Email that we forward for our customers passes through our server, where a program looks for spam. It may ask public lists about the server a message comes from and about the addresses in it, but never about its text. The message then goes on through the company that delivers our email, and we keep no copy. A mailbox gets forwarded email only once its reader has said yes, and they can say no at any time.')
                : '',
        ];
    }

    /**
     * Who runs Northname, as a shop must tell its customers (Consumer Protection Act 6:9 §, Act 917/2014 § 176). The
     * address is on one line; a detail nobody has filled in is null.
     *
     * @return array{name: ?string, address: ?string, email: ?string, phone: ?string, business_id: ?string}
     */
    public function seller(): array
    {
        $lines = preg_split('/\s*\R\s*/', trim((string) $this->billing->value('seller_address'))) ?: [];

        return [
            'name' => self::filled($this->billing->value('seller_name')),
            'address' => self::filled(implode(', ', $lines)),
            'email' => self::filled($this->billing->value('seller_email')),
            'phone' => self::filled($this->billing->value('seller_phone')),
            'business_id' => self::filled($this->billing->value('seller_business_id')),
        ];
    }

    private static function filled(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private static function mail(?string $address): HtmlString|string
    {
        return $address === null ? self::MISSING : new HtmlString('<a href="mailto:'.e($address).'">'.e($address).'</a>');
    }

    private static function hours(string $key): string
    {
        return Period::minutes(config()->integer($key) * 60);
    }

    /**
     * "60, 30, 7 and 1".
     */
    private static function reminderDays(): string
    {
        $days = array_map(fn (mixed $day): string => (string) $day, config()->array('northname.renewals.reminder_days'));
        $last = array_pop($days);

        return $days === [] ? (string) $last : __(':list and :last', ['list' => implode(', ', $days), 'last' => $last]);
    }
}
