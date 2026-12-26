<?php

use App\Enums\AccountRole;
use App\Enums\WatchEnd;
use App\Enums\WatchNews;
use App\Enums\WatchStage;
use App\Livewire\ClientArea\WatchedNames;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Account;
use App\Models\NameWatch;
use App\Models\Tld;
use App\Models\User;
use App\NameWatch\WatchTexts;
use App\Notifications\WatchedNameNews;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P65: how customers have us watch a name, from a taken search result or the page of watched names, and what they see
 * there. "Now" is noon on 10 March 2027.
 */

beforeEach(function () {
    Notification::fake();
    storefrontCatalogue();
    $this->rdap = watchedWorld();
    $this->registry = app(BackendManager::class)->fake();
    [$this->user, $this->account] = clientAreaDomain($this->registry);
});

/**
 * A watch in the test's account.
 *
 * @param  array<string, mixed>  $state
 */
function watchFor(Account $account, User $user, string $name, array $state = []): NameWatch
{
    return NameWatch::factory()->for($account)->for($user)->for(Tld::query()->where('name', substr($name, strrpos($name, '.') + 1))->sole())->create(['domain' => $name, ...$state]);
}

it('watches a name from the page, and shows what the first look finds', function () {
    $this->registry->taken('varattu.fi');
    $this->rdap->registered('varattu.fi', '2028-08-15T15:02:40+03:00');

    $this->actingAs($this->user)->post(route('account.watched-names.store'), ['name' => ' https://www.Varattu.fi/sivu '])
        ->assertRedirect(route('account.watched-names'))
        ->assertSessionHas('status', 'We are watching varattu.fi for you.');

    $watch = NameWatch::query()->sole();
    expect($watch->domain)->toBe('varattu.fi')
        ->and($watch->stage)->toBe(WatchStage::Taken)
        ->and($watch->getAttribute('user_id'))->toBe($this->user->id)
        ->and($watch->ends_at?->toDateString())->toBe('2028-03-10')
        // A day is the registry's: Finnish.
        ->and($watch->free_from?->toDateTimeString())->toBe('2028-09-15 12:02:40');

    $this->actingAs($this->user)->get(route('account.watched-names'))
        ->assertOk()
        ->assertSee('varattu.fi')
        ->assertSee('Somebody has it until 15 August 2028.')
        ->assertSee('You watch 1 of the 25 names an account can.')
        ->assertDontSee('Salainen Haltija');

    // The record of who has it goes nowhere.
    expect(json_encode($watch->getAttributes()))->not->toContain('Haltija');
    Notification::assertNothingSent();
});

it('doesn’t watch what it can’t', function (string $typed, string $says) {
    $this->actingAs($this->user)->from(route('account.watched-names'))->post(route('account.watched-names.store'), ['name' => $typed])
        ->assertRedirect(route('account.watched-names'))
        ->assertSessionHasErrorsIn('watch', ['name' => $says]);

    expect(NameWatch::query()->count())->toBe(0);
})->with([
    'no ending' => ['varattu', 'Write the whole name with its ending, such as example.com.'],
    'no name at all' => ['-huono-.fi', 'Write the whole name with its ending, such as example.com.'],
    'an ending we don’t sell' => ['varattu.example', 'We don’t sell names that end in .example, so we can’t watch this one.'],
    'a name the account has' => ['oma-nimi.com', 'oma-nimi.com is in your account already.'],
]);

it('keeps to the number of names an account may watch, and to so many new ones a day', function () {
    app(SettingsRepository::class)->set('registries', 'watched_names_per_account', 2, null);
    config(['northname.name_watch.adds_per_day' => 3]);
    $this->registry->taken('yksi.com', 'kaksi.com', 'kolme.com', 'nelja.com');
    $add = fn (string $name) => $this->actingAs($this->user)->post(route('account.watched-names.store'), ['name' => $name]);

    $add('yksi.com');
    $add('kaksi.com');
    // Once more is no second watch.
    $add('kaksi.com')->assertSessionHasNoErrors();
    $add('kolme.com')->assertSessionHasErrorsIn('watch', ['name' => 'You already watch 2 names, the most an account can. Stop watching one first.']);

    $this->actingAs($this->user)->delete(route('account.watched-names.destroy', NameWatch::query()->where('domain', 'yksi.com')->sole()))->assertSessionHas('status', 'We no longer watch yksi.com.');
    $add('kolme.com')->assertSessionHasNoErrors();
    $this->actingAs($this->user)->delete(route('account.watched-names.destroy', NameWatch::query()->where('domain', 'kolme.com')->sole()));
    $add('nelja.com')->assertSessionHasErrorsIn('watch', ['name' => 'That was a lot of names for one day. Go on tomorrow.']);

    expect(NameWatch::query()->pluck('domain')->all())->toBe(['kaksi.com']);
});

