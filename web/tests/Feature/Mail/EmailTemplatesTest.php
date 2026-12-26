<?php

use App\Enums\AbuseCategory;
use App\Enums\AbuseOutcome;
use App\Enums\AccountRecoveryStatus;
use App\Enums\AccountRole;
use App\Enums\ApiScope;
use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\DomainContactRole;
use App\Enums\DomainMoveStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\MailPauseReason;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketStatus;
use App\Enums\WatchNews;
use App\Models\Account;
use App\Models\AccountRecovery;
use App\Models\BulkRun;
use App\Models\Contact;
use App\Models\CustomerNotice;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\HolderChange;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\PromoCode;
use App\Models\Refund;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\Tld;
use App\Models\User;
use App\Notices\UsualTexts;
use App\Notifications\AbuseReportClosed;
use App\Notifications\AbuseReportedToHolder;
use App\Notifications\AbuseReportReceived;
use App\Notifications\AccountClosed;
use App\Notifications\AccountRecoveryCancelled;
use App\Notifications\AccountRecoveryStarted;
use App\Notifications\AddedToAccount;
use App\Notifications\ChangeDelayed;
use App\Notifications\ConfirmForwarding;
use App\Notifications\ConfirmYourDetails;
use App\Notifications\CreditWithdrawn;
use App\Notifications\CustomerNoticeEmail;
use App\Notifications\DelayedChangeClosed;
use App\Notifications\DomainExpiryNotice;
use App\Notifications\DomainMoveNews;
use App\Notifications\DomainReady;
use App\Notifications\DomainRequestFailed;
use App\Notifications\DomainsOffered;
use App\Notifications\DomainSuspensionChanged;
use App\Notifications\ForwardingPaused;
use App\Notifications\HolderChangeNews;
use App\Notifications\HolderMadePublic;
use App\Notifications\HolderOfMovedDomains;
use App\Notifications\InvitationRewarded;
use App\Notifications\MessageToOwner;
use App\Notifications\NewSignIn;
use App\Notifications\OrderExpired;
use App\Notifications\OrderFinished;
use App\Notifications\OrderItemRefunded;
use App\Notifications\OrderPlaced;
use App\Notifications\OrderRejected;
use App\Notifications\PaymentCredited;
use App\Notifications\PaymentPartlyReceived;
use App\Notifications\PaymentReceived;
use App\Notifications\PaymentRefunded;
use App\Notifications\RefundedToCredit;
use App\Notifications\SecurityAlert;
use App\Notifications\SupportRequestAnswered;
use App\Notifications\SupportRequestReceived;
use App\Notifications\TestEmail;
use App\Notifications\VerifyHolderEmail;
use App\Notifications\WatchedNameNews;
use App\Notifications\WatchesEnding;
use App\Notifications\WebhookSwitchedOff;
use App\Notifications\WithdrawalReceived;
use App\Portfolio\HolderChanges;
use App\Renewals\NoticeKind;
use App\Security\SecurityAlerts;
use App\Settings\SettingsRepository;
use App\Support\Brand;
use App\Support\Localization\TranslationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;

/*
 * P44: every email the app sends renders in English, Finnish and Swedish, in the Northname layout, with nothing left
 * in English in the other two and no placeholder left unfilled. A new notification fails here until it has a sample.
 */

/**
 * A sample of every email, in each of its shapes: class => list of [notification, recipient].
 *
 * @return array<class-string, list<array{0: Notification, 1: object}>>
 */
