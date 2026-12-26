<?php

use App\Enums\AccountRole;
use App\Enums\StaffRole;
use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketStatus;
use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Resources\SupportTickets\Pages\ViewSupportTicket;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Helpdesk\Inbound\SupportMailbox;
use App\Helpdesk\SupportDesk;
use App\Helpdesk\SupportLinks;
use App\Helpdesk\SupportProblem;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\CannedReply;
use App\Models\Order;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportRequestAnswered;
use App\Notifications\SupportRequestReceived;
use App\Privacy\DataExport;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;

/*
 * P58: support requests. A customer writes from the client area (the request carries the account, and a domain or an
 * order if they pick one), anyone else through the public form; staff answer in the admin; the answer goes out by
 * email, and the customer's emailed reply comes back to the request. A customer sees only their own accounts' requests.
 */

beforeEach(function () {
    $this->freezeTime();
    $this->registry = app(BackendManager::class)->fake();
});

/**
 * An email as a mail server hands it over.
 *
 * @param  array<string, string>  $headers  Added to, or replacing, the usual ones
 */
function supportEmail(string $from, string $to, string $subject, string $body, array $headers = []): string
{
    $all = [
        'Return-Path' => '<'.$from.'>',
        'From' => '=?utf-8?q?Maija_Meik=C3=A4l=C3=A4inen?= <'.$from.'>',
        'To' => $to,
        'Subject' => $subject,
        'Message-ID' => '<'.Str::random(16).'@mail.example.org>',
        'Date' => 'Wed, 30 Sep 2026 12:00:00 +0000',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=utf-8',
        'Content-Transfer-Encoding' => '8bit',
        ...$headers,
    ];

    $head = implode("\r\n", array_map(fn (string $name, string $value): string => "{$name}: {$value}", array_keys($all), $all));

    return $head."\r\n\r\n".str_replace("\n", "\r\n", $body);
}

function supportStaff(StaffRole $role = StaffRole::Support): User
{
    $staff = User::factory()->staff($role)->withAppAuthentication()->create();
    test()->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $staff;
}

/**
 * The public form as a person sends it: after a while, with the hidden field left empty.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function supportForm(array $fields = []): array
{
    return [
        'name' => 'Ville Vieras',
        'email' => 'Ville@Example.org',
        'subject' => 'Can I register a name with ä?',
        'domain' => 'kääpä.fi',
        'message' => "Hello,\ncan I register kääpä.fi with you?",
        'started' => encrypt(now()->subMinute()->getTimestamp()),
        'website' => '',
        ...$fields,
    ];
}

function useSupportAddress(): void
{
    app(SettingsRepository::class)->set('email', 'support_address', 'support@northname.example', null);
}

/**
 * @return list<SentMessage> What reached the array transport underneath GuardedTransport
 */
function sentSupportEmails(): array
{
    return array_values(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all());
}

