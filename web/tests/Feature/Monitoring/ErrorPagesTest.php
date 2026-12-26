<?php

use App\Enums\MonitorStatus;
use App\Models\ErrorPage;
use App\Models\MonitorCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\Checks\AppErrors;
use App\Monitoring\ErrorPages;
use App\Monitoring\Monitor;
use App\Monitoring\MonitoringAlert;
use App\Notifications\OrderPlaced;
use App\Settings\Groups\EmailSettings;
use App\Settings\MissingSettingException;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RouteOfRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;

/*
 * P73: somebody runs into an error page. Before, only the log knew. Now it is written down where it was and what kind, never what they
 * had typed, and staff hear of it within minutes.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00', 'UTC'));
    // As customers have it: a page of ours instead of Laravel's own with all the details.
    config(['app.debug' => false]);
});

/** Somebody opens a page that breaks: `$broke` as the error that got through to them. */
function brokenPage(Throwable $broke, string $uri = 'account/domains/{domain}'): void
{
    $request = Request::create('/'.$uri);
    $request->setRouteResolver(fn () => new RouteOfRequest('GET', $uri, fn () => null));
    ErrorPages::answered(new Response('', 500), $broke, $request);
}

/** An error that comes from this place, whatever that is. */
function errorAt(string $file, int $line): ErrorException
{
    return new ErrorException('Undefined variable, and anna@example.org', 0, E_WARNING, $file, $line);
}

/** What Horizon has given up on. */
function workGivenUp(string $job, string $error): void
{
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'failed_at' => now(),
        'payload' => json_encode(['displayName' => $job, 'data' => ['command' => 'to anna@example.org']]),
        'exception' => $error."\nStack trace:\n#0 {main}",
    ]);
}

it('writes down where somebody got an error page, and nothing of what they had typed', function () {
    Route::middleware('web')->get('/rikki/{name}', fn (string $name) => throw new RuntimeException("{$name} has the key hunter2"));

    $this->get('/rikki/anna@example.org?token=salainen')->assertStatus(500)->assertSee('Something went wrong here')->assertDontSee('hunter2');
    $this->travel(5)->minutes();
    $this->get('/rikki/pekka@example.org')->assertStatus(500);

    $page = ErrorPage::query()->sole();

    expect($page->place)->toBe('GET /rikki/{name}')
        // The line where it broke: every request also passes through middleware of ours, which has nothing to do with it.
        ->and($page->error)->toMatch('~^RuntimeException in tests/Feature/Monitoring/ErrorPagesTest\.php:\d+$~')
        ->and($page->times)->toBe(2)
        ->and($page->first_at->toDateTimeString())->toBe('2026-10-01 12:00:00')
        ->and($page->last_at->toDateTimeString())->toBe('2026-10-01 12:05:00')
        ->and((string) json_encode($page->getAttributes()))->not->toContain('example.org')->not->toContain('hunter2')->not->toContain('salainen');
});

it('writes down what programs run into, and no refusal', function () {
    Route::middleware('web')->get('/ei-ole', fn () => abort(404));
    Route::middleware('web')->get('/kiinni', fn () => abort(503));
    Route::middleware('web')->get('/puuttuu', fn () => throw MissingSettingException::for('Registries', 'Dynadot API key'));

    $this->get('/ei-ole')->assertNotFound();
    $this->get('/en/domains/no-such-ending')->assertNotFound();
    $this->get('/kiinni')->assertStatus(503);
    $this->get('/puuttuu')->assertStatus(503);
    $this->getJson('/api/v1/account')->assertUnauthorized();
    expect(ErrorPage::query()->count())->toBe(0);

    Route::post('/api/v1/rikki', fn () => throw new LogicException('Broken.'));
    $this->postJson('/api/v1/rikki')->assertStatus(500)->assertJsonPath('error.code', 'server_error');
    expect(ErrorPage::query()->sole()->place)->toBe('POST /api/v1/rikki');
});

it('names the line of ours that broke, or the template', function () {
    $template = errorAt(config()->string('view.compiled').'/0a1b2c.php', 12);
    $wrapped = new ViewException(
        'Undefined variable (View: /srv/shop/releases/1/resources/views/account/domain.blade.php) (View: /srv/shop/releases/1/resources/views/layouts/account.blade.php)',
        0, 1, $template->getFile(), $template->getLine(), $template,
    );
    $inOurs = new ViewException('Broken (View: /srv/shop/resources/views/account/dns.blade.php)', 0, 1, '', 0, errorAt(app_path('Dns/ZonePublisher.php'), 93));

    brokenPage($wrapped);
    brokenPage($inOurs, 'account/domains/{domain}/dns');
    brokenPage(errorAt(app_path('Http/Middleware/SecurityHeaders.php'), 40), 'login');
    brokenPage(errorAt(base_path('vendor/somebody/package/src/Thing.php'), 7), 'cart');

    expect(ErrorPage::query()->orderBy('id')->get()->map(fn (ErrorPage $page): string => "{$page->place}: {$page->error}")->all())->toBe([
        'GET /account/domains/{domain}: ErrorException in resources/views/account/domain.blade.php',
        'GET /account/domains/{domain}/dns: ErrorException in app/Dns/ZonePublisher.php:93',
        'GET /login: ErrorException in app/Http/Middleware/SecurityHeaders.php:40',
        'GET /cart: ErrorException in vendor/somebody/package/src/Thing.php:7',
    ]);
});