it('starts an ended watch anew, with nothing left of the old one', function () {
    $old = watchFor($this->account, $this->user, 'varattu.com', ['stage' => WatchStage::Free, 'ended_at' => now()->subDay(), 'end_reason' => WatchEnd::Free, 'round' => 3]);
    $old->notices()->create(['round' => 3, 'kind' => WatchNews::Free]);
    $this->registry->taken('varattu.com');
    $this->rdap->registered('varattu.com', '2027-11-05T10:00:00Z');

    $this->actingAs($this->user)->get(route('account.watched-names'))->assertSee('It became free on')->assertSee('Watch it again');
    $this->actingAs($this->user)->post(route('account.watched-names.store'), ['name' => 'varattu.com'])->assertSessionHasNoErrors();

    $watch = NameWatch::query()->sole();
    expect($watch->stage)->toBe(WatchStage::Taken)
        ->and($watch->ended_at)->toBeNull()
        ->and($watch->round)->toBe(2)
        ->and($watch->notices()->count())->toBe(0);
});

it('keeps one account’s names from everybody else', function () {
    [$other, $theirs] = clientAreaDomain($this->registry, 'heidan.com');
    $watch = watchFor($theirs, $other, 'salainen.com');

    $this->actingAs($this->user)->get(route('account.watched-names'))->assertOk()->assertDontSee('salainen.com');
    $this->actingAs($this->user)->get(route('account.watched-names', ['watch' => $watch->id]))->assertOk()->assertDontSee('salainen.com');
    $this->actingAs($this->user)->post(route('account.watched-names.keep', $watch))->assertNotFound();
    $this->actingAs($this->user)->delete(route('account.watched-names.destroy', $watch))->assertNotFound();
    Livewire::actingAs($this->user)->test(WatchedNames::class, ['account' => $theirs])->assertNotFound();

    expect($watch->fresh())->not->toBeNull();
});

it('opens the account an email is about, for somebody who works in several', function () {
    [, $second] = clientAreaDomain($this->registry, 'toinen.com', account: ['name' => 'Toinen Oy']);
    $second->users()->attach($this->user->id, ['role' => AccountRole::Billing->value]);
    $watch = watchFor($second, $this->user, 'varattu.com');

    $this->actingAs($this->user)->get(route('account.watched-names'))->assertDontSee('varattu.com');
    $this->actingAs($this->user)->get(route('account.watched-names', ['watch' => $watch->id]))->assertSee('varattu.com');
});

it('says what each stage means and what can be done about it, in the reader’s language', function (array $state, string $name, string $says, string $does) {
    watchFor($this->account, $this->user, $name, $state);

    foreach (['fi', 'sv'] as $locale) {
        Locales::apply($locale);
        expect(WatchTexts::about(NameWatch::query()->sole()))->not->toContain($says)->not->toMatch('/(^|\s):[a-z]/');
    }

    Locales::apply('en');
    $this->actingAs($this->user)->get(route('account.watched-names'))->assertSee($says)->assertSee($does);
})->with([
    'new' => [['stage' => WatchStage::New, 'looked_at' => null], 'varattu.com', 'We are looking it up.', 'Stop watching'],
    'no dates' => [['stage' => WatchStage::Taken, 'expires_at' => null], 'varattu.com', 'For this ending we can’t see for how long', 'Stop watching'],
    'expired, with a day' => [['stage' => WatchStage::Expired, 'expires_at' => '2027-02-20 13:02:40', 'free_from' => '2027-03-20 13:02:40'], 'varattu.fi', 'Its holder can renew it until 20 March 2027 15:02, Finnish time.', 'Stop watching'],
    'expired, without' => [['stage' => WatchStage::Expired, 'expires_at' => '2027-02-20 13:02:40'], 'varattu.com', 'Its holder can usually still renew it for some weeks.', 'Stop watching'],
    'expired, any moment now' => [['stage' => WatchStage::Expired, 'expires_at' => '2027-02-08 13:00:00', 'free_from' => '2027-03-08 13:00:00'], 'varattu.fi', 'the time to renew it is over', 'Stop watching'],
    'in redemption' => [['stage' => WatchStage::Redemption], 'varattu.com', 'only its old holder can bring it back', 'Stop watching'],
    'being deleted' => [['stage' => WatchStage::Deleting], 'varattu.com', 'nobody can bring it back', 'Stop watching'],
    'held back' => [['stage' => WatchStage::Withheld], 'varattu.com', 'the registry doesn’t give it out right now', 'Stop watching'],
    'free' => [['stage' => WatchStage::Free, 'stage_since' => '2027-03-09 12:00:00', 'ended_at' => '2027-03-09 12:00:00', 'end_reason' => WatchEnd::Free], 'varattu.com', 'It became free on 9 March 2027', 'Register it'],
    'its year is over' => [['ended_at' => '2027-03-09 12:00:00', 'end_reason' => WatchEnd::Time], 'varattu.com', 'We stopped watching it on 9 March 2027', 'Watch it again'],
    'theirs' => [['ended_at' => '2027-03-09 12:00:00', 'end_reason' => WatchEnd::Yours], 'varattu.com', 'It is in your account now', 'Take off the list'],
    'soon over' => [['ends_at' => '2027-03-20 12:00:00'], 'varattu.com', 'We watch it until 20 March 2027.', 'Go on for another year'],
]);

