<?php

namespace Database\Seeders;

use App\Api\Webhooks\Signature;
use App\Api\Webhooks\WebhookProblem;
use App\Billing\Ledger;
use App\Dns\DnsHistory;
use App\Dns\Fake\FakeDnsProvider;
use App\Dns\Records\RecordDraft;
use App\Dns\Templates\Template;
use App\Enums\AccountRole;
use App\Enums\ApiScope;
use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use App\Enums\ContactType;
use App\Enums\CostSource;
use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\CustomerNoticeStatus;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Enums\DnssecState;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainConnectTemplateStatus;
use App\Enums\DomainContactRole;
use App\Enums\DomainMoveStatus;
use App\Enums\DomainStatus;
use App\Enums\HealthSeverity;
use App\Enums\HolderChangeStatus;
use App\Enums\InvitationStatus;
use App\Enums\LedgerEntryType;
use App\Enums\MailPauseReason;
use App\Enums\MailVerdict;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Enums\RoundingMode;
use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketStatus;
use App\Enums\TransferAwayStatus;
use App\Enums\WatchEnd;
use App\Enums\WatchStage;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEventType;
use App\Forwarding\ForwardDraft;
use App\Health\Finding;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\BulkRun;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\CustomerNotice;
use App\Models\DelayedChange;
use App\Models\DnsTemplateApplication;
use App\Models\DnsZone;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\DomainConnectTemplate;
use App\Models\DomainHealthCheck;
use App\Models\DomainMove;
use App\Models\HolderChange;
use App\Models\Invitation;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailRoute;
use App\Models\NameWatch;
use App\Models\Order;
use App\Models\PriceRule;
use App\Models\PromoCode;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\Tld;
use App\Models\TransferAwayRequest;
use App\Models\User;
use App\Models\WebForward;
use App\Models\WebhookEvent;
use App\Notices\UsualTexts;
use App\Portfolio\HolderChanges;
use App\Settings\SettingsRepository;
use App\Storefront\SearchResult;
use App\Support\Brand;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Data for the accessibility and page-weight checks (P72, scripts/quality/check.mjs): a priced catalogue, a customer
 * who can sign in, a cart with something in it, and a domain, an order and credit for the client area (P40), so every
 * page has content to check.
 *
 * Only ever run against the CI test database. It refuses to run in production.
 */
class QualitySeeder extends Seeder
{
    public const EMAIL = 'quality@northname.test';

