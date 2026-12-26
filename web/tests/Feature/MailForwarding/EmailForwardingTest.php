<?php

use App\ClientArea\ClientAreaProblem;
use App\Enums\AccountRole;
use App\Enums\DnsRecordType;
use App\Enums\DomainStatus;
use App\Enums\HealthSeverity;
use App\Enums\MailPauseReason;
use App\Enums\MailVerdict;
use App\Enums\StaffRole;
use App\Filament\Resources\MailAliases\MailAliasResource;
use App\Filament\Resources\MailAliases\Pages\ListMailAliases;
use App\Health\Checks\MailCheck;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\FakeDnsLookup;
use App\Health\HealthContext;
use App\Health\HealthTexts;
use App\Health\Tls\FakeTlsProbe;
use App\Livewire\ClientArea\MailStatusPanel;
use App\MailForwarding\Destinations;
use App\MailForwarding\EmailForwards;
use App\MailForwarding\ForwardFeedback;
use App\MailForwarding\ForwardLog;
use App\MailForwarding\ForwardTexts;
use App\MailForwarding\MailLiveCheck;
use App\MailForwarding\MailRecords;
use App\Models\AuditLog;
use App\Models\DnsTemplateApplication;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailRoute;
use App\Models\User;
use App\Notifications\ConfirmForwarding;
use App\Notifications\ForwardingPaused;
use App\Privacy\DataExport;
use App\Registry\BackendManager;
use App\ServiceBox\BoxConfiguration;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Email forwarding (P62) as customers and staff see it: addresses and the mailboxes' consent, the records that bring the
 * email here, what became of it, and what stops it. What the service box does with a message is in BoxMailTest.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
    withServiceBox();
});

/**
 * One of the files the box gets.
 */
function mailFile(string $name): string
{
    return app(BoxConfiguration::class)->bundle()['files'][$name];
}

/**
 * What the box tells of messages to an address.
 *
 * @return list<array{id: string, at: int, route: ?string, recipient: string, sender_domain: string, verdict: string, detail: ?string}>
 */
function mailEvents(MailAlias $alias, MailVerdict $verdict, int $count = 1, ?string $detail = null): array
{
    return array_map(fn (): array => [
        'id' => Str::lower(Str::random(24)),
        'at' => now()->getTimestamp(),
        'route' => 'r'.$alias->routes()->value('id'),
        'recipient' => str_replace('*', 'jotain', $alias->address()),
        'sender_domain' => 'Sender.example',
        'verdict' => $verdict->value,
        'detail' => $detail,
    ], range(1, $count));
}

it('forwards an address once whoever reads the mailbox has said yes, and stops when they say no', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $page = route('account.domains.email', $domain);
    $this->actingAs($user)->get($page)->assertOk()->assertSee('No address yet.')->assertSee('Bring the domain’s email to us');

    $this->actingAs($user)->post(route('account.domains.email.store', $domain), ['name' => 'Info@Oma-Nimi.com', 'mailboxes' => ' Anna@Example.org '])
        ->assertRedirect($page)
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Saved. We have written to the mailbox: email goes there once whoever reads it has said yes.');

    $mailbox = MailDestination::query()->sole();
    $route = MailRoute::query()->sole();
    $link = Destinations::link($mailbox);
    Notification::assertSentOnDemand(ConfirmForwarding::class, fn (ConfirmForwarding $mail, array $channels, object $to): bool => $to->routes['mail'] === 'anna@example.org' && $mail->address === 'info@oma-nimi.com' && $mail->link === $link);

    // Nothing goes there yet: whoever writes is asked to come back.
    expect(mailFile('postfix/access'))->toContain('info@oma-nimi.com 450 4.2.1 ')
        ->and(mailFile('postfix/aliases'))->not->toContain('oma-nimi.com')
        ->and(mailFile('mail/ways.map'))->toBe('');
    $this->actingAs($user)->get($page)->assertSee('Waiting for a yes')->assertSee('We have sent a link to anna@example.org.');

    // Whoever reads the mailbox is no customer, and has the link only.
    auth()->logout();
    $this->get(route('forwarded-mail.show', ['destination' => $mailbox->getAttribute('uuid')]))->assertForbidden();
    $this->get($link)->assertOk()->assertSee('Shall email that comes to these addresses be forwarded to anna@example.org?')->assertSee('info@oma-nimi.com');
    expect($mailbox->refresh()->confirmed_at)->toBeNull();
    $this->post($link, ['answer' => 'yes'])->assertOk()->assertSee('Thank you. Email is forwarded to anna@example.org from now on.');

    expect(mailFile('postfix/domains'))->toBe("northname.example ok\noma-nimi.com ok\n")
        ->and(mailFile('postfix/aliases'))->toContain("info@oma-nimi.com r{$route->id}@forward.invalid\n")
        ->and(mailFile('mail/ways.map'))->toBe("r{$route->id}\tinfo@oma-nimi.com\tanna@example.org\t{$route->token}\tsend\n")
        ->and(mailFile('postfix/access'))->not->toContain('oma-nimi.com');

    $this->post($link, ['answer' => 'no'])->assertOk()->assertSee('Nothing is forwarded to anna@example.org any more.');
    expect(mailFile('postfix/access'))->toContain('info@oma-nimi.com 450')
        ->and(AuditLog::query()->where('event', 'like', 'mail.%')->orderBy('id')->pluck('event')->all())->toBe(['mail.alias_set', 'mail.destination_asked', 'mail.destination_confirmed', 'mail.destination_stopped']);
    $this->actingAs($user)->get($page)->assertSee('Said no')->assertSee('Whoever reads anna@example.org doesn’t want email from here.')->assertDontSee('Send the link again');
});

