<?php

use App\Enums\MonitorStatus;
use App\Filament\Pages\ServiceBoxPage;
use App\Models\Domain;
use App\Models\ServiceBoxStatus;
use App\Models\User;
use App\Monitoring\Checks\ServiceBoxHealth;
use App\Monitoring\Monitor;
use App\ServiceBox\BoxConfiguration;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Northname\ServiceBox\RealMachine;
use Symfony\Component\Process\Process;
use Tests\Support\FakeBoxMachine;

/*
 * The service box (P60): what the app hands it, and the box's own agent (service-box/agent.php) run against the real
 * API. Only nginx, Postfix, DNS and the certificate authority are played (Tests\Support\FakeBoxMachine).
 */

const BOX_ADDRESSES = ['203.0.113.50', '2001:db8::50'];

const BOX_NAMES = ['fwd.northname.example', 'mx1.northname.example', 'park.northname.example'];

beforeEach(function () {
    config()->set('northname.service_box.in_use', true);
    config()->set('northname.service_box.addresses', BOX_ADDRESSES);
    $this->box = new FakeBoxMachine($this);
});

afterEach(fn () => File::deleteDirectory($this->box->folder));

function boxSmtp(array $settings = []): void
{
    foreach (['mailer' => 'smtp', 'smtp_host' => 'Email-SMTP.eu-north-1.amazonaws.com', 'smtp_username' => 'AKIAEXAMPLE', 'smtp_password' => 'geheim/+=x', ...$settings] as $key => $value) {
        app(SettingsRepository::class)->set('email', $key, $value, null);
    }
}

/** @return array<string, string> */
function boxFiles(): array
{
    return app(BoxConfiguration::class)->bundle()['files'];
}

it('keeps the box’s API to the box: its own vhost, its own secret, and only where there is a box', function () {
    $this->postJson('/internal/box/v1/sync', [])->assertNotFound();

    // Node's secret doesn't open it.
    expect(fn () => $this->box->agent(config()->string('northname.node_api.secret'))->sync())->toThrow(RuntimeException::class, 'refused the signature');

    config()->set('northname.service_box.in_use', false);
    expect(fn () => $this->box->agent()->sync())->toThrow(RuntimeException::class, 'HTTP 409')
        ->and(ServiceBoxStatus::query()->count())->toBe(0);

    config()->set('northname.service_box.secret', null);
    expect(fn () => $this->box->agent(str_repeat('1', 64))->sync())->toThrow(RuntimeException::class, 'no BOX_API_SECRET yet');
});

it('serves the box’s own names, and sends mail out through the shop’s SMTP connection only', function () {
    boxSmtp();
    $files = boxFiles();

    expect($files['nginx/kinds.map'])->toBe("fwd.northname.example \"own\";\nmx1.northname.example \"own\";\npark.northname.example \"own\";\n")
        ->and($files['nginx/pages/own.html'])->toContain('This address belongs to Northname.', 'Tämä osoite kuuluu', 'Den här adressen')
        ->and($files['nginx/pages/own.html'])->not->toContain('<script', '<link')
        ->and($files['postfix/transport'])->toBe("* smtp:[email-smtp.eu-north-1.amazonaws.com]:587\n")
        ->and($files['postfix/relay_password'])->toBe("[email-smtp.eu-north-1.amazonaws.com]:587 AKIAEXAMPLE:geheim/+=x\n");

    boxSmtp(['smtp_encryption' => 'ssl', 'smtp_port' => 465]);
    expect(boxFiles()['postfix/transport'])->toBe("* relay465:[email-smtp.eu-north-1.amazonaws.com]:465\n");
});

it('holds mail on the box until there is a connection, and to the allowed addresses where email is held', function () {
    expect(boxFiles()['postfix/transport'])->toBe("* retry:4.3.0 No outgoing mail server is set up yet\n")
        ->and(boxFiles()['postfix/relay_password'])->toBe('');

    boxSmtp(['deliver_only_to' => "Kaisa@Example.org\n@example.net"]);
    expect(boxFiles()['postfix/transport'])->toBe(implode("\n", [
        'kaisa@example.org smtp:[email-smtp.eu-north-1.amazonaws.com]:587',
        'example.net smtp:[email-smtp.eu-north-1.amazonaws.com]:587',
        '* error:5.7.1 This installation sends only to the addresses its owner allows',
        '',
    ]));

    // Staging with an empty list sends to nobody, as the app does.
    boxSmtp(['deliver_only_to' => '']);
    app()->detectEnvironment(fn (): string => 'staging');
    expect(boxFiles()['postfix/transport'])->toStartWith('* error:5.7.1');
});