    public const PASSWORD = 'quality-check-password';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('QualitySeeder is for the CI checks, never for production.');
        }

        $this->call(CatalogueSeeder::class);
        // A shop that is the registrar itself, whatever this installation is: its pages have the most on them.
        Tld::query()->whereIn('name', ['fi', 'ax'])->update(['is_active' => true]);

        $com = Tld::query()->updateOrCreate(['name' => 'com'], [
            'backend' => RegistryBackend::Dynadot,
            'is_active' => true,
            'supports_idn' => false,
            'allowed_years' => [1, 2, 3],
            'supports_dnssec' => true,
            'supports_privacy' => true,
            'grace_period_days' => 30,
            'redemption_period_days' => 30,
        ]);

        // A registry that is made up, for trying the script of the WHOIS lookup (P70, scripts/quality/check.mjs).
        Cache::forever('name-watch:rdap-servers', ['read_at' => now()->getTimestamp(), 'servers' => ['com' => 'https://rdap.quality.example/v1/']]);

        // One that doesn't allow WHOIS privacy, for the list on the page of the domain rules (P67).
        Tld::query()->updateOrCreate(['name' => 'us'], ['backend' => RegistryBackend::Dynadot, 'is_active' => true, 'allowed_years' => [1], 'supports_privacy' => false]);

        foreach ([PriceAction::Register, PriceAction::Renew] as $action) {
            foreach ([1, 2, 3] as $years) {
                $com->costs()->updateOrCreate(
                    ['action' => $action, 'years' => $years],
                    ['cost_cents' => 900 * $years, 'currency' => 'EUR', 'source' => CostSource::Manual],
                );
            }
        }

        // A restore is a one-off fee (P42).
        $com->costs()->updateOrCreate(
            ['action' => PriceAction::Restore, 'years' => 1],
            ['cost_cents' => 8000, 'currency' => 'EUR', 'source' => CostSource::Manual],
        );

        // A transfer comes with a year (P66).
        $com->costs()->updateOrCreate(
            ['action' => PriceAction::Transfer, 'years' => 1],
            ['cost_cents' => 900, 'currency' => 'EUR', 'source' => CostSource::Manual],
        );

        // A markup, so every ending has a price and the pages show real numbers.
        PriceRule::query()->updateOrCreate(
            ['tld_id' => null, 'action' => null, 'priority' => 0],
            [
                'markup_percent_bp' => 2500,
                'markup_fixed_cents' => 0,
                'minimum_margin_cents' => 100,
                'rounding' => RoundingMode::EndsIn99,
                'is_active' => true,
            ],
        );

        $user = User::query()->updateOrCreate(
            ['email' => self::EMAIL],
            ['name' => 'Quality check', 'password' => Hash::make(self::PASSWORD), 'email_verified_at' => now()],
        );

        $account = $user->accounts()->first() ?? tap(
            Account::create(['name' => 'Quality check']),
            fn (Account $created) => $created->users()->attach($user->id, ['role' => AccountRole::Owner->value]),
        );

        $contact = Contact::query()->updateOrCreate(
            ['account_id' => $account->id, 'email' => self::EMAIL],
            [
                'type' => ContactType::Person,
                'first_name' => 'Quality',
                'last_name' => 'Check',
                'phone' => '+358401234567',
                'address_line1' => 'Testikatu 1',
                'postal_code' => '00100',
                'city' => 'Helsinki',
                'country_code' => 'FI',
                'is_default' => true,
            ],
        );

        $this->clientArea($account, $user, $contact, $com);
        $this->portfolio($account, $user, $com);
        $this->watchedNames($account, $user, $com);
        $this->api($account, $user);
        $this->notice($account, $user);

        $cart = Cart::query()->firstOrCreate(['account_id' => $account->id]);
        $cart->items()->delete();
        $cart->items()->create([
            'type' => OrderItemType::Register,
            'tld_id' => $com->id,
            'domain_name' => 'northname-quality-check.com',
            'years' => 1,
            'price_cents' => 1199,
            'currency' => 'EUR',
        ]);
        $this->promotions($account, $cart, $com);
    }

    /**
     * Promo codes and invitations (P71): a cart with a code that takes something off and one that doesn't, a domain that keeps a
     * discount, one for trying in a renewal, and a link that somebody came through.
     */
    private function promotions(Account $account, Cart $cart, Tld $com): void
    {
        $codes = [];

        foreach ([
            'QUALITY-20' => ['percent_bp' => 2000, 'every_year' => true, 'actions' => ['register']],
            'QUALITY-FI' => ['percent_bp' => 5000, 'actions' => ['register'], 'endings' => ['fi']],
            'QUALITY-RENEWAL' => ['amount_cents' => 300, 'actions' => ['renew']],
        ] as $name => $gives) {
            $codes[$name] = PromoCode::query()->updateOrCreate(['code' => $name], $gives);
        }

        $cart->promoCodes()->sync([$codes['QUALITY-20']->id, $codes['QUALITY-FI']->id]);
        Domain::query()->where('name', 'northname-quality.com')->sole()->promoCodes()->sync([$codes['QUALITY-20']->id]);
        $order = Order::query()->firstOrCreate(['account_id' => $account->id, 'discount_cents' => 240], [
            'status' => OrderStatus::Completed, 'currency' => 'EUR', 'subtotal_cents' => 959, 'vat_cents' => 0, 'total_cents' => 959, 'placed_at' => now(), 'paid_at' => now(),
        ]);
        $item = $order->items()->firstOrCreate(['domain_name' => 'northname-quality-sale.com'], [
            'type' => OrderItemType::Register, 'tld_id' => $com->id, 'years' => 1, 'amount_cents' => 959, 'discount_cents' => 240, 'cost_cents' => 900, 'status' => OrderItemStatus::Completed,
        ]);
        $item->discounts()->firstOrCreate(['code' => 'QUALITY-20'], ['promo_code_id' => $codes['QUALITY-20']->id, 'amount_cents' => 240, 'is_kept' => false]);

        app(SettingsRepository::class)->set('billing', 'invitations_enabled', true, null);
        Account::query()->where('name', 'Quality giver')->update(['invitation_code' => 'QUALITY2']);

        foreach (['Quality friend' => InvitationStatus::Paid, 'Quality neighbour' => InvitationStatus::Waiting] as $name => $status) {
            Invitation::query()->updateOrCreate(['invited_account_id' => Account::query()->firstOrCreate(['name' => $name])->id], [
                'inviter_account_id' => $account->id, 'status' => $status, 'inviter_cents' => 500, 'invited_cents' => 500, 'least_order_cents' => 1000,
                'settled_at' => $status === InvitationStatus::Paid ? now() : null,
            ]);
        }

        if (! $account->ledgerEntries()->where('type', LedgerEntryType::Bonus->value)->exists()) {
            app(Ledger::class)->credit($account, 500, LedgerEntryType::Bonus, 'Bonus for an invitation');
        }
    }

    /**
     * Many domains at once, moves between accounts and changes of holder (P66), at addresses the page list knows: a choice
     * of domains for each kind of form, a run that is under way, an offer made and one to answer, and a holder change that
     * waits for its key.
     */
    private function portfolio(Account $account, User $user, Tld $com): void
    {
        $domains = Domain::query()->where('account_id', $account->id)->where('status', DomainStatus::Active->value)->orderBy('name')->get();
        $uuid = fn (int $number): string => sprintf('66000000-0000-4000-8000-%012d', $number);

        foreach ([1 => BulkAction::Renew, 2 => BulkAction::Nameservers, 3 => BulkAction::Template, 4 => BulkAction::Move, 5 => BulkAction::Lock] as $number => $action) {
            $run = BulkRun::query()->where('uuid', $uuid($number))->first()
                ?? tap(new BulkRun)->forceFill(['uuid' => $uuid($number), 'account_id' => $account->id, 'action' => $action, 'status' => BulkRunStatus::Draft]);
            $run->forceFill(['user_id' => $user->id, 'status' => $number === 5 ? BulkRunStatus::Finished : BulkRunStatus::Draft])->save();
            $run->items()->delete();

            foreach ($domains as $position => $domain) {
                $run->items()->create([
                    'domain_id' => $domain->id,
                    'domain_name' => $domain->name,
                    ...match (true) {
                        $number !== 5 => [],
                        $position === 0 => ['problem' => 'This account is frozen, so its domains stay as they are. Contact us to sort it out.'],
                        default => ['done_at' => now()],
                    },
                ]);
            }
        }

        $other = Account::query()->firstOrCreate(['name' => 'Quality giver']);
        $theirs = Domain::query()->updateOrCreate(['name' => 'northname-quality-offered.com'], [
            'account_id' => $other->id, 'tld_id' => $com->id, 'unicode_name' => 'northname-quality-offered.com', 'status' => DomainStatus::Active,
            'registered_at' => now()->subYear(), 'expires_at' => now()->addMonths(8), 'auto_renew' => true, 'transfer_lock' => true,
        ]);

        foreach ([11 => [$account, 'somebody@example.org', $domains->last()], 12 => [$other, self::EMAIL, $theirs]] as $number => [$from, $email, $domain]) {
            $move = DomainMove::query()->where('uuid', $uuid($number))->first() ?? tap(new DomainMove)->forceFill(['uuid' => $uuid($number)]);
            $move->forceFill([
                'from_account_id' => $from->id, 'started_by' => $from->id === $account->id ? $user->id : null, 'to_email' => $email,
                'with_mail' => true, 'status' => DomainMoveStatus::Offered, 'offered_at' => now(), 'expires_at' => now()->addDays(14),
            ])->save();
            $move->items()->delete();
            $move->items()->create(['domain_id' => $domain?->id, 'domain_name' => $domain === null ? 'northname-quality.com' : $domain->name]);
        }

        $domain = Domain::query()->where('name', 'northname-quality.com')->sole();
        $buyer = Contact::query()->updateOrCreate(['account_id' => $account->id, 'email' => 'buyer@example.org'], [
            'type' => ContactType::Person, 'first_name' => 'New', 'last_name' => 'Holder', 'phone' => '+358401234568', 'address_line1' => 'Testikatu 2',
            'postal_code' => '00100', 'city' => 'Helsinki', 'country_code' => 'FI', 'is_default' => false,
        ]);
        HolderChange::query()->where('domain_id', $domain->id)->delete();
        HolderChange::create([
            'domain_id' => $domain->id, 'account_id' => $account->id, 'contact_id' => $buyer->id, 'requested_by' => $user->id,
            'status' => HolderChangeStatus::NeedsKey, 'key_sent_at' => now()->subDay(), 'problem' => HolderChanges::KEY_REFUSED,
        ]);
    }

    /**
     * Watched names (P65): one in every stage, and a search whose answers are known, so that no registry is asked during
     * the checks: a name that is free, one that is taken, and one that is taken and watched.
     */
    private function watchedNames(Account $account, User $user, Tld $com): void
    {
        $fi = Tld::query()->where('name', 'fi')->sole();

        foreach ([
            ['northname-quality-taken.com', $com, ['stage' => WatchStage::Taken, 'expires_at' => now()->addMonths(5), 'ends_at' => now()->addDays(20)]],
            ['northname-quality-new.com', $com, ['stage' => WatchStage::New, 'looked_at' => null, 'next_look_at' => now()->addHour()]],
            ['northname-quality-expired.fi', $fi, ['stage' => WatchStage::Expired, 'expires_at' => now()->subDays(12), 'free_from' => now()->addDays(19)]],
            ['northname-quality-given-up.com', $com, ['stage' => WatchStage::Redemption]],
            ['northname-quality-deleting.com', $com, ['stage' => WatchStage::Deleting]],
            ['northname-quality-held.com', $com, ['stage' => WatchStage::Withheld, 'expires_at' => null]],
            ['northname-quality-free.com', $com, ['stage' => WatchStage::Free, 'stage_since' => now()->subDay(), 'ended_at' => now()->subDay(), 'end_reason' => WatchEnd::Free]],
            ['northname-quality-over.com', $com, ['stage' => WatchStage::Taken, 'ended_at' => now()->subDays(3), 'end_reason' => WatchEnd::Time]],
        ] as [$name, $tld, $state]) {
            NameWatch::query()->updateOrCreate(['account_id' => $account->id, 'domain' => $name], [
                'user_id' => $user->id,
                'tld_id' => $tld->id,
                'stage_since' => now()->subWeek(),
                'expires_at' => now()->subDays(40),
                'looked_at' => now()->subHours(8),
                'next_look_at' => now()->addHours(16),
                'ends_at' => now()->addMonths(9),
                ...$state,
            ]);
        }

        foreach (['fi' => SearchResult::TAKEN, 'ax' => SearchResult::AVAILABLE, 'com' => SearchResult::TAKEN, 'us' => SearchResult::PREMIUM] as $ending => $status) {
            Cache::put("domain-availability:northname-quality-taken.{$ending}", $status, now()->addHours(6));
        }
    }

    /**
     * A notice to every customer (P56) that the account has been told, and that stands on every page.
     */
    private function notice(Account $account, User $user): void
    {
        $texts = array_map(fn (array $text): array => [
            'subject' => $text['subject'],
            'body' => (string) preg_replace('/\{\{.*?\}\}/su', '**API:** 120 → 60', $text['body']),
        ], UsualTexts::of(CustomerNoticeKind::Terms));

        $notice = CustomerNotice::query()->firstOrNew(['uuid' => '56000000-0000-4000-8000-000000000001']);

        if (! $notice->exists) {
            $notice->forceFill(['uuid' => '56000000-0000-4000-8000-000000000001'])->fill([
                'kind' => CustomerNoticeKind::Terms, 'audience' => CustomerNoticeAudience::Everybody, 'status' => CustomerNoticeStatus::Sent,
                'texts' => $texts, 'takes_effect_on' => now()->addDays(40), 'started_at' => now()->subDay(), 'finished_at' => now()->subDay(),
            ])->save();
            $notice->deliveries()->create(['account_id' => $account->id, 'user_id' => $user->id, 'email' => $user->email, 'locale' => 'en', 'sent_at' => now()->subDay()]);
        }

        $notice->update(['shown_until' => now()->addDay()]);
    }

    /**
     * The customer API (P74): a token of each kind, and webhooks at an address the page list knows, with something sent to them
     * in every way it can end.
     */
    private function api(Account $account, User $user): void
    {
        ApiToken::query()->where('account_id', $account->id)->delete();

        foreach ([
            ['Website', ['domains:read', 'dns:read', 'dns:write'], ['last_used_at' => now()->subHour(), 'last_used_ip' => '192.0.2.44', 'allowed_ips' => ['192.0.2.0/24'], 'expires_at' => now()->addMonths(6)]],
            ['Bookkeeping', ['billing:read'], ['last_used_at' => now()->subMonths(2), 'last_used_ip' => '192.0.2.45', 'expires_at' => now()->subDay()]],
            ['Everything', array_column(ApiScope::cases(), 'value'), []],
        ] as [$name, $scopes, $state]) {
            // Nobody has these tokens: what is kept is the hash of something thrown away.
            $user->tokens()->make()->forceFill(['account_id' => $account->id, 'name' => $name, 'token' => hash('sha256', Str::random(48)), 'abilities' => $scopes, ...$state])->save();
        }

        $account->webhooks()->delete();
        WebhookEvent::query()->where('account_id', $account->id)->delete();

        foreach ([1 => ['shop.example.com', ['last_delivered_at' => now()->subDay(), 'failing_since' => now()->subHours(20)]], 2 => ['old.example.com', ['enabled' => false, 'switched_off_at' => now()->subDay()]]] as $number => [$host, $state]) {
            $webhook = $account->webhooks()->make()->forceFill([
                'uuid' => sprintf('74000000-0000-4000-8000-%012d', $number), 'created_by' => $user->id, 'url' => "https://{$host}/hooks",
                'events' => array_column(WebhookEventType::choices(), 'value'), 'secret' => Signature::newSecret(), ...$state,
            ]);
            $webhook->save();
        }

        foreach ([
            [WebhookEventType::DomainRegistered, WebhookDeliveryStatus::Delivered, ['attempts' => 1, 'response_status' => 200, 'delivered_at' => now()->subDay()]],
            [WebhookEventType::DnsChanged, WebhookDeliveryStatus::Failed, ['attempts' => 9, 'problem' => WebhookProblem::TIMEOUT]],
            [WebhookEventType::OrderPaid, WebhookDeliveryStatus::Dropped, []],
            [WebhookEventType::DomainExpiring, WebhookDeliveryStatus::Pending, ['attempts' => 3, 'response_status' => 500, 'problem' => WebhookProblem::REFUSED, 'next_attempt_at' => now()->addHour()]],
        ] as [$type, $status, $state]) {
            $event = WebhookEvent::query()->create(['account_id' => $account->id, 'type' => $type, 'payload' => '{}', 'created_at' => now()]);
            $event->deliveries()->create(['webhook_endpoint_id' => $account->webhooks()->orderBy('id')->firstOrFail()->id, 'status' => $status, ...$state]);
        }
    }

    /**
     * The client area (P40): a domain expiring soon with nameservers, a DS record and its holder, a paid order and
     * some account credit, so every client-area page is checked with content on it.
     */
    private function clientArea(Account $account, User $user, Contact $contact, Tld $com): void
    {
        $domain = Domain::query()->updateOrCreate(['name' => 'northname-quality.com'], [
            'account_id' => $account->id,
            'tld_id' => $com->id,
            'unicode_name' => 'northname-quality.com',
            'status' => DomainStatus::Active,
            'registered_at' => now()->subYear(),
            'expires_at' => now()->addDays(30),
            'auto_renew' => true,
            'transfer_lock' => true,
            'whois_privacy' => true,
        ]);

        $domain->nameservers()->delete();

        foreach (array_values(Brand::nameservers()) as $position => $hostname) {
            $domain->nameservers()->create(['hostname' => $hostname, 'position' => $position + 1]);
        }

        // Northname DNS (P41): the domain's zone with the usual records, signed, and its DS record at the registry.
        $key = FakeDnsProvider::keyFor($domain->name);
        $zone = DnsZone::query()->updateOrCreate(['name' => $domain->name], [
            'account_id' => $account->id,
            'domain_id' => $domain->id,
            'provider' => 'powerdns',
            'status' => DnsZoneStatus::Active,
            'version' => 1,
            'published_version' => 1,
            'published_at' => now(),
            'dnssec' => true,
            'dnssec_state' => DnssecState::On,
            'dnssec_since' => now()->subDays(3),
            'dnssec_signed_at' => now()->subDays(4),
            'dnssec_key' => $key->toArray(),
        ]);
        $zone->records()->delete();

        foreach ([
            ['@', DnsRecordType::A, 3600, '192.0.2.10'],
            ['@', DnsRecordType::AAAA, 3600, '2001:db8::10'],
            ['www', DnsRecordType::CNAME, 3600, 'northname-quality.com.'],
            ['@', DnsRecordType::MX, 3600, '10 mail.example.net.'],
            ['@', DnsRecordType::TXT, 3600, '"v=spf1 include:_spf.example.net -all"'],
            ['_dmarc', DnsRecordType::TXT, 3600, '"v=DMARC1; p=reject;"'],
            ['@', DnsRecordType::CAA, 3600, '0 issue "letsencrypt.org"'],
            ['_sip._tcp', DnsRecordType::SRV, 3600, '10 5 5060 sip.example.net.'],
        ] as [$name, $type, $ttl, $content]) {
            $zone->records()->create(['name' => $name, 'type' => $type, 'ttl' => $ttl, 'content' => $content]);
        }

        // DNS history (P64): a few changes, one of them undone, so the history page has something of each kind.
        DnsZoneChange::query()->where('dns_zone_id', $zone->id)->delete();
        $www = new RecordDraft('www', DnsRecordType::CNAME, 3600, 'northname-quality.com.');
        $oldMx = new RecordDraft('@', DnsRecordType::MX, 3600, '10 old-mail.example.net.');
        $newMx = new RecordDraft('@', DnsRecordType::MX, 3600, '10 mail.example.net.');
        DnsHistory::record($zone, $user, DnsChangeKind::RecordAdded, [], [$www]);
        $changed = DnsHistory::record($zone, $user, DnsChangeKind::RecordChanged, [$newMx], [$oldMx]);
        $undo = DnsHistory::record($zone, $user, DnsChangeKind::ChangeUndone, [$oldMx], [$newMx], [], $changed);
        $changed->update(['undone_by_change_id' => $undo->id]);

        // DNS templates (P63): one applied, so the DNS page lists it with its undo button.
        $verification = ['name' => '@', 'type' => 'TXT', 'ttl' => 3600, 'content' => '"google-site-verification=quality-check"'];
        $zone->records()->create(['name' => '@', 'type' => DnsRecordType::TXT, 'ttl' => 3600, 'content' => $verification['content']]);
        DnsTemplateApplication::query()->where('dns_zone_id', $zone->id)->delete();
        $applied = DnsHistory::record($zone, $user, DnsChangeKind::TemplateApplied, [], [RecordDraft::fromArray($verification) ?? $www], ['service' => 'Google Search Console']);
        DnsTemplateApplication::create([
            'dns_zone_id' => $zone->id,
            'dns_zone_change_id' => $applied->id,
            'user_id' => $user->id,
            'source' => Template::BUILT_IN,
            'provider_id' => Brand::domain(),
            'service_id' => 'google-search-console',
            'service_name' => 'Google Search Console',
            'host' => '',
            'variables' => ['verification' => 'quality-check'],
            'added' => [$verification],
            'removed' => [],
        ]);

        // Domain Connect (P63): an approved template of a made-up service, so the consent page has changes to show.
        $template = (string) json_encode([
            'providerId' => 'quality.example',
            'providerName' => 'Quality Example',
            'serviceId' => 'website',
            'serviceName' => 'Quality Website',
            'version' => 1,
            'description' => 'A template for the quality checks.',
            'syncRedirectDomain' => 'quality.example',
            'warnPhishing' => true,
            'records' => [
                ['type' => 'A', 'host' => '@', 'pointsTo' => '%ip%', 'ttl' => 3600],
                ['type' => 'TXT', 'host' => '@', 'data' => 'quality-verification=%code%', 'ttl' => 3600],
            ],
        ], JSON_UNESCAPED_SLASHES);
        DomainConnectTemplate::query()->updateOrCreate(['provider_id' => 'quality.example', 'service_id' => 'website'], [
            'version' => 1,
            'template' => $template,
            'sha256' => hash('sha256', $template),
            'status' => DomainConnectTemplateStatus::Approved,
            'approved_at' => now(),
        ]);

        $domain->dsRecords()->delete();
        $domain->dsRecords()->create($key->ds->toArray());

        // Domain health (P64): a check that found something of each weight, for the health panel and the badges.
        DomainHealthCheck::query()->updateOrCreate(['domain_id' => $domain->id], [
            'status' => HealthSeverity::Warn,
            'findings' => array_map(fn (Finding $finding): array => $finding->toArray(), [
                Finding::of('delegation.ok', HealthSeverity::Ok, ['nameservers' => array_values(Brand::nameservers())]),
                Finding::of('nameservers.ok', HealthSeverity::Ok, ['count' => 2]),
                Finding::of('dnssec.ok', HealthSeverity::Ok),
                Finding::of('web.ok', HealthSeverity::Ok),
                Finding::of('tls.expiring', HealthSeverity::Warn, ['host' => 'northname-quality.com', 'date' => now()->addDays(9)->toDateString(), 'days' => 9]),
                Finding::of('tls.none', HealthSeverity::Warn, ['host' => 'www.northname-quality.com']),
                Finding::of('mail.dmarc_invalid', HealthSeverity::Warn),
                Finding::of('expiry.soon', HealthSeverity::Warn, ['date' => now()->addDays(30)->toDateString(), 'days' => 30]),
            ]),
            'checked_at' => now()->subHour(),
            'duration_ms' => 2400,
            'requested_at' => null,
        ]);

        $domain->contacts()->syncWithPivotValues([$contact->id], ['role' => DomainContactRole::Registrant->value]);

        // Web forwarding (P61): a name that is forwarded, and a second domain whose visitors see that it is for sale.
        WebForward::query()->updateOrCreate(['domain_id' => $domain->id, 'name' => 'shop'], [
            'host' => 'shop.northname-quality.com',
            'target' => 'https://www.example.com/shop',
            'permanent' => true,
            'keep_path' => true,
        ]);
        DnsHistory::record($zone, $user, DnsChangeKind::ForwardingOn, [new RecordDraft('shop', DnsRecordType::A, 3600, '192.0.2.20')], [], [
            'hosts' => 'shop.northname-quality.com',
            'target' => 'https://www.example.com/shop',
        ], forwardsAfter: [new ForwardDraft('shop', 'https://www.example.com/shop', true, true)]);

        // Email forwarding (P62): an address that works beside a mailbox that hasn't answered, one that gets nothing but
        // spam and one that is off, and what became of the messages.
        $mailboxes = [];

        foreach ([
            'anna@example.org' => ['confirmed_at' => now()->subMonth()],
            'ben@example.org' => ['confirmed_at' => null],
            'carl@example.org' => ['confirmed_at' => now()->subMonth(), 'paused_at' => now()->subDay(), 'pause_reason' => MailPauseReason::Bounces, 'pause_detail' => 'smtp; 550 5.1.1 The email account that you tried to reach does not exist'],
        ] as $address => $state) {
            $mailboxes[$address] = MailDestination::query()->updateOrCreate(['account_id' => $account->id, 'address' => $address], ['locale' => 'en', 'asked_at' => now()->subMonth(), ...$state]);
        }

        foreach ([
            ['info', ['anna@example.org', 'ben@example.org'], []],
            ['sales', ['carl@example.org'], ['enabled' => false]],
            ['*', ['anna@example.org'], ['paused_at' => now()->subHour(), 'pause_reason' => MailPauseReason::Spam]],
        ] as [$name, $addresses, $state]) {
            $alias = MailAlias::query()->updateOrCreate(['domain_id' => $domain->id, 'local_part' => $name], $state);

            foreach ($addresses as $address) {
                MailRoute::query()->firstOrCreate(['mail_alias_id' => $alias->id, 'mail_destination_id' => $mailboxes[$address]->id]);
            }

            foreach ([MailVerdict::Forwarded, MailVerdict::Marked, MailVerdict::Refused, MailVerdict::Bounced] as $hours => $verdict) {
                MailForwardEvent::query()->updateOrCreate(['event_id' => "quality-{$alias->id}-{$verdict->value}"], [
                    'domain_id' => $domain->id,
                    'mail_alias_id' => $alias->id,
                    'mail_destination_id' => $verdict === MailVerdict::Refused ? null : $mailboxes[$addresses[0]]->id,
                    'recipient' => str_replace('*', 'anything', $name).'@northname-quality.com',
                    'sender_domain' => 'newsletter.example.net',
                    'verdict' => $verdict,
                    'detail' => $verdict === MailVerdict::Forwarded ? null : 'Spam score 14.2',
                    'at' => now()->subHours($hours),
                ]);
            }
        }

        $forSale = Domain::query()->updateOrCreate(['name' => 'northname-quality-sale.com'], [
            'account_id' => $account->id,
            'tld_id' => $com->id,
            'unicode_name' => 'northname-quality-sale.com',
            'status' => DomainStatus::Active,
            'registered_at' => now()->subYear(),
            'expires_at' => now()->addMonths(9),
            'auto_renew' => true,
            'transfer_lock' => true,
            'whois_privacy' => false,
            'parked_page' => true,
            'for_sale' => true,
        ]);
        $forSale->contacts()->syncWithPivotValues([$contact->id], ['role' => DomainContactRole::Registrant->value]);
        $forSale->nameservers()->delete();

        // Our page is shown, and its form open, while the domain is on our nameservers and has no website.
        foreach (array_values(Brand::nameservers()) as $position => $hostname) {
            $forSale->nameservers()->create(['hostname' => $hostname, 'position' => $position + 1]);
        }

        DnsZone::query()->updateOrCreate(['name' => $forSale->name], [
            'account_id' => $account->id,
            'domain_id' => $forSale->id,
            'provider' => 'powerdns',
            'status' => DnsZoneStatus::Active,
            'version' => 1,
            'published_version' => 1,
            'published_at' => now(),
        ])->records()->delete();

        // Renewals and expiry (P42): a domain in redemption, so the restore form is checked too.
        $lapsed = Domain::query()->updateOrCreate(['name' => 'northname-quality-lapsed.com'], [
            'account_id' => $account->id,
            'tld_id' => $com->id,
            'unicode_name' => 'northname-quality-lapsed.com',
            'status' => DomainStatus::Redemption,
            'registered_at' => now()->subYears(2),
            'expires_at' => now()->subDays(40),
            'auto_renew' => true,
            'transfer_lock' => true,
        ]);
        $lapsed->contacts()->syncWithPivotValues([$contact->id], ['role' => DomainContactRole::Registrant->value]);

        if (! $account->orders()->exists()) {
            $order = Order::create([
                'account_id' => $account->id,
                'user_id' => $user->id,
                'contact_id' => $contact->id,
                'status' => OrderStatus::Completed,
                'currency' => 'EUR',
                'subtotal_cents' => 1199,
                'vat_cents' => 0,
                'total_cents' => 1199,
                'placed_at' => now()->subYear(),
                'paid_at' => now()->subYear(),
            ]);

            $order->items()->create([
                'type' => OrderItemType::Register,
                'tld_id' => $com->id,
                'domain_id' => $domain->id,
                'domain_name' => $domain->name,
                'years' => 1,
                'amount_cents' => 1199,
                'cost_cents' => 900,
                'status' => OrderItemStatus::Completed,
            ]);
        }

        if (! $account->ledgerEntries()->exists()) {
            app(Ledger::class)->credit($account, 2500, LedgerEntryType::Adjustment, 'Credit for the quality checks');
        }

        // Support (P58): a request about the domain with our answer, for the list and the conversation.
        if (! SupportTicket::query()->where('account_id', $account->id)->exists()) {
            $ticket = SupportTicket::create([
                'channel' => SupportChannel::Web,
                'account_id' => $account->id,
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'locale' => 'en',
                'subject' => 'Pointing northname-quality.com to a new web host',
                'domain_id' => $domain->id,
                'domain_name' => $domain->name,
                'status' => SupportTicketStatus::Answered,
                'last_message_at' => now()->subHour(),
            ]);

            SupportMessage::create([
                'support_ticket_id' => $ticket->id,
                'kind' => SupportMessageKind::Customer,
                'channel' => SupportChannel::Web,
                'user_id' => $user->id,
                'body' => "Hello,\nmy site is moving to a new host next week. What do I change?",
            ]);
            SupportMessage::create([
                'support_ticket_id' => $ticket->id,
                'kind' => SupportMessageKind::Staff,
                'channel' => SupportChannel::Web,
                'body' => "Hello,\n\nchange the A and AAAA records on the domain's DNS page to the addresses your new host gives you. The change reaches everyone within an hour.\n\nRegards,\nNorthname",
            ]);
        }

        // Hijack protection (P49): a transfer away waiting to be denied, and a change waiting for the owners.
        TransferAwayRequest::query()->firstOrCreate(
            ['domain_id' => $domain->id, 'reference' => 'QUALITY-1'],
            ['account_id' => $account->id, 'registry_status' => 'waiting', 'status' => TransferAwayStatus::Pending, 'detected_at' => now()->subHour()],
        );

        if (! $account->delayedChanges()->exists()) {
            $account->update(['change_delay' => true]);
            DelayedChange::create([
                'account_id' => $account->id,
                'domain_id' => $domain->id,
                'requested_by' => $user->id,
                'kind' => DelayedChangeKind::Nameservers,
                'payload' => ['nameservers' => [['hostname' => 'ns1.example.net', 'addresses' => []], ['hostname' => 'ns2.example.net', 'addresses' => []]]],
                'status' => DelayedChangeStatus::Waiting,
                'effective_at' => now()->addDay(),
            ]);
        }
    }
}