it('takes the customer’s own confirmed address without asking', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->post(route('account.domains.email.store', $domain), ['name' => 'info', 'mailboxes' => Str::upper($user->email)])
        ->assertSessionHas('status', 'Saved. It works within a minute.');

    Notification::assertNothingSent();
    expect(MailDestination::query()->sole()->takesMail())->toBeTrue();
});

it('writes to nobody’s mailbox more than a few times a day, whoever asks for it', function () {
    config()->set('northname.mail_forwarding.confirmations_per_day', 2);
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $this->actingAs($user)->post(route('account.domains.email.store', $domain), ['name' => 'info', 'mailboxes' => 'anna@example.org']);
    $mailbox = MailDestination::query()->sole();
    $ask = fn () => $this->actingAs($user)->post(route('account.domains.email.ask', [$domain, MailAlias::query()->firstOrFail(), $mailbox->getAttribute('uuid')]));

    $ask()->assertSessionHasNoErrors()->assertSessionHas('status', 'We have sent the link to anna@example.org again.');
    $ask()->assertSessionHasErrorsIn('mailAliases', ['alias']);

    // Nor for another customer, who is told so.
    [$other, , $elsewhere] = northnameDnsDomain($this->registry, 'toinen.com');
    $this->actingAs($other)->post(route('account.domains.email.store', $elsewhere), ['name' => 'info', 'mailboxes' => 'anna@example.org'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Saved.');
    $this->actingAs($other)->get(route('account.domains.email', $elsewhere))->assertSee('We have sent the link to anna@example.org several times today.');
    Notification::assertSentOnDemandTimes(ConfirmForwarding::class, 2);

    // And once there is an answer, nobody asks again.
    $this->travel(25)->hours();
    $mailbox->update(['confirmed_at' => now()]);
    $ask()->assertSessionHasErrorsIn('mailAliases', ['alias']);
    Notification::assertSentOnDemandTimes(ConfirmForwarding::class, 2);
});

it('shows that a mailbox doesn’t exist, and asks again once the customer has looked into it', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $alias = app(EmailForwards::class)->set($domain, $user, 'info', 'typo@example.org');
    app(Destinations::class)->questionBounced('typo@example.org', 'smtp; 550 5.1.1 no such user');

    Notification::assertSentToTimes($user, ForwardingPaused::class, 1);
    $this->actingAs($user)->get(route('account.domains.email', $domain))
        ->assertSee('typo@example.org refuses the email we send there.')
        ->assertSee('no such user')
        ->assertSee('Try again')
        ->assertDontSee('Send the link again');

    $this->actingAs($user)->post(route('account.domains.email.resume', [$domain, $alias]))->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(ConfirmForwarding::class, 2);
    $this->actingAs($user)->get(route('account.domains.email', $domain))->assertSee('Waiting for a yes')->assertSee('Send the link again');

    // Our question marked as spam is a no, and one who has said yes isn't asked any more.
    app(Destinations::class)->questionUnwanted('typo@example.org');
    expect(MailDestination::query()->sole()->stopped_at)->not->toBeNull();
    MailDestination::query()->update(['stopped_at' => null, 'confirmed_at' => now()]);
    app(Destinations::class)->questionBounced('typo@example.org', 'late');
    expect(MailDestination::query()->sole()->takesMail())->toBeTrue();
});

it('refuses what can’t work, next to the field it is about', function (array $form, string $field, string $problem) {
    [$user, , $domain] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->post(route('account.domains.email.store', $domain), [...['name' => 'info', 'mailboxes' => 'anna@example.org'], ...$form])
        ->assertSessionHasErrorsIn('mailAlias', [$field]);

    expect(session('errors')->getBag('mailAlias')->first($field))->toContain($problem)
        ->and(MailAlias::query()->count())->toBe(0);
})->with([
    'a space' => [['name' => 'in fo'], 'name', 'Write the name before the @'],
    'two dots' => [['name' => 'in..fo'], 'name', 'Write the name before the @'],
    'letters Postfix doesn’t take' => [['name' => 'päivi'], 'name', 'Write the name before the @'],
    'what could be an instruction' => [['name' => "info\nroot"], 'name', 'Write the name before the @'],
    'another domain' => [['name' => 'info@toinen.com'], 'name', 'info@toinen.com is not an address of oma-nimi.com'],
    'no mailbox' => [['mailboxes' => ' , '], 'mailboxes', 'Write the mailbox to forward to.'],
    'half a mailbox' => [['mailboxes' => 'anna'], 'mailboxes', 'anna is not an email address'],
    'the domain itself' => [['mailboxes' => 'anna@oma-nimi.com'], 'mailboxes', 'anna@oma-nimi.com is at the same domain'],
    'the shop itself' => [['mailboxes' => 'support@northname.example'], 'mailboxes', 'can’t be forwarded to one of our own'],
    'a crowd' => [['mailboxes' => 'a@example.org b@example.org c@example.org d@example.org e@example.org f@example.org'], 'mailboxes', 'at most 5 mailboxes'],
]);

it('has a limit to the addresses of a domain and to mailboxes that haven’t answered', function () {
    app(SettingsRepository::class)->set('forwarding', 'addresses_per_domain', 2, null);
    config()->set('northname.mail_forwarding.max_unconfirmed', 2);
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $forwards = app(EmailForwards::class);
    $forwards->set($domain, $user, 'eka', 'a@example.org');
    $forwards->set($domain, $user, 'toka', 'b@example.org');

    expect(fn () => $forwards->set($domain, $user, 'kolmas', 'a@example.org'))->toThrow(ClientAreaProblem::class, 'at most 2 forwarded addresses')
        ->and(MailAlias::query()->count())->toBe(2)
        // Changing one is no new address, but a third mailbox that has to answer is too many.
        ->and(fn () => $forwards->set($domain, $user, 'toka', 'c@example.org'))->toThrow(ClientAreaProblem::class, 'haven’t answered')
        ->and($forwards->set($domain, $user, 'toka', "a@example.org, {$user->email}")->destinations()->count())->toBe(2);
});

it('switches an address off and on, changes where it goes, and removes it', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $alias = forwardedAddress($domain, $user);
    $page = route('account.domains.email', $domain);

    $this->actingAs($user)->put(route('account.domains.email.switch', [$domain, $alias]), ['on' => '0'])->assertRedirect($page)->assertSessionHasNoErrors();
    expect(mailFile('postfix/access'))->toContain('info@oma-nimi.com 550 5.2.1 ')
        ->and(mailFile('mail/ways.map'))->toBe('');
    $this->actingAs($user)->get($page)->assertSee('Switch on');

    $this->actingAs($user)->put(route('account.domains.email.switch', [$domain, $alias]), ['on' => '1'])->assertSessionHas('status', 'info@oma-nimi.com is on again.');
    expect(mailFile('mail/ways.map'))->toContain("\tanna@example.org\t");

    // The form shows what is there, and saving it moves the address.
    $this->actingAs($user)->get(route('account.domains.email', [$domain, 'address' => 'info']))->assertSee('Change where info@oma-nimi.com goes')->assertSee('value="anna@example.org"', false);
    $this->actingAs($user)->post(route('account.domains.email.store', $domain), ['name' => 'info', 'mailboxes' => $user->email])->assertSessionHasNoErrors();
    expect(MailAlias::query()->sole()->id)->toBe($alias->id)
        ->and(mailFile('mail/ways.map'))->toContain("\t{$user->email}\t")->not->toContain('anna@example.org');

    // Another domain's address isn't found through this one.
    [$other, , $elsewhere] = northnameDnsDomain($this->registry, 'toinen.com');
    $this->actingAs($other)->delete(route('account.domains.email.destroy', [$elsewhere, $alias]))->assertNotFound();

    $this->actingAs($user)->delete(route('account.domains.email.destroy', [$domain, $alias]))->assertSessionHas('status', 'info@oma-nimi.com is removed.');
    expect(MailAlias::query()->count())->toBe(0)
        ->and(mailFile('postfix/domains'))->toBe("northname.example ok\n");
});

