<?php

use App\Enums\MailStatus;
use App\Enums\MonitorStatus;
use App\Filament\Resources\MonitorChecks\Pages\ListMonitorChecks;
use App\Models\AuditLog;
use App\Models\MailLog;
use App\Models\MonitorCheck;
use App\Models\OutsideWatcher;
use App\Models\User;
use App\Monitoring\Checks\SeenFromOutside;
use App\Monitoring\MonitoringAlert;
use App\Monitoring\OutsideWatch;
use App\ServiceBox\BoxConfiguration;
use App\Settings\Groups\EmailSettings;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Support\FakeBoxMachine;
use Tests\Support\OutsideWorld;

/*
 * P56: looking at the installation from outside. The app says what there is to look at and answers whether its own monitoring
 * lives; outside/watch.sh looks, remembers, and tells somebody. The script runs here as it is (Tests\Support\OutsideWorld).
 */

/** Monitoring as it is when all is well: it has just run, and its alerts leave by email. */
function livingMonitoring(): void
{
    foreach (['mailer' => 'smtp', 'smtp_host' => 'smtp.example.net', 'smtp_username' => 'shop', 'smtp_password' => 'geheim"\\+=x', EmailSettings::ALERT_TO => "ops@example.org\nkaisa@example.net"] as $key => $value) {
        app(SettingsRepository::class)->set('email', $key, $value, null);
    }

    MonitorCheck::query()->updateOrCreate(['key' => 'mail'], ['status' => MonitorStatus::Ok, 'message' => 'Fine', 'checked_at' => now()]);
}

function outsideWorld(): OutsideWorld
{
    return test()->world = new OutsideWorld;
}

/** @return list<string> */
function watchedShop(OutsideWorld $world, string ...$more): array
{
    return array_values(['SHOP=Northname', 'WATCHER=home', "PAGE=http://127.0.0.1:{$world->port}/ 200", "CONTROL=http://127.0.0.1:{$world->elsewhere}/", "PUSH=http://127.0.0.1:{$world->elsewhere}/topic", ...$more]);
}

afterEach(function () {
    if (isset($this->world)) {
        $this->world->end();
    }
});

