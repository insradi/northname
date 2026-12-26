<?php

use App\Enums\AccountRole;
use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\CustomerNoticeStatus;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\MailStatus;
use App\Jobs\SendCustomerNotices;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\CustomerNotice;
use App\Models\CustomerNoticeDelivery;
use App\Models\Domain;
use App\Models\MailLog;
use App\Models\Tld;
use App\Models\User;
use App\Node\Sleeper;
use App\Notices\Audience;
use App\Notices\NoticeProblem;
use App\Notices\NoticeSender;
use App\Notices\SiteNotices;
use App\Notices\UsualTexts;
use App\Notifications\CustomerNoticeEmail;
use App\Privacy\Anonymiser;
use App\Privacy\DataExport;
use App\Settings\SettingsRepository;
use App\Support\Localization\Locales;
use App\Support\Text\MarkdownFile;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\TravellingSleeper;

/*
 * P56: notices to every customer. Staff write one once, in each language; every account hears of it, and nobody twice, whatever
 * happens to the queue or the mail server meanwhile.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 09:00:00', 'UTC'));
    app()->instance(Sleeper::class, new TravellingSleeper);
    // The tests take the job's place, a stretch at a time.
    Queue::fake([SendCustomerNotices::class]);
    $this->owner = User::factory()->staff()->create(['name' => 'Olli Omistaja', 'email' => 'olli@example.org']);
    storefrontCatalogue();
});

/**
 * An account with one owner and, unless told otherwise, a .com domain.
 *
 * @param  array<string, mixed>  $user
 */
function noticeCustomer(string $name, array $user = [], ?string $domain = '', AccountRole $role = AccountRole::Owner): Account
{
    $account = Account::factory()->create(['name' => $name]);
    $account->users()->attach(User::factory()->create(['name' => $name, 'email' => mb_strtolower($name).'@example.org', ...$user])->id, ['role' => $role->value]);

    if ($domain !== null) {
        noticeDomain($account, $domain === '' ? mb_strtolower($name).'.com' : $domain);
    }

    return $account;
}

function noticeDomain(Account $account, string $name, ?string $holder = null, DomainStatus $status = DomainStatus::Active): Domain
{
    $tld = Tld::query()->where('name', substr($name, strrpos($name, '.') + 1))->sole();
    $domain = Domain::factory()->for($account)->for($tld)->create(['name' => $name, 'unicode_name' => $name, 'status' => $status]);
    $domain->contacts()->attach(Contact::factory()->for($account)->create(['email' => $holder ?? 'haltija@'.$name])->id, ['role' => DomainContactRole::Registrant->value]);

    return $domain;
}

/**
 * A change of the terms in forty days, ready to go to everybody.
 *
 * @param  array<string, mixed>  $with
 */
function noticeDraft(array $with = []): CustomerNotice
{
    return CustomerNotice::create([
        'kind' => CustomerNoticeKind::Terms,
        'audience' => CustomerNoticeAudience::Everybody,
        'takes_effect_on' => now()->addDays(40)->toDateString(),
        'texts' => [
            'en' => ['subject' => 'Our terms change on :date', 'body' => "From :date :brand has new [terms](route:legal.terms).\n\n- One <b>point</b>\n- Another"],
            'fi' => ['subject' => 'Ehtomme muuttuvat :date', 'body' => 'Uudet [ehdot](route:legal.terms) tulevat voimaan :date.'],
            'sv' => ['subject' => 'Våra villkor ändras :date', 'body' => 'Nya [villkor](route:legal.terms) gäller från :date.'],
        ],
        ...$with,
    ]);
}

/**
 * As the scheduler does, until nobody is left.
 */
function noticeRounds(int $most = 20): void
{
    for ($round = 0; $round < $most && NoticeSender::hasWork(); $round++) {
        app(NoticeSender::class)->run();
        test()->travel(1)->minutes();
    }
}

/**
 * The mailboxes that got the notice, with how often.
 *
 * @return array<string, int>
 */