it('lets one address be closed beside one that takes every name, and the other way round', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $info = forwardedAddress($domain, $user, 'info');
    $every = forwardedAddress($domain, $user, '*', 'anna@example.org, ben@example.org');
    $ways = fn (MailAlias $alias): string => $alias->routes()->pluck('id')->map(fn (int $id): string => "r{$id}@forward.invalid")->implode(', ');
    expect(mailFile('postfix/aliases'))->toContain("@oma-nimi.com {$ways($every)}\n", "info@oma-nimi.com {$ways($info)}\n");
    $this->actingAs($user)->get(route('account.domains.email', $domain))->assertSee('every name without an address of its own');

    // Postfix looks for the whole address first, and "info" must not fall to the one that takes the rest.
    app(EmailForwards::class)->switch($info, $user, false);
    expect(mailFile('postfix/access'))->toContain('info@oma-nimi.com 550')
        ->and(mailFile('postfix/aliases'))->toContain("@oma-nimi.com {$ways($every)}\n")->not->toContain('info@oma-nimi.com');

    app(EmailForwards::class)->switch($info->refresh(), $user, true);
    app(EmailForwards::class)->switch($every, $user, false);
    expect(mailFile('postfix/access'))->toContain("info@oma-nimi.com DUNNO\n", 'oma-nimi.com 550');
});