it('takes a request from the client area to an answer by email, and the customer’s emailed reply back to staff', function () {
    Notification::fake();
    storefrontCatalogue();
    useSupportAddress();
    [$customer, $account, $domain] = clientAreaDomain($this->registry);
    $staff = User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create();
    $finance = User::factory()->staff(StaffRole::Finance)->create();

    // The customer writes from the client area, about one of their domains.
    $this->actingAs($customer)->get('/account/support/new?domain=oma-nimi.com')->assertOk()->assertSee('oma-nimi.com');
    $this->actingAs($customer)->post('/account/support', [
        'subject' => 'Using my own nameservers',
        'message' => "Hello,\nwhere do I change the nameservers?",
        'domain' => $domain->id,
    ])->assertRedirect();

    $ticket = SupportTicket::query()->sole();

    expect($ticket->account_id)->toBe($account->id)
        ->and($ticket->user_id)->toBe($customer->id)
        ->and($ticket->domain_id)->toBe($domain->id)
        ->and($ticket->status)->toBe(SupportTicketStatus::Open)
        ->and($ticket->respond_by?->toDateTimeString())->toBe(now()->addHours(24)->toDateTimeString())
        ->and($ticket->reference())->toBe(sprintf('SR-%06d', $ticket->id))
        ->and(AuditLog::query()->where('event', 'support.request_opened')->where('account_id', $account->id)->exists())->toBeTrue();

    Notification::assertSentTo($customer, SupportRequestReceived::class);
    Notification::assertSentTo($staff, DatabaseNotification::class);
    Notification::assertNotSentTo($finance, DatabaseNotification::class);

    $this->actingAs($customer)->get("/account/support/{$ticket->uuid}")
        ->assertOk()
        ->assertSee('Using my own nameservers')
        ->assertSee('where do I change the nameservers?')
        ->assertSee($ticket->reference());

    // Staff answer in the admin. The request becomes theirs, and the answer is emailed.
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewSupportTicket::class, ['record' => $ticket->getRouteKey()])
        ->callAction('replyToTicket', ['body' => "Hello,\n\nchange them on the domain's page, under Nameservers."])
        ->assertNotified('Answer sent.');

    expect($ticket->refresh()->status)->toBe(SupportTicketStatus::Answered)
        ->and($ticket->assigned_to)->toBe($staff->id)
        ->and($ticket->respond_by)->toBeNull();

    Notification::assertSentTo($customer, SupportRequestAnswered::class, fn (SupportRequestAnswered $notice): bool => str_contains($notice->answer->body, 'under Nameservers'));

    // The customer replies to that email; their mail program quotes our answer below the reply.
    $raw = supportEmail($customer->email, 'Northname <support+'.$ticket->reply_token.'@northname.example>', 'Re: Support request '.$ticket->reference().': Using my own nameservers', implode("\n", [
        'Thank you, that worked!',
        '',
        'On Wed, 30 Sep 2026 at 12:00, Northname <support+'.$ticket->reply_token.'@northname.example> wrote:',
        '',
        '> Hello!',
        '>',
        '> ##- Write your reply above this line -##',
        '>',
        '> We answered your support request '.$ticket->reference().':',
        '> change them on the domain\'s page, under Nameservers.',
    ]));

    expect(app(SupportMailbox::class)->receive($raw))->toBe(SupportMailbox::THREADED);

    $reply = SupportMessage::query()->latest('id')->firstOrFail();

    expect($reply->kind)->toBe(SupportMessageKind::Customer)
        ->and($reply->channel)->toBe(SupportChannel::Email)
        ->and($reply->body)->toBe('Thank you, that worked!')
        ->and($reply->user_id)->toBe($customer->id)
        ->and($ticket->refresh()->status)->toBe(SupportTicketStatus::Open)
        ->and($ticket->respond_by?->toDateTimeString())->toBe(now()->addHours(24)->toDateTimeString());

    // Staff see it in the admin, and the one who has the request hears about it.
    Notification::assertSentToTimes($staff, DatabaseNotification::class, 2);
    $this->get(SupportTicketResource::getUrl('view', ['record' => $ticket]))
        ->assertOk()
        ->assertSee('Thank you, that worked!')
        ->assertSee('where do I change the nameservers?');

    // The same email again changes nothing.
    expect(app(SupportMailbox::class)->receive($raw))->toBe(SupportMailbox::DUPLICATE)
        ->and($ticket->messages()->count())->toBe(3);
});

it('sends every email of a request from its own reply address, with one subject, the acknowledgement marked automatic', function () {
    storefrontCatalogue();
    [$customer, $account] = clientAreaDomain($this->registry);
    $staff = User::factory()->staff()->create();
    app(SettingsRepository::class)->set('email', 'reply_to', 'kaisa@example.org', null);
    useSupportAddress();
    // The mailer reads the reply-to address when it starts: start again.
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');
    app()->forgetInstance(ChannelManager::class);

    $desk = app(SupportDesk::class);
    $ticket = $desk->openForAccount($customer, $account, 'An invoice question', 'Can I get the invoice in Finnish?');
    $desk->answer($ticket, $staff, "Yes.\nChoose Finnish under Profile.\n\nThe next invoice follows it.");

    [$acknowledgement, $answer] = array_map(fn (SentMessage $sent): Email => $sent->getOriginalMessage(), sentSupportEmails());
    $address = 'support+'.$ticket->reply_token.'@northname.example';

    expect($acknowledgement->getReplyTo())->toHaveCount(1)
        ->and($acknowledgement->getReplyTo()[0]->getAddress())->toBe($address)
        ->and($acknowledgement->getHeaders()->get('Auto-Submitted')?->getBodyAsString())->toBe('auto-replied')
        ->and($acknowledgement->getSubject())->toBe('Support request '.$ticket->reference().': An invoice question')
        ->and($answer->getReplyTo()[0]->getAddress())->toBe($address)
        ->and($answer->getHeaders()->has('Auto-Submitted'))->toBeFalse()
        ->and($answer->getHeaders()->get('X-Auto-Response-Suppress')?->getBodyAsString())->toBe('OOF, AutoReply')
        ->and($answer->getSubject())->toBe($acknowledgement->getSubject())
        ->and((string) $answer->getHtmlBody())->toContain('##- Write your reply above this line -##')
        ->and((string) $answer->getHtmlBody())->toContain('Choose Finnish under Profile.')
        ->and((string) $answer->getTextBody())->toContain('The next invoice follows it.');

    // Without a support address, replies go to the general reply-to address and the email says to use the link.
    app(SettingsRepository::class)->set('email', 'support_address', null, null);
    $desk->answer($ticket, $staff, 'One more thing.');
    $plain = sentSupportEmails()[2]->getOriginalMessage();

    expect($plain->getReplyTo()[0]->getAddress())->toBe('kaisa@example.org')
        ->and((string) $plain->getHtmlBody())->not->toContain('##-')
        ->and((string) $plain->getHtmlBody())->toContain('To answer, write in the conversation.');
});