function noticeMailboxes(): array
{
    $got = array_count_values(MailLog::query()->where('notification', CustomerNoticeEmail::class)->where('status', MailStatus::Sent->value)->pluck('recipient')->all());
    ksort($got);

    return $got;
}

it('reaches every account once, in each reader’s language, and writes down who was told', function () {
    app(SettingsRepository::class)->set('email', 'mailer', 'smtp', null);
    config()->set('northname.notices.per_minute', 20);

    $anna = noticeCustomer('Anna');
    $bert = noticeCustomer('Bert', ['locale' => 'fi']);
    // Carla is in two accounts: one email, and a record for each of them.
    $carla = noticeCustomer('Carla', ['locale' => 'sv']);
    $firm = Account::factory()->create(['name' => 'Yritys Oy']);
    $firm->users()->attach($carla->users()->sole()->id, ['role' => AccountRole::Owner->value]);
    $firm->users()->attach(User::factory()->create(['email' => 'laskut@example.org'])->id, ['role' => AccountRole::Billing->value]);

    foreach (range(1, 30) as $number) {
        noticeCustomer("Muu{$number}", domain: null);
    }

    // Not customers, or not any more.
    noticeCustomer('Vieras', ['email_verified_at' => null], domain: null);
    noticeCustomer('Suljettu', ['closed_at' => now()])->update(['closed_at' => now()]);
    $staffed = noticeCustomer('Henkilo', ['is_staff' => true]);

    $notice = noticeDraft();
    app(NoticeSender::class)->send($notice, $this->owner);
    Queue::assertPushed(SendCustomerNotices::class);

    expect($notice->refresh()->status)->toBe(CustomerNoticeStatus::Sending);
    noticeRounds();

    $got = noticeMailboxes();

    expect($notice->refresh()->status)->toBe(CustomerNoticeStatus::Sent)
        ->and($got)->toHaveCount(33)
        ->and(array_unique(array_values($got)))->toBe([1])
        ->and(array_keys($got))->toContain('anna@example.org', 'bert@example.org', 'carla@example.org', 'muu30@example.org')
        ->and(array_keys($got))->not->toContain('laskut@example.org', 'vieras@example.org', 'suljettu@example.org', 'henkilo@example.org')
        // A record for each account, also for the second one of somebody who has one email.
        ->and($notice->deliveries()->distinct()->count('account_id'))->toBe(34)
        ->and($notice->deliveries()->whereBelongsTo($firm)->sole()->sameAs?->account_id)->toBe($carla->id)
        ->and($notice->deliveries()->whereBelongsTo($firm)->sole()->mailStatus())->toBe(MailStatus::Sent)
        ->and(Audience::unreachable($notice)->pluck('accounts.id')->all())->toBe([$staffed->id]);

    $subjects = MailLog::query()->where('notification', CustomerNoticeEmail::class)->pluck('subject', 'recipient');
    expect($subjects['anna@example.org'])->toBe('Our terms change on 13 February 2027')
        ->and($subjects['bert@example.org'])->toStartWith('Ehtomme muuttuvat 13. helmikuuta 2027')
        ->and($subjects['carla@example.org'])->toStartWith('Våra villkor ändras 13 februari 2027');

    // Twenty a minute, no more.
    $first = MailLog::query()->where('notification', CustomerNoticeEmail::class)->min('created_at');
    expect(MailLog::query()->where('notification', CustomerNoticeEmail::class)->where('created_at', '<', CarbonImmutable::parse($first)->addMinute())->count())->toBeLessThanOrEqual(20);

    expect(AuditLog::query()->where('event', 'notice.account_told')->where('account_id', $anna->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'notice.finished')->sole()->getAttribute('context'))->toMatchArray(['notice' => $notice->uuid, 'accounts' => 34, 'not_reachable' => 1]);

    // Whoever sent it hears that it is done.
    expect($this->owner->notifications()->sole()->data['body'])->toBe('“Our terms change on 13 February 2027” went to 34 account(s). One more has nobody we can write to: Support → Notices says which.');

    // And nothing more leaves, however often the scheduler asks.
    noticeRounds(3);
    app(NoticeSender::class)->run();
    expect(noticeMailboxes())->toBe($got);
});