it('lets owners and technical members change it, and everyone in the account see it', function () {
    [$billing, $account, $domain] = northnameDnsDomain($this->registry, role: AccountRole::Billing);
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $form = ['name' => 'info', 'mailboxes' => 'anna@example.org'];

    $this->actingAs($billing)->get(route('account.domains.email', $domain))->assertOk()->assertSee('Only the account’s owners and technical members can do this.')->assertDontSee('Add the address');
    $this->actingAs($billing)->post(route('account.domains.email.store', $domain), $form)->assertSessionHasErrorsIn('mailAlias', ['mailboxes']);
    $this->actingAs($technical)->post(route('account.domains.email.store', $domain), $form)->assertSessionHasNoErrors();
    $alias = MailAlias::query()->sole();
    $this->actingAs($billing)->put(route('account.domains.email.switch', [$domain, $alias]), ['on' => '0'])->assertSessionHasErrorsIn('mailAliases', ['alias']);

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get(route('account.domains.email', $domain))->assertNotFound();
    $this->actingAs($stranger)->delete(route('account.domains.email.destroy', [$domain, $alias]))->assertNotFound();
    Livewire::actingAs($stranger)->test(MailStatusPanel::class, ['domain' => $domain])->assertNotFound();
});

it('offers nothing of it without a service box', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertSee('Set up email forwarding');
    $this->actingAs($user)->get(route('account.domains.dns.templates', $domain))->assertSee(route('account.domains.email', $domain));
    $this->get('/en/privacy')->assertSee('A mailbox gets forwarded email only once its reader has said yes');
    $this->get('/en/terms')->assertSee('at most 200 messages a day for each domain');

    withServiceBox(false);
    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertOk()->assertDontSee('Email forwarding');
    $this->actingAs($user)->get(route('account.domains.dns.templates', $domain))->assertOk()->assertDontSee('Email forwarding');
    $this->actingAs($user)->get(route('account.domains.email', $domain))->assertNotFound();
    $this->actingAs($user)->post(route('account.domains.email.store', $domain), ['name' => 'info', 'mailboxes' => 'anna@example.org'])->assertNotFound();
    $this->actingAs($user)->post(route('account.domains.email.records', $domain))->assertNotFound();
    $this->get('/en/privacy')->assertOk()->assertDontSee('forwarded email');
    // The point that says it goes with its text, rather than stay behind empty.
    expect((string) $this->get('/en/terms')->assertDontSee('messages a day for each domain')->getContent())->not->toMatch('~<li>\s*</li>~')
        ->and(fn () => app(EmailForwards::class)->set($domain, $user, 'info', 'anna@example.org'))->toThrow(ClientAreaProblem::class, 'isn’t available right now');
});

it('stops for a suspended domain, and for one that has left', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $alias = forwardedAddress($domain, $user);
    $domain->update(['suspended_at' => now()]);

    expect(mailFile('postfix/access'))->toContain("oma-nimi.com 550 5.2.1 This domain is suspended\n")
        ->and(mailFile('mail/ways.map'))->toBe('');
    $this->actingAs($user)->put(route('account.domains.email.switch', [$domain, $alias]), ['on' => '0'])->assertSessionHasErrorsIn('mailAliases', ['alias']);

    // In its grace period the registry still leads people to it; after that it doesn't.
    $domain->update(['suspended_at' => null, 'status' => DomainStatus::Expired]);
    expect(mailFile('mail/ways.map'))->toContain('info@oma-nimi.com');

    foreach ([DomainStatus::Redemption, DomainStatus::TransferredOut, DomainStatus::Deleted] as $status) {
        $domain->update(['status' => $status]);
        expect(mailFile('postfix/domains'))->toBe("northname.example ok\n");
    }
});