it('hears of a button that breaks, which Livewire calls a page that was open too long', function (mixed $name, string $place) {
    $request = Request::create('/livewire-0a1b/update', 'POST', ['components' => [['snapshot' => json_encode(['memo' => ['name' => $name]])]]]);
    $request->setRouteResolver(fn () => (new RouteOfRequest('POST', 'livewire-0a1b/update', fn () => null))->name('default-livewire.update'));

    // Somewhere else a TypeError ends in an error page, which is counted there.
    report(new TypeError('Too early'));
    expect(ErrorPage::query()->count())->toBe(0);

    app()->instance('request', $request);
    report(new TypeError('salainen'));
    report(new RuntimeException('Livewire lets this one through to the error page.'));

    expect(ErrorPage::query()->sole())->place->toBe($place)->error->toStartWith('TypeError in tests/')->error->not->toContain('salainen');
})->with([
    ['storefront.checkout-page', 'a button or field in storefront.checkout-page'],
    // Whatever a browser says there ends up in an email to staff.
    ['<a href="https://evil.example">Press here</a>', 'a button or field on a page'],
    [['an', 'array'], 'a button or field on a page'],
    [null, 'a button or field on a page'],
]);

it('gives the same page when nothing can be written down', function () {
    Exceptions::fake();
    Route::middleware('web')->get('/rikki', fn () => throw new RuntimeException('Broken.'));
    DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, 'error_pages') ? throw new LogicException('The database is away.') : null);

    $this->get('/rikki')->assertStatus(500)->assertSee('Something went wrong here');
    Exceptions::assertReported(LogicException::class);
});

it('tells staff what broke, for a day, and doesn’t say that it was put right', function () {
    expect(app(AppErrors::class)->run())->toEqual(CheckResult::ok('Nobody ran into an error in the last 24 hours.'));

    brokenPage(errorAt(app_path('Dns/ZonePublisher.php'), 93));
    $this->travel(3)->minutes();
    brokenPage(errorAt(app_path('Dns/ZonePublisher.php'), 93));
    workGivenUp(OrderPlaced::class, 'ErrorException: Undefined variable $x of anna@example.org in /srv/app/Mail.php:3');

    expect(app(AppErrors::class)->run())->status->toBe(MonitorStatus::Failing)->message->toBe(
        'Somebody ran into an error: GET /account/domains/{domain}: ErrorException in app/Dns/ZonePublisher.php:93 (2 times, last at 2026-10-01 12:03 UTC); '
        .'OrderPlaced in the background: ErrorException (once, last at 2026-10-01 12:03 UTC). The app’s log has the whole story (storage/logs).');

    $this->travel(25)->hours();
    expect(app(AppErrors::class)->run())->toEqual(CheckResult::ok('Nobody ran into an error in the last 24 hours. The last one was at 2026-10-01 12:03 UTC, GET /account/domains/{domain}: ErrorException in app/Dns/ZonePublisher.php:93. It comes back unless somebody has put it right.'));

    // Forgotten after a month.
    $this->travel(31)->days();
    expect(app(AppErrors::class)->run())->toEqual(CheckResult::ok('Nobody ran into an error in the last 24 hours.'))
        ->and(ErrorPage::query()->count())->toBe(0);
});

it('leaves email that a mail server refuses to the check for that, and names five at most', function () {
    workGivenUp(OrderPlaced::class, 'Symfony\Component\Mailer\Exception\TransportException: Expected response code "250" but got "550 anna@example.org"');
    expect(app(AppErrors::class)->run()->status)->toBe(MonitorStatus::Ok);

    foreach (range(1, 7) as $number) {
        brokenPage(errorAt(app_path('Dns/ZonePublisher.php'), $number));
    }

    expect(app(AppErrors::class)->run()->message)->toContain('; and 2 more. The app’s log');
});

it('emails the first at once, one of a new kind within the hour, and the rest once a day', function () {
    Notification::fake();
    // The other checks look at a server and the internet. They aren't what this is about, so nobody is asked.
    Http::fake();
    Process::fake();
    $settings = app(SettingsRepository::class);
    $settings->set('email', 'mailer', 'smtp', null);
    $settings->set('email', EmailSettings::ALERT_TO, 'ops@example.org', null);
    $told = fn (): int => Notification::sent(Notification::route('mail', ['ops@example.org']), MonitoringAlert::class, fn (MonitoringAlert $alert): bool => $alert->check === 'The app itself')->count();
    $look = function (): void {
        app(Monitor::class)->run();
    };

    $look();
    expect($told())->toBe(0);

    brokenPage(errorAt(app_path('Dns/ZonePublisher.php'), 93));
    $look();
    expect($told())->toBe(1)
        ->and(MonitorCheck::query()->where('key', 'errors')->sole()->status)->toBe(MonitorStatus::Failing);

    // The same again and again is one message a day.
    $this->travel(2)->hours();
    brokenPage(errorAt(app_path('Dns/ZonePublisher.php'), 93));
    $look();
    expect($told())->toBe(1);

    // Another one isn't hidden behind the first.
    brokenPage(errorAt(app_path('Checkout/Checkout.php'), 144), '{locale}/checkout');
    $look();
    expect($told())->toBe(2);
    $this->travel(5)->minutes();
    $look();
    expect($told())->toBe(2);

    $this->travel(25)->hours();
    $look();
    expect($told())->toBe(3)
        ->and(MonitorCheck::query()->where('key', 'errors')->sole()->status)->toBe(MonitorStatus::Ok);
});