it('tells accounts opened before the day too, and nobody after it', function () {
    noticeCustomer('Anna');
    $notice = noticeDraft();
    app(NoticeSender::class)->send($notice, $this->owner);
    noticeRounds();
    expect(noticeMailboxes())->toBe(['anna@example.org' => 1])->and(NoticeSender::hasWork())->toBeFalse();

    // Somebody signs up. Until they have confirmed the address, it could be anybody's.
    $new = noticeCustomer('Uusi', ['email_verified_at' => null], domain: null);
    expect(NoticeSender::hasWork())->toBeFalse();
    $new->users()->sole()->markEmailAsVerified();
    expect(NoticeSender::hasWork())->toBeTrue();
    noticeRounds();
    expect(noticeMailboxes())->toBe(['anna@example.org' => 1, 'uusi@example.org' => 1]);

    $this->travelTo($notice->takes_effect_on->addDay());
    noticeCustomer('Myohempi');
    expect(NoticeSender::hasWork())->toBeFalse();
    app(NoticeSender::class)->run();
    expect(noticeMailboxes())->toHaveCount(2);
});

it('makes it one email when a job dies, a mail server fails or two workers meet', function () {
    foreach (['Anna', 'Bert', 'Carla'] as $name) {
        noticeCustomer($name);
    }

    $notice = noticeDraft();
    app(NoticeSender::class)->send($notice, $this->owner);

    // The mail server is down. One try, and the rest wait for the next minute.
    $channels = app(ChannelManager::class);
    Notification::shouldReceive('sendNow')->once()->andThrow(new RuntimeException('Connection refused'));
    app(NoticeSender::class)->run();
    $tried = $notice->deliveries()->where('tries', 1)->sole();

    expect($notice->deliveries()->count())->toBe(3)
        ->and($tried->sent_at)->toBeNull()
        ->and($tried->claimed_at)->toBeNull()
        ->and($tried->problem)->toBe('Connection refused')
        ->and((int) now()->diffInMinutes($tried->next_try_at))->toBeGreaterThanOrEqual(4)
        ->and($tried->trouble())->toBe('Tried 1 time(s): Connection refused');

    Notification::swap($channels);

    // It is back. The next one is in the hands of a job that dies after the email has left, and one before.
    [$left, $lost] = $notice->deliveries()->where('tries', 0)->orderBy('id')->get()->all();
    MailLog::create(['recipient' => $left->email, 'subject' => $notice->text('en')->subject, 'notification' => CustomerNoticeEmail::class, 'status' => MailStatus::Sent]);
    $notice->deliveries()->whereKey([$left->id, $lost->id])->update(['claimed_at' => now()]);

    // While it may still be at work, nobody touches them.
    app(NoticeSender::class)->run();
    expect($left->refresh()->sent_at)->toBeNull()->and($lost->refresh()->sent_at)->toBeNull();

    $this->travel(11)->minutes();
    noticeRounds();

    expect($left->refresh()->sent_at)->not->toBeNull()
        ->and($left->mail_log_id)->not->toBeNull()
        ->and(MailLog::query()->where('recipient', $left->email)->count())->toBe(1)
        ->and(MailLog::query()->where('recipient', $lost->email)->count())->toBe(1)
        ->and(MailLog::query()->where('recipient', $tried->email)->count())->toBe(1)
        ->and($notice->refresh()->status)->toBe(CustomerNoticeStatus::Sent);

    // One job at a time, whoever asks.
    expect((new SendCustomerNotices)->uniqueFor)->toBeGreaterThan((new SendCustomerNotices)->timeout);
});

it('gives up an address after five tries, and says so', function () {
    noticeCustomer('Anna');
    $notice = noticeDraft();
    app(NoticeSender::class)->send($notice, $this->owner);
    $channels = app(ChannelManager::class);
    Notification::shouldReceive('sendNow')->times(5)->andThrow(new RuntimeException('550 no such user'));

    foreach (range(1, 5) as $_) {
        app(NoticeSender::class)->run();
        $this->travel(13)->hours();
    }

    Notification::swap($channels);
    app(NoticeSender::class)->run();
    $delivery = $notice->deliveries()->sole();
    expect($delivery->tries)->toBe(5)
        ->and($delivery->trouble())->toBe('Given up: 550 no such user')
        ->and(CustomerNoticeDelivery::troubled($notice->deliveries()->getQuery())->count())->toBe(1)
        ->and($notice->refresh()->status)->toBe(CustomerNoticeStatus::Sent);
});