it('brings the domain’s email here with records the customer sees first and can undo', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $records = route('account.domains.email.records', $domain);
    $page = $this->actingAs($user)->get(route('account.domains.email', $domain))->assertOk()->assertSee('mx1.northname.example')->assertSee('Bring the email here');
    preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', (string) $page->getContent(), $shown);

    // Not what the customer saw: they look again.
    $this->actingAs($user)->post($records, ['fingerprint' => str_repeat('0', 64)])->assertSessionHasErrorsIn('mailRecords', ['records']);
    $this->actingAs($user)->post($records, ['fingerprint' => $shown[1]])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'The domain’s email comes to us within a minute or two. You can undo it on the DNS page.');

    // The zone said "no email"; that nobody sends in its name stays true.
    expect($this->dns->lines('oma-nimi.com'))->toContain('@ MX 3600 10 mx1.northname.example.', '@ TXT 3600 "v=spf1 -all"')->not->toContain('@ MX 3600 0 .')
        ->and(MailRecords::inZone($zone))->toBeTrue()
        ->and(MailRecords::arrivesHere('oma-nimi.com'))->toBeFalse();
    forwardedAddress($domain, $user);
    expect(MailRecords::arrivesHere('oma-nimi.com'))->toBeTrue();
    $this->actingAs($user)->get(route('account.domains.email', $domain))->assertDontSee('Bring the email here');
    $this->actingAs($user)->get(route('account.domains.dns.history', $domain))->assertSee('Email forwarding set up');

    $this->actingAs($user)->post(route('account.domains.dns.history.undo', [$domain, DnsZoneChange::query()->latest('id')->firstOrFail()]))->assertSessionHasNoErrors();
    expect($this->dns->lines('oma-nimi.com'))->toContain('@ MX 3600 0 .')->not->toContain('@ MX 3600 10 mx1.northname.example.')
        ->and(DnsTemplateApplication::query()->sole()->getAttribute('service_id'))->toBe(MailRecords::TEMPLATE);
});

it('says that nobody sends email for the domain only where the zone doesn’t say otherwise', function () {
    [, , , $zone] = northnameDnsDomain($this->registry);
    $adds = function () use ($zone): array {
        $lines = array_map(fn ($record): string => "{$record->name} {$record->type->value} {$record->content}", app(MailRecords::class)->plan($zone->refresh())->adds);
        sort($lines);

        return $lines;
    };
    $zone->records()->whereIn('type', [DnsRecordType::MX->value, DnsRecordType::TXT->value])->delete();
    expect($adds())->toBe(['@ MX 10 mx1.northname.example.', '@ TXT "v=spf1 -all"', '_dmarc TXT "v=DMARC1; p=reject;"']);

    // Somebody else sends for it, by SPF or with a key of their own.
    $spf = $zone->records()->create(['name' => '@', 'type' => DnsRecordType::TXT, 'ttl' => 3600, 'content' => '"v=spf1 include:_spf.example.net ~all"']);
    expect($adds())->toBe(['@ MX 10 mx1.northname.example.']);
    $spf->delete();
    $zone->records()->create(['name' => 's1._domainkey', 'type' => DnsRecordType::TXT, 'ttl' => 3600, 'content' => '"v=DKIM1; p=abc"']);
    expect($adds())->toBe(['@ MX 10 mx1.northname.example.']);
});

it('says which records to add where the DNS is somewhere else', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->get(route('account.domains.email', $domain))
        ->assertOk()
        ->assertSee('The domain’s DNS is somewhere else')
        ->assertSee('mx1.northname.example')
        ->assertSee('v=spf1 -all')
        ->assertDontSee('Bring the email here');
    $this->actingAs($user)->post(route('account.domains.email.records', $domain))->assertNotFound();
});