describe('the app', function () {
    it('says whether monitoring lives, and why not only to those it knows', function (Closure $trouble, ?string $why) {
        $this->freezeSecond();
        livingMonitoring();
        $trouble();
        $address = OutsideWatch::address('home');

        if ($why === null) {
            $this->get('/up/monitoring')->assertOk()->assertContent("OK\n")->assertHeaderMissing('Set-Cookie');
            $this->get($address)->assertOk()->assertContent("OK\n");
        } else {
            $this->get('/up/monitoring')->assertServiceUnavailable()->assertContent("Not OK\n");
            // Plain letters only: a script reads it.
            expect($this->get($address)->assertServiceUnavailable()->getContent())->toContain($why)->toMatch('/^[ -~]+\n$/D');
        }
    })->with([
        'all is well' => [fn () => null, null],
        'a problem it has told already is no trouble of its own' => [fn () => MonitorCheck::query()->create(['key' => 'disk', 'status' => MonitorStatus::Failing, 'message' => 'Almost full', 'checked_at' => now()]), null],
        'it never ran' => [fn () => MonitorCheck::query()->delete(), 'Monitoring has never run here.'],
        'it stopped' => [function () {
            MonitorCheck::query()->update(['checked_at' => now()->subMinutes(16)]);
        }, 'Monitoring stopped: it last ran at '],
        'nobody to tell' => [fn () => app(SettingsRepository::class)->set('email', EmailSettings::ALERT_TO, null, null), 'has nobody to tell'],
        'email goes to the log' => [fn () => app(SettingsRepository::class)->set('email', 'mailer', 'log', null), 'only written to the log'],
        'the mail server refuses' => [fn () => MonitorCheck::query()->update(['status' => MonitorStatus::Failing]), 'takes no email'],
        'the last alert bounced' => [fn () => MailLog::query()->create(['recipient' => 'ops@example.org', 'subject' => 'x', 'status' => MailStatus::Bounced, 'notification' => MonitoringAlert::class]), 'its last alert did not arrive'],
    ]);

    it('remembers who looked, and only under names it has signed', function () {
        livingMonitoring();
        $this->get(OutsideWatch::address('home'))->assertOk();
        $this->travel(5)->minutes();
        $this->get(OutsideWatch::address('home'));

        foreach (['home', 'home.', 'home.'.str_repeat('0', 32), str_replace('home', 'office', (string) parse_url(OutsideWatch::address('home'), PHP_URL_QUERY)), 'a.b.c'] as $forged) {
            $this->get('/up/monitoring?watch='.str_replace('watch=', '', $forged));
        }

        $this->get('/up/monitoring?watch[]=home');
        expect(OutsideWatcher::query()->sole())->name->toBe('home')->last_seen_at->toEqual(now()->startOfSecond());
    });

    it('notices when nobody looks', function () {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $says = fn () => app(SeenFromOutside::class)->run();
        expect($says()->status)->toBe(MonitorStatus::Warning)
            ->and($says()->message)->toStartWith('Nobody looks from outside');

        // Its settings were shown, and nobody has put them anywhere yet.
        OutsideWatcher::query()->create(['name' => 'office']);
        expect($says()->status)->toBe(MonitorStatus::Warning)->and($says()->message)->toContain('office never yet');

        OutsideWatch::seen('home');
        expect($says()->status)->toBe(MonitorStatus::Warning)->and($says()->message)->toContain('Not looking: office never yet');
        OutsideWatcher::query()->where('name', 'office')->delete();
        expect($says()->status)->toBe(MonitorStatus::Ok)->and($says()->message)->toBe('Last looked: home at '.now()->format('Y-m-d').' 12:00 UTC.');

        // The box counts only where there is one.
        OutsideWatch::seen('box');
        $this->travel(31)->minutes();
        OutsideWatch::seen('home');
        expect($says()->status)->toBe(MonitorStatus::Ok);
        config()->set('northname.service_box.in_use', true);
        expect($says()->message)->toBe('Not looking: box at '.now()->format('Y-m-d').' 12:00 UTC. Its timer there, or "Stop expecting a machine" above.');

        $this->travel(31)->minutes();
        expect($says()->status)->toBe(MonitorStatus::Failing)->and($says()->message)->toStartWith('Nobody has looked from outside for 30 minutes: box at')
            // A server that comes back from a backup gives them time to look again.
            ->and(app(SeenFromOutside::class)->confirmMinutes())->toBe(15);
    });

    it('expects of each page what it answers', function () {
        storefrontCatalogue();
        livingMonitoring();
        app()->detectEnvironment(fn (): string => 'production');
        $pages = OutsideWatch::pages('home');
        $asked = 0;

        foreach ($pages as $address => $status) {
            if (str_starts_with($address, config()->string('app.url').'/')) {
                $this->get($address)->assertStatus($status);
                $asked++;
            }
        }

        expect($asked)->toBe(5)
            ->and($pages)->toHaveKey('https://northname.example/up')
            // Staging is only looked at from inside.
            ->and(array_filter(array_keys($pages), fn (string $address): bool => str_contains($address, 'staging')))->toBe([]);

        app()->detectEnvironment(fn (): string => 'staging');
        expect(OutsideWatch::pages('home')[config()->string('app.url').'/en'])->toBe(401);
    });

    it('writes settings the script can read: for the box with the login, for another machine without', function () {
        livingMonitoring();
        config()->set('app.url', 'https://shop.example.org');
        $home = app(OutsideWatch::class)->forMachine('home');
        $box = app(OutsideWatch::class)->forBox();

        expect($home)->toContain('WATCHER=home', 'PAGE=https://shop.example.org/payments/webhooks/paypal 405', 'NAMESERVER=ns1.northname.example 192.0.34.125 2620:0:2d0:125::1', "MAIL_TO=ops@example.org\nMAIL_TO=kaisa@example.net", 'SMTP=smtp://smtp.example.net:587', "SMTP_PASSWORD=\n", "PUSH=\n")
            ->not->toContain('geheim', 'RESOLVER', 'watch=box')
            ->and($box)->toContain('RESOLVER=127.0.0.1', 'SMTP_USER=shop', 'SMTP_PASSWORD=geheim"\\+=x', 'watch=box.');

        // Everything it names is asked for: the web and the mail server are played.
        $world = outsideWorld();
        $world->program('curl', <<<'SH'
            while [ $# -gt 0 ]; do case "$1" in --url) url=$2 ;; --config) cat > "$WATCHED_WORLD/config" ;; esac; shift; done
            case "$url" in */webhooks/*) echo '405 0.1 text/html' ;; */en) echo '401 0.1 text/html' ;; *) echo '200 0.1 text/plain' ;; esac
            SH);
        $looked = $world->watch('check', explode("\n", $home));
        expect($looked->getErrorOutput())->toBe('')
            ->and($looked->getOutput())->toContain('OK     https://shop.example.org/up/monitoring over IPv4', 'OK     https://shop.example.org/mail/webhooks/ses over IPv4', 'WRONG  ns2.northname.example at 2620:0:2d0:126::1 over TCP: no answer')
            // Whose address it is stays out of messages.
            ->not->toContain('watch=');
        expect($world->watch('test', explode("\n", $box))->getOutput())->toBe("told ops@example.org\ntold kaisa@example.net\n")
            ->and(File::get($world->folder.'/config'))->toContain('mail-rcpt = "kaisa@example.net"', 'user = "shop:geheim\\"\\\\+=x"');
    });

    it('has the service box look by itself, as soon as there is somebody to tell', function () {
        config()->set('northname.service_box.in_use', true);
        $box = new FakeBoxMachine($this);
        $box->agent()->sync();
        expect($box->file('live/watch/settings'))->toBe('');

        livingMonitoring();
        $box->agent()->sync();
        expect($box->file('live/watch/settings'))->toBe(app(OutsideWatch::class)->forBox())
            ->and(substr(sprintf('%o', fileperms($box->folder.'/live/watch/settings')), -3))->toBe('640')
            // An agent that knows nothing of it isn't sent a file it would refuse.
            ->and(app(BoxConfiguration::class)->bundle('1.3')['files'])->not->toHaveKey('watch/settings');
        File::deleteDirectory($box->folder);
    });

    it('gives staff the settings for a machine, and stops expecting one', function () {
        livingMonitoring();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->staff()->withAppAuthentication()->create());
        $page = Livewire::test(ListMonitorChecks::class);
        $page->callAction('lookFromOutside', ['name' => 'box'])->assertHasActionErrors(['name']);
        $page->unmountAction();
        $page->callAction('lookFromOutside', ['name' => 'Home office'])->assertHasActionErrors(['name']);
        $page->unmountAction();
        $page->callAction('lookFromOutside', ['name' => 'home'])
            ->assertActionMounted('showOutsideSettings')
            ->assertSchemaStateSet(['settings' => app(OutsideWatch::class)->forMachine('home')]);

        expect(OutsideWatcher::query()->sole()->last_seen_at)->toBeNull()
            ->and(AuditLog::query()->where('event', 'monitoring.outside_settings_shown')->sole()->user_id)->not->toBeNull();

        Livewire::test(ListMonitorChecks::class)->callAction('forgetOutsideWatcher', ['name' => 'home'])->assertNotified('home is no longer expected.');
        expect(OutsideWatcher::query()->count())->toBe(0);
    });
});