function emailSamples(): array
{
    storefrontCatalogue();

    $customer = User::factory()->create(['name' => 'Maija Meikäläinen']);
    $colleague = User::factory()->create(['name' => 'Olli Omistaja']);
    $account = Account::factory()->create(['name' => 'Meikäläinen Oy']);
    $account->users()->attach($customer->id, ['role' => AccountRole::Owner->value]);
    $account->users()->attach($colleague->id, ['role' => AccountRole::Owner->value]);
    $com = Tld::query()->where('name', 'com')->sole();
    $com->update(['supports_privacy' => true]);
    $domain = Domain::factory()->for($account)->for($com)->create(['name' => 'esimerkki.com', 'unicode_name' => 'esimerkki.com']);
    $holder = (new AnonymousNotifiable)->route('mail', 'haltija@example.org');

    // An order waiting to be paid with PayPal, a renewal paid from credit, and a credit top-up.
    // Its holder will be public (P67), which the confirmation says.
    $pending = Order::factory()->for($account)->create(['user_id' => $customer->id, 'whois_privacy' => false, 'subtotal_cents' => 1199, 'total_cents' => 1199, 'expires_at' => now()->addDay()]);
    $item = OrderItem::factory()->for($pending)->for($com)->create(['domain_name' => 'esimerkki.com', 'amount_cents' => 1199]);
    $request = PaymentRequest::create([
        'account_id' => $account->id,
        'order_id' => $pending->id,
        'gateway' => PaymentGateway::PayPal,
        'status' => PaymentRequestStatus::Open,
        'amount_cents' => 1199,
        'expires_at' => now()->addDay(),
    ]);
    $renewal = Order::factory()->for($account)->create(['user_id' => $customer->id, 'status' => OrderStatus::Paid, 'subtotal_cents' => 1199, 'total_cents' => 1199, 'paid_at' => now()]);
    OrderItem::factory()->for($renewal)->for($com)->create(['type' => OrderItemType::Renew, 'domain_id' => $domain->id, 'domain_name' => 'esimerkki.com', 'amount_cents' => 1199]);
    $topUp = Order::factory()->for($account)->create(['user_id' => $customer->id, 'subtotal_cents' => 5000, 'total_cents' => 5000, 'expires_at' => now()->addDay()]);
    OrderItem::factory()->for($topUp)->create(['type' => OrderItemType::CreditTopUp, 'tld_id' => null, 'domain_name' => null, 'years' => null, 'amount_cents' => 5000]);

    $payment = Payment::factory()->for($account)->create(['gateway' => PaymentGateway::PayPal, 'amount_cents' => 1199]);
    $refund = fn (RefundMethod $method, RefundStatus $status, ?Payment $paid = null): Refund => Refund::create([
        'account_id' => $account->id,
        'payment_id' => $paid?->id,
        'method' => $method,
        'status' => $status,
        'amount_cents' => 1199,
        'currency' => 'EUR',
        'reason' => 'Sample',
    ]);

    $change = DelayedChange::create([
        'account_id' => $account->id,
        'domain_id' => $domain->id,
        'requested_by' => $colleague->id,
        'kind' => DelayedChangeKind::Nameservers,
        'payload' => ['nameservers' => [['hostname' => 'ns1.example.net'], ['hostname' => 'ns2.example.net']]],
        'status' => DelayedChangeStatus::Waiting,
        'effective_at' => now()->addDay(),
    ]);
    $recovery = AccountRecovery::create([
        'user_id' => $customer->id,
        'identity_checks' => ['holder'],
        'status' => AccountRecoveryStatus::Waiting,
        'completes_at' => now()->addDays(3),
    ]);

    $facts = [
        'domain' => 'esimerkki.com',
        'expires_at' => now()->addDays(30)->toDateString(),
        'renew_cents' => 1199,
        'restore_cents' => 9199,
        'credit_cents' => 500,
        'auto_renew' => true,
        'auto_renew_from' => now()->addDays(16)->toDateString(),
        'renew_by' => now()->addDays(60)->toDateString(),
        'restore_by' => now()->addDays(90)->toDateString(),
        'kept_until' => now()->addDays(7)->toDateString(),
        'methods' => [PaymentGateway::PayPal->value, PaymentGateway::BankTransfer->value],
        'charged_cents' => 1199,
        'credit_after_cents' => 3000,
    ];
    $details = [
        'by' => 'Olli Omistaja',
        'ip' => '203.0.113.7',
        'before' => ['ns1.old-host.example', 'ns2.old-host.example'],
        'after' => ['ns1.example.net', 'ns2.example.net'],
        'source' => 'registry',
        'user' => 'Maija Meikäläinen',
        'email' => 'maija@example.org',
        'at' => now()->toIso8601String(),
    ];
    $alerts = [
        SecurityAlerts::TRANSFER_CODE_SHOWN, SecurityAlerts::TRANSFER_AWAY_REQUESTED, SecurityAlerts::TRANSFER_AWAY_DENIED,
        SecurityAlerts::TRANSFERRED_AWAY, SecurityAlerts::REGISTRANT_CHANGED, SecurityAlerts::NAMESERVERS_CHANGED,
        SecurityAlerts::TWO_FACTOR_DISABLED,
    ];
    $notices = [
        NoticeKind::before(60), NoticeKind::CREDIT_SHORT, NoticeKind::AUTO_RENEWED, NoticeKind::EXPIRED,
        NoticeKind::REDEMPTION, NoticeKind::LAST_CHANCE, NoticeKind::DELETED,
    ];
    $shown = [
        'name' => 'Maija Meikäläinen',
        'organization' => 'Meikäläinen Oy',
        'email' => 'haltija@example.org',
        'phone' => '+358401234567',
        'address' => ['Esimerkkikatu 1', '00100 Helsinki'],
        'country' => 'FI',
        'domains' => ['esimerkki.com'],
    ];

    // Support (P58), with emailed replies coming back, so the reply line is in them too.
    app(SettingsRepository::class)->set('email', 'support_address', 'support@'.Brand::domain(), null);
    $supportRequest = SupportTicket::create([
        'channel' => SupportChannel::Web, 'account_id' => $account->id, 'user_id' => $customer->id, 'name' => $customer->name,
        'email' => $customer->email, 'locale' => 'en', 'subject' => 'Nimipalvelimet', 'domain_id' => $domain->id,
        'domain_name' => $domain->name, 'status' => SupportTicketStatus::Answered,
    ]);
    $guestRequest = SupportTicket::create([
        'channel' => SupportChannel::Web, 'name' => 'Ville Vieras', 'email' => 'ville@example.org', 'locale' => 'en',
        'subject' => 'Kysymys', 'status' => SupportTicketStatus::Open,
    ]);
    $answer = SupportMessage::create([
        'support_ticket_id' => $supportRequest->id, 'kind' => SupportMessageKind::Staff, 'channel' => SupportChannel::Web,
        'body' => "Hei,\n\nnimipalvelimet vaihdetaan verkkotunnuksen sivulla.\nKysy, jos jokin jää epäselväksi.",
    ]);

    // Orders for several domains (P66): a transfer that costs nothing and has begun, registrations beside a transfer, and orders
    // that are over: with everything done, with some of it, and with nothing.
    $portfolioOrder = function (OrderStatus $status, int $cents, array $items) use ($account, $customer, $com, $domain): Order {
        $order = Order::factory()->for($account)->create(['user_id' => $customer->id, 'status' => $status, 'subtotal_cents' => $cents, 'total_cents' => $cents, 'expires_at' => now()->addDay()]);

        foreach ($items as $name => [$type, $state]) {
            OrderItem::factory()->for($order)->for($com)->create([
                'type' => $type, 'status' => $state, 'domain_name' => $name, 'amount_cents' => $cents, 'domain_id' => $state === OrderItemStatus::Completed ? $domain->id : null,
            ]);
        }

        return $order;
    };
    $transferIn = $portfolioOrder(OrderStatus::Provisioning, 0, ['siirtyy.com' => [OrderItemType::Transfer, OrderItemStatus::Provisioning]]);
    $transferPaid = $portfolioOrder(OrderStatus::PendingPayment, 1199, ['siirtyy.com' => [OrderItemType::Transfer, OrderItemStatus::Pending]]);
    $mixed = $portfolioOrder(OrderStatus::PendingPayment, 1199, ['uusi.com' => [OrderItemType::Register, OrderItemStatus::Pending], 'siirtyy.com' => [OrderItemType::Transfer, OrderItemStatus::Pending]]);
    $renewals = $portfolioOrder(OrderStatus::PendingPayment, 1199, ['yksi.com' => [OrderItemType::Renew, OrderItemStatus::Pending], 'kaksi.com' => [OrderItemType::Renew, OrderItemStatus::Pending]]);
    // One with a promo code (P71) that the domain keeps.
    $discounted = $portfolioOrder(OrderStatus::PendingPayment, 959, ['alennettu.com' => [OrderItemType::Register, OrderItemStatus::Pending]]);
    $discounted->update(['discount_cents' => 240]);
    $discounted->items()->sole()->discounts()->create(['promo_code_id' => PromoCode::factory()->create(['code' => 'KEVAT', 'every_year' => true])->id, 'code' => 'KEVAT', 'amount_cents' => 240, 'is_kept' => false]);
    $finished = [
        $portfolioOrder(OrderStatus::Completed, 1199, ['a.com' => [OrderItemType::Register, OrderItemStatus::Completed], 'b.com' => [OrderItemType::Renew, OrderItemStatus::Completed], 'c.com' => [OrderItemType::Transfer, OrderItemStatus::Completed], 'd.com' => [OrderItemType::Restore, OrderItemStatus::Completed]]),
        $portfolioOrder(OrderStatus::PartiallyFailed, 1199, ['a.com' => [OrderItemType::Transfer, OrderItemStatus::Completed], 'b.com' => [OrderItemType::Transfer, OrderItemStatus::Failed]]),
        $portfolioOrder(OrderStatus::Failed, 0, ['a.com' => [OrderItemType::Transfer, OrderItemStatus::Failed], 'b.com' => [OrderItemType::Transfer, OrderItemStatus::Failed]]),
    ];

    // Domains for another account, and a new holder for a .fi domain (P66).
    $fiDomain = Domain::factory()->for($account)->for(Tld::query()->where('name', 'fi')->sole())->create(['name' => 'esimerkki.fi', 'unicode_name' => 'esimerkki.fi']);
    $newHolder = Contact::factory()->for($account)->create(['first_name' => 'Uuno', 'last_name' => 'Uusi']);
    $move = DomainMove::create(['from_account_id' => $account->id, 'started_by' => $colleague->id, 'to_email' => 'saaja@example.org', 'status' => DomainMoveStatus::Offered, 'expires_at' => now()->addWeek(), 'new_holder' => true]);
    $sameHolder = DomainMove::create(['from_account_id' => $account->id, 'started_by' => $colleague->id, 'to_email' => 'saaja@example.org', 'status' => DomainMoveStatus::Accepted, 'new_holder' => false]);
    $move->items()->createMany([['domain_name' => 'esimerkki.com'], ['domain_name' => 'x2.fi']]);
    $sameHolder->items()->create(['domain_name' => 'esimerkki.com']);
    $holderChange = fn (array $with = []): HolderChange => HolderChange::create([
        'domain_id' => $fiDomain->id, 'account_id' => $account->id, 'contact_id' => $newHolder->id, 'requested_by' => $customer->id,
        'status' => HolderChangeStatus::NeedsKey, 'key_sent_at' => now(), ...$with,
    ]);
    $run = BulkRun::create(['account_id' => $account->id, 'user_id' => $colleague->id, 'action' => BulkAction::Nameservers, 'status' => BulkRunStatus::Held, 'details' => ['nameservers' => ['ns1.example.net', 'ns2.example.net']]]);
    $run->items()->createMany([['domain_name' => 'esimerkki.com'], ['domain_name' => 'esimerkki.fi']]);
    $heldFor = fn (DelayedChangeKind $kind, ?Domain $about, array $payload): DelayedChange => DelayedChange::create([
        'account_id' => $account->id, 'domain_id' => $about?->id, 'requested_by' => $colleague->id, 'kind' => $kind, 'payload' => $payload,
        'status' => DelayedChangeStatus::Waiting, 'effective_at' => now()->addDay(),
    ]);
    $heldPortfolio = [
        $heldFor(DelayedChangeKind::Holder, $fiDomain, ['holder_change' => $holderChange(['status' => HolderChangeStatus::Held])->uuid]),
        $heldFor(DelayedChangeKind::MoveDomains, null, ['move' => $move->uuid]),
        $heldFor(DelayedChangeKind::Bulk, null, ['bulk' => $run->uuid]),
    ];

    // Notices to every customer (P56), in their usual texts: for a member of one account and of two, and for the holder of one domain
    // and of several.
    $second = Account::factory()->create(['name' => 'Toinen Oy']);
    $notices = array_map(fn (CustomerNoticeKind $kind): CustomerNotice => CustomerNotice::create([
        'kind' => $kind, 'audience' => CustomerNoticeAudience::Everybody, 'takes_effect_on' => $kind->needsDate() ? now()->addDays(40) : null, 'texts' => UsualTexts::of($kind),
    ]), array_values(array_filter(CustomerNoticeKind::cases(), fn (CustomerNoticeKind $kind): bool => $kind->hasUsualText())));
    $deliveries = [];

    foreach ([[$notices[0], [$account], $customer, null], [$notices[1], [$account, $second], $customer, null], [$notices[1], [$account], null, $domain], [$notices[2], [$account], null, $fiDomain]] as [$about, $told, $who, $held]) {
        $email = $who === null ? 'haltija@example.org' : $customer->email;
        $deliveries[] = array_map(fn (Account $one) => $about->deliveries()->create(['account_id' => $one->id, 'user_id' => $who?->id, 'email' => $email, 'locale' => 'fi']), $told)[0];
        $held?->contacts()->attach(Contact::factory()->for($account)->create(['email' => $email])->id, ['role' => DomainContactRole::Registrant->value]);
    }

    return [
        CustomerNoticeEmail::class => [
            ...array_map(fn (CustomerNotice $notice): array => [new CustomerNoticeEmail($notice), $customer], $notices),
            [new CustomerNoticeEmail($notices[0], $deliveries[0]), $customer],
            [new CustomerNoticeEmail($notices[1], $deliveries[1]), $customer],
            [new CustomerNoticeEmail($notices[1], $deliveries[2]), $holder],
            [new CustomerNoticeEmail($notices[2], $deliveries[3]), $holder],
        ],
        OrderPlaced::class => array_map(fn (Order $order): array => [new OrderPlaced($order), $customer], [$pending, $renewal, $topUp, $transferIn, $transferPaid, $mixed, $renewals, $discounted]),
        // Credit for an invitation (P71), for whoever sent the link and whoever came.
        InvitationRewarded::class => [[new InvitationRewarded(500, true), $customer], [new InvitationRewarded(500, false), $customer]],
        OrderFinished::class => array_map(fn (Order $order): array => [new OrderFinished($order), $customer], $finished),
        DomainsOffered::class => [[new DomainsOffered($move), $holder], [new DomainsOffered($sameHolder), $holder]],
        DomainMoveNews::class => [
            ...array_map(fn (string $kind): array => [new DomainMoveNews($kind, $move), $customer], [DomainMoveNews::STARTED, DomainMoveNews::ACCEPTED, DomainMoveNews::DECLINED, DomainMoveNews::CANCELLED, DomainMoveNews::EXPIRED]),
            [new DomainMoveNews(DomainMoveNews::ACCEPTED, $sameHolder), $customer],
        ],
        HolderChangeNews::class => [
            [new HolderChangeNews(HolderChangeNews::KEY_SENT, $holderChange()), $customer],
            [new HolderChangeNews(HolderChangeNews::KEY_SENT, $holderChange(['requested_by' => null])), $customer],
            [new HolderChangeNews(HolderChangeNews::KEY_SENT, $holderChange(['domain_move_id' => $move->id])), $customer],
            [new HolderChangeNews(HolderChangeNews::KEY_FOR_YOU, $holderChange(), 'https://shop.test/holder-key/1'), $holder],
            [new HolderChangeNews(HolderChangeNews::KEY_FOR_YOU, $holderChange(['domain_move_id' => $move->id]), 'https://shop.test/holder-key/2'), $holder],
            [new HolderChangeNews(HolderChangeNews::ENDED, $holderChange(['status' => HolderChangeStatus::Cancelled, 'problem' => HolderChanges::KEY_RAN_OUT])), $customer],
            [new HolderChangeNews(HolderChangeNews::ENDED, $holderChange(['status' => HolderChangeStatus::Failed, 'problem' => HolderChanges::REFUSED])), $customer],
        ],
        HolderMadePublic::class => [[new HolderMadePublic('esimerkki.com'), $holder]],
        HolderOfMovedDomains::class => [
            [new HolderOfMovedDomains(['esimerkki.com'], false), $holder],
            [new HolderOfMovedDomains(['esimerkki.fi', 'x2.fi'], true), $holder],
        ],
        PaymentReceived::class => array_map(fn (array $paid): array => [new PaymentReceived(...$paid), $customer], [[$pending, 200], [$renewal], [$topUp], [$transferPaid], [$mixed], [$renewals]]),
        PaymentPartlyReceived::class => [[new PaymentPartlyReceived($request, 500, 699), $customer]],
        PaymentCredited::class => [[new PaymentCredited($payment, 1199), $customer]],
        OrderExpired::class => [[new OrderExpired($pending), $customer], [new OrderExpired($pending, 500), $customer]],
        OrderRejected::class => [[new OrderRejected($pending, 1199), $customer]],
        OrderItemRefunded::class => [[new OrderItemRefunded($item, 1199), $customer]],
        RefundedToCredit::class => [[new RefundedToCredit($refund(RefundMethod::AccountCredit, RefundStatus::Completed)), $customer]],
        PaymentRefunded::class => [
            [new PaymentRefunded($refund(RefundMethod::OriginalMethod, RefundStatus::Completed, $payment)), $customer],
            [new PaymentRefunded($refund(RefundMethod::OriginalMethod, RefundStatus::Pending, $payment), 'https://btcpay.example.org/claim/1'), $customer],
        ],
        CreditWithdrawn::class => [[new CreditWithdrawn($refund(RefundMethod::CreditWithdrawal, RefundStatus::Completed)), $customer]],
        DomainReady::class => array_map(fn (string $action): array => [new DomainReady('esimerkki.com', $action, '2027-09-29'), $customer], ['register', 'renew', 'restore', 'transfer']),
        DomainRequestFailed::class => [
            [new DomainRequestFailed('esimerkki.com', 'register', 'The registry refused the name.'), $customer],
            [new DomainRequestFailed('esimerkki.com', 'set_nameservers', 'The registry refused the nameservers.'), $customer],
        ],
        NewSignIn::class => [[new NewSignIn('203.0.113.7', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'), $customer]],
        SecurityAlert::class => [
            ...array_map(fn (string $kind): array => [new SecurityAlert($kind, $kind === SecurityAlerts::TWO_FACTOR_DISABLED ? null : 'esimerkki.com', $details), $customer], $alerts),
            [new SecurityAlert(SecurityAlerts::MANY_NAMESERVERS_CHANGED, null, ['domains' => ['esimerkki.com', 'esimerkki.fi'], 'count' => 2] + $details), $customer],
            // The customer API (P74): its tokens, a transfer code a program read, and a new webhook.
            [new SecurityAlert(SecurityAlerts::TRANSFER_CODE_SHOWN, 'esimerkki.com', ['token' => 'Julkaisu'] + $details), $customer],
            ...array_map(fn (string $kind): array => [new SecurityAlert($kind, null, [
                'token' => 'Julkaisu', 'of' => 'Olli Omistaja', 'account' => 'Meikäläinen Oy', 'scopes' => array_column(ApiScope::cases(), 'value'), 'host' => 'shop.example.com',
            ] + $details), $customer], [SecurityAlerts::API_TOKEN_CREATED, SecurityAlerts::API_TOKEN_NEW_ADDRESS, SecurityAlerts::API_TOKEN_REVOKED, SecurityAlerts::WEBHOOK_ADDED, SecurityAlerts::WEBHOOK_REMOVED]),
            [new SecurityAlert(SecurityAlerts::API_TOKEN_REVOKED, null, ['token' => 'Julkaisu', 'account' => 'Meikäläinen Oy', 'by' => null] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::EMAIL_CHANGED, null, ['user' => 'Matti Virtanen', 'from' => 'vanha@esimerkki.com', 'to' => 'uusi@esimerkki.com'] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::PASSWORD_CHANGED, null, ['ip' => '192.0.2.7'] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::PASSWORD_CHANGED, null, ['ip' => null] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::MEMBER_ADDED, null, ['by' => 'Matti Virtanen', 'name' => 'Liisa Virtanen', 'email' => 'liisa@esimerkki.com', 'role' => 'owner', 'account' => 'Meikäläinen Oy'] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::MEMBER_ROLE_CHANGED, null, ['by' => 'Matti Virtanen', 'name' => 'Liisa Virtanen', 'email' => 'liisa@esimerkki.com', 'role' => 'technical', 'account' => 'Meikäläinen Oy'] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::MAIL_FORWARDED, 'esimerkki.com', ['by' => 'Matti Virtanen', 'address' => 'info@esimerkki.com', 'after' => ['joku@esimerkki.net']] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::MAIL_SERVERS_CHANGED, 'esimerkki.com', ['by' => 'Matti Virtanen', 'after' => ['mail.esimerkki.net']] + $details), $customer],
            [new SecurityAlert(SecurityAlerts::MAIL_SERVERS_CHANGED, 'esimerkki.com', ['by' => null, 'after' => ['mail.esimerkki.net']] + $details), $customer],
        ],
        WebhookSwitchedOff::class => [[new WebhookSwitchedOff('0199a7c4-2f5e-7c31-9b1d-5d1f6d2c8a10', 'shop.example.com', 'Meikäläinen Oy'), $customer]],
        AddedToAccount::class => [[new AddedToAccount($account, $colleague, AccountRole::Technical), $customer]],
        ChangeDelayed::class => [
            [new ChangeDelayed($change), $customer],
            [new ChangeDelayed($change), $holder],
            ...array_map(fn (DelayedChange $held): array => [new ChangeDelayed($held), $customer], $heldPortfolio),
        ],
        DelayedChangeClosed::class => [
            [new DelayedChangeClosed($change, DelayedChangeClosed::CANCELLED, 'Olli Omistaja'), $customer],
            [new DelayedChangeClosed($change, DelayedChangeClosed::FAILED, null, 'The registry refused it.'), $customer],
        ],
        AccountRecoveryStarted::class => [[new AccountRecoveryStarted($recovery), $customer], [new AccountRecoveryStarted($recovery), $colleague]],
        AccountRecoveryCancelled::class => [[new AccountRecoveryCancelled($recovery), $customer]],
        DomainExpiryNotice::class => [
            ...array_map(fn (string $kind): array => [new DomainExpiryNotice($kind, $facts), $customer], $notices),
            // The holder's copy, without payment links.
            [new DomainExpiryNotice(NoticeKind::EXPIRED, $facts), $holder],
        ],
        // Abuse (P48): the reporter's receipt and closing note, the holder's notice, suspension and lifting.
        AbuseReportReceived::class => [
            [new AbuseReportReceived('AR-000042', 'esimerkki.com', AbuseCategory::Phishing, now()->addDay()->toIso8601String()), $holder],
            [new AbuseReportReceived('AR-000043', 'esimerkki.com', AbuseCategory::Csam, now()->addDay()->toIso8601String()), $holder],
        ],
        AbuseReportClosed::class => array_map(fn (AbuseOutcome $outcome): array => [new AbuseReportClosed('AR-000042', 'esimerkki.com', $outcome), $holder], AbuseOutcome::cases()),
        AbuseReportedToHolder::class => [[new AbuseReportedToHolder('esimerkki.com', AbuseCategory::Malware, now()->addDays(2)->toIso8601String()), $customer]],
        DomainSuspensionChanged::class => [[new DomainSuspensionChanged('esimerkki.com', true), $customer], [new DomainSuspensionChanged('esimerkki.com', false), $holder]],
        // Registry obligations (P53): the yearly details check for owners and for a holder, and the holder email check.
        ConfirmYourDetails::class => [
            [new ConfirmYourDetails([$shown, [...$shown, 'organization' => null, 'domains' => ['esimerkki.fi']]], 'https://shop.test/details/1', forOwners: true), $customer],
            [new ConfirmYourDetails([$shown], 'https://shop.test/details/1?holder=2', forOwners: false), $holder],
        ],
        VerifyHolderEmail::class => [[new VerifyHolderEmail('https://shop.test/holder-email/2'), $holder]],
        // Data retention (P57): closing the account.
        AccountClosed::class => [[new AccountClosed(30), $customer]],
        // Support (P58): the acknowledgement and an answer, for a request from an account and one without.
        SupportRequestReceived::class => [[new SupportRequestReceived($supportRequest), $customer], [new SupportRequestReceived($guestRequest), $holder]],
        SupportRequestAnswered::class => [[new SupportRequestAnswered($supportRequest, $answer), $customer], [new SupportRequestAnswered($guestRequest, $answer), $holder]],
        // Withdrawing from an order (P50): one that is cancelled at once, and one staff look at.
        WithdrawalReceived::class => [
            [new WithdrawalReceived($supportRequest, 'I withdraw from my contract with '.Brand::name().".\nOrder: 1A2B3C4D\nName: Maija Meikäläinen", true), $customer],
            [new WithdrawalReceived($guestRequest, 'I withdraw from my contract with '.Brand::name().".\nDomains: esimerkki.com\nName: Ville Vieras", false), $holder],
        ],
        // Email forwarding (P62): a mailbox is asked, and what becomes of one that refuses, complains or drowns in spam.
        ConfirmForwarding::class => [[new ConfirmForwarding('info@esimerkki.com', 'https://shop.test/forwarded-mail/1'), $holder]],
        ForwardingPaused::class => [
            [new ForwardingPaused('esimerkki.com', 'anna@example.org', MailPauseReason::Bounces, '550 5.1.1 user unknown'), $customer],
            [new ForwardingPaused('esimerkki.com', 'anna@example.org', MailPauseReason::Complaints, 'Marked as spam by the recipient'), $customer],
            [new ForwardingPaused('esimerkki.com', '*@esimerkki.com', MailPauseReason::Spam, null), $customer],
        ],
        // Watched names (P65): each kind of news, an expiry with and without a day the name becomes free, one that is dear,
        // and the question whether to go on.
        WatchedNameNews::class => [
            ...array_map(fn (WatchNews $news): array => [new WatchedNameNews($news, 1, 'varattu.com', $com->id, CarbonImmutable::now()->subDay()), $customer], WatchNews::cases()),
            [new WatchedNameNews(WatchNews::Expired, 1, 'varattu.fi', $com->id, null, CarbonImmutable::now()->addMonth(), toTheMinute: true), $customer],
            [new WatchedNameNews(WatchNews::Expired, 1, 'varattu.ax', $com->id, CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addMonth()), $customer],
            [new WatchedNameNews(WatchNews::Kept, 1, 'varattu.com', $com->id), $customer],
            [new WatchedNameNews(WatchNews::Free, 1, 'varattu.com', $com->id, premium: true), $customer],
        ],
        WatchesEnding::class => [
            [new WatchesEnding([['name' => 'varattu.com', 'ends_at' => now()->addWeek()->toIso8601String()]], 1), $customer],
            [new WatchesEnding([['name' => 'varattu.com', 'ends_at' => now()->addWeek()->toIso8601String()], ['name' => 'toinen.fi', 'ends_at' => now()->addDays(9)->toIso8601String()]], 1), $customer],
        ],
        // A message through the page of a domain for sale (P61).
        MessageToOwner::class => [[new MessageToOwner('esimerkki.com', 'Olli Ostaja', 'olli@example.org', "Hei,\n\npaljonko haluat verkkotunnuksesta?"), $customer]],
        TestEmail::class => [[new TestEmail('Kaisa', 'staging'), $holder]],
        // Laravel's own, sent by Fortify: translated in lang/{fi,sv}.json like the rest.
        VerifyEmail::class => [[new VerifyEmail, $customer]],
        ResetPassword::class => [[new ResetPassword('sample-token'), $customer]],
    ];
}

/**
 * As a queue worker makes it: in the reader's language, but links get no language by themselves there, as they do on a page.
 * An address with {locale} in it that isn't given one fails here, as it would there.
 *
 * @return array{0: MailMessage, 1: string}
 */
function renderEmail(Notification $notification, object $notifiable, string $locale): array
{
    app()->setLocale($locale);
    URL::defaults(['locale' => null]);
    $message = $notification->toMail($notifiable);

    return [$message, (string) $message->render()];
}

it('has a sample of every notification the app sends', function () {
    $samples = array_keys(emailSamples());

    foreach (File::files(app_path('Notifications')) as $file) {
        expect($samples)->toContain('App\\Notifications\\'.$file->getFilenameWithoutExtension());
    }
});

it('renders every email in English, in the Northname layout, with every placeholder filled', function () {
    foreach (emailSamples() as $class => $variants) {
        foreach ($variants as [$notification, $notifiable]) {
            [$message, $html] = renderEmail($notification, $notifiable, 'en');

            expect($message->subject)->not->toBeEmpty("{$class} has no subject")
                ->and($html)->toContain('<img src=')
                ->and($html)->toContain('Hello!')
                ->and($html)->toContain('Regards,')
                ->and(strip_tags($html))->not->toMatch('/(^|\s):[a-z_]{2,}\b/m');
        }
    }
});

it('shows a name as it was typed, never as a link or a picture', function () {
    $name = '[Vahvista tilisi](https://evil.example) ![x](https://evil.example/x.png) <a href="https://evil.example">tästä</a>';
    $giver = User::factory()->create(['name' => $name]);
    $account = Account::factory()->create(['name' => $name]);
    $html = renderEmail(new AddedToAccount($account, $giver, AccountRole::Technical), $giver, 'en')[1];

    expect($html)->toContain('[Vahvista tilisi](https://evil.example)')
        // Typed HTML is there too, as text.
        ->toContain('&lt;a href=')
        ->not->toMatch('/<(a|img)\b[^>]*evil\.example/');

    // The links we mean are links.
    $facts = ['domain' => 'esimerkki.com', 'expires_at' => now()->toDateString(), 'renew_cents' => 1199, 'credit_cents' => 0, 'methods' => [PaymentGateway::BankTransfer->value]];
    expect(renderEmail(new DomainExpiryNotice(NoticeKind::CREDIT_SHORT, $facts), $giver, 'en')[1])
        ->toMatch('/<a href="[^"]*pay=bank_transfer[^"]*"[^>]*>Renew with /')
        ->toMatch('/<a href="[^"]*\/account\/credit"[^>]*>Add account credit<\/a>/');
});

it('sends every email in another shop’s name, with nothing of Northname’s in it', function (string $locale) {
    asAnotherShop();

    foreach (emailSamples() as $class => $variants) {
        foreach ($variants as [$notification, $notifiable]) {
            [$message, $html] = renderEmail($notification, $notifiable, $locale);

            expect($html)->toContain('Esimerkki Domains')
                ->and(tracesOfNorthname($message->subject."\n".$html))->toBe([], "{$class} in {$locale}");
        }
    }
})->with(['en', 'fi', 'sv']);

it('renders every email in Finnish and Swedish with nothing left in English', function (string $locale, string $greeting, string $regards) {
    if (translationsMayComeLater() && array_filter(app(TranslationAudit::class)->missing()) !== []) {
        $this->markTestSkipped('Some texts are still to be translated: php artisan translations:missing lists them.');
    }

    foreach (emailSamples() as $class => $variants) {
        foreach ($variants as [$notification, $notifiable]) {
            [$english] = renderEmail($notification, $notifiable, 'en');
            [$message, $html] = renderEmail($notification, $notifiable, $locale);
            $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

            expect($message->subject)->not->toBe($english->subject, "{$class}: the subject is still English")
                ->and($text)->toContain($greeting)
                ->and($text)->toContain($regards)
                ->and($text)->not->toContain('Regards,')
                ->and($text)->not->toMatch('/(^|\s):[a-z_]{2,}\b/m');

            // Every sentence of the English version is gone, except lines that are only a link. (Pest's toContain takes
            // needles only, so the sentence itself is what the failure shows.)
            foreach ($english->introLines as $line) {
                if (is_string($line) && mb_strlen($line) > 20 && ! str_contains($line, '](')) {
                    expect($text)->not->toContain($line);
                }
            }
        }
    }
})->with([
    'Finnish' => ['fi', 'Hei!', 'Terveisin,'],
    'Swedish' => ['sv', 'Hej!', 'Hälsningar,'],
]);
