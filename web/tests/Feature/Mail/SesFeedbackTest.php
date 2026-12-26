<?php

use App\Enums\AccountRole;
use App\Enums\MailPauseReason;
use App\Enums\MailStatus;
use App\Filament\Resources\UndeliverableEmails\Pages\ListUndeliverableEmails;
use App\Mail\Ses\SnsVerifier;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailLog;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Notifications\ConfirmForwarding;
use App\Notifications\ForwardingPaused;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * P44: Amazon SES reports bounces, complaints and deliveries through SNS to /mail/webhooks/ses. The messages here are
 * signed with a throwaway certificate served from an SNS-looking address, so the real signature check runs.
 */

const SES_TOPIC = 'arn:aws:sns:eu-north-1:123456789012:northname-ses';
const SNS_CERTIFICATE = 'https://sns.eu-north-1.amazonaws.com/SimpleNotificationService-0123456789abcdef.pem';

beforeEach(function () {
    [$this->snsKey, $certificate] = snsKeyPair();

    Http::fake([
        'sns.eu-north-1.amazonaws.com/SimpleNotificationService-*' => Http::response($certificate),
        'sns.eu-north-1.amazonaws.com/?Action=ConfirmSubscription*' => Http::response('<ConfirmSubscriptionResponse/>'),
        '*' => Http::response('Not expected', 500),
    ]);

    app(SettingsRepository::class)->set('email', 'ses_topic_arn', SES_TOPIC, null);
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
});

/**
 * @return array{0: OpenSSLAsymmetricKey, 1: string} The private key, and a certificate for it in PEM
 */
function snsKeyPair(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $request = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key, ['digest_alg' => 'sha256']);
    $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']);
    openssl_x509_export($certificate, $pem);

    return [$key, $pem];
}

/**
 * A message as SNS sends it, signed the way SNS signs.
 *
 * @param  array<string, string>  $fields
 * @return array<string, string>
 */
function snsMessage(OpenSSLAsymmetricKey $key, array $fields, string $version = '1'): array
{
    $message = $fields + [
        'MessageId' => (string) Str::uuid(),
        'TopicArn' => SES_TOPIC,
        'Timestamp' => now()->toIso8601ZuluString(),
        'SignatureVersion' => $version,
        'SigningCertURL' => SNS_CERTIFICATE,
    ];

    openssl_sign(SnsVerifier::stringToSign($message), $signature, $key, $version === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1);

    return $message + ['Signature' => base64_encode($signature)];
}

/**
 * An SES notification inside an SNS one.
 *
 * @param  array<string, mixed>  $event
 * @return array<string, string>
 */
function sesNotification(OpenSSLAsymmetricKey $key, array $event, string $messageId = 'ses-message-1'): array
{
    return snsMessage($key, [
        'Type' => 'Notification',
        'Message' => (string) json_encode($event + ['mail' => ['messageId' => $messageId, 'source' => 'noreply@northname.example']]),
    ]);
}

/**
 * @return array<string, mixed>
 */
function sesBounce(string $address, string $type = 'Permanent'): array
{
    return [
        'notificationType' => 'Bounce',
        'bounce' => [
            'bounceType' => $type,
            'bounceSubType' => $type === 'Permanent' ? 'General' : 'MailboxFull',
            'bouncedRecipients' => [['emailAddress' => $address, 'status' => '5.1.1', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
        ],
    ];
}

/**
 * @param  array<string, mixed>|string  $message
 */
function postToSes(array|string $message): TestResponse
{
    return test()->call('POST', '/mail/webhooks/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain; charset=UTF-8'], is_string($message) ? $message : (string) json_encode($message));
}

function sentLog(string $address, string $messageId = 'ses-message-1'): MailLog
{
    return MailLog::create([
        'recipient' => $address,
        'subject' => 'Your domain is registered',
        'status' => MailStatus::Sent,
        'mailer' => 'smtp',
        'message_id' => $messageId,
        'sent_at' => now(),
    ]);
}

it('confirms the subscription to the topic in the settings by itself', function () {
    postToSes(snsMessage($this->snsKey, [
        'Type' => 'SubscriptionConfirmation',
        'Message' => 'You have chosen to subscribe to the topic.',
        'Token' => 'token-123',
        'SubscribeURL' => 'https://sns.eu-north-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn='.SES_TOPIC.'&Token=token-123',
    ]))->assertOk();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'Action=ConfirmSubscription'));

    expect(AuditLog::query()->where('event', 'mail.sns_subscribed')->exists())->toBeTrue()
        ->and($this->staff->notifications()->count())->toBe(1);
});