it('lets nothing but names and addresses into the box’s files', function () {
    expect(BoxConfiguration::hostName('Shop.Example.'))->toBe('shop.example')
        ->and(BoxConfiguration::hostName('xn--slhbdt-buaedh.fi'))->toBe('xn--slhbdt-buaedh.fi')
        ->and(BoxConfiguration::emailAddress('Matti+Net@Example.org'))->toBe('matti+net@example.org')
        ->and(BoxConfiguration::emailAddress('@example.org'))->toBe('@example.org');

    foreach (['', 'fi', 'a b.fi', "a.fi\nb.fi", "a.fi\n", 'a.fi;', 'a.fi"', '{a}.fi', '../a.fi', '*.fi', '-a.fi', 'a..fi', '192.0.2.1;x'] as $name) {
        expect(BoxConfiguration::hostName($name))->toBeNull();
    }

    foreach (['a@b', "a@example.org\nb", 'a b@example.org', '"a b"@example.org', 'example.org', 'a@example.org smtp:evil'] as $address) {
        expect(BoxConfiguration::emailAddress($address))->toBeNull();
    }
});

it('puts a new configuration in place once, and tells the app at once', function () {
    boxSmtp();
    $this->box->agent()->sync();
    $status = ServiceBoxStatus::query()->sole();

    expect($status->isOnline())->toBeTrue()
        ->and($status->isCurrent())->toBeTrue()
        ->and($status->applied_at)->not->toBeNull()
        ->and($status->services)->toBe(['nginx' => true, 'postfix' => true, 'rspamd' => true, 'redis' => true])
        ->and($this->box->file('live/nginx/kinds.map'))->toContain('fwd.northname.example "own";')
        ->and(substr(sprintf('%o', fileperms($this->box->folder.'/live/postfix/relay_password')), -3))->toBe('600')
        ->and($this->box->ran('systemctl reload nginx'))->toBe(1)
        ->and($this->box->ran('postfix reload'))->toBe(1)
        // The password goes to the box and nowhere else.
        ->and((string) json_encode($status->getAttributes()))->not->toContain('geheim');

    // What waits on the box is told with it (P62), and what has waited too long is a problem.
    $waits = fn (int $minutes, string $why): string => (string) json_encode(['queue_name' => 'deferred', 'arrival_time' => $this->box->clock - $minutes * 60, 'recipients' => [['address' => 'r1@forward.invalid', 'delay_reason' => $why]]]);
    $this->box->queue = implode("\n", [$waits(5, 'greylisted'), $waits(90, 'The outgoing mail server answered AUTH PLAIN with: 535 no'), $waits(90, 'asiakas.fi has had its messages for today.'), '']);
    $this->box->agent()->sync();
    expect(ServiceBoxStatus::query()->sole())->mail_queue->toBe(3)->mail_late->toBe(1)->mail_late_reason->toBe('The outgoing mail server answered AUTH PLAIN with: 535 no')
        ->and(app(ServiceBoxHealth::class)->run()->message)->not->toContain('isn’t leaving');
    config()->set('northname.service_box.late_messages', 1);
    expect(app(ServiceBoxHealth::class)->run()->status)->toBe(MonitorStatus::Failing)
        ->and(app(ServiceBoxHealth::class)->run()->message)->toContain('forwarded mail isn’t leaving', 'AUTH PLAIN with: 535 no');

    // Half a minute later nothing is new.
    $this->box->agent()->sync();
    expect($this->box->ran('systemctl reload nginx'))->toBe(1);

    boxSmtp(['smtp_password' => 'another']);
    $this->box->agent()->sync();
    expect($this->box->file('live/postfix/relay_password'))->toEndWith(":another\n")
        ->and($this->box->ran('postfix reload'))->toBe(2)
        ->and(ServiceBoxStatus::query()->sole()->isCurrent())->toBeTrue();
});