describe('the script', function () {
    it('prints what it sees', function () {
        $world = outsideWorld()->nameserver('192.0.2.1')->nameserver('2001:db8::1');
        $world->pages['/up/monitoring?watch=home.abc'] = [503, "Monitoring stopped: it last ran at 2026-12-24 10:00 UTC\nand more"];
        $world->pages['/hook'] = [405, ''];
        $settings = watchedShop($world, "PAGE=http://127.0.0.1:{$world->port}/hook 405", 'ZONE=example.org', 'NAMESERVER=ns1.example.org 192.0.2.1 2001:db8::1');

        $looked = $world->watch('check', $settings);
        expect($looked->getExitCode())->toBe(0)
            ->and($looked->getOutput())->toMatch("~^OK     http://127.0.0.1:{$world->port}/ over IPv4: 200 in [0-9.]+ s$~m")
            ->toContain("-      http://127.0.0.1:{$world->port}/ over IPv6: it has no IPv6 address", 'OK     ns1.example.org at 192.0.2.1 over UDP: serial 2026122401', 'OK     ns1.example.org at 2001:db8::1 over TCP: serial 2026122401');

        $looked = $world->watch('check', [...$settings, "PAGE=http://127.0.0.1:{$world->port}/up/monitoring?watch=home.abc 200"]);
        expect($looked->getExitCode())->toBe(1)
            ->and($looked->getOutput())->toContain("WRONG  http://127.0.0.1:{$world->port}/up/monitoring over IPv4: it answers 503 instead of 200: Monitoring stopped: it last ran at 2026-12-24 10:00 UTC\n")
            ->not->toContain('home.abc', 'and more');
    });

    it('tells once that something has stopped, reminds, and says when it works again', function () {
        $world = outsideWorld();
        $settings = watchedShop($world);
        $round = function (int $minutes = 5) use ($world, $settings): string {
            $world->clock += $minutes * 60;
            $process = $world->watch('run', $settings);
            expect($process->getExitCode())->toBe(0);

            return $process->getOutput();
        };

        // All is well: not a word.
        expect($round())->toBe('')->and($world->pushed())->toBe('');

        $world->stop($world->port);
        // A restart isn't an outage.
        expect($round())->toBe('')->and($round())->toBe('')->and($world->pushed())->toBe('');
        expect($round())->toContain("told http://127.0.0.1:{$world->elsewhere}\n");
        expect($world->pushed())->toStartWith("[Northname] Seen from outside: 1 thing(s) not working\nNorthname, looked at from home:\n\nNOT WORKING: http://127.0.0.1:{$world->port}/ over IPv4\n")
            ->toMatch('/\nFailed to connect to .* \(since 2027-01-15 08:10 UTC\)\n/');

        // Once is enough, until the reminder.
        expect($round())->toBe('')->and($round(5 * 60))->toBe('')->and($round(56))->toContain('STILL NOT WORKING');
        expect($world->pushed())->toContain('STILL NOT WORKING: ', '(since 2027-01-15 08:10 UTC)');

        $world->serve($world->port);
        expect($round())->toContain('WORKING AGAIN');
        expect($world->pushed())->toStartWith('[Northname] Seen from outside: working again')->toContain("It hadn't been since 2027-01-15 08:10 UTC.", 'Everything answers.')
            ->and($world->memory())->toBe('')
            ->and($round())->toBe('');
    });

    it('forgets what ended before anybody was told, and tries again when nobody could be', function () {
        $world = outsideWorld();
        $settings = watchedShop($world);
        $world->pages['/'] = [500, ''];
        $world->watch('run', $settings);
        expect($world->memory())->toContain("1800000000\t0\thttp://127.0.0.1:{$world->port}/ over IPv4\tit answers 500 instead of 200");
        $world->pages['/'] = [200, ''];
        $world->clock += 900;
        $world->watch('run', $settings);
        expect($world->memory())->toBe('')->and($world->pushed())->toBe('');

        $world->pages['/'] = [500, ''];
        $world->watch('run', $settings);
        $world->clock += 900;
        $unheard = str_replace("{$world->elsewhere}/topic", '1/topic', $settings);
        $process = $world->watch('run', $unheard);
        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('http://127.0.0.1:1 not told: ', 'The next round tries again.')
            ->and($world->memory())->toContain("\t0\t");
        $world->watch('run', $settings);
        expect($world->pushed())->toContain('NOT WORKING: ')->and($world->memory())->not->toContain("\t0\t");
    });

    it('blames nobody while it is offline itself', function () {
        $world = outsideWorld();
        $settings = watchedShop($world, 'AFTER_MINUTES=0');

        // Not one page answers, but neither does the one that is always there.
        $world->stop($world->port);
        $world->stop($world->elsewhere);
        expect($world->watch('check', $settings)->getExitCode())->toBe(3);
        $run = $world->watch('run', $settings);
        expect($run->getExitCode())->toBe(0)->and($run->getErrorOutput())->toContain('offline')->and(File::exists($world->folder.'/memory/wrong'))->toBeFalse();
        $world->serve($world->elsewhere);
        expect($world->watch('check', $settings)->getExitCode())->toBe(1);

        // Its resolver doesn't answer: every name would look gone.
        $world->answers('system', 'udp', '.', 'NS', null);
        expect($world->watch('check', $settings)->getErrorOutput())->toContain('nothing can be said from here');
    });

    it('knows a nameserver that is there from one that does its work', function () {
        $world = outsideWorld()->nameserver('192.0.2.1')->nameserver('192.0.2.2', OutsideWorld::reply('REFUSED', 'qr'))->nameserver('192.0.2.3', OutsideWorld::reply('NOERROR', 'qr ra', 'example.org. 60 IN SOA a. b. 1 2 3 4 5'));
        $world->answers('192.0.2.1', 'tcp', 'example.org', 'SOA', null);
        $settings = ['ZONE=example.org', 'NAMESERVER=ns1.example.org 192.0.2.1', 'NAMESERVER=ns2.example.org 192.0.2.2', 'NAMESERVER=ns3.example.org 192.0.2.3', 'NAMESERVER=ns4.example.org 2001:db8::4'];

        expect($world->watch('check', $settings)->getOutput())->toContain(
            'OK     ns1.example.org at 192.0.2.1 over UDP',
            'WRONG  ns1.example.org at 192.0.2.1 over TCP: no answer',
            'WRONG  ns2.example.org at 192.0.2.2 over UDP: it answers REFUSED for example.org',
            'WRONG  ns3.example.org at 192.0.2.3 over TCP: it doesn\'t have example.org',
            'WRONG  ns4.example.org at 2001:db8::4 over UDP: no answer',
        );

        // Where the roots don't answer either, it is this machine's network.
        foreach (OutsideWorld::ROOTS as $root) {
            $world->answers($root, 'tcp', '.', 'NS', null);
            str_contains($root, ':') && $world->answers($root, 'udp', '.', 'NS', null);
        }
        expect($world->watch('check', $settings)->getOutput())->toContain(
            '-      ns1.example.org at 192.0.2.1 over TCP: this machine can\'t ask nameservers over IPv4 and TCP',
            '-      ns4.example.org at 2001:db8::4 over UDP: this machine can\'t ask nameservers over IPv6 and UDP',
        );
    });

    it('calls signatures broken only when a resolver that checks them does', function () {
        $world = outsideWorld();
        $settings = ['ZONE=example.org', 'DNSSEC=yes', 'RESOLVER=192.0.2.53', 'RESOLVER=192.0.2.54', 'AFTER_MINUTES=0', "PUSH=http://127.0.0.1:{$world->elsewhere}/topic"];
        $soa = 'example.org. 60 IN SOA a. b. 1 2 3 4 5';
        $signed = OutsideWorld::reply('NOERROR', 'qr rd ra ad', $soa);
        $plain = OutsideWorld::reply('NOERROR', 'qr rd ra', $soa);
        $fails = OutsideWorld::reply('SERVFAIL', 'qr rd ra');
        $check = fn (): string => $world->watch('check', $settings)->getOutput();
        $asks = fn (string $server, string $reply, ?string $unchecked = null) => $world->answers($server, 'udp', 'example.org', 'SOA', $reply)->answers($server, 'udp', 'example.org', 'SOA-cd', $unchecked);

        expect($check())->toBe("?      DNSSEC of example.org: none of these could say: 192.0.2.53 192.0.2.54\n");

        // It can't get at the domain at all: that isn't the signatures.
        $asks('192.0.2.53', $fails, $fails);
        expect($check())->toStartWith('?');
        $asks('192.0.2.53', $fails, $plain);
        expect($check())->toContain('WRONG  DNSSEC of example.org: the signatures don\'t hold, says 192.0.2.53');
        // Another one can check them: the first remembers an old answer.
        $asks('192.0.2.54', $signed);
        expect($check())->toBe("OK     DNSSEC of example.org: checked by 192.0.2.54\n");

        // No signatures. A resolver that never checks says nothing, and a shop that never had a DS record hasn't lost it.
        $asks('192.0.2.53', $plain);
        $asks('192.0.2.54', $plain);
        expect($check())->toStartWith('?');
        $world->answers('192.0.2.54', 'udp', '.', 'SOA', OutsideWorld::reply('NOERROR', 'qr rd ra ad', '. 60 IN SOA a. b. 1 2 3 4 5'));
        expect($check())->toBe("?      DNSSEC of example.org: 192.0.2.54 finds no signatures up to the root: there is no DS record at the registry\n");
        $world->watch('run', $settings);
        expect($world->pushed())->toBe('');

        $asks('192.0.2.54', $signed);
        $world->watch('run', $settings);
        $asks('192.0.2.54', $plain);
        $world->watch('run', $settings);
        expect($world->pushed())->toContain('NOT WORKING: DNSSEC of example.org', 'any more: is the DS record gone?');
    });

    it('sends email through a mail server with a login, over TLS, and shows the password to nobody', function () {
        $world = outsideWorld();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 2), $certificate);
        openssl_pkey_export($key, $private);
        File::put("{$world->folder}/server.pem", $private.$certificate);
        File::put("{$world->folder}/trusted.pem", $certificate);
        // Everybody on a machine can read what a program was started with.
        $world->program('curl', 'printf \'%s \' "$@" >> "$WATCHED_WORLD/started"; exec /usr/bin/curl "$@"');
        $server = new Process([PHP_BINARY, base_path('tests/Support/mail-server.php'), "{$world->folder}/server.pem", "{$world->folder}/heard", 'starttls']);
        $server->start();
        $server->waitUntil(fn (string $type, string $said): bool => str_contains($said, "\n"));

        $sent = $world->watch('test', ['SHOP=Päivän nimet', 'WATCHER=home', 'MAIL_TO=ops@example.org', 'MAIL_FROM=noreply@example.net', 'SMTP=smtp://localhost:'.trim($server->getOutput()), 'SMTP_USER=shop', 'SMTP_PASSWORD=ge"he\\im'], ['CURL_CA_BUNDLE' => "{$world->folder}/trusted.pem"]);
        $server->wait();
        $heard = File::get("{$world->folder}/heard");

        expect($sent->getErrorOutput())->toBe('')
            ->and($sent->getOutput())->toBe("told ops@example.org\n")
            ->and($heard)->toContain('tls MAIL FROM:<noreply@example.net>', 'tls RCPT TO:<ops@example.org>', "> From: <noreply@example.net>\r\n", "> \r\n> This is a test of the check from outside.")
            ->toContain('=?UTF-8?B?'.base64_encode('[Päivän nimet] Test from home').'?=')
            ->and($heard)->toContain("tls AUTH PLAIN\r\ntls ".base64_encode("\0shop\0ge\"he\\im")."\r\n")
            ->and(File::get("{$world->folder}/started"))->not->toContain('ge"he')->not->toContain('im ');
    });

    it('takes only settings it knows, and starts nothing that is written in them', function (string $line) {
        $world = outsideWorld();
        $process = $world->watch('check', ['ZONE=example.org', $line]);

        expect($process->getExitCode())->toBe(64)->and($process->getErrorOutput())->toContain('line 2');
    })->with([
        'no setting' => 'COMMAND=reboot',
        'not a setting at all' => 'reboot',
        'a command in an address' => 'PAGE=https://example.org/$(reboot) 200',
        'an option instead of an address' => 'PAGE=--output 200',
        'a page without its status' => 'PAGE=https://example.org/',
        'an option as a nameserver' => 'NAMESERVER=ns1.example.org +trace',
        'two lines of a header' => "MAIL_TO=a@example.org\rBcc: b@example.org",
        'a file as the way for email' => 'SMTP=file:///etc/passwd',
        'a time that is none' => 'AFTER_MINUTES=1+a[$(reboot)]',
    ]);
});