it('sees where the domain’s email goes', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $lookup = new FakeDnsLookup;
    app()->instance(DnsLookup::class, $lookup);
    $serves = function (string ...$servers) use ($lookup): string {
        $lookup->onServer(config('northname.dns.nameserver_addresses')[0], 'oma-nimi.com', 'MX', FakeDnsLookup::answer('oma-nimi.com', ['MX' => array_values($servers)]));

        return app(MailLiveCheck::class)->run(Domain::query()->where('name', 'oma-nimi.com')->sole())['status'][0];
    };
    expect($serves('0 .'))->toBe('Takes no email');

    app(MailRecords::class)->apply($zone, $user, null);
    expect($serves('0 .'))->toBe('On its way');
    Livewire::actingAs($user)->test(MailStatusPanel::class, ['domain' => $domain])
        ->assertSee('Looking it up…')
        ->call('check')
        ->assertSee('On its way')
        ->assertSeeHtml('wire:poll.8s="check"');

    expect($serves('10 MX1.northname.example.'))->toBe('Works');
    Livewire::actingAs($user)->test(MailStatusPanel::class, ['domain' => $domain])->call('check')->assertSee('The domain’s email comes to us.')->assertDontSeeHtml('wire:poll');

    $zone->records()->create(['name' => '@', 'type' => DnsRecordType::MX, 'ttl' => 3600, 'content' => '20 mail.other.example.']);
    expect($serves('10 mx1.northname.example.', '20 mail.other.example.'))->toBe('Leads elsewhere too');

    // Where the DNS isn't ours, a resolver is asked, and one that can't say is no news about the domain.
    [, , $elsewhere] = clientAreaDomain($this->registry, 'toinen.com');
    $lookup->onResolver('toinen.com', 'MX', FakeDnsLookup::answer('toinen.com', ['MX' => ['10 mail.other.example.']], false));
    expect(app(MailLiveCheck::class)->run($elsewhere))->toMatchArray(['status' => ['Goes elsewhere', 'muted'], 'text' => 'The domain’s email goes to mail.other.example now.', 'here' => false]);
    $lookup->onResolver('toinen.com', 'MX', new DnsAnswer(DnsAnswer::SERVFAIL));
    expect(app(MailLiveCheck::class)->run($elsewhere)['status'][0])->toBe('Not checked');
});

it('shows what became of the messages, and counts the day’s', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $alias = forwardedAddress($domain, $user, '*');
    $told = mailEvents($alias, MailVerdict::Forwarded, 2);
    $refused = ['route' => null, 'recipient' => 'Jotain+x@oma-nimi.com', 'detail' => "Spam score\n 14.2"];
    $events = [...$told, [...mailEvents($alias, MailVerdict::Refused)[0], ...$refused], mailEvents($alias, MailVerdict::Marked, detail: 'Spam score 7')[0]];
    $log = app(ForwardLog::class);
    $log->store($events);
    // Our answer got lost, so the box tells it again.
    $log->store($told);
    // An address nobody forwards, one that is gone and a word this app doesn't know leave no trace.
    $log->store([[...$told[0], 'id' => 'x1', 'route' => 'r999999'], [...$told[0], 'id' => 'x2', 'route' => 'o1'], [...$told[0], 'id' => 'x3', 'verdict' => 'other'], [...$told[0], 'id' => 'x4', 'route' => null, 'recipient' => 'a@example.net']]);

    expect(MailForwardEvent::query()->count())->toBe(4)
        ->and(ForwardLog::today($domain))->toBe(3)
        ->and(ForwardLog::allToday())->toBe(3)
        ->and(ForwardLog::counts($domain))->toEqual(['forwarded' => 2, 'marked' => 1, 'refused' => 1])
        ->and(MailForwardEvent::query()->where('verdict', 'refused')->sole())->recipient->toBe('jotain+x@oma-nimi.com')->sender_domain->toBe('sender.example')->detail->toBe('Spam score 14.2');

    $this->actingAs($user)->get(route('account.domains.email', $domain))
        ->assertSee('Forwarded today: 3 of 200.')
        ->assertSee('Refused as spam in the last 30 days: 1.')
        ->assertSee('Forwarded, looked like spam')
        ->assertSee('Spam score 7')
        ->assertSee('sender.example');
    // The filter's word in the reader's language, a mail server's as it came.
    app()->setLocale('fi');
    expect(ForwardTexts::detail('Spam score -1.5'))->toBe('Roskapostipisteet: -1.5')
        ->and(ForwardTexts::detail('550 5.1.1 user unknown'))->toBe('550 5.1.1 user unknown')
        ->and(ForwardTexts::detail(null))->toBeNull();
    app()->setLocale('en');

    $this->travel(1)->days();
    expect(ForwardLog::today($domain))->toBe(0);
});