it('goes only to those it concerns: a registry’s customers, listed domains, the technical members, holders', function () {
    $com = noticeCustomer('Anna');
    $fi = noticeCustomer('Bert', domain: 'bert.fi');
    $fi->users()->attach(User::factory()->create(['email' => 'tekniikka@example.org'])->id, ['role' => AccountRole::Technical->value]);
    noticeDomain($fi, 'bert.com', 'bert@example.org');
    noticeDomain($fi, 'toinen.fi', 'Asiakas@Example.net');
    noticeDomain($fi, 'poissa.fi', 'poissa@example.net', DomainStatus::TransferredOut);
    noticeCustomer('Carla', domain: null);

    $to = fn (CustomerNotice $notice): array => Audience::waiting($notice)->orderBy('id')->get()
        ->mapWithKeys(fn (Account $account): array => [$account->name => array_column(Audience::in($account, $notice), 'email')])->all();

    expect($to(noticeDraft()))->toBe(['Anna' => ['anna@example.org'], 'Bert' => ['bert@example.org'], 'Carla' => ['carla@example.org']])
        ->and($to(noticeDraft(['audience' => CustomerNoticeAudience::WithDomains])))->toBe(['Anna' => ['anna@example.org'], 'Bert' => ['bert@example.org']])
        ->and($to(noticeDraft(['audience' => CustomerNoticeAudience::Registries, 'registries' => ['fi_epp']])))->toBe(['Bert' => ['bert@example.org']])
        // An incident is also for those who look after the technical side.
        ->and($to(noticeDraft(['kind' => CustomerNoticeKind::Incident, 'audience' => CustomerNoticeAudience::Listed, 'domains' => ['bert.fi']])))->toBe(['Bert' => ['bert@example.org', 'tekniikka@example.org']])
        // Holders nobody in the account has the address of, for the domains it is about. Not of one that has left.
        ->and($to(noticeDraft(['kind' => CustomerNoticeKind::Closing, 'tell_holders' => true])))->toBe([
            'Anna' => ['anna@example.org', 'haltija@anna.com'], 'Bert' => ['bert@example.org', 'haltija@bert.fi', 'asiakas@example.net'], 'Carla' => ['carla@example.org'],
        ])
        ->and($to(noticeDraft(['audience' => CustomerNoticeAudience::Listed, 'domains' => ['toinen.fi'], 'tell_holders' => true])))->toBe(['Bert' => ['bert@example.org', 'asiakas@example.net']])
        ->and($to(noticeDraft(['audience' => CustomerNoticeAudience::Site])))->toBe([]);

    // An account nobody is in any more can still be reached through the holder.
    $com->users()->detach();
    expect($to(noticeDraft(['audience' => CustomerNoticeAudience::Listed, 'domains' => ['anna.com']])))->toBe([])
        ->and($to(noticeDraft(['audience' => CustomerNoticeAudience::Listed, 'domains' => ['anna.com'], 'tell_holders' => true])))->toBe(['Anna' => ['haltija@anna.com']]);
});