it('tells what we forwarded for customers from our own mail, by its sender', function () {
    $domain = Domain::factory()->create(['name' => 'asiakas.com', 'unicode_name' => 'asiakas.com']);
    $mailbox = MailDestination::query()->create(['account_id' => $domain->account_id, 'address' => 'pomppaa@example.org', 'locale' => 'en', 'confirmed_at' => now()]);
    $route = $domain->mailAliases()->create(['local_part' => 'info'])->routes()->create(['mail_destination_id' => $mailbox->id]);
    $about = fn (array $event, string $messageId): array => sesNotification($this->snsKey, [...$event, 'mail' => ['messageId' => $messageId, 'source' => "bounces+{$route->token}@northname.example"]]);
    $pausedFor = fn (): ?MailPauseReason => $mailbox->refresh()->pause_reason;

    // It arrived; and an out-of-office note, which SES calls a bounce too.
    postToSes($about(['notificationType' => 'Delivery', 'delivery' => ['recipients' => ['pomppaa@example.org'], 'smtpResponse' => '250 ok']], 'f1'))->assertOk();
    $note = sesBounce('pomppaa@example.org', 'Transient');
    $note['bounce']['bounceSubType'] = 'AutoReply';
    postToSes($about($note, 'f2'))->assertOk();
    expect(MailForwardEvent::query()->count())->toBe(0);

    postToSes($about(sesBounce('pomppaa@example.org'), 'f3'))->assertOk();
    expect($pausedFor())->toBe(MailPauseReason::Bounces)
        ->and($mailbox->pause_detail)->toBe('smtp; 550 5.1.1 user unknown');

    $mailbox->update(['paused_at' => null, 'pause_reason' => null]);
    config()->set('northname.mail_forwarding.complaints_to_pause', 1);
    postToSes($about(['notificationType' => 'Complaint', 'complaint' => ['complaintFeedbackType' => 'abuse', 'complainedRecipients' => [['emailAddress' => 'pomppaa@example.org']]]], 'f4'))->assertOk();

    // Nobody else's mailbox is flagged, and staff have nothing to do with it.
    expect($pausedFor())->toBe(MailPauseReason::Complaints)
        ->and(UndeliverableEmail::query()->count())->toBe(0)
        ->and($this->staff->notifications()->count())->toBe(0);
});

it('tells the customer, and not staff, of a mailbox to forward to that doesn’t exist or doesn’t want to', function () {
    $owner = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($owner->id, ['role' => AccountRole::Owner->value]);
    $domain = Domain::factory()->for($account)->create(['name' => 'asiakas.com', 'unicode_name' => 'asiakas.com']);
    $mailbox = MailDestination::query()->create(['account_id' => $account->id, 'address' => 'typo@example.org', 'locale' => 'en', 'asked_at' => now()]);
    $domain->mailAliases()->create(['local_part' => 'info'])->routes()->create(['mail_destination_id' => $mailbox->id]);
    sentLog('typo@example.org')->update(['notification' => ConfirmForwarding::class]);

    postToSes(sesNotification($this->snsKey, sesBounce('typo@example.org')))->assertOk();
    expect($mailbox->refresh()->pause_reason)->toBe(MailPauseReason::Bounces)
        ->and(MailLog::query()->where('notification', ForwardingPaused::class)->sole()->recipient)->toBe($owner->email);

    $mailbox->update(['paused_at' => null, 'pause_reason' => null]);
    postToSes(sesNotification($this->snsKey, ['notificationType' => 'Complaint', 'complaint' => ['complainedRecipients' => [['emailAddress' => 'typo@example.org']]]]))->assertOk();
    expect($mailbox->refresh()->stopped_at)->not->toBeNull()
        ->and(UndeliverableEmail::query()->count())->toBe(0)
        ->and($this->staff->notifications()->count())->toBe(0);
});

it('turns a permanent bounce into an address staff see on the account, and can clear', function () {
    $customer = User::factory()->create(['email' => 'pomppaa@example.org', 'name' => 'Pekka Pomppu']);
    $account = Account::factory()->create();
    $account->users()->attach($customer->id, ['role' => AccountRole::Owner->value]);
    $log = sentLog('pomppaa@example.org');

    postToSes(sesNotification($this->snsKey, sesBounce('Pomppaa@example.org')))->assertOk();
    // SNS delivers again now and then; that changes nothing and tells nobody twice.
    postToSes(sesNotification($this->snsKey, sesBounce('pomppaa@example.org')))->assertOk();

    $flagged = UndeliverableEmail::query()->sole();

    expect($log->fresh()?->status)->toBe(MailStatus::Bounced)
        ->and($log->fresh()?->feedback)->toBe('Permanent bounce (General): smtp; 550 5.1.1 user unknown')
        ->and($flagged->address)->toBe('pomppaa@example.org')
        ->and($flagged->reason)->toBe(UndeliverableEmail::BOUNCE)
        ->and($flagged->isOpen())->toBeTrue()
        ->and($flagged->getAttribute('mail_log_id'))->toBe($log->id)
        ->and($this->staff->notifications()->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'mail.undeliverable')->where('account_id', $account->id)->count())->toBe(1);

    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->get("/admin/accounts/{$account->id}")->assertOk()->assertSee('Email bounces')->assertSee('pomppaa@example.org');
    $this->get('/admin/undeliverable-addresses')->assertOk()->assertSee('Pekka Pomppu');

    Livewire::test(ListUndeliverableEmails::class)->callTableAction('clearUndeliverable', $flagged);

    expect($flagged->fresh()?->isOpen())->toBeFalse()
        ->and($flagged->fresh()?->getAttribute('cleared_by'))->toBe($this->staff->id)
        ->and(AuditLog::query()->where('event', 'mail.undeliverable_cleared')->exists())->toBeTrue();

    // Bouncing again after that puts it back, and staff hear again.
    postToSes(sesNotification($this->snsKey, sesBounce('pomppaa@example.org'), 'ses-message-2'))->assertOk();

    expect($flagged->fresh()?->isOpen())->toBeTrue()
        ->and($this->staff->notifications()->count())->toBe(2);
});

