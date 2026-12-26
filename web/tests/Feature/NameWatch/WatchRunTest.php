<?php

use App\Enums\AccountRole;
use App\Enums\RegistryBackend as BackendName;
use App\Enums\WatchEnd;
use App\Enums\WatchNews;
use App\Enums\WatchStage;
use App\Models\Account;
use App\Models\Domain;
use App\Models\NameWatch;
use App\Models\Tld;
use App\Models\User;
use App\NameWatch\NameLookup;
use App\NameWatch\WatchRun;
use App\Notifications\WatchedNameNews;
use App\Notifications\WatchesEnding;
use App\Registry\Ax\AxWhoisTransport;
use App\Registry\BackendManager;
use App\Registry\Fake\FakeBackend;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/*
 * P65: the looks at watched names over days and months: who is written to, how often, and that no source is ever asked more
 * than its share. "Now" starts at noon on 10 March 2027.
 */

beforeEach(function () {
    Notification::fake();
    storefrontCatalogue();
    $this->rdap = watchedWorld();
    $this->registry = app(BackendManager::class)->fake();
});

/**
 * A customer and a name they have us watch, which was taken when it was last looked at.
 *
 * @param  array<string, mixed>  $state
 * @return array{0: User, 1: NameWatch}
 */
function watchedBy(string $name, array $state = [], ?User $user = null): array
{
    $user ??= User::factory()->create();
    $account = $user->accounts()->first();

    if ($account === null) {
        $account = Account::factory()->create();
        $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);
    }

    return [$user, NameWatch::factory()->for($account)->for($user)->create([
        'domain' => $name,
        'tld_id' => Tld::query()->where('name', substr($name, strrpos($name, '.') + 1))->sole()->id,
        'next_look_at' => now(),
        ...$state,
    ])];
}

/**
 * Lives through the time until then: whenever a name is due, the clock goes there and the looks are started as the
 * scheduler does.
 */
function liveUntil(string $until): void
{
    $end = CarbonImmutable::parse($until);

    while (($next = NameWatch::query()->whereNull('ended_at')->min('next_look_at')) !== null && ($at = CarbonImmutable::parse($next))->lte($end)) {
        test()->travelTo($at->max(now()));
        test()->artisan('names:look')->assertSuccessful();
    }

    test()->travelTo($end);
}

/**
 * What a customer was written about a name, in order.
 *
 * @return list<string>
 */
function newsTo(User $user, string $name): array
{
    return Notification::sent($user, WatchedNameNews::class, fn (WatchedNameNews $mail): bool => $mail->domain === $name)
        ->map(fn (WatchedNameNews $mail): string => $mail->news->value)->values()->all();
}

it('writes to everybody who watches a name when it becomes free, exactly once', function () {
    [$anna] = watchedBy('varattu.com');
    [$ben] = watchedBy('varattu.com');
    $this->rdap->registered('varattu.com', '2027-11-05T10:00:00Z');
    $this->registry->taken('varattu.com');
    liveUntil('2027-03-14 12:00:00');

    Notification::assertNothingSent();

    $this->rdap->nobody('varattu.com');
    $this->registry->released('varattu.com');
    liveUntil('2027-03-15 12:00:00');

    expect(newsTo($anna, 'varattu.com'))->toBe(['free'])
        ->and(newsTo($ben, 'varattu.com'))->toBe(['free'])
        // One name is one question, however many watch it: the first look, four nights, and the one that found it free.
        ->and($this->rdap->questions('rdap.registry.test'))->toBe(6);

    // Whatever happens afterwards, nobody hears of it again: the watch has ended.
    NameWatch::query()->update(['next_look_at' => now()]);
    liveUntil('2027-06-01 12:00:00');
    $this->registry->taken('varattu.com');
    $this->artisan('names:look');
    app(WatchRun::class)->run();

    Notification::assertCount(2);
    expect(NameWatch::query()->pluck('end_reason')->all())->toBe([WatchEnd::Free, WatchEnd::Free])
        ->and($this->rdap->questions('rdap.registry.test'))->toBe(6);
});