it('pauses an address that gets little but spam, tells the people who can help it, and tries again when they say so', function () {
    config()->set('northname.mail_forwarding.spam_to_pause', 5);
    [$user, $account, $domain] = northnameDnsDomain($this->registry);
    $billing = User::factory()->create();
    $account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);
    $alias = forwardedAddress($domain, $user, '*');
    $log = app(ForwardLog::class);

    // Four are too few to tell.
    $log->store([...mailEvents($alias, MailVerdict::Forwarded), ...mailEvents($alias, MailVerdict::Marked, 4)]);
    expect($alias->refresh()->paused_at)->toBeNull();
    $log->store(mailEvents($alias, MailVerdict::Marked));

    expect($alias->refresh())->pause_reason->toBe(MailPauseReason::Spam)
        ->and(mailFile('postfix/access'))->toContain('oma-nimi.com 450');
    Notification::assertSentToTimes($user, ForwardingPaused::class, 1);
    Notification::assertNotSentTo($billing, ForwardingPaused::class);
    $log->store(mailEvents($alias, MailVerdict::Marked));
    Notification::assertSentToTimes($user, ForwardingPaused::class, 1);

    $this->actingAs($user)->get(route('account.domains.email', $domain))->assertSee('Most of the email to *@oma-nimi.com looked like spam.');
    $this->actingAs($user)->post(route('account.domains.email.resume', [$domain, $alias]))->assertSessionHas('status', 'We are trying again: email to *@oma-nimi.com goes on within a minute.');
    expect($alias->refresh()->paused_at)->toBeNull();
});

it('pauses a mailbox that refuses our mail, or whose reader calls it spam', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $alias = forwardedAddress($domain, $user, 'info', 'anna@example.org, ben@example.org');
    [$anna, $ben] = $alias->routes()->pluck('token')->all();
    $feedback = app(ForwardFeedback::class);
    $mailbox = fn (string $name): MailDestination => MailDestination::query()->where('address', "{$name}@example.org")->sole();

    // For good: at once. The other mailbox still gets its copy.
    $feedback->bounced($anna, true, 'smtp; 550 5.1.1 user unknown');
    expect($mailbox('anna'))->pause_reason->toBe(MailPauseReason::Bounces)->pause_detail->toBe('smtp; 550 5.1.1 user unknown')
        ->and(mailFile('mail/ways.map'))->toContain('ben@example.org')->not->toContain('anna@example.org');
    Notification::assertSentToTimes($user, ForwardingPaused::class, 1);
    $this->actingAs($user)->get(route('account.domains.email', $domain))->assertSee('anna@example.org refuses the email we send there.')->assertSee('user unknown');

    // Full for now: only when it goes on. Marked as spam: after a few times in a month.
    foreach (range(1, 4) as $time) {
        $feedback->bounced($ben, false, 'smtp; 452 mailbox full');
    }

    expect($mailbox('ben')->paused_at)->toBeNull();
    $feedback->bounced($ben, false, 'smtp; 452 mailbox full');
    expect($mailbox('ben')->pause_reason)->toBe(MailPauseReason::Bounces);

    $this->actingAs($user)->post(route('account.domains.email.resume', [$domain, $alias]))->assertSessionHasNoErrors();
    expect(MailDestination::query()->whereNotNull('paused_at')->count())->toBe(0);

    foreach (range(1, 3) as $time) {
        $feedback->complained($ben, 'Marked as spam by the recipient');
        $this->travel(8)->days();
    }

    expect($mailbox('ben')->pause_reason)->toBe(MailPauseReason::Complaints)
        ->and(ForwardLog::counts($domain))->toEqual(['bounced' => 6, 'complained' => 3])
        ->and(MailForwardEvent::query()->where('mail_destination_id', $mailbox('anna')->id)->count())->toBe(1);

    // A token nobody has any more, after the address was removed for instance.
    $feedback->bounced('gone', true, 'x');
    $feedback->complained('gone', 'x');
    expect(MailForwardEvent::query()->count())->toBe(9);
});

it('shows staff every forwarded address, and what they pause stays paused', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $alias = forwardedAddress($domain, $user);
    $support = User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create();
    $this->actingAs($support);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->get(MailAliasResource::getUrl())->assertOk()->assertSee('info@oma-nimi.com')->assertSee('anna@example.org');
    $this->get("/admin/domains/{$domain->id}")->assertOk()->assertSee('info@oma-nimi.com');
    Livewire::test(ListMailAliases::class)->searchTable('anna@example.org')->assertCanSeeTableRecords([$alias])->searchTable('ben@example.org')->assertCanNotSeeTableRecords([$alias]);
    Livewire::test(ListMailAliases::class)->callTableAction('pauseForwarding', $alias);

    expect($alias->refresh()->pause_reason)->toBe(MailPauseReason::Staff)
        ->and(AuditLog::query()->where('event', 'mail.alias_paused')->sole()->getAttribute('user_id'))->toBe($support->id);

    // Neither trying again nor saving it anew opens it.
    $this->actingAs($user)->get(route('account.domains.email', $domain))->assertSee('We have paused this address. Ask us why through support.');
    $this->actingAs($user)->post(route('account.domains.email.resume', [$domain, $alias]))->assertSessionHasErrorsIn('mailAliases', ['alias']);
    app(EmailForwards::class)->set($domain, $user, 'info', $user->email);
    expect($alias->refresh()->pause_reason)->toBe(MailPauseReason::Staff);

    $this->actingAs(User::factory()->staff(StaffRole::ReadOnly)->withAppAuthentication()->create());
    Livewire::test(ListMailAliases::class)->assertTableActionHidden('resumeForwarding', $alias);
    $this->actingAs($support);
    Livewire::test(ListMailAliases::class)->callTableAction('resumeForwarding', $alias);
    expect($alias->refresh()->paused_at)->toBeNull();

    withServiceBox(false);
    $this->get(MailAliasResource::getUrl())->assertForbidden();
});