it('goes back to what worked when nginx refuses the new files, and says why', function () {
    $this->box->agent()->sync();
    $worked = readlink($this->box->folder.'/live');

    boxSmtp();
    $this->box->nginxRefuses = "nginx: [emerg] invalid parameter in kinds.map:1\nnginx: configuration file test failed\n";
    $this->box->agent()->sync();
    $status = ServiceBoxStatus::query()->sole();

    expect(readlink($this->box->folder.'/live'))->toBe($worked)
        ->and($status->isCurrent())->toBeFalse()
        ->and($status->error)->toBe('nginx: nginx: [emerg] invalid parameter in kinds.map:1')
        ->and(app(ServiceBoxHealth::class)->run()->status)->toBe(MonitorStatus::Failing);

    // Not again at every round, but after ten minutes; and once it works, the error is gone.
    $tests = $this->box->ran('nginx -t');
    $this->box->agent()->sync();
    expect($this->box->ran('nginx -t'))->toBe($tests);

    // Whoever has just repaired it doesn't want to wait (northname-box retry).
    $agent = $this->box->agent();
    $agent->forgetFailures();
    $agent->sync();
    expect($this->box->ran('nginx -t'))->toBe($tests + 1);

    $this->box->nginxRefuses = null;
    $this->box->clock += 601;
    $this->travel(601)->seconds();
    $this->box->agent()->sync();
    expect(ServiceBoxStatus::query()->sole()->isCurrent())->toBeTrue()
        ->and(ServiceBoxStatus::query()->sole()->error)->toBeNull();
});

it('gets a certificate for a name as soon as it leads to the box, and not before', function () {
    $this->box->names = ['fwd.northname.example' => ['198.51.100.9']];
    $this->box->agent()->sync();
    $certificates = collect(ServiceBoxStatus::query()->sole()->certificates)->keyBy('host');

    // Asking for one that can't be checked would only use up the attempts Let's Encrypt allows.
    expect($this->box->ran('dehydrated'))->toBe(0)
        ->and($certificates['fwd.northname.example']['state'])->toBe('waiting')
        ->and($certificates['fwd.northname.example']['error'])->toBe('the name leads to 198.51.100.9, not here')
        ->and($certificates['mx1.northname.example']['error'])->toBe('the name leads nowhere yet');

    $this->box->names = array_fill_keys(BOX_NAMES, ['203.0.113.50', '2001:0db8:0::50']);
    $this->box->clock += 301;
    $this->travel(301)->seconds();
    $this->box->agent()->sync();

    expect(array_column(ServiceBoxStatus::query()->sole()->certificates, 'state', 'host'))->toBe(array_fill_keys(BOX_NAMES, 'ok'))
        ->and($this->box->ran('--register'))->toBe(1)
        ->and($this->box->ran('--cron --domain'))->toBe(3)
        ->and($this->box->file('tls/secure.map'))->toBe("fwd.northname.example fwd.northname.example;\nmx1.northname.example mx1.northname.example;\npark.northname.example park.northname.example;\n")
        // One server for all of them, which opens the certificate of the name that was asked for.
        ->and($this->box->file('tls/servers.conf'))->toContain('server_name park.northname.example;', "ssl_certificate {$this->box->folder}/tls/names/\$nn_certificate.crt;")
        ->and(substr_count($this->box->file('tls/servers.conf'), 'server {'))->toBe(1)
        ->and($this->box->file('tls/names/park.northname.example.crt'))->toBe($this->box->file('certs/park.northname.example/fullchain.pem'))
        ->and($this->box->file('tls/names/park.northname.example.key'))->toContain('PRIVATE KEY')
        ->and(substr(sprintf('%o', fileperms($this->box->folder.'/tls/names/park.northname.example.key')), -3))->toBe('640')
        // The mail server shows its own.
        ->and($this->box->file('tls/mail.pem'))->toContain('PRIVATE KEY', 'BEGIN CERTIFICATE')
        ->and(app(ServiceBoxHealth::class)->run()->status)->toBe(MonitorStatus::Ok);

    // They are kept, and renewed in their last 30 days.
    $this->box->agent()->sync();
    expect($this->box->ran('--cron --domain'))->toBe(3);
    $this->box->certificate('fwd.northname.example', 29);
    $this->box->agent()->sync();
    expect($this->box->ran('--cron --domain'))->toBe(4);
});