it('looks again by itself while a new name is being looked up', function () {
    $watch = watchFor($this->account, $this->user, 'varattu.com', ['stage' => WatchStage::New, 'looked_at' => null]);
    $page = Livewire::actingAs($this->user)->test(WatchedNames::class, ['account' => $this->account])->assertSeeHtml('wire:poll.3s="look"');

    $watch->update(['stage' => WatchStage::Taken, 'looked_at' => now()]);
    $page->call('look')->assertDontSeeHtml('wire:poll.3s')->assertSee('Somebody has it until');
});

it('offers to watch a taken name in the search, and stops the same way', function () {
    $this->registry->taken('varattu.fi', 'varattu.com');
    $this->rdap->registered('varattu.com', '2027-11-05T10:00:00Z');

    $page = Livewire::actingAs($this->user)->test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'varattu')
        ->call('search')
        ->call('resolve')
        ->assertSee('Taken')
        ->assertSee('Watch a taken name, and we write to you when it can be registered.')
        ->call('watchName', 'varattu.com')
        ->assertSee('We are watching varattu.com, and write to you when it can be registered.')
        ->assertSee('Watching');

    expect($page->get('watching'))->toBe(['varattu.com'])
        ->and(NameWatch::query()->sole()->expires_at?->toDateString())->toBe('2027-11-05');

    // A name that is free has nothing to watch.
    $page->call('watchName', 'varattu.ax')->call('watchName', 'jokin-muu.com');
    expect(NameWatch::query()->count())->toBe(1);

    $page->call('watchName', 'varattu.com')->assertSee('We no longer watch varattu.com.');
    expect(NameWatch::query()->count())->toBe(0);

    // What can't be watched says why.
    app(SettingsRepository::class)->set('registries', 'watched_names_per_account', 1, null);
    $page->call('watchName', 'varattu.com')->call('watchName', 'varattu.fi')->assertSee('You already watch 1 name, the most an account can.');
});

it('sends a guest who wants to watch a name to sign in, and back to it', function () {
    $this->registry->taken('varattu.com');
    $link = route('account.watched-names', ['name' => 'varattu.com']);

    Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', 'varattu.com')->call('search')->call('resolve')
        ->assertSeeHtml('href="'.e($link).'"')
        // Nothing is watched for nobody.
        ->call('watchName', 'varattu.com');
    expect(NameWatch::query()->count())->toBe(0);

    $this->get($link)->assertRedirect('/login');
    $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect($link);
    $this->get($link)->assertOk()->assertSee('value="varattu.com"', false);
});

it('offers staff nothing to watch: they have no account to do it in', function () {
    $this->registry->taken('varattu.com');

    Livewire::actingAs(User::factory()->staff()->create())->test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'varattu.com')->call('search')->call('resolve')
        ->assertSee('Taken')
        ->assertDontSee('Watch')
        ->call('watchName', 'varattu.com');

    expect(NameWatch::query()->count())->toBe(0);
});

it('writes with a link that searches for the name at once, and with what it costs', function () {
    $free = new WatchedNameNews(WatchNews::Free, 1, 'varattu.com', Tld::query()->where('name', 'com')->sole()->id);
    $mail = $free->toMail($this->user);
    $link = route('home', ['locale' => 'en', 'q' => 'varattu.com']);

    expect($mail->subject)->toBe('varattu.com is free')
        ->and($mail->actionUrl)->toBe($link.'#search')
        ->and(implode(' ', $mail->introLines))->toContain('The first year costs €11.99 and each year after that €11.99, at today’s prices.');

    $this->get($link)->assertOk()->assertSee('varattu')->assertSee('Checking');

    // One the registry asks a price of its own for can't simply be ordered.
    $premium = new WatchedNameNews(WatchNews::Free, 1, 'varattu.com', $free->tldId, premium: true);
    expect($premium->toMail($this->user)->actionUrl)->toBe(route('support.create', ['locale' => 'en']));

    $expired = new WatchedNameNews(WatchNews::Expired, 1, 'varattu.fi', $free->tldId, CarbonImmutable::parse('2027-02-20 22:30:00'), CarbonImmutable::parse('2027-03-20 22:30:00'), toTheMinute: true);
    expect(implode(' ', $expired->toMail($this->user)->introLines))
        ->toContain('ran out on 21 February 2027.')
        ->toContain('Its holder can renew it until 21 March 2027 00:30, Finnish time.');
});

it('shows staff every watched name and why a look learned nothing', function () {
    watchFor($this->account, $this->user, 'varattu.com', ['problem' => 'rdap.registry.test turned the question down (429).']);
    watchFor($this->account, $this->user, 'mennyt.com', ['ended_at' => now(), 'end_reason' => WatchEnd::Free]);

    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create())->get('/admin/watched-names')
        ->assertOk()
        ->assertSee('varattu.com')
        ->assertSee('turned the question down (429)')
        ->assertDontSee('mennyt.com');
});
