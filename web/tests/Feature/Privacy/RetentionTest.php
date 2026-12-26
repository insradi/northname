<?php

use App\Enums\AbuseCategory;
use App\Enums\AbuseReportStatus;
use App\Enums\AccountRecoveryStatus;
use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\DomainContactRole;
use App\Enums\DomainMoveStatus;
use App\Enums\DomainStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\InvitationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\MailVerdict;
use App\Enums\OrderItemType;
use App\Enums\RegistryOperationStatus;
use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEventType;
use App\Models\AbuseReport;
use App\Models\Account;
use App\Models\AccountRecovery;
use App\Models\ApiIdempotencyKey;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\BulkRun;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\CustomerNotice;
use App\Models\DataConfirmation;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\GatewayEvent;
use App\Models\HolderChange;
use App\Models\Invitation;
use App\Models\Invoice;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailLog;
use App\Models\NameWatch;
use App\Models\Order;
use App\Models\OrderAgreement;
use App\Models\RegistryOperation;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\Tld;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Privacy\IpAddress;
use App\Privacy\Retention;
use App\Privacy\RetentionRules;
use App\Privacy\Rules\ForwardedMail;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * P57: every retention rule on seeded data. What is past its time is deleted or anonymised; everything newer, and
 * everything still in use, stays. The privacy policy shows the same rules.
 */

beforeEach(function () {
    Notification::fake();
    // Before 2038: Laravel's sessions table keeps last_activity as a 32-bit timestamp.
    $this->travelTo(CarbonImmutable::parse('2037-06-15 12:00:00'));
});

/**
 * Moves a row's dates into the past, by query: models keep their own timestamps.
 *
 * @param  list<string>  $columns
 */
function backdate(Model $model, CarbonInterface $at, array $columns = ['created_at', 'updated_at']): void
{
    DB::table($model->getTable())->where($model->getKeyName(), $model->getKey())->update(array_fill_keys($columns, $at));
}

it('knows every rule this test covers, in the privacy policy’s order', function () {
    expect(array_map(fn ($rule): string => $rule->key(), RetentionRules::all()))->toBe([
        'closed_accounts', 'sessions', 'carts', 'ended_watches', 'settled_invitations', 'identity_data', 'unused_holders', 'ip_addresses',
        'order_evidence', 'billing_records', 'email_records', 'customer_notices', 'forwarded_mail', 'security_log', 'security_records', 'abuse_reports', 'support_requests',
        'domain_records', 'zone_history', 'api_records', 'web_server_log', 'technical_records', 'backups',
    ]);
});