it('tells the health check whether the addresses and the records agree', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $lookup = new FakeDnsLookup;
    $lookup->onResolver('oma-nimi.com', 'TXT', FakeDnsLookup::answer('oma-nimi.com', ['TXT' => ['"v=spf1 -all"']], false));
    $lookup->onResolver('_dmarc.oma-nimi.com', 'TXT', FakeDnsLookup::answer('_dmarc.oma-nimi.com', ['TXT' => ['"v=DMARC1; p=reject;"']], false));
    $lookup->onResolver('mx1.northname.example', 'A', FakeDnsLookup::answer('mx1.northname.example', ['A' => ['203.0.113.50']], false));
    $finds = function (string $mx) use ($domain, $lookup): array {
        $lookup->onResolver('oma-nimi.com', 'MX', FakeDnsLookup::answer('oma-nimi.com', ['MX' => [$mx]], false));
        $context = new HealthContext($domain->refresh(), 'oma-nimi.com', 'com', [], $lookup, new FakeTlsProbe, microtime(true) + 30);
        $context->delegated = true;
        $findings = (new MailCheck)->run($context);
        expect($findings)->toHaveCount(1);
        // In words, and with the way there.
        expect(HealthTexts::text($findings[0], $domain, true)[0])->not->toBe($findings[0]->code)
            ->and(HealthTexts::fix($findings[0], $domain, true)[1] ?? null)->toBe(str_starts_with($findings[0]->code, 'mail.no_email') ? null : route('account.domains.email', $domain));

        return [$findings[0]->code, $findings[0]->severity];
    };

    expect($finds('0 .'))->toBe(['mail.no_email', HealthSeverity::Ok])
        ->and($finds('10 mx1.northname.example.'))->toBe(['mail.forward_empty', HealthSeverity::Warn]);
    forwardedAddress($domain, $user);
    expect($finds('10 mx1.northname.example.'))->toBe(['mail.forwarded', HealthSeverity::Ok])
        ->and($finds('0 .'))->toBe(['mail.not_forwarded', HealthSeverity::Warn]);
});

it('is on the domain’s page and in the customer’s own data', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $alias = forwardedAddress($domain, $user);
    app(ForwardLog::class)->store(mailEvents($alias, MailVerdict::Forwarded));

    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertSee('info@oma-nimi.com')->assertSee('→ anna@example.org')->assertSee('Change the addresses');

    $exported = app(DataExport::class)->for($user)['accounts'][0]['domains'][0];
    expect($exported['email_forwarding'][0])->toMatchArray(['address' => 'info@oma-nimi.com', 'on' => true])
        ->and($exported['email_forwarding'][0]['to'][0]['mailbox'])->toBe('anna@example.org')
        ->and($exported['forwarded_email'][0])->toMatchArray(['to' => 'info@oma-nimi.com', 'from_domain' => 'sender.example', 'result' => 'forwarded']);
});

it('speaks the language of whoever set it up to the mailbox, in the shop’s own name', function (string $locale) {
    asAnotherShop();
    withServiceBox();
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $user->update(['locale' => $locale]);
    $alias = app(EmailForwards::class)->set($domain, $user, 'info', 'anna@example.org');
    $mailbox = MailDestination::query()->sole();
    $pages = [
        (string) $this->get(Destinations::link($mailbox))->assertOk()->assertSee("<html lang=\"{$locale}\"", false)->getContent(),
        (string) $this->actingAs($user)->get(route('account.domains.email', $domain))->assertOk()->getContent(),
        (string) $this->actingAs($user)->get(route('account.domains.show', $domain))->assertOk()->getContent(),
    ];

    foreach ($pages as $html) {
        expect($html)->toContain('Esimerkki Domains')->and(tracesOfNorthname($html))->toBe([]);
    }

    expect($pages[1])->toContain('mx1.esimerkki.example')
        ->and($alias->address())->toBe('info@oma-nimi.com');
})->with(['en', 'fi', 'sv']);