it('tells the whole story of a name nobody renewed, each step once', function () {
    [$anna, $watch] = watchedBy('varattu.com');
    $this->registry->taken('varattu.com');
    $this->rdap->registered('varattu.com', '2027-04-01T10:00:00Z', registrar: 'rdap.registrar.test')->registrarSays('rdap.registrar.test', 'varattu.com', '2027-04-01T10:00:00Z');
    liveUntil('2027-04-01 10:00:00');
    expect(newsTo($anna, 'varattu.com'))->toBe([]);

    // Its registry adds a year by itself; its registrar knows that nobody has paid.
    $this->rdap->registered('varattu.com', '2028-04-01T10:00:00Z', registrar: 'rdap.registrar.test');
    liveUntil('2027-05-08 09:00:00');
    expect(newsTo($anna, 'varattu.com'))->toBe(['expired'])
        ->and($watch->refresh()->expires_at?->toDateString())->toBe('2027-04-01');

    // One night the registrar doesn't answer: that isn't news.
    $this->rdap->refuses('rdap.registrar.test', 0);
    liveUntil('2027-05-10 09:00:00');
    expect($watch->refresh()->stage)->toBe(WatchStage::Expired);

    $this->rdap->registered('varattu.com', '2027-04-01T10:00:00Z', ['redemption period']);
    liveUntil('2027-06-09 09:00:00');
    expect(newsTo($anna, 'varattu.com'))->toBe(['expired', 'redemption']);

    $this->rdap->registered('varattu.com', '2027-04-01T10:00:00Z', ['pending delete']);
    liveUntil('2027-06-14 19:00:00');
    expect(newsTo($anna, 'varattu.com'))->toBe(['expired', 'redemption', 'deleting']);

    // While it is being deleted we look every hour.
    $this->rdap->nobody('varattu.com');
    $this->registry->released('varattu.com');
    liveUntil('2027-06-14 20:10:00');
    expect(newsTo($anna, 'varattu.com'))->toBe(['expired', 'redemption', 'deleting', 'free'])
        ->and($watch->refresh()->end_reason)->toBe(WatchEnd::Free);
});

it('looks at a .fi name at the minute it becomes free, though the public record is slower', function () {
    [$anna, $watch] = watchedBy('varattu.fi');
    $this->registry->taken('varattu.fi');
    $this->rdap->registered('varattu.fi', '2027-03-20T10:30:00+02:00');
    liveUntil('2027-04-20 07:29:00');

    expect(newsTo($anna, 'varattu.fi'))->toBe(['expired'])
        // A month by the clock on a Finnish wall, which moved an hour meanwhile.
        ->and($watch->refresh()->free_from?->toDateTimeString())->toBe('2027-04-20 07:30:00');

    // The registry gives it out; RDAP still has the old record.
    $this->registry->released('varattu.fi');
    liveUntil('2027-04-20 07:33:00');

    expect(newsTo($anna, 'varattu.fi'))->toBe(['expired', 'free']);
});

it('goes on looking often when a name’s time has come and the registry is late', function () {
    [$anna] = watchedBy('varattu.fi', ['stage' => WatchStage::Expired, 'expires_at' => '2027-02-10 12:30:00', 'free_from' => '2027-03-10 12:30:00']);
    $this->registry->taken('varattu.fi');
    $this->rdap->registered('varattu.fi', '2027-02-10T14:30:00+02:00');
    liveUntil('2027-03-10 13:29:00');
    $asked = $this->registry->callCount('check');

    // Every ten minutes at first.
    expect($asked)->toBeGreaterThanOrEqual(6)->toBeLessThanOrEqual(8);

    $this->registry->released('varattu.fi');
    liveUntil('2027-03-10 13:45:00');

    expect(newsTo($anna, 'varattu.fi'))->toBe(['free']);
});