it('shows a request to everyone in its account and to nobody else', function () {
    Notification::fake();
    storefrontCatalogue();
    [$customer, $account] = clientAreaDomain($this->registry);
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $stranger = User::factory()->create();
    $stranger->accounts()->attach(Account::factory()->create()->id, ['role' => AccountRole::Owner->value]);

    $ticket = app(SupportDesk::class)->openForAccount($customer, $account, 'Renewal price', 'Why did the price change?');
    // Someone wrote through the public form with the customer's own address: that stays apart from the account.
    $guest = app(SupportDesk::class)->openFromForm('Imposter', $customer->email, 'Send me the transfer code', 'Please.', null, 'en', '203.0.113.9');

    $this->actingAs($technical)->get("/account/support/{$ticket->uuid}")->assertOk()->assertSee('Why did the price change?');
    $this->actingAs($technical)->post("/account/support/{$ticket->uuid}/reply", ['message' => 'Also: is VAT included?'])->assertRedirect();
    $this->actingAs($stranger)->get("/account/support/{$ticket->uuid}")->assertNotFound();
    $this->actingAs($stranger)->post("/account/support/{$ticket->uuid}/reply", ['message' => 'Hi'])->assertNotFound();
    $this->actingAs($stranger)->get('/account/support')->assertOk()->assertDontSee('Renewal price');
    $this->actingAs($customer)->get("/account/support/{$guest->uuid}")->assertNotFound();
    $this->actingAs($customer)->get('/account/support')->assertOk()->assertSee('Renewal price')->assertDontSee('Send me the transfer code');

    // Staff never see the client area; they answer in the admin.
    $this->actingAs(User::factory()->staff()->create())->get("/account/support/{$ticket->uuid}")->assertForbidden();

    // Both members who wrote hear the answer; the guest request's answer goes only to the address on it.
    Notification::fake();
    app(SupportDesk::class)->answer($ticket->refresh(), User::factory()->staff()->create(), 'VAT is not charged.');

    Notification::assertSentTo($customer, SupportRequestAnswered::class);
    Notification::assertSentTo($technical, SupportRequestAnswered::class);
    Notification::assertNotSentTo($stranger, SupportRequestAnswered::class);
});

it('lets a member write again, close a request as solved, and a closed request open again when written to', function () {
    Notification::fake();
    storefrontCatalogue();
    [$customer, $account, $domain] = clientAreaDomain($this->registry);
    $order = Order::factory()->for($account)->create(['user_id' => $customer->id]);
    $other = Order::factory()->create();

    // A domain or order of another account can't be named.
    $this->actingAs($customer)->post('/account/support', ['subject' => 'X', 'message' => 'Y', 'order' => $other->id])->assertSessionHasErrors('order');
    $this->actingAs($customer)->post('/account/support', ['subject' => 'An order', 'message' => 'Did it go through?', 'order' => $order->id])->assertRedirect();

    $ticket = SupportTicket::query()->sole();
    expect($ticket->order_id)->toBe($order->id);

    $this->actingAs($customer)->post("/account/support/{$ticket->uuid}/close")->assertRedirect();
    expect($ticket->refresh()->status)->toBe(SupportTicketStatus::Closed)
        ->and($ticket->getAttribute('closed_by'))->toBe($customer->id);

    $this->actingAs($customer)->post("/account/support/{$ticket->uuid}/reply", ['message' => ''])->assertSessionHasErrorsIn('reply', 'message');
    $this->actingAs($customer)->post("/account/support/{$ticket->uuid}/reply", ['message' => 'Actually, one more question.'])->assertRedirect();

    expect($ticket->refresh()->status)->toBe(SupportTicketStatus::Open)
        ->and($ticket->closed_at)->toBeNull()
        ->and(AuditLog::query()->where('event', 'support.closed')->value('context'))->toMatchArray(['by' => 'customer']);

    // The badge in the navigation counts answered requests.
    app(SupportDesk::class)->answer($ticket, User::factory()->staff()->create(), 'Here you go.');
    $this->actingAs($customer)->get('/account')->assertSee('<span class="visually-hidden"> answered by us</span>', false);
});