it('asks its own resolver where a name leads, and the provider’s only when that one can’t tell', function () {
    $folder = $this->box->folder;
    File::put("{$folder}/dig", "#!/bin/sh\ncase \"$*\" in *@127.0.0.1*) cat {$folder}/own ;; *) cat {$folder}/provider ;; esac\n");
    chmod("{$folder}/dig", 0755);
    // The provider's still remembers where the name led before.
    File::put("{$folder}/provider", ";; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 1\nwww.example.\t3600\tIN\tA\t192.0.2.9\n");
    $path = (string) getenv('PATH');
    putenv("PATH={$folder}:{$path}");

    try {
        foreach ([
            [";; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 2\nwww.example.\t60\tIN\tCNAME\tfwd.example.\nfwd.example.\t60\tIN\tA\t203.0.113.50\nfwd.example.\t60\tIN\tAAAA\t2001:db8::50\n", BOX_ADDRESSES],
            [";; ->>HEADER<<- opcode: QUERY, status: NXDOMAIN, id: 3\n", []],
            [";; ->>HEADER<<- opcode: QUERY, status: SERVFAIL, id: 4\n", ['192.0.2.9']],
            [";; communications error to 127.0.0.1#53: connection refused\n;; no servers could be reached\n", ['192.0.2.9']],
        ] as [$own, $leads]) {
            File::put("{$folder}/own", $own);
            expect((new RealMachine)->addressesOf('www.example'))->toBe($leads);
        }
    } finally {
        putenv("PATH={$path}");
    }
});

it('works one round at a time: whoever comes second waits', function () {
    $first = fopen($this->box->folder.'/lock', 'c');
    flock($first, LOCK_EX);
    $second = new Process([PHP_BINARY, '-r', 'require $argv[1]; $turn = Northname\ServiceBox\turn($argv[2]); echo "my turn";', '--', base_path('service-box/agent.php'), $this->box->folder]);
    $second->start();
    $second->waitUntil(fn (string $type, string $said): bool => str_contains($said, 'Another round is under way'));

    expect($second->isRunning())->toBeTrue()
        ->and($second->getOutput())->toBe('');

    flock($first, LOCK_UN);
    $second->wait();
    expect($second->getOutput())->toBe('my turn');
});

it('keeps serving without HTTPS when nginx refuses the certificates, and forgets it once they work', function () {
    $this->box->agent()->sync();
    $this->box->names = array_fill_keys(BOX_NAMES, BOX_ADDRESSES);
    $this->box->nginxRefuses = 'nginx: [emerg] cannot load certificate';
    $agent = $this->box->agent();
    $agent->forgetFailures();
    $agent->sync();

    expect(ServiceBoxStatus::query()->sole()->error)->toBe('Certificates: nginx: nginx: [emerg] cannot load certificate')
        ->and($this->box->file('tls/servers.conf'))->toBe('');

    // Next round, without asking for them again.
    $this->box->nginxRefuses = null;
    $this->box->agent()->sync();
    expect(ServiceBoxStatus::query()->sole()->error)->toBeNull()
        ->and($this->box->file('tls/servers.conf'))->toContain('server_name fwd.northname.example;')
        ->and($this->box->ran('--cron --domain'))->toBe(3);
});

/** Customers' names (P61), as the box gets them: forwarded, so that nothing else about the domain matters. */
function boxForwards(string ...$hosts): Domain
{
    $domain = Domain::factory()->create(['name' => 'asiakas.fi', 'unicode_name' => 'asiakas.fi']);

    foreach ($hosts as $host) {
        $domain->webForwards()->create(['name' => $host, 'host' => $host, 'target' => 'https://example.org', 'permanent' => true, 'keep_path' => true]);
    }

    return $domain;
}

it('says how its own names are, and a customer’s name only when something is wrong or on its way', function () {
    boxForwards('hyva.asiakas.fi', 'toisaalla.asiakas.fi');
    $this->box->names = array_fill_keys([...BOX_NAMES, 'hyva.asiakas.fi'], BOX_ADDRESSES);
    $this->box->agent()->sync();
    $this->box->agent()->sync();
    $status = ServiceBoxStatus::query()->sole();

    expect(array_column($status->certificates, 'state', 'host'))->toBe([...array_fill_keys(BOX_NAMES, 'ok'), 'toisaalla.asiakas.fi' => 'waiting'])
        ->and($status->certificates_wanted)->toBe(5)
        ->and($status->certificates_working)->toBe(4)
        ->and($this->box->file('live/nginx/targets.map'))->toContain('hyva.asiakas.fi "https://example.org$nn_path";')
        ->and($this->box->agent()->status())->toContain('4 of 5 names have one')
        // That a customer's name leads elsewhere is no fault of the box.
        ->and(app(ServiceBoxHealth::class)->run()->status)->toBe(MonitorStatus::Ok);
});