it('says when a name it raised hopes for is kept after all, and starts again a year later', function () {
    [$anna, $watch] = watchedBy('varattu.fi');
    $this->registry->taken('varattu.fi');
    $this->rdap->registered('varattu.fi', '2027-03-20T10:30:00+02:00');
    liveUntil('2027-04-10 12:00:00');
    expect(newsTo($anna, 'varattu.fi'))->toBe(['expired']);

    // Renewed in its last days. Seen once, it might be a mistake; the second look makes it true.
    $this->rdap->registered('varattu.fi', '2028-03-20T10:30:00+02:00');
    $this->travelTo($watch->refresh()->next_look_at);
    $this->artisan('names:look');
    expect(newsTo($anna, 'varattu.fi'))->toBe(['expired'])
        ->and($watch->refresh()->stage)->toBe(WatchStage::Expired)
        ->and($watch->doubted_stage)->toBe(WatchStage::Taken);

    liveUntil('2027-04-12 12:00:00');
    expect(newsTo($anna, 'varattu.fi'))->toBe(['expired', 'kept'])
        ->and($watch->refresh()->expires_at?->toDateString())->toBe('2028-03-20');

    $watch->update(['ends_at' => '2029-01-01', 'next_look_at' => '2028-03-19 23:00:00']);
    liveUntil('2028-03-21 12:00:00');
    expect(newsTo($anna, 'varattu.fi'))->toBe(['expired', 'kept', 'expired']);
});

it('says nothing about what a new watch finds at its first look, unless the name is free', function () {
    $new = ['stage' => WatchStage::New, 'looked_at' => null, 'expires_at' => null];
    [$anna, $expired] = watchedBy('mennyt.fi', $new);
    watchedBy('vapaa.fi', $new, $anna);
    $this->registry->taken('mennyt.fi');
    $this->rdap->registered('mennyt.fi', '2027-02-20T12:00:00+02:00');
    $this->artisan('names:look');

    expect($expired->refresh()->stage)->toBe(WatchStage::Expired)
        ->and(newsTo($anna, 'mennyt.fi'))->toBe([])
        ->and(newsTo($anna, 'vapaa.fi'))->toBe(['free']);

    // Renewed: nobody had said that it might become free, so nobody has to take it back.
    $this->rdap->registered('mennyt.fi', '2028-02-20T12:00:00+02:00');
    liveUntil('2027-03-13 12:00:00');

    expect($expired->refresh()->stage)->toBe(WatchStage::Taken)
        ->and(newsTo($anna, 'mennyt.fi'))->toBe([]);
});

it('believes a single source only when it says "free" twice', function () {
    Tld::factory()->create(['name' => 'io']);
    [$anna, $watch] = watchedBy('varattu.io', ['expires_at' => null]);

    // A slip: free now, taken ten minutes later.
    $this->artisan('names:look');
    expect($watch->refresh()->doubted_stage)->toBe(WatchStage::Free);
    $this->registry->taken('varattu.io');
    liveUntil('2027-03-12 12:00:00');
    expect($watch->refresh()->doubted_stage)->toBeNull()
        ->and($watch->stage)->toBe(WatchStage::Taken);
    Notification::assertNothingSent();

    $this->registry->released('varattu.io');
    liveUntil('2027-03-13 12:00:00');
    expect(newsTo($anna, 'varattu.io'))->toBe(['free']);
});

it('keeps what it knows when nothing can be learned, asks again every hour, and tells staff why', function () {
    [, $watch] = watchedBy('varattu.com', ['looked_at' => now(), 'expires_at' => '2027-11-05 10:00:00']);
    $this->rdap->refuses('rdap.registry.test', 0);

    foreach (range(1, 60) as $time) {
        $this->registry->failNext('check', RegistryError::retryable('dynadot_down', 'Dynadot did not answer the search request.'));
    }

    $this->artisan('names:look');
    expect($watch->refresh()->stage)->toBe(WatchStage::Taken)
        ->and($watch->expires_at?->toDateString())->toBe('2027-11-05')
        ->and($watch->problem)->toBe('rdap.registry.test didn\'t answer. Dynadot did not answer the search request.')
        ->and((int) round(now()->diffInMinutes($watch->next_look_at)))->toBe(60);

    // After a day and a half it goes back to once a night.
    liveUntil('2027-03-15 12:00:00');
    expect($watch->refresh()->next_look_at?->hour)->toBeIn([22, 23, 0, 1, 2, 3]);

    $this->rdap->answersAgain('rdap.registry.test')->registered('varattu.com', '2027-11-05T10:00:00Z');
    liveUntil('2027-03-17 12:00:00');
    expect($watch->refresh()->problem)->toBeNull();
});