it('says why somebody gets it, and lets HTML and names be text', function () {
    $account = noticeCustomer('Anna', domain: 'anna.fi');
    $account->update(['name' => 'Anna [tästä](https://evil.example)']);
    $second = Account::factory()->create(['name' => 'Toinen']);
    $second->users()->attach($account->users()->sole()->id, ['role' => AccountRole::Owner->value]);
    $notice = noticeDraft(['tell_holders' => true]);
    app(NoticeSender::class)->send($notice, $this->owner);

    $mails = [];
    Notification::fake();
    app(NoticeSender::class)->run();
    Notification::assertSentOnDemand(CustomerNoticeEmail::class, function (CustomerNoticeEmail $email, array $channels, AnonymousNotifiable $to) use (&$mails): bool {
        app()->setLocale('en');
        $mails[$to->routes['mail']] = (string) $email->toMail($to)->render();

        return true;
    });

    expect(array_keys($mails))->toBe(['anna@example.org', 'haltija@anna.fi'])
        ->and(readable($mails['anna@example.org']))
        ->toContain('From 13 February 2027 '.config('app.name').' has new terms .')
        ->toContain('One <b>point</b>')
        ->toContain('because you look after the accounts Anna [tästä](https://evil.example), Toinen at')
        ->toContain('there is nothing to unsubscribe from')
        ->and($mails['anna@example.org'])->toContain('href="'.route('legal.terms', ['locale' => 'en']).'"')
        ->toContain(route('notices.show', ['locale' => 'en', 'notice' => $notice->uuid]))
        ->not->toMatch('/<a[^>]*evil\.example/')
        ->and(readable($mails['haltija@anna.fi']))->toContain('because you are the holder of anna.fi, which is registered through');
});

it('doesn’t leave before everything is in order, nor late without a word', function () {
    noticeCustomer('Anna');
    $sender = app(NoticeSender::class);
    $usual = noticeDraft(['texts' => UsualTexts::of(CustomerNoticeKind::Terms)]);

    expect(NoticeSender::problems($usual))->toHaveCount(3)
        ->and(NoticeSender::problems($usual)[1])->toStartWith('Still to be filled in, or taken out, in Finnish: {{yksi kohta')
        ->and(NoticeSender::problems(noticeDraft()))->toBe([])
        ->and(NoticeSender::problems(noticeDraft(['texts' => ['en' => ['subject' => 'On :date', 'body' => '[x](route:no.such.page) :date']]])))
        ->toMatchArray([1 => 'The Finnish subject is missing.', 2 => 'The Swedish subject is missing.'])
        ->and(NoticeSender::problems(noticeDraft(['texts' => ['en' => ['subject' => 'On :date', 'body' => '[x](route:no.such.page)']]]))[0])->toStartWith('A link in the English text leads to no page of ours')
        ->and(NoticeSender::problems(noticeDraft(['takes_effect_on' => null])))->toBe(['It has to say on which day it takes effect.'])
        ->and(NoticeSender::problems(noticeDraft(['takes_effect_on' => now()->toDateString()])))->toBe(['The day it takes effect (2027-01-04) isn’t ahead any more.'])
        ->and(NoticeSender::problems(noticeDraft(['audience' => CustomerNoticeAudience::Listed, 'domains' => ['anna.com', 'muualla.fi']])))->toBe(['Not a domain in an account here: muualla.fi.'])
        ->and(NoticeSender::problems(noticeDraft(['audience' => CustomerNoticeAudience::Registries, 'registries' => ['ovh']])))->toBe(['There is no account it would go to.'])
        ->and(NoticeSender::problems(noticeDraft(['audience' => CustomerNoticeAudience::Site])))->toBe(['Say until when it stands on the site: nobody gets it by email.']);

    $noDay = noticeDraft(['texts' => array_map(fn (array $text): array => ['subject' => 'x', 'body' => 'y'], noticeDraft()->texts)]);
    expect(NoticeSender::problems($noDay)[0])->toBe('The English text doesn’t name the day. Write :date where it belongs.');

    expect(fn () => $sender->send($usual, $this->owner))->toThrow(NoticeProblem::class, 'Still to be filled in');

    // Thirty days for the terms, two weeks for a shop that closes, no time at all for an incident.
    foreach ([[CustomerNoticeKind::Terms, 30], [CustomerNoticeKind::Feature, 30], [CustomerNoticeKind::Closing, 14]] as [$kind, $days]) {
        expect(NoticeSender::late(noticeDraft(['kind' => $kind, 'takes_effect_on' => now()->addDays($days)->toDateString()])))->toBeNull()
            ->and(NoticeSender::late(noticeDraft(['kind' => $kind, 'takes_effect_on' => now()->addDays($days - 1)->toDateString()])))->toContain("at least {$days} days before");
    }

    expect(NoticeSender::late(noticeDraft(['kind' => CustomerNoticeKind::Incident, 'takes_effect_on' => now()->addDay()->toDateString()])))->toBeNull();

    $late = noticeDraft(['takes_effect_on' => now()->addDays(12)->toDateString()]);
    expect(fn () => $sender->send($late, $this->owner))->toThrow(NoticeProblem::class, 'From today it is 12.');
    $sender->send($late, $this->owner, lateAllTheSame: true);
    expect($late->status)->toBe(CustomerNoticeStatus::Sending)
        ->and(AuditLog::query()->where('event', 'notice.sent')->sole()->getAttribute('context'))->toMatchArray(['kind' => 'terms', 'late' => true])
        ->and(fn () => $sender->send($late, $this->owner, true))->toThrow(NoticeProblem::class, 'sent already');

    // What customers have can't be rewritten or taken away.
    expect(fn () => $late->update(['texts' => []]))->toThrow(LogicException::class)
        ->and(fn () => $late->refresh()->delete())->toThrow(LogicException::class);
});