it('applies every rule to seeded data: what is past its time goes, the rest stays', function () {
    storefrontCatalogue();
    $fi = Tld::query()->where('name', 'fi')->sole();
    $account = Account::factory()->create();

    // closed_accounts: 30 days after closing.
    $gone = User::factory()->create(['closed_at' => now()->subDays(31)]);
    $goneAccount = Account::factory()->create(['name' => 'Vanha Oy', 'vat_id' => 'FI12345678', 'closed_at' => now()->subDays(31)]);
    $goneAccount->users()->attach($gone->id, ['role' => 'owner']);
    $goneHolder = Contact::factory()->for($goneAccount)->create(['registry_data' => ['fi_identity' => '131052-308T']]);
    $recentlyClosed = User::factory()->create(['closed_at' => now()->subDays(5)]);

    // sessions: past their lifetime.
    DB::table('sessions')->insert([
        ['id' => 'old-session', 'payload' => '', 'last_activity' => now()->subHours(3)->getTimestamp()],
        ['id' => 'live-session', 'payload' => '', 'last_activity' => now()->subMinutes(10)->getTimestamp()],
    ]);
    DB::table('password_reset_tokens')->insert([
        ['email' => 'old@example.org', 'token' => 'x', 'created_at' => now()->subHours(2)],
        ['email' => 'new@example.org', 'token' => 'y', 'created_at' => now()->subMinutes(10)],
    ]);

    // carts: 30 days untouched.
    $abandoned = Cart::query()->create(['session_id' => 'abandoned']);
    $item = $abandoned->items()->create(['type' => OrderItemType::Register, 'tld_id' => $fi->id, 'domain_name' => 'vanha.fi', 'years' => 1, 'price_cents' => 1599, 'currency' => 'EUR']);
    backdate($abandoned, now()->subDays(31));
    backdate($item, now()->subDays(31));
    $live = Cart::query()->create(['session_id' => 'live']);

    // ended_watches: 30 days after the watch of a name ended.
    foreach (['kauan-ohi.fi' => now()->subDays(31), 'juuri-ohi.fi' => now()->subDays(29), 'kesken.fi' => null] as $name => $ended) {
        NameWatch::factory()->for($account)->for($fi)->create(['domain' => $name, 'ended_at' => $ended, 'user_id' => null, 'ends_at' => now()]);
    }

    // settled_invitations: 12 months after the credit was given or it came to nothing (P71).
    foreach (['old' => now()->subMonths(13), 'recent' => now()->subMonths(11), 'open' => null] as $settled) {
        Invitation::create([
            'inviter_account_id' => $account->id, 'invited_account_id' => Account::factory()->create()->id, 'inviter_cents' => 500, 'invited_cents' => 500, 'least_order_cents' => 1000,
            'status' => $settled === null ? InvitationStatus::Waiting : InvitationStatus::Paid, 'settled_at' => $settled,
        ]);
    }

    // identity_data: 30 days after the holder's last .fi domain left.
    $leftHolder = Contact::factory()->for($account)->create(['registry_data' => ['fi_identity' => '131052-308T']]);
    $leftDomain = Domain::factory()->for($account)->for($fi)->create(['name' => 'poissa.fi', 'unicode_name' => 'poissa.fi', 'status' => DomainStatus::TransferredOut]);
    $leftDomain->contacts()->attach($leftHolder->id, ['role' => DomainContactRole::Registrant->value]);
    backdate($leftDomain, now()->subDays(31), ['left_at']);
    $heldHolder = Contact::factory()->for($account)->create(['registry_data' => ['fi_identity' => '131052-308T']]);
    Domain::factory()->for($account)->for($fi)->create(['name' => 'pysyy.fi', 'unicode_name' => 'pysyy.fi'])
        ->contacts()->attach($heldHolder->id, ['role' => DomainContactRole::Registrant->value]);
    $organisation = Contact::factory()->organization()->for($account)->create(['registry_data' => ['fi_holder_type' => 1]]);

    foreach ([$leftHolder, $heldHolder, $organisation] as $contact) {
        backdate($contact, now()->subDays(31));
    }

    // unused_holders: a year after the last use, except the saved holder.
    $unused = Contact::factory()->for($account)->create(['first_name' => 'Unohdettu']);
    $saved = Contact::factory()->for($account)->create(['first_name' => 'Tallennettu', 'is_default' => true]);
    backdate($unused, now()->subMonths(13));
    backdate($saved, now()->subMonths(13));

    // ip_addresses: shortened after 12 months.
    DB::table('audit_logs')->insert([
        ['event' => 'test.old', 'ip' => '203.0.113.7', 'user_agent' => 'Firefox', 'created_at' => now()->subMonths(13)],
        ['event' => 'test.recent', 'ip' => '203.0.113.8', 'user_agent' => 'Firefox', 'created_at' => now()->subMonth()],
        // security_log: gone after 3 years.
        ['event' => 'test.ancient', 'ip' => null, 'user_agent' => null, 'created_at' => now()->subYears(3)->subDay()],
    ]);
    $signedIn = User::factory()->create(['last_login_at' => now()->subMonths(13), 'last_login_ip' => '2001:db8:abcd:12::1']);
    $report = AbuseReport::query()->create([
        'source' => 'web', 'category' => AbuseCategory::Spam, 'status' => AbuseReportStatus::New, 'domain_name' => 'example.com',
        'evidence' => 'Spam', 'locale' => 'en', 'ip' => '198.51.100.23', 'respond_by' => now(),
    ]);
    backdate($report, now()->subMonths(13));

    // order_evidence: 3 years after the order.
    $oldOrder = Order::factory()->for($account)->create(['risk_signals' => [['key' => 'k', 'points' => 1, 'detail' => 'd']], 'risk_ip' => '203.0.113.9']);
    $agreement = OrderAgreement::query()->create(['order_id' => $oldOrder->id, 'key' => 'our_terms', 'version' => 'v1', 'url' => 'https://northname.example/en/terms', 'accepted_at' => now()->subYears(4), 'ip_address' => '203.0.113.10']);
    backdate($oldOrder, now()->subYears(4));
    $newOrder = Order::factory()->for($account)->create(['risk_ip' => '203.0.113.11']);

    // billing_records: 10 years after the end of the year.
    $user = User::factory()->create();
    $ancientOrder = Order::factory()->for($account)->create(['user_id' => $user->id]);
    backdate($ancientOrder, CarbonImmutable::parse('2026-06-01'));
    $invoice = fn (string $number, string $issued): Invoice => Invoice::query()->create([
        'account_id' => $account->id, 'series' => 'NN', 'number' => (int) substr($number, -1), 'full_number' => $number,
        'status' => InvoiceStatus::Issued, 'currency' => 'EUR', 'subtotal_cents' => 1599, 'vat_cents' => 0, 'total_cents' => 1599,
        'vat_scheme' => 'none', 'seller' => ['name' => 'Northname'], 'buyer' => ['name' => 'Maija', 'email' => 'maija@example.org', 'country' => 'FI'],
        'locale' => 'fi', 'issued_at' => CarbonImmutable::parse($issued),
    ]);
    $oldInvoice = $invoice('NN-2026-000001', '2026-12-31');
    $keptInvoice = $invoice('NN-2027-000002', '2027-01-02');

    // email_records: 2 years.
    $oldMail = MailLog::query()->create(['recipient' => 'old@example.org', 'subject' => 'Old', 'status' => 'sent']);
    backdate($oldMail, now()->subMonths(25), ['created_at']);
    $newMail = MailLog::query()->create(['recipient' => 'new@example.org', 'subject' => 'New', 'status' => 'sent']);
    UndeliverableEmail::query()->create(['address' => 'bounced@example.org', 'reason' => 'bounce', 'first_seen_at' => now()->subMonths(26), 'last_seen_at' => now()->subMonths(25)]);

    // customer_notices: who was told, 3 years. What was said stays.
    $notice = CustomerNotice::create(['kind' => CustomerNoticeKind::Terms, 'audience' => CustomerNoticeAudience::Everybody, 'texts' => ['en' => ['subject' => 'Terms', 'body' => 'x']]]);

    foreach (['ennen@example.org' => 37, 'nyt@example.org' => 35] as $address => $months) {
        backdate($notice->deliveries()->create(['account_id' => $account->id, 'email' => $address, 'locale' => 'fi', 'sent_at' => now()->subMonths($months)]), now()->subMonths($months));
    }

    // security_records: 2 years after they ended; a waiting one stays.
    $recovery = fn (AccountRecoveryStatus $status): AccountRecovery => AccountRecovery::query()->create([
        'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'identity_checks' => ['holder'], 'status' => $status, 'completes_at' => now()->subYears(3),
    ]);
    $finishedRecovery = $recovery(AccountRecoveryStatus::Completed);
    $waitingRecovery = $recovery(AccountRecoveryStatus::Waiting);
    backdate($finishedRecovery, now()->subMonths(25));
    backdate($waitingRecovery, now()->subMonths(25));

    // abuse_reports: 2 years after closing.
    $closedReport = fn (CarbonImmutable $closed): AbuseReport => AbuseReport::query()->create([
        'source' => 'web', 'category' => AbuseCategory::Phishing, 'status' => AbuseReportStatus::Closed, 'domain_name' => 'example.net',
        'evidence' => 'Phishing', 'reporter_email' => 'reporter@example.org', 'locale' => 'en', 'respond_by' => $closed, 'closed_at' => $closed,
    ]);
    $oldReport = $closedReport(now()->subMonths(25)->toImmutable());
    $newReport = $closedReport(now()->subMonth()->toImmutable());

    // support_requests: 3 years after closing, messages and all; an open one stays however old. The address a web
    // request came from is shortened after 12 months (ip_addresses).
    $supportRequest = fn (SupportTicketStatus $status, ?CarbonImmutable $closed): SupportTicket => SupportTicket::query()->create([
        'channel' => SupportChannel::Web, 'name' => 'Maija', 'email' => 'maija@example.org', 'subject' => 'Help',
        'status' => $status, 'closed_at' => $closed, 'ip' => '203.0.113.12',
    ]);
    $oldRequest = $supportRequest(SupportTicketStatus::Closed, now()->subMonths(37)->toImmutable());
    SupportMessage::query()->create(['support_ticket_id' => $oldRequest->id, 'kind' => SupportMessageKind::Customer, 'channel' => SupportChannel::Web, 'body' => 'Old question']);
    $newRequest = $supportRequest(SupportTicketStatus::Closed, now()->subMonth()->toImmutable());
    $openRequest = $supportRequest(SupportTicketStatus::Open, null);

    foreach ([$oldRequest, $newRequest, $openRequest] as $request) {
        backdate($request, now()->subMonths(40));
    }

    // domain_records: 3 years.
    $operation = RegistryOperation::factory()->create(['status' => RegistryOperationStatus::Succeeded]);
    backdate($operation, now()->subMonths(37));
    $oldCheck = DataConfirmation::query()->create(['account_id' => $account->id, 'sent_at' => now()->subMonths(37), 'contact_ids' => [], 'shown' => []]);
    $newCheck = DataConfirmation::query()->create(['account_id' => $account->id, 'sent_at' => now()->subMonth(), 'contact_ids' => [], 'shown' => []]);

    // Who gave a domain to whom (P66) is part of its history too, once it is over; an offer that came to nothing, and what was
    // done to many domains at once, are technical_records (90 days, a choice nothing was done with 7).
    $move = fn (DomainMoveStatus $status, CarbonInterface $ended): DomainMove => DomainMove::query()->create(['from_account_id' => $account->id, 'to_email' => 'saaja@example.org', 'status' => $status, 'ended_at' => $ended]);
    $move(DomainMoveStatus::Accepted, now()->subMonths(37))->items()->create(['domain_name' => 'pysyy.fi']);
    $move(DomainMoveStatus::Declined, now()->subDays(91));
    $keptMoves = [$move(DomainMoveStatus::Accepted, now()->subMonths(35)), $move(DomainMoveStatus::Expired, now()->subDays(89))];
    $holderChange = fn (HolderChangeStatus $status, ?CarbonInterface $ended): HolderChange => HolderChange::query()->create([
        'domain_id' => $leftDomain->id, 'account_id' => $account->id, 'contact_id' => $saved->id, 'status' => $status, 'ended_at' => $ended,
    ]);
    $holderChange(HolderChangeStatus::Done, now()->subMonths(37));
    $keptChanges = [$holderChange(HolderChangeStatus::Failed, now()->subMonths(35)), $holderChange(HolderChangeStatus::NeedsKey, null)];
    $run = fn (BulkRunStatus $status, ?CarbonInterface $finished, int $days): BulkRun => tap(BulkRun::query()->create(['account_id' => $account->id, 'action' => BulkAction::Lock, 'status' => $status, 'finished_at' => $finished]), fn (BulkRun $created) => backdate($created, now()->subDays($days)));
    $run(BulkRunStatus::Draft, null, 8)->items()->create(['domain_name' => 'pysyy.fi']);
    $run(BulkRunStatus::Finished, now()->subDays(91), 91);
    $keptRuns = [$run(BulkRunStatus::Draft, null, 6), $run(BulkRunStatus::Finished, now()->subDays(89), 91), $run(BulkRunStatus::Held, null, 200)];

    // zone_history: 12 months, also for where a domain that has left sent its visitors.
    $longGone = Domain::factory()->for($account)->for($fi)->create(['name' => 'kauan-poissa.fi', 'unicode_name' => 'kauan-poissa.fi', 'status' => DomainStatus::TransferredOut]);
    backdate($longGone, now()->subMonths(13), ['left_at']);

    foreach ([$longGone, $leftDomain] as $domain) {
        $domain->webForwards()->create(['name' => '@', 'host' => $domain->name, 'target' => 'https://example.org', 'permanent' => true, 'keep_path' => true]);
    }

    // forwarded_mail: the log for 30 days, a domain that has left with its addresses, and a mailbox nothing goes to.
    $stayed = Domain::query()->where('name', 'pysyy.fi')->sole();
    $mailbox = fn (string $address): MailDestination => MailDestination::query()->create(['account_id' => $account->id, 'address' => $address, 'locale' => 'fi']);

    foreach ([[$leftDomain, $mailbox('poissa@example.org')], [$stayed, $mailbox('luettu@example.org')]] as [$domain, $destination]) {
        $alias = $domain->mailAliases()->create(['local_part' => 'info']);
        $alias->routes()->create(['mail_destination_id' => $destination->id]);

        foreach ([31, 29] as $days) {
            MailForwardEvent::query()->create(['event_id' => "{$domain->name}-{$days}", 'domain_id' => $domain->id, 'mail_alias_id' => $alias->id, 'recipient' => "info@{$domain->name}", 'sender_domain' => 'example.net', 'verdict' => MailVerdict::Forwarded, 'at' => now()->subDays($days)]);
        }

        backdate($destination, now()->subDays(31));
    }

    backdate($mailbox('unohdettu@example.org'), now()->subDays(31));
    $mailbox('uusi@example.org');

    $zone = DB::table('dns_zones')->insertGetId(['account_id' => $account->id, 'name' => 'vanha.com', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('dns_zone_changes')->insert([
        'uuid' => (string) Str::uuid(), 'dns_zone_id' => $zone, 'kind' => 'record_added', 'before' => '[]', 'after' => '[]',
        'created_at' => now()->subMonths(13), 'updated_at' => now()->subMonths(13),
    ]);

    // api_records: 30 days, and a day for the answers kept for repeated calls. A token's addresses go like any others.
    $tokens = [];

    foreach (['paattynyt' => ['expires_at' => now()->subDays(31)], 'juuri-paattynyt' => ['expires_at' => now()->subDays(29)], 'voimassa' => []] as $name => $attributes) {
        $tokens[$name] = $user->tokens()->make()->forceFill($attributes + ['account_id' => $account->id, 'name' => $name, 'token' => hash('sha256', $name), 'abilities' => ['domains:read']]);
        $tokens[$name]->save();
    }

    $tokens['voimassa']->forceFill([
        'last_used_ip' => '203.0.113.80', 'last_used_at' => now()->subMonths(13), 'created_at' => now()->subYears(2),
        'addresses' => [['address' => '203.0.113.81', 'seen' => now()->subMonth()->toDateString()], ['address' => '203.0.113.80', 'seen' => now()->subMonths(13)->toDateString()]],
    ])->save();
    $webhook = $account->webhooks()->create(['url' => 'https://shop.example.com/', 'events' => ['order.paid'], 'secret' => 'whsec_x']);

    foreach ([31, 29] as $days) {
        $told = WebhookEvent::query()->create(['account_id' => $account->id, 'type' => WebhookEventType::OrderPaid, 'payload' => "{$days}", 'created_at' => now()->subDays($days)]);
        $told->deliveries()->create(['webhook_endpoint_id' => $webhook->id, 'status' => WebhookDeliveryStatus::Delivered]);
    }

    foreach ([25, 23] as $hours) {
        ApiIdempotencyKey::query()->create(['account_id' => $account->id, 'key_hash' => hash('sha256', "{$hours}"), 'fingerprint' => str_repeat('0', 64), 'created_at' => now()->subHours($hours)]);
    }

    // technical_records: 90 days.
    $event = GatewayEvent::query()->create(['gateway' => 'paypal', 'event_id' => 'WH-1', 'type' => 'PAYMENT.CAPTURE.COMPLETED', 'outcome' => 'processed']);
    backdate($event, now()->subDays(91));
    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => '{}',
        'created_at' => now()->subDays(91), 'updated_at' => now()->subDays(91),
    ]);
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(91)]);

    $this->artisan('retention:apply')->assertSuccessful();

    // closed_accounts
    $goneHolder = Contact::withTrashed()->findOrFail($goneHolder->id);
    expect($gone->refresh()->email)->toBe("deleted-{$gone->id}@anonymised.invalid")
        ->and($gone->name)->toBe('Deleted user')
        ->and($gone->anonymised_at)->not->toBeNull()
        ->and($goneAccount->refresh()->name)->toBe('Closed account')
        ->and($goneAccount->getAttribute('vat_id'))->toBeNull()
        ->and($goneHolder->trashed())->toBeTrue()
        ->and($goneHolder->email)->not->toContain('example')
        ->and($goneHolder->getAttribute('registry_data'))->toBeNull()
        ->and($recentlyClosed->refresh()->anonymised_at)->toBeNull();

    // sessions
    expect(DB::table('sessions')->pluck('id')->all())->toBe(['live-session'])
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['new@example.org']);

    // carts
    expect(Cart::query()->pluck('id')->all())->toBe([$live->id]);

    // ended_watches
    expect(NameWatch::query()->orderBy('id')->pluck('domain')->all())->toBe(['juuri-ohi.fi', 'kesken.fi']);

    // settled_invitations
    expect(Invitation::query()->orderBy('id')->get()->map(fn (Invitation $invitation): string => $invitation->status->value)->all())->toBe(['paid', 'waiting']);

    // identity_data
    expect($leftHolder->refresh()->getAttribute('registry_data'))->toBeNull()
        ->and($heldHolder->refresh()->getAttribute('registry_data'))->toBe(['fi_identity' => '131052-308T'])
        ->and($organisation->refresh()->getAttribute('registry_data'))->toBe(['fi_holder_type' => 1]);

    // unused_holders
    expect(Contact::withTrashed()->findOrFail($unused->id)->trashed())->toBeTrue()
        ->and(Contact::withTrashed()->findOrFail($unused->id)->first_name)->toBe('Deleted')
        ->and($saved->refresh()->first_name)->toBe('Tallennettu')
        ->and($leftHolder->trashed())->toBeFalse();

    // ip_addresses and security_log
    $old = DB::table('audit_logs')->where('event', 'test.old')->first();

    expect($old?->ip)->toBe('203.0.113.0/24')
        ->and($old?->user_agent)->toBeNull()
        ->and(DB::table('audit_logs')->where('event', 'test.recent')->value('ip'))->toBe('203.0.113.8')
        ->and(DB::table('audit_logs')->where('event', 'test.ancient')->exists())->toBeFalse()
        ->and($signedIn->refresh()->getAttribute('last_login_ip'))->toBe('2001:db8:abcd::/48')
        ->and($report->refresh()->getAttribute('ip'))->toBe('198.51.100.0/24');

    // order_evidence
    expect($agreement->refresh()->getAttribute('ip_address'))->toBe('203.0.113.0/24')
        ->and($oldOrder->refresh()->risk_signals)->toBeNull()
        ->and($oldOrder->risk_ip)->toBeNull()
        ->and($newOrder->refresh()->risk_ip)->toBe('203.0.113.11');

    // customer_notices
    expect($notice->deliveries()->pluck('email')->all())->toBe(['nyt@example.org']);

    // billing_records
    expect($oldInvoice->refresh()->getAttribute('buyer'))->toBe(['anonymised' => true, 'country' => 'FI'])
        ->and($keptInvoice->refresh()->getAttribute('buyer'))->toBe(['name' => 'Maija', 'email' => 'maija@example.org', 'country' => 'FI'])
        ->and($ancientOrder->refresh()->getAttribute('user_id'))->toBeNull();

    // email_records
    expect(MailLog::query()->pluck('id')->all())->toBe([$newMail->id])
        ->and(UndeliverableEmail::query()->count())->toBe(0);

    // security_records
    expect(AccountRecovery::query()->pluck('id')->all())->toBe([$waitingRecovery->id]);

    // abuse_reports
    expect(AbuseReport::query()->whereKey($oldReport->id)->exists())->toBeFalse()
        ->and(AbuseReport::query()->whereKey($newReport->id)->exists())->toBeTrue();

    // support_requests, and their addresses
    expect(SupportTicket::query()->whereKey($oldRequest->id)->exists())->toBeFalse()
        ->and(SupportMessage::query()->where('support_ticket_id', $oldRequest->id)->exists())->toBeFalse()
        ->and($newRequest->refresh()->getAttribute('ip'))->toBe('203.0.113.0/24')
        ->and($openRequest->refresh()->status)->toBe(SupportTicketStatus::Open);

    // domain_records
    expect(RegistryOperation::query()->whereKey($operation->id)->exists())->toBeFalse()
        ->and(DataConfirmation::query()->pluck('id')->all())->toBe([$newCheck->id])
        ->and(DataConfirmation::query()->whereKey($oldCheck->id)->exists())->toBeFalse();

    // Moves, changes of holder and bulk runs
    expect(DomainMove::query()->pluck('id')->all())->toBe(array_column($keptMoves, 'id'))
        ->and(HolderChange::query()->pluck('id')->all())->toBe(array_column($keptChanges, 'id'))
        ->and(BulkRun::query()->pluck('id')->all())->toBe(array_column($keptRuns, 'id'))
        ->and(DB::table('domain_move_items')->count() + DB::table('bulk_run_items')->count())->toBe(0);

    // zone_history
    expect(DB::table('dns_zone_changes')->count())->toBe(0)
        ->and(DB::table('web_forwards')->pluck('host')->all())->toBe(['poissa.fi']);

    // forwarded_mail
    expect(MailForwardEvent::query()->pluck('event_id')->sort()->values()->all())->toBe(['poissa.fi-29', 'pysyy.fi-29'])
        ->and(DB::table('mail_aliases')->pluck('domain_id')->all())->toBe([$stayed->id])
        ->and(MailDestination::query()->pluck('address')->sort()->values()->all())->toBe(['luettu@example.org', 'uusi@example.org']);

    // api_records, and where tokens were used from
    expect(ApiToken::query()->orderBy('id')->pluck('name')->all())->toBe(['juuri-paattynyt', 'voimassa'])
        ->and($tokens['voimassa']->refresh()->last_used_ip)->toBe('203.0.113.0/24')
        ->and(array_column($tokens['voimassa']->addresses, 'address'))->toBe(['203.0.113.81'])
        ->and(WebhookEvent::query()->pluck('payload')->all())->toBe(['29'])
        ->and(DB::table('webhook_deliveries')->count())->toBe(1)
        ->and(ApiIdempotencyKey::query()->pluck('key_hash')->all())->toBe([hash('sha256', '23')]);

    // technical_records
    expect(GatewayEvent::query()->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // The run is logged with its counts, and nothing is left for a second run.
    $log = AuditLog::query()->where('event', 'retention.applied')->sole();

    expect($log->getAttribute('context'))->toMatchArray(['closed_accounts' => 2, 'carts' => 1, 'identity_data' => 1, 'unused_holders' => 1])
        ->and(app(Retention::class)->apply())->each->toBe(0);
});