it('puts a name off before looking at it, so that a job cut short never starts with the same one again', function () {
    [, $watch] = watchedBy('varattu.com');
    $this->mock(NameLookup::class)->shouldReceive('look')->andThrow(new Error('The worker was stopped.'));

    expect(fn () => app(WatchRun::class)->run())->toThrow(Error::class)
        ->and((int) round(now()->diffInMinutes($watch->refresh()->next_look_at)))->toBe(60);
});

it('looks at every name once a night, spread over the quiet hours', function () {
    foreach (range(1, 40) as $number) {
        watchedBy("nimi{$number}.com", ['next_look_at' => now()], User::query()->first());
        $this->rdap->registered("nimi{$number}.com", '2027-11-05T10:00:00Z');
    }

    liveUntil('2027-03-10 13:00:00');
    $hours = NameWatch::query()->get()->map(fn (NameWatch $watch): int => (int) $watch->next_look_at?->hour)->countBy();

    expect($hours->keys()->sort()->values()->all())->toBe([0, 1, 2, 3, 22, 23])
        ->and($hours->max())->toBeLessThan(16);

    liveUntil('2027-03-12 12:00:00');

    // The first time, and two nights.
    expect($this->rdap->questions('rdap.registry.test'))->toBe(120);
});

it('never asks a source more than its share, however many names are due at once', function () {
    Tld::factory()->create(['name' => 'io']);
    // Small hourly budgets, so that a night of a few names runs into them.
    config([
        'northname.name_watch.budgets.dynadot' => [15, 25],
        'northname.name_watch.budgets.fi_epp' => [4, 6],
        'northname.name_watch.budgets.ax_manual' => [10, 12],
        'northname.name_watch.budgets.rdap' => [20, 40],
        'northname.name_watch.budgets.rdap_server' => [10, 25],
    ]);

    // Our own connections, noting when they are asked and by how many names.
    $registry = app(BackendManager::class)->fake(new class extends FakeBackend
    {
        /** @var list<array{ending: string, at: int, names: int}> */
        public array $asked = [];

        public function check(array $domains): array
        {
            $this->asked[] = ['ending' => explode('.', $domains[0], 2)[1], 'at' => (int) now()->getTimestampMs(), 'names' => count($domains)];

            return parent::check($domains);
        }
    });
    $whois = new class implements AxWhoisTransport
    {
        /** @var list<int> */
        public array $asked = [];

        public function query(string $domain): string
        {
            $this->asked[] = (int) now()->getTimestampMs();

            return (string) file_get_contents(base_path('tests/Fixtures/ax/registered-elsewhere.txt'));
        }
    };
    app()->instance(AxWhoisTransport::class, $whois);

    $user = User::factory()->create();

    foreach (['com' => 45, 'io' => 45, 'fi' => 30, 'ax' => 25] as $ending => $many) {
        foreach (range(1, $many) as $number) {
            $name = "nimi{$number}.{$ending}";
            watchedBy($name, user: $user);
            $registry->taken($name);

            // Every tenth is held back, so both sides are asked about it.
            if (in_array($ending, ['com', 'fi'], true) && $number % 10 !== 0) {
                $this->rdap->registered($name, '2027-11-05T10:00:00Z');
            }
        }
    }

    $started = now()->toImmutable();

    // The scheduler starts a job every minute while anything is due.
    while (NameWatch::query()->whereNull('looked_at')->orWhere('looked_at', '<', $started)->exists() && now()->lt($started->addHours(12))) {
        $this->artisan('names:look');
        $this->travel(1)->minutes();
    }

    $times = fn (callable $of): array => array_column(array_values(array_filter($this->rdap->asked, $of)), 'at');
    $ours = fn (BackendName $backend): array => array_column(array_values(array_filter($registry->asked, fn (array $question): bool => ($question['ending'] === 'fi') === ($backend === BackendName::FiEpp))), 'at');

    foreach ([
        'dynadot' => $ours(BackendName::Dynadot),
        'fi_epp' => $ours(BackendName::FiEpp),
        'ax_manual' => $whois->asked,
        'rdap' => $times(fn (): bool => true),
        'rdap_server' => $times(fn (array $question): bool => $question['host'] === 'rdap.fi'),
        'rdap_server:rdap.registry.test' => $times(fn (array $question): bool => $question['host'] === 'rdap.registry.test'),
    ] as $source => $asked) {
        [$minute, $hour] = config('northname.name_watch.budgets.'.explode(':', $source)[0]);
        expect($asked)->not->toBeEmpty();

        foreach ($asked as $at) {
            $within = fn (int $milliseconds): int => count(array_filter($asked, fn (int $other): bool => $other >= $at && $other < $at + $milliseconds));

            expect($within(60_000))->toBeLessThanOrEqual($minute, "{$source}: too many in a minute")
                ->and($within(3_600_000))->toBeLessThanOrEqual($hour, "{$source}: too many in an hour");
        }
    }

    // All the same, every name had its turn, and names of the same registry shared a question.
    expect(NameWatch::query()->where('looked_at', '>=', $started)->count())->toBe(145)
        ->and(max(array_column($registry->asked, 'names')))->toBeGreaterThan(1);
});