it('stops, and goes on with those who don’t have it yet', function () {
    foreach (range(1, 5) as $number) {
        noticeCustomer("Muu{$number}");
    }

    config()->set('northname.notices.run_seconds', 2);
    $sender = app(NoticeSender::class);
    $notice = noticeDraft();
    $sender->send($notice, $this->owner);
    $sender->run();
    $had = noticeMailboxes();
    expect(count($had))->toBeGreaterThan(0)->toBeLessThan(5);

    $sender->stop($notice, $this->owner);
    noticeRounds(3);
    expect(noticeMailboxes())->toBe($had)
        ->and($notice->status)->toBe(CustomerNoticeStatus::Stopped)
        ->and(fn () => $sender->stop($notice, $this->owner))->toThrow(NoticeProblem::class);

    $sender->goOn($notice, $this->owner);
    noticeRounds();
    expect(noticeMailboxes())->toHaveCount(5)
        ->and(array_unique(array_values(noticeMailboxes())))->toBe([1])
        ->and($notice->refresh()->status)->toBe(CustomerNoticeStatus::Sent);
});

it('shows a notice on its own page in each language, and on every page of the site while it should', function () {
    noticeCustomer('Anna');
    $draft = noticeDraft(['shown_until' => now()->addDays(2)]);
    $this->get("/en/notices/{$draft->uuid}")->assertNotFound();
    $this->get('/en')->assertDontSee('Our terms change');

    app(NoticeSender::class)->send($draft, $this->owner);

    $page = $this->get("/en/notices/{$draft->uuid}")->assertOk();
    expect(readable((string) $page->getContent()))->toContain('Our terms change on 13 February 2027')->toContain('A notice to our customers, 4 January 2027.')->toContain('One <b>point</b>')
        ->and((string) $page->getContent())->toContain('<meta name="robots" content="noindex">')->toContain('<ul>');
    $this->get("/fi/notices/{$draft->uuid}")->assertOk()->assertSee('Ehtomme muuttuvat 13. helmikuuta 2027');
    $this->get('/en/notices/0199a7c4-2f5e-7c31-9b1d-5d1f6d2c8a10')->assertNotFound();

    // One line on top of every page, in the reader's language.
    $this->get('/sv/prices')->assertSee('Våra villkor ändras 13 februari 2027')->assertSee("/sv/notices/{$draft->uuid}");
    $this->get('/login')->assertSee('Our terms change on 13 February 2027');

    app(NoticeSender::class)->showUntil($draft, null, $this->owner);
    $this->get('/sv/prices')->assertDontSee('Våra villkor ändras');

    // It goes by itself when its time is over, although the answer is kept for a while.
    app(NoticeSender::class)->showUntil($draft, now()->addMinute(), $this->owner);
    expect(SiteNotices::current())->toHaveCount(1)
        // Its own page doesn't send its reader to itself.
        ->and(SiteNotices::current(SiteNotices::current()[0]['uuid']))->toBe([]);
    $this->travel(61)->seconds();
    expect(SiteNotices::current())->toBe([]);

    // One that nobody gets by email.
    $site = noticeDraft(['audience' => CustomerNoticeAudience::Site, 'kind' => CustomerNoticeKind::Maintenance, 'takes_effect_on' => null, 'shown_until' => now()->addHour(), 'texts' => [
        'en' => ['subject' => 'Maintenance tonight', 'body' => 'Back soon.'], 'fi' => ['subject' => 'Huolto illalla', 'body' => 'Pian takaisin.'], 'sv' => ['subject' => 'Underhåll i kväll', 'body' => 'Snart tillbaka.'],
    ]]);
    app(NoticeSender::class)->send($site, $this->owner);
    expect($site->status)->toBe(CustomerNoticeStatus::Sent)->and($site->deliveries()->count())->toBe(0);
    $this->get('/fi')->assertSee('Huolto illalla');
});