it('shows what would change without changing anything in a dry run', function () {
    $cart = Cart::query()->create(['session_id' => 'abandoned']);
    backdate($cart, now()->subDays(31));

    $this->artisan('retention:apply --dry-run')->expectsOutputToContain('Dry run: 1 record(s) would be deleted or anonymised.')->assertSuccessful();

    expect(Cart::query()->whereKey($cart->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'retention.applied')->exists())->toBeFalse();
});

it('shortens IPv4 and IPv6 addresses to their network, once', function () {
    expect(IpAddress::shorten('203.0.113.77'))->toBe('203.0.113.0/24')
        ->and(IpAddress::shorten('2001:db8:abcd:12:3456::1'))->toBe('2001:db8:abcd::/48')
        ->and(IpAddress::shorten('203.0.113.0/24'))->toBe('203.0.113.0/24')
        ->and(IpAddress::shorten('not an address'))->toBeNull();
});

it('lists every rule in the privacy policy, in each language, from the same rules the nightly run applies', function (string $locale) {
    // Email forwarding is only there where a service box can do it.
    withServiceBox(false);
    Locales::apply($locale);
    $this->get("/{$locale}/privacy")->assertOk()->assertDontSee((new ForwardedMail)->data());
    withServiceBox();
    $page = $this->get("/{$locale}/privacy")->assertOk();

    Locales::apply($locale);

    foreach (RetentionRules::all() as $rule) {
        $page->assertSee($rule->data())->assertSee($rule->period())->assertSee($rule->reason());
    }
})->with(['en', 'fi', 'sv']);