it('asks in good time whether to go on, once and about all names together, and then ends the watch', function () {
    [$anna, $first] = watchedBy('yksi.com', ['ends_at' => now()->addDays(13), 'next_look_at' => '2027-03-30']);
    [, $second] = watchedBy('kaksi.com', ['ends_at' => now()->addDays(10), 'next_look_at' => '2027-03-30'], $anna);
    watchedBy('myohemmin.com', ['ends_at' => now()->addDays(40), 'next_look_at' => '2027-03-30'], $anna);
    [$ben, $over] = watchedBy('ohi.com', ['ends_at' => now()->subHour()]);

    $this->artisan('names:remind')->expectsOutput('Watched names: 1 ended, somebody was asked about 2 that end soon.');
    $this->travel(1)->days();
    $this->artisan('names:remind')->expectsOutput('Watched names: 0 ended, somebody was asked about 0 that end soon.');

    Notification::assertSentToTimes($anna, WatchesEnding::class, 1);
    Notification::assertSentTo($anna, WatchesEnding::class, fn (WatchesEnding $mail): bool => array_column($mail->names, 'name') === ['kaksi.com', 'yksi.com']);
    Notification::assertNotSentTo($ben, WatchesEnding::class);
    expect($over->refresh()->end_reason)->toBe(WatchEnd::Time);

    // Anna goes on with one of them.
    $this->actingAs($anna)->post(route('account.watched-names.keep', $second))->assertRedirect(route('account.watched-names'));
    $this->travel(20)->days();
    $this->artisan('names:remind');

    expect($first->refresh()->end_reason)->toBe(WatchEnd::Time)
        ->and($second->refresh()->ended_at)->toBeNull()
        ->and($second->ends_at?->toDateString())->toBe('2028-03-11');
});

it('stops watching a name the account has got by itself', function () {
    [$anna, $watch] = watchedBy('varattu.com');
    Domain::factory()->for($anna->accounts()->sole())->for(Tld::query()->where('name', 'com')->sole())->create(['name' => 'varattu.com', 'unicode_name' => 'varattu.com']);
    $this->artisan('names:remind');

    expect($watch->refresh()->end_reason)->toBe(WatchEnd::Yours);
    Notification::assertNothingSent();
});

it('writes to the account’s first owner when whoever asked has left', function () {
    [$anna, $watch] = watchedBy('varattu.com');
    $owner = User::factory()->create();
    $account = $watch->account()->sole();
    $account->users()->attach($owner->id, ['role' => AccountRole::Owner->value]);
    $account->users()->detach($anna->id);
    $this->artisan('names:look');

    expect(newsTo($anna, 'varattu.com'))->toBe([])
        ->and(newsTo($owner, 'varattu.com'))->toBe([WatchNews::Free->value]);
});

it('doesn’t ask about an ending that isn’t sold any more', function () {
    [, $watch] = watchedBy('varattu.com');
    $watch->tld()->sole()->update(['is_active' => false]);

    $this->artisan('names:look')->expectsOutput('Watched names: 0 due.');
    expect($this->rdap->asked)->toBe([]);
});