it('records a temporary bounce without flagging the address', function () {
    $log = sentLog('taynna@example.org');

    postToSes(sesNotification($this->snsKey, sesBounce('taynna@example.org', 'Transient')))->assertOk();

    expect($log->fresh()?->status)->toBe(MailStatus::Bounced)
        ->and($log->fresh()?->feedback)->toStartWith('Transient bounce (MailboxFull)')
        ->and(UndeliverableEmail::query()->count())->toBe(0)
        ->and($this->staff->notifications()->count())->toBe(0);
});

it('flags an address whose owner marked our email as spam', function () {
    $log = sentLog('valittaa@example.org');

    postToSes(sesNotification($this->snsKey, [
        'notificationType' => 'Complaint',
        'complaint' => ['complainedRecipients' => [['emailAddress' => 'valittaa@example.org']], 'complaintFeedbackType' => 'abuse'],
    ]))->assertOk();

    expect($log->fresh()?->status)->toBe(MailStatus::Complained)
        ->and(UndeliverableEmail::query()->sole()->reason)->toBe(UndeliverableEmail::COMPLAINT)
        ->and(UndeliverableEmail::query()->sole()->detail)->toContain('abuse');
});

it('marks a delivered email as delivered, but never over a bounce', function () {
    $delivered = sentLog('perilla@example.org', 'ses-message-3');
    $bounced = sentLog('pomppaa@example.org', 'ses-message-4');
    postToSes(sesNotification($this->snsKey, sesBounce('pomppaa@example.org'), 'ses-message-4'))->assertOk();

    // Configuration-set events say eventType instead of notificationType.
    foreach ([['perilla@example.org', 'ses-message-3'], ['pomppaa@example.org', 'ses-message-4']] as [$address, $id]) {
        postToSes(sesNotification($this->snsKey, [
            'eventType' => 'Delivery',
            'delivery' => ['recipients' => [$address], 'smtpResponse' => '250 2.0.0 OK'],
        ], $id))->assertOk();
    }

    expect($delivered->fresh()?->status)->toBe(MailStatus::Delivered)
        ->and($delivered->fresh()?->feedback)->toBe('Delivered: 250 2.0.0 OK')
        ->and($bounced->fresh()?->status)->toBe(MailStatus::Bounced);
});

it('accepts SNS signature version 2', function () {
    $log = sentLog('perilla@example.org');

    postToSes(snsMessage($this->snsKey, [
        'Type' => 'Notification',
        'Message' => (string) json_encode(['notificationType' => 'Delivery', 'delivery' => ['recipients' => ['perilla@example.org']], 'mail' => ['messageId' => 'ses-message-1']]),
        'Subject' => 'Amazon SES Email Event Notification',
    ], '2'))->assertOk();

    expect($log->fresh()?->status)->toBe(MailStatus::Delivered);
});

it('acts on nothing SNS did not sign for the topic in the settings', function () {
    $log = sentLog('pomppaa@example.org');
    [$otherKey] = snsKeyPair();

    // Signed by someone else.
    postToSes(sesNotification($otherKey, sesBounce('pomppaa@example.org')))->assertForbidden();

    // Another topic.
    $foreign = snsMessage($this->snsKey, ['Type' => 'Notification', 'Message' => (string) json_encode(sesBounce('pomppaa@example.org') + ['mail' => ['messageId' => 'ses-message-1']]), 'TopicArn' => 'arn:aws:sns:eu-north-1:999999999999:other']);
    postToSes($foreign)->assertForbidden();

    // A certificate from somewhere that isn't SNS is never even fetched.
    $elsewhere = snsMessage($this->snsKey, ['Type' => 'Notification', 'Message' => (string) json_encode(sesBounce('pomppaa@example.org')), 'SigningCertURL' => 'https://sns.eu-north-1.amazonaws.com.evil.example/cert.pem']);
    postToSes($elsewhere)->assertForbidden();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.example'));

    postToSes('not json at all')->assertForbidden();

    expect($log->fresh()?->status)->toBe(MailStatus::Sent)
        ->and(UndeliverableEmail::query()->count())->toBe(0);

    // Not set up yet: SNS is asked to come back later.
    app(SettingsRepository::class)->set('email', 'ses_topic_arn', null, null);
    postToSes(sesNotification($this->snsKey, sesBounce('pomppaa@example.org')))->assertStatus(503);
});