it('shows an account what it was told, exports it, and forgets the address with the person', function () {
    $account = noticeCustomer('Anna', ['locale' => 'fi']);
    $user = $account->users()->sole();
    $other = noticeCustomer('Bert');
    $notice = noticeDraft();
    app(NoticeSender::class)->send($notice, $this->owner);
    noticeRounds();
    $untold = noticeDraft(['audience' => CustomerNoticeAudience::Listed, 'domains' => ['bert.com'], 'texts' => ['en' => ['subject' => 'Only for Bert :date', 'body' => 'x'], 'fi' => ['subject' => 'Vain Bertille :date', 'body' => 'x'], 'sv' => ['subject' => 'Bara för Bert :date', 'body' => 'x']]]);
    app(NoticeSender::class)->send($untold, $this->owner);
    noticeRounds();

    $this->actingAs($user)->get('/account')->assertOk()->assertSee('Ehtomme muuttuvat 13. helmikuuta 2027')->assertDontSee('Vain Bertille')->assertSee("/fi/notices/{$notice->uuid}");

    app()->setLocale('fi');
    expect(app(DataExport::class)->for($user)['accounts'][0]['notices'])->toHaveCount(1)
        ->and(app(DataExport::class)->for($user)['accounts'][0]['notices'][0])->toMatchArray(['subject' => 'Ehtomme muuttuvat 13. helmikuuta 2027', 'to' => 'anna@example.org']);

    app(Anonymiser::class)->user($user);
    $delivery = $notice->deliveries()->whereBelongsTo($account)->sole();
    expect($delivery->email)->toBeNull()->and($delivery->sent_at)->not->toBeNull()
        ->and($notice->deliveries()->whereBelongsTo($other)->sole()->email)->toBe('bert@example.org');
});

it('has a usual text for each kind, the same in every language', function () {
    foreach (CustomerNoticeKind::cases() as $kind) {
        $texts = UsualTexts::of($kind);
        expect(array_keys($texts))->toBe($kind->hasUsualText() ? Locales::codes() : [], $kind->value);

        $shape = [];

        foreach ($texts as $locale => $text) {
            $all = $text['subject']."\n".$text['body'];
            preg_match_all('/\]\((route:[^)]+)\)/', $all, $links);
            sort($links[1]);
            $shape[$locale] = [
                'links' => $links[1],
                'open' => count(UsualTexts::unfilled($all)) > 0,
                'points' => preg_match_all('/^(?:-|\d+\.) /m', $text['body']),
                'paragraphs' => count(explode("\n\n", $text['body'])),
                'day' => str_contains($all, ':date'),
            ];

            // Every link leads somewhere, and nobody is promised another shop's name.
            Locales::apply($locale);
            expect(MarkdownFile::html($text['body'], ['date' => 'x']))->not->toContain('route:')
                ->and($all)->not->toContain('Northname')
                ->and(str_contains($all, ':date'))->toBe($kind->needsDate(), "{$locale}/{$kind->value}");
        }

        foreach ($shape as $locale => $one) {
            expect($one)->toBe($shape['en'], "{$locale}/{$kind->value}");
        }
    }
});
