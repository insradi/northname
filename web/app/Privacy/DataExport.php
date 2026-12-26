<?php

namespace App\Privacy;

use App\Api\Tokens\ApiTokens;
use App\Enums\SupportMessageKind;
use App\Models\AbuseReport;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\CustomerNoticeDelivery;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\DomainDsRecord;
use App\Models\DomainMove;
use App\Models\DomainNameserver;
use App\Models\HolderChange;
use App\Models\Invitation;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailLog;
use App\Models\NameWatch;
use App\Models\Order;
use App\Models\OrderAgreement;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\WebForward;
use App\Models\WebhookEndpoint;
use App\Portfolio\DomainMoves;
use App\Support\Brand;
use App\Support\Localization\LocaleFormat;
use BackedEnum;
use Carbon\CarbonInterface;

/**
 * Everything Northname holds about a customer, in one machine-readable file (P57, GDPR arts. 15 and 20): their own
 * details and every account they are in, as the client area shows it (support requests too, P58), the security log
 * about them, the emails sent to them, domains offered to them (P66), and the abuse reports and support requests they
 * sent without signing in. Left out on purpose, so a stolen session can't carry them off: identity codes and birth
 * dates, transfer codes, holder keys, passwords and authenticator secrets.
 */
class DataExport
{
    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $email = mb_strtolower((string) $user->email);