it('takes a request from the public form, answers it by email with a signed link, and keeps it out of every account', function () {
    Notification::fake();

    $this->get('/fi/support')->assertOk()->assertSee('name="website"', false);
    $this->post('/fi/support', supportForm())->assertRedirect('/fi/support');

    $ticket = SupportTicket::query()->sole();

    expect($ticket->account_id)->toBeNull()
        ->and($ticket->email)->toBe('ville@example.org')
        ->and($ticket->locale)->toBe('fi')
        ->and($ticket->domain_name)->toBe('xn--kp-viaab.fi')
        ->and($ticket->getAttribute('ip'))->not->toBeNull();

    // The acknowledgement goes to the address given, in the form's language, and repeats nothing that was written.
    Notification::assertSentOnDemand(SupportRequestReceived::class, function (SupportRequestReceived $notice, array $channels, AnonymousNotifiable $to) use ($ticket): bool {
        $mail = $notice->toMail($to);

        return $to->routes['mail'] === 'ville@example.org'
            && $notice->locale === 'fi'
            && ! str_contains((string) $mail->subject, 'ä')
            && ! str_contains((string) $mail->render(), 'kääpä')
            && str_contains((string) $mail->actionUrl, '/support/requests/'.$ticket->uuid);
    });

    // The link opens the conversation and takes a reply; changed or expired, it doesn't.
    $link = SupportLinks::conversation($ticket);
    $this->get($link)->assertOk()->assertSee('can I register kääpä.fi with you?');
    $this->post($link, ['message' => 'And .ax too?'])->assertRedirect();
    $this->get($link.'x')->assertForbidden();

    expect($ticket->messages()->count())->toBe(2)
        ->and($ticket->refresh()->status)->toBe(SupportTicketStatus::Open);

    $this->travel(31)->days();
    $this->get($link)->assertForbidden()->assertSee('This link has expired');

    // An account's request can't be opened through such a link.
    storefrontCatalogue();
    [$customer, $account] = clientAreaDomain($this->registry);
    $own = app(SupportDesk::class)->openForAccount($customer, $account, 'Mine', 'Only for my account.');
    $this->get(URL::temporarySignedRoute('support.request', now()->addDay(), ['ticket' => $own->uuid]))->assertForbidden();
});

it('thanks robots without storing anything, takes three requests a day from one address, and sends signed-in customers to their account', function () {
    Notification::fake();

    // Robots, from an address of their own (the routes' limit counts per address).
    $robot = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    $robot->post('/en/support', supportForm(['website' => 'http://spam.example']))->assertRedirect('/en/support');
    $robot->post('/en/support', supportForm(['started' => encrypt(now()->getTimestamp())]))->assertRedirect('/en/support');
    $robot->post('/en/support', supportForm(['started' => 'forged']))->assertRedirect('/en/support');

    expect(SupportTicket::query()->count())->toBe(0);

    $person = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20']);

    foreach (range(1, 3) as $count) {
        $person->post('/en/support', supportForm(['domain' => '']))->assertSessionHasNoErrors();
    }

    // The fourth from the same email address in a day is refused, so nobody can flood someone's mailbox through us;
    // and five an hour is all one address may send.
    $person->post('/en/support', supportForm())->assertSessionHasErrors('email');
    $person->post('/en/support', supportForm())->assertSessionHasErrors('email');
    $person->post('/en/support', supportForm())->assertTooManyRequests();

    expect(SupportTicket::query()->count())->toBe(3);

    $this->actingAs(User::factory()->create())->get('/en/support')
        ->assertOk()
        ->assertDontSee('name="website"', false)
        ->assertSee(route('account.support.create'), false);
});