it('looks at a new name every round, and at one that stays away every five minutes', function () {
    boxForwards('uusi.asiakas.fi');
    $this->box->names = array_fill_keys(BOX_NAMES, BOX_ADDRESSES);
    $round = function (int $later): void {
        $this->box->clock += $later;
        $this->travel($later)->seconds();
        $this->box->looked = [];
        $this->box->agent()->sync();
    };
    $round(0);
    $round(30);
    expect($this->box->looked)->toContain('uusi.asiakas.fi');

    // A quarter of an hour later it isn't new any more.
    $round(900);
    expect($this->box->looked)->toContain('uusi.asiakas.fi');
    $round(30);
    expect($this->box->looked)->not->toContain('uusi.asiakas.fi');
    $round(280);
    expect($this->box->looked)->toContain('uusi.asiakas.fi');

    // And the moment it leads here, it gets its certificate.
    $this->box->names['uusi.asiakas.fi'] = BOX_ADDRESSES;
    $round(301);
    expect($this->box->file('tls/secure.map'))->toContain('uusi.asiakas.fi uusi.asiakas.fi;');
});

it('asks for no more certificates than the authority gives in three hours', function () {
    $this->box->agent()->sync();
    $state = json_decode($this->box->file('state.json'), true);
    File::put($this->box->folder.'/state.json', json_encode([...$state, 'attempts' => [], 'orders' => array_fill(0, 249, $this->box->clock)]));
    $this->box->names = array_fill_keys(BOX_NAMES, BOX_ADDRESSES);

    $this->box->agent()->sync();
    $this->box->agent()->sync();
    expect($this->box->ran('--cron --domain'))->toBe(1);

    $this->box->clock += 3 * 3600;
    $this->travel(3)->hours();
    $this->box->agent()->sync();
    expect($this->box->ran('--cron --domain'))->toBe(3);
});

it('lets go of the certificate of a name that is gone, and of the key once it has run out', function () {
    $domain = boxForwards('lahtee.asiakas.fi');
    $this->box->names = array_fill_keys([...BOX_NAMES, 'lahtee.asiakas.fi'], BOX_ADDRESSES);
    $this->box->agent()->sync();
    $this->box->agent()->sync();
    expect($this->box->file('tls/names/lahtee.asiakas.fi.key'))->toContain('PRIVATE KEY');

    $domain->webForwards()->delete();
    $this->box->agent()->sync();
    expect($this->box->file('tls/names/lahtee.asiakas.fi.key'))->toBe('')
        ->and($this->box->file('tls/servers.conf'))->not->toContain('lahtee.asiakas.fi')
        // The customer may come back: asking again would use up the attempts.
        ->and($this->box->file('certs/lahtee.asiakas.fi/privkey.pem'))->toContain('PRIVATE KEY');

    $this->box->clock += 91 * 86400;
    $this->travel(91)->days();
    $this->box->agent()->sync();
    expect(is_dir($this->box->folder.'/certs/lahtee.asiakas.fi'))->toBeFalse();
});

it('hands nginx certificates only, never what a link in their place leads to', function () {
    $this->box->names = array_fill_keys(BOX_NAMES, BOX_ADDRESSES);
    $this->box->agent()->sync();
    File::put($this->box->folder.'/secret', 'a file only root reads');
    $folder = $this->box->folder.'/certs/park.northname.example';

    // The way it really is: dehydrated keeps every issue, and links to the newest.
    File::move("{$folder}/privkey.pem", "{$folder}/privkey-2.pem");
    symlink('privkey-2.pem', "{$folder}/privkey.pem");
    File::delete($this->box->folder.'/tls/names/park.northname.example.key');
    $this->box->agent()->sync();
    expect($this->box->file('tls/names/park.northname.example.key'))->toContain('PRIVATE KEY');

    // Whoever took over the user that asks for certificates could do this.
    File::delete("{$folder}/privkey.pem");
    symlink($this->box->folder.'/secret', "{$folder}/privkey.pem");
    File::delete($this->box->folder.'/tls/names/park.northname.example.key');
    $this->box->agent()->sync();
    expect($this->box->file('tls/names/park.northname.example.key'))->toBe('');
});

it('runs on what an older app sends, which knows nothing of forwarding', function () {
    $this->box->anotherApp = function (array $answer): array {
        unset($answer['bundle']['own'], $answer['bundle']['files']['nginx/targets.map'], $answer['bundle']['files']['nginx/names.map'], $answer['bundle']['files']['nginx/languages.map']);

        return $answer;
    };
    $this->box->agent()->sync();

    // nginx includes each of them, so each has to be there.
    foreach (['targets', 'names', 'languages'] as $map) {
        expect(is_file("{$this->box->folder}/live/nginx/{$map}.map"))->toBeTrue()
            ->and($this->box->file("live/nginx/{$map}.map"))->toBe('');
    }

    expect($this->box->file('live/nginx/kinds.map'))->toContain('fwd.northname.example "own";')
        ->and(json_decode($this->box->file('state.json'), true)['own'])->toBe(BOX_NAMES);
});