        return [
            'exported_at' => now()->toIso8601String(),
            'note' => __('Your data at :brand, as it was when you downloaded it. Left out for your safety: identity codes and dates of birth, transfer codes, passwords and authenticator secrets. Ask us if you need them.'),
            'you' => [
                'name' => $user->name,
                'email' => $user->email,
                'email_confirmed_at' => self::date($user->email_verified_at),
                'language' => $user->preferredLocale(),
                'created_at' => self::date($user->getAttribute('created_at')),
                'last_sign_in_at' => self::date($user->getAttribute('last_login_at')),
                'last_sign_in_from' => $user->getAttribute('last_login_ip'),
                'two_factor_authentication' => $user->hasEnabledTwoFactorAuthentication(),
            ],
            'accounts' => $user->accounts()->orderBy('accounts.id')->get()
                ->map(fn (Account $account): array => $this->account($account, $user))->all(),
            'security_log' => AuditLog::query()->where('user_id', $user->id)->orderBy('id')->get()
                ->map(fn (AuditLog $entry): array => [
                    'event' => $entry->getAttribute('event'),
                    'at' => self::date($entry->getAttribute('created_at')),
                    'from' => $entry->getAttribute('ip'),
                ])->all(),
            'emails' => MailLog::query()
                ->where(fn ($query) => $query->where('user_id', $user->id)->orWhere('recipient', $email))
                ->orderBy('id')->get()
                ->map(fn (MailLog $log): array => [
                    'to' => $log->recipient,
                    'subject' => $log->subject,
                    'status' => $log->status->value,
                    'at' => self::date($log->sent_at ?? $log->getAttribute('created_at')),
                ])->all(),
            'domains_offered_to_you' => DomainMove::query()->where('to_email', $email)->whereNotNull('offered_at')->with('fromAccount')->orderBy('id')->get()
                ->map(fn (DomainMove $move): array => ['from' => $move->fromAccount?->name, ...self::move($move)])->all(),
            'abuse_reports_you_sent' => AbuseReport::query()->where('reporter_email', $email)->orderBy('id')->get()
                ->map(fn (AbuseReport $report): array => [
                    'reference' => $report->reference(),
                    'domain' => $report->domain_name,
                    'category' => $report->category->value,
                    'status' => $report->status->value,
                    'sent_at' => self::date($report->getAttribute('created_at')),
                ])->all(),
            // Sent through the public form or by email with this address (P58). Anyone can type an address, so only
            // what they were, not what was written.
            'support_requests_sent_without_signing_in' => SupportTicket::query()->whereNull('account_id')->where('email', $email)->orderBy('id')->get()
                ->map(fn (SupportTicket $ticket): array => [
                    'reference' => $ticket->reference(),
                    'kind' => $ticket->kind->value,
                    'subject' => $ticket->subject,
                    'status' => $ticket->status->value,
                    'sent_at' => self::date($ticket->getAttribute('created_at')),
                ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function account(Account $account, User $user): array
    {
        return [
            'name' => $account->name,
            'your_role' => $user->roleIn($account)?->value,
            'created_at' => self::date($account->getAttribute('created_at')),
            'vat_id' => $account->getAttribute('vat_id'),
            'einvoice_address' => $account->getAttribute('einvoice_address'),
            'einvoice_operator' => $account->getAttribute('einvoice_operator'),
            'change_delay' => $account->delaysChanges(),
            'members' => $account->users()->orderBy('users.id')->get()
                ->map(fn (User $member): array => ['name' => $member->name, 'role' => $member->roleIn($account)?->value])->all(),
            'holders' => $account->contacts()->orderBy('id')->get()->map(fn (Contact $contact): array => [
                'type' => $contact->type->value,
                'first_name' => $contact->first_name,
                'last_name' => $contact->last_name,
                'organization' => $contact->organization,
                'business_id' => $contact->registration_number,
                'vat_number' => $contact->getAttribute('vat_number'),
                'email' => $contact->email,
                'email_confirmed_at' => self::date($contact->email_verified_at),
                'phone' => $contact->phone,
                'address' => array_values(array_filter([$contact->address_line1, $contact->address_line2, $contact->postal_code, $contact->city, $contact->state])),
                'country' => $contact->country_code,
                'identity_data_on_file' => self::identityOnFile($contact),
                'saved_holder' => (bool) $contact->getAttribute('is_default'),
            ])->all(),
            'domains' => $account->domains()->with(['nameservers', 'dsRecords', 'webForwards', 'mailAliases.destinations'])->orderBy('name')->get()->map(fn (Domain $domain): array => [
                'name' => $domain->unicode_name,
                'status' => $domain->status->value,
                'registered_at' => self::date($domain->registered_at),
                'expires_at' => self::date($domain->expires_at),
                'left_at' => self::date($domain->left_at),
                'automatic_renewal' => $domain->auto_renew,
                'transfer_lock' => $domain->transfer_lock,
                'holder_hidden_in_public_record' => $domain->whois_privacy,
                'nameservers' => $domain->nameservers->map(fn (DomainNameserver $nameserver): string => $nameserver->hostname)->all(),
                'ds_records' => $domain->dsRecords->map(fn (DomainDsRecord $ds): array => [
                    'key_tag' => $ds->key_tag, 'algorithm' => $ds->algorithm, 'digest_type' => $ds->digest_type, 'digest' => $ds->digest,
                ])->all(),
                'web_forwarding' => $domain->webForwards->map(fn (WebForward $forward): array => [
                    'name' => $forward->host, 'to' => $forward->target, 'permanent' => $forward->permanent, 'keeps_path' => $forward->keep_path,
                ])->all(),
                'email_forwarding' => $domain->mailAliases->map(fn (MailAlias $alias): array => [
                    'address' => $alias->address(),
                    'on' => $alias->enabled,
                    'to' => $alias->destinations->map(fn (MailDestination $mailbox): array => ['mailbox' => $mailbox->address, 'confirmed_at' => self::date($mailbox->confirmed_at)])->all(),
                ])->all(),
                'forwarded_email' => MailForwardEvent::query()->where('domain_id', $domain->id)->with('destination')->orderBy('at')->get()->map(fn (MailForwardEvent $event): array => [
                    'at' => self::date($event->at), 'to' => $event->recipient, 'mailbox' => $event->destination?->address, 'from_domain' => $event->sender_domain, 'result' => $event->verdict->value,
                ])->all(),
                'page_while_no_website' => $domain->parked_page,
                'for_sale' => $domain->for_sale,
            ])->all(),
            'watched_names' => $account->nameWatches()->orderBy('domain')->get()->map(fn (NameWatch $watch): array => [
                'name' => LocaleFormat::domain($watch->domain),
                'state' => $watch->stage->value,
                'expires_at' => self::date($watch->expires_at),
                'watched_since' => self::date($watch->created_at),
                'watched_until' => self::date($watch->ended_at ?? $watch->ends_at),
            ])->all(),
            // The customer API (P74): neither tokens nor secrets, which only their owner has.
            'api_tokens' => ApiTokens::visibleTo($user, $account)->map(fn (ApiToken $token): array => [
                'name' => $token->name,
                'may' => $token->abilities,
                'only_from' => $token->allowed_ips,
                'made_at' => self::date($token->created_at),
                'ends_at' => self::date($token->expires_at),
                'last_used_at' => self::date($token->last_used_at),
                'last_used_from' => $token->last_used_ip,
                'used_from' => array_column($token->addresses ?? [], 'address'),
            ])->all(),
            'webhooks' => $account->webhooks()->orderBy('id')->get()->map(fn (WebhookEndpoint $webhook): array => [
                'address' => $webhook->url,
                'events' => $webhook->events,
                'on' => $webhook->enabled,
                'made_at' => self::date($webhook->getAttribute('created_at')),
                'last_delivered_at' => self::date($webhook->last_delivered_at),
            ])->all(),
            'domains_given_to_other_accounts' => DomainMove::query()->where('from_account_id', $account->id)->orderBy('id')->get()
                ->map(fn (DomainMove $move): array => ['to' => $move->to_email, ...self::move($move)])->all(),
            'domains_taken_from_other_accounts' => DomainMove::query()->where('to_account_id', $account->id)->with('fromAccount')->orderBy('id')->get()
                ->map(fn (DomainMove $move): array => ['from' => $move->fromAccount?->name, 'terms_accepted' => $move->agreements, ...self::move($move)])->all(),
            'changes_of_holder' => HolderChange::query()->where('account_id', $account->id)->with(['domain', 'contact'])->orderBy('id')->get()
                ->map(fn (HolderChange $change): array => [
                    'domain' => $change->domain?->unicode_name,
                    'new_holder' => $change->contact?->displayName(),
                    'status' => $change->status->value,
                    'asked_at' => self::date($change->getAttribute('created_at')),
                    'ended_at' => self::date($change->ended_at),
                ])->all(),
            'dns_zones' => DnsZone::query()->where('account_id', $account->id)->with('records')->orderBy('name')->get()->map(fn (DnsZone $zone): array => [
                'zone' => $zone->name,
                'records' => $zone->records->map(fn (DnsRecord $record): array => [
                    'name' => $record->name, 'type' => $record->type, 'ttl' => $record->ttl, 'content' => $record->content,
                ])->all(),
            ])->all(),
            'orders' => $account->orders()->with(['items.discounts', 'agreements'])->orderBy('id')->get()->map(fn (Order $order): array => [
                'reference' => $order->getAttribute('uuid'),
                'status' => $order->status->value,
                'placed_at' => self::date($order->getAttribute('placed_at')),
                'paid_at' => self::date($order->getAttribute('paid_at')),
                'total_cents' => $order->total_cents,
                'discount_cents' => $order->discount_cents,
                'currency' => $order->getAttribute('currency'),
                'items' => $order->items->map(fn (OrderItem $item): array => [
                    'type' => $item->type->value,
                    'domain' => $item->getAttribute('domain_name'),
                    'years' => $item->getAttribute('years'),
                    'amount_cents' => $item->getAttribute('amount_cents'),
                    'promo_codes' => $item->discounts->pluck('code')->all(),
                    'status' => $item->status->value,
                ])->all(),
                'terms_accepted' => $order->agreements->map(fn (OrderAgreement $agreement): array => [
                    'document' => $agreement->getAttribute('key'),
                    'version' => $agreement->getAttribute('version'),
                    'at' => self::date($agreement->getAttribute('accepted_at')),
                    'from' => $agreement->getAttribute('ip_address'),
                ])->all(),
            ])->all(),
            'invoices' => $account->invoices()->orderBy('id')->get()->map(fn (Invoice $invoice): array => [
                'number' => $invoice->getAttribute('full_number'),
                'issued_at' => self::date($invoice->getAttribute('issued_at')),
                'total_cents' => $invoice->getAttribute('total_cents'),
                'vat_cents' => $invoice->getAttribute('vat_cents'),
                'currency' => $invoice->getAttribute('currency'),
            ])->all(),
            'payments' => $account->payments()->orderBy('id')->get()->map(fn (Payment $payment): array => [
                'method' => $payment->gateway->value,
                'status' => $payment->status->value,
                'amount_cents' => $payment->getAttribute('amount_cents'),
                'currency' => $payment->getAttribute('currency'),
                'received_at' => self::date($payment->getAttribute('received_at')),
            ])->all(),
            'account_credit' => [
                'balance_cents' => $account->creditBalanceCents(),
                'entries' => $account->ledgerEntries()->orderBy('id')->get()->map(fn (LedgerEntry $entry): array => [
                    'type' => self::value($entry->getAttribute('type')),
                    'amount_cents' => $entry->getAttribute('amount_cents'),
                    'balance_after_cents' => $entry->getAttribute('balance_after_cents'),
                    'description' => $entry->getAttribute('description'),
                    'at' => self::date($entry->getAttribute('created_at')),
                ])->all(),
            ],
            // Bringing others (P71): whether somebody did, never who.
            'invitations' => [
                'your_link_ends_in' => $account->getAttribute('invitation_code'),
                'accounts_opened_through_it' => Invitation::query()->where('inviter_account_id', $account->id)->count(),
                'opened_through_an_invitation' => Invitation::query()->where('invited_account_id', $account->id)->exists(),
            ],
            // Notices to every customer (P56): which the account was told, and at which address.
            'notices' => CustomerNoticeDelivery::query()->where('account_id', $account->id)->with(['notice', 'sameAs'])->orderBy('id')->get()
                ->map(fn (CustomerNoticeDelivery $delivery): array => [
                    'subject' => $delivery->notice?->text()->subject,
                    'to' => $delivery->email,
                    'sent_at' => self::date(($delivery->sameAs ?? $delivery)->sent_at),
                ])->all(),
            // Support (P58): as the client area shows them, without staff's notes.
            'support_requests' => SupportTicket::query()->where('account_id', $account->id)->with('messages.author')->orderBy('id')->get()
                ->map(fn (SupportTicket $ticket): array => [
                    'reference' => $ticket->reference(),
                    'kind' => $ticket->kind->value,
                    'subject' => $ticket->subject,
                    'status' => $ticket->status->value,
                    'sent_at' => self::date($ticket->getAttribute('created_at')),
                    'messages' => $ticket->messages
                        ->filter(fn (SupportMessage $message): bool => $message->isForCustomer())
                        ->map(fn (SupportMessage $message): array => [
                            'from' => $message->kind === SupportMessageKind::Staff ? Brand::name() : ($message->author->name ?? $ticket->name),
                            'at' => self::date($message->created_at),
                            'text' => $message->body,
                        ])->values()->all(),
                ])->all(),
        ];
    }

    /**
     * Domains that went from one account here to another, or were offered (P66).
     *
     * @return array<string, mixed>
     */
    private static function move(DomainMove $move): array
    {
        return [
            'domains' => DomainMoves::names($move),
            'status' => $move->status->value,
            'offered_at' => self::date($move->offered_at),
            'ended_at' => self::date($move->ended_at),
        ];
    }

    /**
     * Whether an identity code or birth date is held for the holder: said, never shown.
     */
    private static function identityOnFile(Contact $contact): bool
    {
        $data = $contact->getAttribute('registry_data');

        return is_array($data) && (array_key_exists('fi_identity', $data) || array_key_exists('fi_birth_date', $data));
    }

    private static function date(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : null;
    }

    private static function value(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