it('keeps notes from the customer, lets staff take, give, close and reopen a request, and only the roles that answer customers', function () {
    Notification::fake();
    storefrontCatalogue();
    [$customer, $account] = clientAreaDomain($this->registry);
    $ticket = app(SupportDesk::class)->openForAccount($customer, $account, 'Lost my authenticator', 'I changed phones.');
    $colleague = User::factory()->staff(StaffRole::Support)->create();

    $readOnly = supportStaff(StaffRole::ReadOnly);
    Livewire::test(ViewSupportTicket::class, ['record' => $ticket->getRouteKey()])
        ->assertActionHidden('replyToTicket')
        ->assertActionHidden('addTicketNote')
        ->assertActionHidden('closeTicket');

    $staff = supportStaff();
    Livewire::test(ViewSupportTicket::class, ['record' => $ticket->getRouteKey()])
        ->callAction('addTicketNote', ['body' => 'Start a 2FA recovery: identity checks first.'])
        ->callAction('takeTicket')
        ->callAction('assignTicket', ['assignee' => $colleague->id])
        ->callAction('closeTicket');

    $note = SupportMessage::query()->where('kind', SupportMessageKind::Note->value)->sole();

    expect($ticket->refresh()->assigned_to)->toBe($colleague->id)
        ->and($ticket->status)->toBe(SupportTicketStatus::Closed)
        ->and($note->user_id)->toBe($staff->id);

    Notification::assertSentTo($colleague, DatabaseNotification::class);
    Notification::assertNotSentTo($customer, SupportRequestAnswered::class);

    // Notes never reach the customer's page or their data export.
    $this->actingAs($customer)->get("/account/support/{$ticket->uuid}")->assertOk()->assertDontSee('identity checks first');
    expect(json_encode(app(DataExport::class)->for($customer)))->not->toContain('identity checks first')
        ->and(json_encode(app(DataExport::class)->for($customer)))->toContain('I changed phones.');

    // Reopened, and a message the customer sent to the general address entered for them.
    $this->actingAs($staff);
    Livewire::test(ViewSupportTicket::class, ['record' => $ticket->getRouteKey()])
        ->callAction('reopenTicket')
        ->callAction('addCustomerMessage', ['body' => 'My new phone number is on file.']);

    $entered = SupportMessage::query()->latest('id')->firstOrFail();

    expect($entered->kind)->toBe(SupportMessageKind::Customer)
        ->and($entered->channel)->toBe(SupportChannel::Staff)
        ->and($ticket->refresh()->status)->toBe(SupportTicketStatus::Open)
        ->and(AuditLog::query()->where('event', 'support.customer_message_added')->where('user_id', $staff->id)->exists())->toBeTrue();

    // A request can only be given to staff who answer customers.
    expect(fn () => app(SupportDesk::class)->assign($ticket, $readOnly, $staff))->toThrow(SupportProblem::class);
});

it('fills a canned reply in the request’s language', function () {
    $reply = CannedReply::query()->create([
        'title' => 'Transfer code',
        'body_en' => 'Hello {name}, the code for {domain} is on the domain page ({reference}).',
        'body_fi' => 'Hei {name}, verkkotunnuksen {domain} siirtokoodi on sen sivulla ({reference}).',
        'body_sv' => 'Hej {name}, flyttkoden för {domain} finns på domänens sida ({reference}).',
    ]);
    $ticket = SupportTicket::query()->create([
        'channel' => SupportChannel::Web, 'name' => 'Maija', 'email' => 'maija@example.org', 'locale' => 'fi',
        'subject' => 'Siirto', 'domain_name' => 'xn--kp-viaab.fi', 'status' => SupportTicketStatus::Open,
    ]);

    expect(SupportDesk::cannedText($reply, $ticket))->toBe('Hei Maija, verkkotunnuksen kääpä.fi siirtokoodi on sen sivulla ('.$ticket->reference().').');
});