it('gets its configuration once more after an update from an agent that didn’t note the box’s own names', function () {
    $this->box->agent()->sync();
    $state = json_decode($this->box->file('state.json'), true);
    unset($state['own']);
    File::put($this->box->folder.'/state.json', json_encode($state));

    $this->box->agent()->sync();
    $this->box->agent()->sync();
    expect(json_decode($this->box->file('state.json'), true)['own'])->toEqualCanonicalizing(BOX_NAMES)
        ->and($this->box->ran('systemctl reload nginx'))->toBe(2);
});

it('waits longer after every refusal of the certificate authority', function () {
    $this->box->names = array_fill_keys(BOX_NAMES, BOX_ADDRESSES);
    $this->box->acmeRefuses = "  + ERROR: Challenge is invalid!\n\"detail\": \"203.0.113.50: Fetching http://fwd.northname.example/: Timeout\"\n";
    $this->box->agent()->sync();

    expect($this->box->ran('--cron --domain'))->toBe(3)
        ->and(ServiceBoxStatus::query()->sole()->certificates[0]['error'])->toBe('203.0.113.50: Fetching http://fwd.northname.example/: Timeout')
        ->and(app(ServiceBoxHealth::class)->run()->message)->toContain('fwd.northname.example has no certificate');

    foreach ([[3500, 3], [200, 6], [3 * 3600 - 100, 6], [200, 9]] as [$later, $asked]) {
        $this->box->clock += $later;
        $this->travel($later)->seconds();
        $this->box->agent()->sync();
        expect($this->box->ran('--cron --domain'))->toBe($asked);
    }
});

it('believes nothing without the app’s signature', function () {
    $this->box->tamper = '{"version":"0000000000000000","bundle":{"version":"0000000000000000","files":{"nginx/kinds.map":"evil.example \"own\";"}}}';

    expect(fn () => $this->box->agent()->sync())->toThrow(RuntimeException::class, 'signature of the answer is wrong')
        ->and(is_link($this->box->folder.'/live'))->toBeFalse();
});

it('sends a test message in the shop’s name through the box itself', function () {
    boxSmtp();
    expect(fn () => $this->box->agent()->testMail('someone@example.org'))->toThrow(RuntimeException::class, 'no configuration yet');

    $this->box->agent()->sync();
    $this->box->agent()->testMail('someone@example.org');

    expect($this->box->ran('sendmail -i -f noreply@northname.example -- someone@example.org'))->toBe(1)
        ->and($this->box->mail)->toContain('From: "Northname" <noreply@northname.example>', 'Subject: Test from the service box')
        ->and(fn () => $this->box->agent()->testMail('not an address'))->toThrow(RuntimeException::class, 'Usage');
});

it('watches the box, and only where there is one', function () {
    $check = app(ServiceBoxHealth::class);
    expect($check->run()->status)->toBe(MonitorStatus::Warning)
        ->and(array_map(fn ($check): string => $check->key(), Monitor::checks()))->toContain('service_box');

    $this->box->names = array_fill_keys(BOX_NAMES, BOX_ADDRESSES);
    $this->box->agent()->sync();
    expect($check->run()->message)->toContain('configuration up to date, 3 certificate(s), 0 message(s) waiting');

    $this->box->services = "active\nfailed\nactive\n";
    $this->box->agent()->sync();
    expect($check->run()->message)->toBe('Not running on the service box: rspamd.');

    $this->travel(6)->minutes();
    expect($check->run()->message)->toContain('No word from the service box since');

    config()->set('northname.service_box.in_use', false);
    expect(array_map(fn ($check): string => $check->key(), Monitor::checks()))->not->toContain('service_box');
});

it('shows staff how the box is doing', function () {
    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->get(ServiceBoxPage::getUrl())->assertOk()->assertSee('It has never called');

    $this->box->names = array_fill_keys(BOX_NAMES, BOX_ADDRESSES);
    $this->box->agent()->sync();
    $this->get(ServiceBoxPage::getUrl())->assertOk()->assertSee('Up to date')->assertSee('fwd.northname.example')->assertSee('Works');

    config()->set('northname.service_box.in_use', false);
    $this->get(ServiceBoxPage::getUrl())->assertForbidden();
});