it('keeps an email with a request’s address from someone else for staff, and ignores machines, our own mail and repeats', function () {
    Notification::fake();
    useSupportAddress();
    storefrontCatalogue();
    [$customer, $account] = clientAreaDomain($this->registry);
    $ticket = app(SupportDesk::class)->openForAccount($customer, $account, 'Question', 'A question.');
    $to = 'support+'.$ticket->reply_token.'@northname.example';
    $mailbox = app(SupportMailbox::class);

    // The token alone doesn't make someone the customer.
    expect($mailbox->receive(supportEmail('mallory@example.net', $to, 'Re: hi', 'Send the code to me instead.')))->toBe(SupportMailbox::HELD);

    $held = SupportMessage::query()->latest('id')->firstOrFail();
    expect($held->kind)->toBe(SupportMessageKind::Note)
        ->and($held->unverified_sender)->toBeTrue()
        ->and($held->from_email)->toBe('mallory@example.net');
    $this->actingAs($customer)->get("/account/support/{$ticket->uuid}")->assertDontSee('Send the code to me instead.');

    // Out-of-office replies, bounces, lists, and our own address.
    expect($mailbox->receive(supportEmail($customer->email, $to, 'Out of office', 'Away.', ['Auto-Submitted' => 'auto-replied'])))->toBe(SupportMailbox::IGNORED)
        ->and($mailbox->receive(supportEmail('mailer-daemon@example.org', $to, 'Undelivered', 'Bounce.', ['Return-Path' => '<>'])))->toBe(SupportMailbox::IGNORED)
        ->and($mailbox->receive(supportEmail($customer->email, $to, 'News', 'Letter.', ['Precedence' => 'bulk'])))->toBe(SupportMailbox::IGNORED)
        ->and($mailbox->receive(supportEmail('noreply@northname.example', $to, 'Loop', 'Ours.')))->toBe(SupportMailbox::IGNORED);

    // Without the token, the request number in the subject counts only from the customer's own address.
    expect($mailbox->receive(supportEmail($customer->email, 'support@northname.example', 'Re: '.$ticket->reference(), 'By subject.')))->toBe(SupportMailbox::THREADED)
        ->and($mailbox->receive(supportEmail('someone@example.net', 'support@northname.example', 'Re: '.$ticket->reference(), 'Guessing numbers.')))->toBe(SupportMailbox::OPENED)
        ->and($ticket->messages()->pluck('body')->all())->toContain('By subject.')
        ->and($ticket->messages()->pluck('body')->all())->not->toContain('Guessing numbers.');

    // A new email opens a new request apart from every account, acknowledged at most three times a day per sender.
    $new = SupportTicket::query()->where('email', 'someone@example.net')->sole();

    expect($new->account_id)->toBeNull()
        ->and($new->channel)->toBe(SupportChannel::Email)
        ->and($new->subject)->toBe('Re: '.$ticket->reference());

    foreach (range(1, 3) as $count) {
        $mailbox->receive(supportEmail('someone@example.net', 'support@northname.example', "Again {$count}", 'More.'));
    }

    expect(SupportTicket::query()->where('email', 'someone@example.net')->count())->toBe(4);
    Notification::assertSentOnDemandTimes(SupportRequestReceived::class, 3);
});

it('reminds staff of requests past their answer time, and closes answered ones that went quiet', function () {
    Notification::fake();
    storefrontCatalogue();
    [$customer, $account] = clientAreaDomain($this->registry);
    $staff = User::factory()->staff(StaffRole::Support)->create();
    $desk = app(SupportDesk::class);
    $waiting = $desk->openForAccount($customer, $account, 'Waiting', 'Hello?');
    $answered = $desk->openForAccount($customer, $account, 'Answered', 'Hi.');
    $desk->answer($answered, $staff, 'Done.');
    Notification::fake();

    expect(app(DashboardFigures::class)->support())->toBe(['waiting' => 1, 'overdue' => 0]);

    $this->travel(25)->hours();
    $this->artisan('support:remind')->assertSuccessful();

    expect(app(DashboardFigures::class)->support())->toBe(['waiting' => 1, 'overdue' => 1]);
    Notification::assertSentToTimes($staff, DatabaseNotification::class, 1);

    // Not again until six hours have passed.
    $this->artisan('support:remind')->assertSuccessful();
    Notification::assertSentToTimes($staff, DatabaseNotification::class, 1);
    $this->travel(6)->hours();
    $this->artisan('support:remind')->assertSuccessful();
    Notification::assertSentToTimes($staff, DatabaseNotification::class, 2);

    $this->travel(14)->days();
    $this->artisan('support:remind')->assertSuccessful();

    expect($answered->refresh()->status)->toBe(SupportTicketStatus::Closed)
        ->and($waiting->refresh()->status)->toBe(SupportTicketStatus::Open)
        ->and(AuditLog::query()->where('event', 'support.closed')->value('context'))->toMatchArray(['by' => 'automatically']);
    Notification::assertNotSentTo($customer, SupportRequestAnswered::class);
});
