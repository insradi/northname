<?php

/*
 * The service box's agent (P60). infra/scripts/15-service-box.sh installs it as /usr/local/sbin/northname-box, and
 * northname-box.timer starts it every half minute:
 *
 *   northname-box sync                  tells the app how the box is and what became of forwarded mail, puts a new
 *                                       configuration in place, asks for missing certificates
 *   northname-box retry                 the same at once, also for what failed and would wait before it is tried again
 *   northname-box status                what it did last
 *   northname-box test-mail <address>   sends a message through the box's own Postfix, Rspamd and the SMTP connection
 *
 * The app prepares the files (App\ServiceBox\BoxConfiguration); this only checks them, switches to them and goes back
 * when nginx or Postfix refuse them. It believes nothing without the app's signature. The messages themselves are for
 * mail.php, which shares the first classes of this file. It is one file without
 * dependencies, and it isn't part of the app: it lives here so that the app's tests can run it against the real API
 * (tests/Feature/ServiceBox).
 */

namespace Northname\ServiceBox;

use JsonException;
use RuntimeException;
use Throwable;

final readonly class Settings
{
    public function __construct(
        public string $url,
        public string $secret,
        public string $folder = '/var/lib/northname-box',
        public string $acmeConfig = '/etc/northname/service-box/dehydrated.conf',
    ) {}

    public static function read(string $file): self
    {
        $values = is_readable($file) ? parse_ini_file($file, false, INI_SCANNER_RAW) : false;
        $url = is_array($values) && is_string($values['API_URL'] ?? null) ? $values['API_URL'] : '';
        $secret = is_array($values) && is_string($values['API_SECRET'] ?? null) ? $values['API_SECRET'] : '';

        if (preg_match('#^http://[0-9.]+:\d+/internal/box/v1/$#D', $url) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $secret) !== 1) {
            throw new RuntimeException("{$file} has no usable API_URL and API_SECRET (infra/scripts/15-service-box.sh writes them).");
        }

        return new self($url, $secret);
    }
}

/**
 * What the agent does outside its own files, so that a test can stand in for it.
 */
interface Machine
{
    /**
     * @param  list<string>  $command
     * @return array{code: int, output: string}
     */
    public function run(array $command, int $timeout = 60, string $input = ''): array;

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, signature: string, body: string}
     */
    public function post(string $url, array $headers, string $body): array;

    /**
     * The addresses a name leads to, as this host sees it.
     *
     * @return list<string>
     */
    public function addressesOf(string $name): array;

    public function now(): int;
}

final class RealMachine implements Machine
{
    public function run(array $command, int $timeout = 60, string $input = ''): array
    {
        // What it says goes to a file, errors included, so that nothing waits for a reader.
        $said = tmpfile();
        $process = $said === false ? false : proc_open(['timeout', (string) $timeout, ...$command], [['pipe', 'r'], $said, $said], $pipes);

        if ($said === false || ! is_resource($process)) {
            return ['code' => 127, 'output' => "{$command[0]} could not be started"];
        }

        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $code = proc_close($process);
        rewind($said);

        return ['code' => $code, 'output' => (string) stream_get_contents($said)];
    }

    public function post(string $url, array $headers, string $body): array
    {
        $lines = ['Connection: close'];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $answer = @file_get_contents($url, false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $lines),
            'content' => $body,
            'timeout' => 20,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]));

        if ($answer === false) {
            throw new RuntimeException('Server does not answer through the tunnel (wg show wg-nn-box).');
        }

        $received = http_get_last_response_headers() ?? [];
        $signature = '';

        foreach ($received as $line) {
            if (stripos($line, 'X-Server-Signature:') === 0) {
                $signature = trim(substr($line, 19));
            }
        }

        return ['status' => (int) (explode(' ', $received[0] ?? '')[1] ?? 0), 'signature' => $signature, 'body' => $answer];
    }

    /**
     * Asked of the box's own resolver, which goes to the domain's nameservers and forgets within a minute. The provider's
     * may remember for an hour that a name didn't exist, or where it led before: it is asked only when ours can't tell.
     */
    public function addressesOf(string $name): array
    {
        $found = [];

        foreach (['A', 'AAAA'] as $type) {
            foreach ([['@127.0.0.1'], []] as $resolver) {
                $answer = $this->run(['dig', ...$resolver, '+noall', '+comments', '+answer', '+time=4', '+tries=1', $name, $type], 10)['output'];

                if (preg_match('/status: (NOERROR|NXDOMAIN)/', $answer) === 1) {
                    break;
                }
            }

            preg_match_all('/\sIN\s+'.$type.'\s+(\S+)/', $answer, $addresses);

            foreach ($addresses[1] as $address) {
                if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                    $found[] = $address;
                }
            }
        }

        return $found;
    }

    public function now(): int
    {
        return time();
    }
}

/**
 * The app's side of the tunnel. Calls are signed, and so are the answers: nothing else is believed.
 */
final class Api
{
    public function __construct(private readonly Settings $settings, private readonly Machine $machine) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> The answer, once its signature holds
     *
     * @throws RuntimeException With the HTTP status as its code when the app understood the call and refused it
     */
    public function post(string $task, array $data): array
    {
        $url = $this->settings->url.$task;
        $body = (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $time = (string) $this->machine->now();
        $nonce = bin2hex(random_bytes(16));
        $answer = $this->machine->post($url, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Node-Timestamp' => $time,
            'X-Node-Nonce' => $nonce,
            'X-Node-Signature' => $this->sign('POST', (string) parse_url($url, PHP_URL_PATH), $time, $nonce, hash('sha256', $body)),
        ], $body);

        if ($answer['signature'] === '') {
            throw new RuntimeException(match ($answer['status']) {
                401 => 'Server refused the signature: check API_SECRET and the clock.',
                404 => 'There is no service box API at this address (infra/scripts/16-service-box-link.sh on server).',
                503 => 'Server has no BOX_API_SECRET yet (infra/scripts/16-service-box-link.sh on server).',
                default => "Server answered HTTP {$answer['status']} without a signature; ignored.",
            });
        }

        if (! hash_equals($this->sign((string) $answer['status'], $nonce, hash('sha256', $answer['body'])), strtolower($answer['signature']))) {
            throw new RuntimeException('The signature of the answer is wrong; ignored.');
        }

        if ($answer['status'] !== 200) {
            throw new RuntimeException("Server refused the call (HTTP {$answer['status']}): ".substr($answer['body'], 0, 200), $answer['status']);
        }

        try {
            $data = json_decode($answer['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Server sent something that is not JSON.');
        }

        return is_array($data) ? $data : [];
    }

    private function sign(string ...$parts): string
    {
        return hash_hmac('sha256', implode("\n", $parts), $this->settings->secret);
    }
}

/**
 * What became of forwarded mail (P62): mail.php writes it down here, and the agent tells the app. Also how many messages
 * went on today, for the day's limits.
 */
final class Notes
{
    private const ALL = '_all';

    public function __construct(private readonly string $folder, private readonly Machine $machine) {}

    /**
     * @param  array<string, scalar|null>  $event
     */
    public function add(array $event): void
    {
        $this->alone(fn () => file_put_contents(
            $this->folder.'/mail/events',
            json_encode(['id' => bin2hex(random_bytes(12)), 'at' => $this->machine->now(), ...$event], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n",
            FILE_APPEND,
        ));
    }

    public function count(string $domain): void
    {
        $this->alone(function () use ($domain): void {
            $folder = $this->day();

            if (! is_dir($folder)) {
                @mkdir($folder, 0750, true);
            }

            foreach ([$domain, self::ALL] as $whose) {
                file_put_contents("{$folder}/{$whose}", '.', FILE_APPEND);
            }
        });
    }

    /**
     * How many went on today, by domain, and all together under "".
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        clearstatcache();
        $counts = ['' => 0];

        foreach (glob($this->day().'/*') ?: [] as $file) {
            $counts[basename($file) === self::ALL ? '' : basename($file)] = (int) filesize($file);
        }

        return $counts;
    }

    /**
     * What the app hasn't been told yet, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function untold(int $most): array
    {
        $events = [];

        foreach (array_slice(@file($this->folder.'/mail/events', FILE_IGNORE_NEW_LINES) ?: [], 0, $most) as $line) {
            $event = json_decode($line, true);
            // A line that can't be read is passed over, but counts when they are taken off.
            $events[] = is_array($event) ? $event : [];
        }

        return $events;
    }

    /**
     * The app has the first of them.
     */
    public function told(int $number): void
    {
        if ($number === 0) {
            return;
        }

        $this->alone(function () use ($number): void {
            $file = $this->folder.'/mail/events';
            // Written over, not replaced: it stays the file of the user mail.php runs as.
            file_put_contents($file, implode('', array_slice(@file($file) ?: [], $number)));
        });
    }

    public function isUntidy(): bool
    {
        return array_any(glob($this->folder.'/mail/counts/*', GLOB_ONLYDIR) ?: [], fn (string $day): bool => $day < $this->day());
    }

    /**
     * Forgets the counts of days gone by.
     */
    public function tidy(): void
    {
        foreach (glob($this->folder.'/mail/counts/*', GLOB_ONLYDIR) ?: [] as $day) {
            if ($day < $this->day()) {
                array_map(unlink(...), glob($day.'/*') ?: []);
                @rmdir($day);
            }
        }
    }

    private function day(): string
    {
        return $this->folder.'/mail/counts/'.gmdate('Y-m-d', $this->machine->now());
    }

    private function alone(callable $do): void
    {
        $lock = @fopen($this->folder.'/mail/lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException("Can't write in {$this->folder}/mail.");
        }

        try {
            $do();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

final class Agent
{
    /** The app sends an older agent nothing that agent doesn't know (App\ServiceBox\BoxConfiguration). */
    public const VERSION = '1.4';

    /** What mail.php says of a message that waits for tomorrow. */
    public const SHARE_USED = 'has had its messages for today';

    private const FILE = '#^(nginx|postfix|mail|rspamd|watch)/(pages/)?[a-z0-9_-]+(\.(map|html|json))?$#D';

    /** Only root reads these. */
    private const PRIVATE_FILES = ['postfix/relay_password'];

    /**
     * What is in these folders is for one user and nobody else: customers' mailboxes and the way out for mail.php, and the way
     * out for watch.sh, which looks at the shop from outside.
     */
    private const READERS = ['mail/' => 'nn-mail', 'watch/' => 'nn-watch'];

    /** nginx, Postfix, Rspamd and watch.sh read these: an app that doesn't send one yet means it has nothing to say there. */
    private const EXPECTED_FILES = ['nginx/targets.map', 'nginx/names.map', 'nginx/languages.map', 'postfix/access', 'mail/ways.map', 'rspamd/lists-off.map', 'watch/settings'];

    /** How many messages' fates the app hears of with one call. */
    private const EVENTS_TOLD = 500;

    private const RENEW_BEFORE = 30 * 86400;

    /** Seconds before a name that failed is tried again. Let's Encrypt allows five failures an hour for each name. */
    private const RETRY = [3600, 3 * 3600, 12 * 3600, 24 * 3600];

    /** A name that doesn't lead here yet is looked at every round while it is new, and later every five minutes. */
    private const LOOK_AGAIN = 300;

    private const NEW_FOR = 900;

    private const LOOKS_PER_ROUND = 100;

    /** A round doesn't start on another name after this long: nameservers that don't answer take their time. */
    private const LOOKING_SECONDS = 60;

    private const CERTIFICATES_PER_ROUND = 3;

    /** Let's Encrypt gives an account 300 in three hours. */
    private const CERTIFICATES_IN_THREE_HOURS = 250;

    /** How many names with a problem the app hears about at most. */
    private const PROBLEMS_TOLD = 500;

    private const CERTIFICATES_REFUSED = 'Certificates: ';

    /** @var array<string, mixed> */
    private array $state;

    /** @var array<string, ?int> When certificates end, as read in this round */
    private array $expiries = [];

    private readonly Api $api;

    private readonly Notes $notes;

    public function __construct(private readonly Settings $settings, private readonly Machine $machine)
    {
        $written = @file_get_contents($this->path('state.json'));
        $state = $written === false ? null : json_decode($written, true);
        $this->state = is_array($state) ? $state : [];
        $this->api = new Api($settings, $machine);
        $this->notes = new Notes($settings->folder, $machine);
    }

    /**
     * One round. When anything changed, the app hears of it at once instead of half a minute later.
     */
    public function sync(): void
    {
        $this->readRefusals();
        $answer = $this->call();
        $changed = is_array($answer['bundle'] ?? null) && $this->apply($answer['bundle']);
        $this->limits();

        if ($this->certificates() || $changed) {
            $this->call();
        }
    }

    /**
     * Forgets what failed, so that the next round tries all of it again.
     */
    public function forgetFailures(): void
    {
        $this->state['failed'] = null;
        $this->state['attempts'] = [];
        $this->save();
    }

    public function status(): string
    {
        $lines = [
            'configuration: '.($this->text('applied_version') ?? 'none yet'),
            'last problem:  '.($this->text('error') ?? 'none'),
        ];

        [$told, $wanted, $working] = $this->certificateReport();

        foreach ($told as $certificate) {
            $lines[] = sprintf('%-40s %-8s %s', $certificate['host'], $certificate['state'], $certificate['expires_at'] ?? $certificate['error'] ?? '');
        }

        return implode("\n", [
            ...$lines,
            "certificates:  {$working} of {$wanted} names have one",
            "forwarded:     {$this->notes->counts()['']} messages today",
        ])."\n";
    }

    public function testMail(string $to): string
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Usage: northname-box test-mail <address>');
        }

        $mail = is_array($this->state['mail'] ?? null) ? $this->state['mail'] : [];
        [$from, $host, $shop] = array_map(fn (string $key): string => is_string($mail[$key] ?? null) ? $mail[$key] : '', ['from', 'host', 'shop']);

        if ($from === '') {
            throw new RuntimeException('There is no configuration yet: northname-box sync.');
        }

        $message = implode("\n", [
            // The name is only encoded when it needs to be: a filter gives points for doing it without cause.
            'From: '.(preg_match('/^[\x20-\x7E]*$/D', $shop) === 1 ? '"'.addcslashes($shop, '"\\').'"' : '=?UTF-8?B?'.base64_encode($shop).'?=').' <'.$from.'>',
            "To: {$to}",
            'Subject: Test from the service box',
            'Date: '.gmdate('D, d M Y H:i:s', $this->machine->now()).' +0000',
            'Message-ID: <'.bin2hex(random_bytes(12)).'@'.$host.'>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            '',
            "This message came from {$host}, through its spam filter and the shop's outgoing mail server.",
            '',
        ]);
        $sent = $this->machine->run(['sendmail', '-i', '-f', $from, '--', $to], 30, $message);

        if ($sent['code'] !== 0) {
            throw new RuntimeException('Postfix did not take it: '.trim($sent['output']));
        }

        return "Handed to Postfix for {$to}. Whether it left: journalctl -u 'postfix*' -n 20\n";
    }

    /**
     * Tells the app how the box is and what became of forwarded mail, and returns its answer. What it was told is
     * forgotten only once it has answered.
     *
     * @return array<string, mixed>
     */
    private function call(): array
    {
        $events = $this->notes->untold(self::EVENTS_TOLD);
        $refused = array_slice($this->refused(), 0, self::EVENTS_TOLD);
        $answer = $this->api->post('sync', [...$this->report(), 'mail_events' => [...array_values(array_filter($events)), ...$refused]]);

        if ($events !== []) {
            $this->asMailUser('told', (string) count($events));
        }

        if ($refused !== []) {
            $this->state['refused'] = array_slice($this->refused(), count($refused));
            $this->save();
        }

        return $answer;
    }

    /**
     * Has the mail user change its own notes (P51). It reads strangers' mail, so what lies in its folder may one day not be what it
     * seems, such as a link to a file of root's: root reads there, and writes and deletes nothing.
     */
    private function asMailUser(string ...$task): void
    {
        $this->machine->run(['runuser', '-u', 'nn-mail', '--', 'php', '-d', 'pcre.jit=0', __DIR__.'/mail.php', ...$task], 30);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function refused(): array
    {
        return array_values(array_filter(is_array($this->state['refused'] ?? null) ? $this->state['refused'] : [], is_array(...)));
    }

    /**
     * What the spam filter has refused since the last round. Only its log knows: Postfix never took those messages
     * (15-service-box.sh has it write one line for each).
     */
    private function readRefusals(): void
    {
        $since = $this->text('log_cursor');
        $answer = $this->machine->run(['journalctl', '--unit=rspamd', '--output=short-unix', '--no-pager', '--show-cursor', $since === null ? '--lines=0' : "--after-cursor={$since}"], 30);
        $refused = [];

        foreach (explode("\n", $answer['output']) as $line) {
            if (preg_match('/^(\d+)[\d.]* .*nn-mail action=\[reject\] score=\[*(-?[0-9.]+)[^<]*from=<([^>]*)> rcpts=<([^>]*)>/', $line, $said) !== 1) {
                continue;
            }

            foreach (array_filter(explode(',', $said[4])) as $recipient) {
                $refused[] = [
                    'id' => substr(hash('sha256', $line.$recipient), 0, 24),
                    'at' => (int) $said[1],
                    'recipient' => strtolower(trim($recipient)),
                    'sender_domain' => strtolower(substr((string) strrchr($said[3], '@'), 1)),
                    'verdict' => 'refused',
                    'detail' => 'Spam score '.$said[2],
                ];
            }
        }

        $cursor = preg_match('/^-- cursor: (\S+)$/m', $answer['output'], $at) === 1 ? $at[1] : ($answer['code'] === 0 ? $since : null);

        if ($refused !== [] || $cursor !== $since) {
            $this->state['log_cursor'] = $cursor;
            $this->state['refused'] = [...$this->refused(), ...$refused];
            $this->save();
        }
    }

    /**
     * Has Postfix turn mail away for domains that have had their share of the day, before it takes it: senders' servers
     * come back by themselves. A list of all of them once everybody's share together is used up.
     */
    private function limits(): void
    {
        $settings = json_decode((string) @file_get_contents($this->path('live/mail/settings.json')), true);
        $limits = is_array($settings) && is_array($settings['limits'] ?? null) ? $settings['limits'] : null;

        if ($limits === null) {
            return;
        }

        if ($this->notes->isUntidy()) {
            $this->asMailUser('tidy');
        }

        $counts = $this->notes->counts();
        $shop = substr((string) strrchr((string) ($settings['sender'] ?? ''), '@'), 1);
        $full = $counts[''] >= (int) $limits['total']
            ? array_map(fn (string $line): string => explode(' ', $line)[0], @file($this->path('live/postfix/domains'), FILE_IGNORE_NEW_LINES) ?: [])
            : array_keys(array_filter($counts, fn (int $count): bool => $count >= (int) $limits['domain']));
        // Names only: they become lines of Postfix's configuration, and the counts are files the mail user names (P51).
        $full = array_diff($this->names($full), [$shop]);
        sort($full);
        $list = implode('', array_map(fn (string $domain): string => "{$domain} 450 4.7.1 This domain has had its share of mail for today, try again later\n", $full));

        if ($list !== (string) @file_get_contents($this->path('limits/over'))) {
            $this->put('limits/over', $list, 0644);
            $this->reload('postfix');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        $units = $this->machine->run(['systemctl', 'is-active', 'nginx', 'rspamd', 'redis-server'], 15);
        $active = array_map(fn (string $line): bool => in_array($line, ['active', 'reloading'], true), array_pad(explode("\n", trim($units['output'])), 3, ''));
        $failed = $this->machine->run(['systemctl', '--failed', '--no-legend', '--plain'], 15);
        $total = @disk_total_space($this->settings->folder);
        [$certificates, $wanted, $working] = $this->certificateReport();

        return [
            'agent_version' => self::VERSION,
            // An agent before 1.2 didn't note which names are the box's own: it gets its configuration once more.
            'applied_version' => isset($this->state['own']) ? $this->text('applied_version') : null,
            'error' => $this->text('error'),
            'services' => [
                'nginx' => $active[0],
                'postfix' => $this->machine->run(['postfix', 'status'], 15)['code'] === 0,
                'rspamd' => $active[1],
                'redis' => $active[2],
            ],
            'certificates' => $certificates,
            'certificates_wanted' => $wanted,
            'certificates_working' => $working,
            ...$this->queue(),
            'failed_units' => array_values(array_filter(array_map(fn (string $line): string => explode(' ', trim($line))[0], explode("\n", $failed['output'])))),
            'disk_free_percent' => $total === false || $total <= 0 ? null : (int) round(100 * (float) disk_free_space($this->settings->folder) / $total),
        ];
    }

    /**
     * What waits to leave, how much of it for over an hour, and why. Messages of a domain that has had its share of the
     * day (Forwarder) are meant to wait.
     *
     * @return array{mail_queue: ?int, mail_late: ?int, mail_late_reason: ?string}
     */
    private function queue(): array
    {
        $answer = $this->machine->run(['postqueue', '-j'], 20);
        $waiting = 0;
        $late = 0;
        $reason = null;

        foreach (explode("\n", $answer['output']) as $line) {
            $message = json_decode($line, true);

            if (! is_array($message)) {
                continue;
            }

            $waiting++;
            $reasons = implode(' ', array_map(fn (mixed $recipient): string => is_array($recipient) ? (string) ($recipient['delay_reason'] ?? '') : '', (array) ($message['recipients'] ?? [])));

            if ((int) ($message['arrival_time'] ?? PHP_INT_MAX) < $this->machine->now() - 3600 && ! str_contains($reasons, self::SHARE_USED)) {
                $late++;
                $reason ??= $reasons === '' ? null : substr($reasons, 0, 280);
            }
        }

        return $answer['code'] === 0
            ? ['mail_queue' => $waiting, 'mail_late' => $late, 'mail_late_reason' => $reason]
            : ['mail_queue' => null, 'mail_late' => null, 'mail_late_reason' => null];
    }

    /**
     * Puts a new configuration in place: written beside the old one, switched to in one step, and back if nginx or
     * Postfix don't take it. Returns whether the app should hear about it now.
     *
     * @param  array<mixed>  $bundle
     */
    private function apply(array $bundle): bool
    {
        $version = $bundle['version'] ?? null;

        if (! is_string($version) || preg_match('/^[0-9a-f]{16}$/D', $version) !== 1 || ! is_array($bundle['files'] ?? null)) {
            throw new RuntimeException('Server sent a configuration in a form this agent does not know.');
        }

        $files = [...array_fill_keys(self::EXPECTED_FILES, ''), ...$bundle['files']];
        $failed = is_array($this->state['failed'] ?? null) ? $this->state['failed'] : [];

        // The same one again within ten minutes would only fail again.
        if (($failed['version'] ?? null) === $version && $this->machine->now() - (int) ($failed['at'] ?? 0) < 600) {
            return false;
        }

        $live = $this->path('live');
        $before = is_link($live) ? (string) readlink($live) : null;

        try {
            $this->write("versions/{$version}", $files);
            $this->point($live, "versions/{$version}");
            $problem = $this->refusal();

            if ($problem !== null) {
                throw new RuntimeException($problem);
            }
        } catch (RuntimeException $exception) {
            if ($before !== null) {
                $this->point($live, $before);
            }

            $this->state['error'] = substr($exception->getMessage(), 0, 900);
            $this->state['failed'] = ['version' => $version, 'at' => $this->machine->now()];
            $this->save();

            return true;
        }

        $this->reload('nginx');
        $this->reload('postfix');
        $this->state = [
            ...$this->state,
            'applied_version' => $version,
            'certificates' => $this->names($bundle['certificates'] ?? null),
            'own' => $this->names($bundle['own'] ?? $bundle['certificates'] ?? null),
            'addresses' => array_values(array_filter(is_array($bundle['addresses'] ?? null) ? $bundle['addresses'] : [], is_string(...))),
            'mail' => is_array($bundle['mail'] ?? null) ? $bundle['mail'] : [],
            'error' => null,
            'failed' => null,
        ];
        $this->save();
        $this->tidy($version);

        return true;
    }

    /**
     * @param  array<mixed>  $files
     */
    private function write(string $folder, array $files): void
    {
        foreach ($files as $name => $content) {
            if (! is_string($name) || preg_match(self::FILE, $name) !== 1 || ! is_string($content)) {
                throw new RuntimeException('Server sent a file this agent does not know: '.substr((string) $name, 0, 60));
            }
        }

        foreach ($files as $name => $content) {
            $reader = self::READERS[substr($name, 0, (int) strpos($name, '/') + 1)] ?? null;
            $this->put("{$folder}/{$name}", (string) $content, in_array($name, self::PRIVATE_FILES, true) ? 0600 : ($reader !== null ? 0640 : 0644), $reader);
        }
    }

    /**
     * What nginx or Postfix have against the files in place, or null.
     */
    private function refusal(): ?string
    {
        foreach (['nginx' => ['nginx', '-t'], 'Postfix' => ['postfix', 'check']] as $name => $command) {
            $answer = $this->machine->run($command);

            if ($answer['code'] !== 0) {
                preg_match('/^.*(?:emerg|fatal|error).*$/mi', $answer['output'], $line);

                return "{$name}: ".trim($line[0] ?? $answer['output']);
            }
        }

        return null;
    }

    private function reload(string $service): void
    {
        $this->machine->run($service === 'postfix' ? ['postfix', 'reload'] : ['systemctl', 'reload', $service]);
    }

    /**
     * Certificates for every name that leads here: asked for once, renewed 30 days before they end. Returns whether
     * the app should hear about it now.
     */
    private function certificates(): bool
    {
        $wanted = $this->names($this->state['certificates'] ?? null);
        $attempts = array_intersect_key(is_array($this->state['attempts'] ?? null) ? $this->state['attempts'] : [], array_flip($wanted));
        $before = $attempts;
        $orders = array_filter(is_array($this->state['orders'] ?? null) ? $this->state['orders'] : [], fn (mixed $at): bool => is_int($at) && $at > $this->machine->now() - 3 * 3600);
        $began = $this->machine->now();
        $asked = 0;
        $looked = 0;
        $issued = false;
        // Whoever has waited longest is looked at first, so that a crowd of new names keeps nobody out.
        $next = fn (string $host): int => is_array($attempts[$host] ?? null) ? (int) ($attempts[$host]['next'] ?? 0) : 0;
        $queue = $wanted;
        usort($queue, fn (string $a, string $b): int => $next($a) <=> $next($b));

        foreach ($queue as $host) {
            $now = $this->machine->now();
            $expires = $this->expiry($host);

            if ($expires !== null && $expires - $now > self::RENEW_BEFORE) {
                unset($attempts[$host]);

                continue;
            }

            $last = is_array($attempts[$host] ?? null) ? $attempts[$host] : [];

            if ((int) ($last['next'] ?? 0) > $now || $asked >= self::CERTIFICATES_PER_ROUND || $looked >= self::LOOKS_PER_ROUND || $now - $began > self::LOOKING_SECONDS || count($orders) >= self::CERTIFICATES_IN_THREE_HOURS) {
                continue;
            }

            $fails = (int) ($last['fails'] ?? 0);
            $since = (int) ($last['since'] ?? $now);
            $looked++;
            $elsewhere = $this->leadsElsewhere($host);

            if ($elsewhere !== null) {
                $attempts[$host] = ['state' => 'waiting', 'error' => $elsewhere, 'next' => $now + ($now - $since < self::NEW_FOR ? 0 : self::LOOK_AGAIN), 'fails' => $fails, 'since' => $since];

                continue;
            }

            $asked++;
            $orders[] = $now;
            $problem = $this->ask($host);

            if ($problem === null) {
                unset($attempts[$host]);
                $issued = true;
            } else {
                $attempts[$host] = ['state' => 'failed', 'error' => $problem, 'next' => $now + self::RETRY[min($fails, count(self::RETRY) - 1)], 'fails' => $fails + 1];
            }
        }

        $this->state['attempts'] = $attempts;
        $this->state['orders'] = array_values($orders);
        $this->save();
        $served = $this->serve($wanted, $issued);
        $told = fn (array $list): array => array_map(fn (mixed $attempt): array => is_array($attempt) ? [$attempt['state'] ?? null, $attempt['error'] ?? null] : [], $list);

        return $served || $issued || $told($attempts) !== $told($before);
    }

    /**
     * Why a certificate can't be had yet: the name doesn't lead to this box, or not only to it. Asking all the same
     * would only use up the attempts the certificate authority allows.
     */
    private function leadsElsewhere(string $host): ?string
    {
        $ours = is_array($this->state['addresses'] ?? null) ? $this->state['addresses'] : [];

        if ($ours === []) {
            return null;
        }

        $found = $this->machine->addressesOf($host);

        if ($found === []) {
            return 'the name leads nowhere yet';
        }

        $packed = array_map(fn (mixed $address): string|false => is_string($address) ? inet_pton($address) : false, $ours);
        $others = array_filter($found, fn (string $address): bool => ! in_array(inet_pton($address), $packed, true));

        return $others === [] ? null : 'the name leads to '.implode(', ', $others).', not here';
    }

    /**
     * Has dehydrated get one certificate, as a user of its own. Returns what went wrong, or null.
     */
    private function ask(string $host): ?string
    {
        // Only one round works at a time (turn), so a lock of its own could only be one that a crash left behind.
        $acme = ['runuser', '-u', 'nn-acme', '--', 'dehydrated', '--config', $this->settings->acmeConfig, '--no-lock'];

        if (glob($this->path('acme/accounts/*/account_key.pem')) === []) {
            $registered = $this->machine->run([...$acme, '--register', '--accept-terms'], 60);

            if ($registered['code'] !== 0) {
                return $this->reason($registered['output']);
            }
        }

        $answer = $this->machine->run([...$acme, '--cron', '--domain', $host], 120);
        unset($this->expiries[$host]);
        $expires = $this->expiry($host);

        return $answer['code'] === 0 && $expires !== null && $expires > $this->machine->now() ? null : $this->reason($answer['output']);
    }

    private function reason(string $output): string
    {
        if (preg_match('/"detail"\]?[\s:]+"([^"]+)"/', $output, $detail) === 1) {
            return substr($detail[1], 0, 250);
        }

        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output))));

        return substr($lines === [] ? 'the certificate authority gave no reason' : $lines[count($lines) - 1], 0, 250);
    }

    /**
     * nginx's part for every name with a working certificate, and the mail server's own certificate. All names share
     * one server, which opens the certificate of the name a visitor asks for: thousands of names cost it no memory.
     *
     * @param  list<string>  $wanted
     */
    private function serve(array $wanted, bool $issued): bool
    {
        $secure = array_values(array_filter($wanted, fn (string $host): bool => ($this->expiry($host) ?? 0) > $this->machine->now()));
        $this->handOver($secure);
        $files = [
            'tls/secure.map' => implode('', array_map(fn (string $host): string => "{$host} {$host};\n", $secure)),
            'tls/servers.conf' => $secure === [] ? '' : implode("\n", [
                'server {',
                ...array_map(fn (string $host): string => "    server_name {$host};", $secure),
                // Which certificate that is: secure.map again, by the name the visitor's browser says (15-service-box.sh).
                "    ssl_certificate {$this->path('tls/names/$nn_certificate.crt')};",
                "    ssl_certificate_key {$this->path('tls/names/$nn_certificate.key')};",
                '    include /etc/nginx/northname-box/https.conf;',
                '}',
                '',
            ]),
        ];
        $old = array_map(fn (string $name): string => (string) @file_get_contents($this->path($name)), array_combine(array_keys($files), array_keys($files)));
        $changed = $old !== $files;

        if ($changed || $issued) {
            foreach ($files as $name => $content) {
                $this->put($name, $content, 0644);
            }

            $problem = $this->refusal();

            if ($problem !== null) {
                foreach ($old as $name => $content) {
                    $this->put($name, $content, 0644);
                }

                $this->state['error'] = substr(self::CERTIFICATES_REFUSED.$problem, 0, 900);
                $this->save();

                return true;
            }

            $this->reload('nginx');

            if (str_starts_with($this->text('error') ?? '', self::CERTIFICATES_REFUSED)) {
                $this->state['error'] = null;
                $this->save();
            }
        }

        $mail = is_array($this->state['mail'] ?? null) ? ($this->state['mail']['host'] ?? null) : null;

        if (is_string($mail) && in_array($mail, $secure, true)) {
            $chain = $this->issued($mail, 'privkey').$this->issued($mail, 'fullchain');

            if ($chain !== '' && $chain !== (string) @file_get_contents($this->path('tls/mail.pem'))) {
                $this->put('tls/mail.pem', $chain, 0600);
                $this->reload('postfix');
            }
        }

        return $changed;
    }

    /**
     * nginx's workers read a certificate and its key when a visitor comes, so they get copies they may read. Names that
     * are gone lose theirs at once, and what was asked for them once it has run out: a customer may come back.
     *
     * @param  list<string>  $secure
     */
    private function handOver(array $secure): void
    {
        clearstatcache();

        foreach ($secure as $host) {
            foreach (['fullchain' => 'crt', 'privkey' => 'key'] as $from => $to) {
                $source = $this->path("certs/{$host}/{$from}.pem");
                $copy = "tls/names/{$host}.{$to}";

                if (! is_file($this->path($copy)) || filemtime($this->path($copy)) <= filemtime($source)) {
                    $this->put($copy, $this->issued($host, $from), 0640, 'www-data');
                }
            }
        }

        $kept = array_flip($secure);

        foreach (glob($this->path('tls/names/*.{crt,key}'), GLOB_BRACE) ?: [] as $copy) {
            if (! isset($kept[substr(basename($copy), 0, -4)])) {
                @unlink($copy);
            }
        }

        $wanted = array_flip($this->names($this->state['certificates'] ?? null));

        foreach (glob($this->path('certs/*'), GLOB_ONLYDIR) ?: [] as $folder) {
            $host = basename($folder);

            if (! isset($wanted[$host]) && ($this->expiry($host) ?? PHP_INT_MAX) < $this->machine->now()) {
                $this->machine->run(['rm', '-rf', '--', $folder]);
            }
        }
    }

    /**
     * A certificate or key as it was issued. The user that talks to the certificate authority owns the folder, so a link
     * that leads out of it leads to somebody else's file, and is nothing (P51).
     */
    private function issued(string $host, string $file): string
    {
        $path = (string) realpath($this->path("certs/{$host}/{$file}.pem"));

        return str_starts_with($path, realpath($this->path('certs')).'/') ? (string) @file_get_contents($path) : '';
    }

    /**
     * How the certificates are: the box's own always, a customer's only when something is wrong or on its way, and how
     * many names want one and have one.
     *
     * @return array{0: list<array{host: string, state: string, expires_at: ?string, error: ?string}>, 1: int, 2: int}
     */
    private function certificateReport(): array
    {
        $attempts = is_array($this->state['attempts'] ?? null) ? $this->state['attempts'] : [];
        $names = $this->names($this->state['certificates'] ?? null);
        $own = array_flip($this->names($this->state['own'] ?? $names));
        $told = [];
        $problems = [];
        $working = 0;

        foreach ($names as $host) {
            $expires = $this->expiry($host);
            $attempt = is_array($attempts[$host] ?? null) ? $attempts[$host] : [];
            $works = $expires !== null && $expires > $this->machine->now();
            $working += (int) $works;
            $certificate = [
                'host' => $host,
                'state' => $works ? 'ok' : (is_string($attempt['state'] ?? null) ? $attempt['state'] : 'waiting'),
                'expires_at' => $expires === null ? null : gmdate('Y-m-d\TH:i:s\Z', $expires),
                'error' => is_string($attempt['error'] ?? null) ? $attempt['error'] : null,
            ];

            if (isset($own[$host])) {
                $told[] = $certificate;
            } elseif (! $works || $certificate['error'] !== null) {
                $problems[] = $certificate;
            }
        }

        // What was refused before what is only waiting, when there are too many to tell.
        usort($problems, fn (array $a, array $b): int => ($b['state'] === 'failed') <=> ($a['state'] === 'failed'));

        return [[...$told, ...array_slice($problems, 0, self::PROBLEMS_TOLD)], count($names), $working];
    }

    private function expiry(string $host): ?int
    {
        return $this->expiries[$host] ??= $this->readExpiry($host);
    }

    private function readExpiry(string $host): ?int
    {
        $pem = @file_get_contents($this->path("certs/{$host}/fullchain.pem"));
        $parsed = $pem === false ? false : openssl_x509_parse($pem);

        return is_array($parsed) && is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
    }

    /**
     * Host names only: they become paths and lines of nginx's configuration.
     *
     * @return list<string>
     */
    private function names(mixed $list): array
    {
        return array_values(array_filter(
            is_array($list) ? $list : [],
            fn (mixed $name): bool => is_string($name) && strlen($name) <= 253 && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]*[a-z0-9])?\.)+[a-z0-9][a-z0-9-]*[a-z0-9]$/D', $name) === 1,
        ));
    }

    /**
     * Keeps the version in use and the two before it.
     */
    private function tidy(string $current): void
    {
        $versions = array_filter(glob($this->path('versions/*'), GLOB_ONLYDIR) ?: [], fn (string $path): bool => basename($path) !== $current);
        usort($versions, fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));

        foreach (array_slice($versions, 2) as $path) {
            $this->machine->run(['rm', '-rf', '--', $path]);
        }
    }

    private function path(string $name): string
    {
        return $this->settings->folder.'/'.$name;
    }

    private function text(string $key): ?string
    {
        return is_string($this->state[$key] ?? null) ? $this->state[$key] : null;
    }

    private function save(): void
    {
        $this->put('state.json', (string) json_encode($this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0600);
    }

    /**
     * Writes a file in one step: nobody ever reads half of it.
     */
    private function put(string $name, string $content, int $mode, ?string $group = null): void
    {
        $path = $this->path($name);

        if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0755, true) && ! is_dir(dirname($path))) {
            throw new RuntimeException("Can't make the folder of {$name}.");
        }

        $new = $path.'.new';
        touch($new);
        chmod($new, $mode);

        if ($group !== null) {
            @chgrp($new, $group);
        }

        if (file_put_contents($new, $content) !== strlen($content) || ! rename($new, $path)) {
            throw new RuntimeException("Can't write {$name}: is the disk full?");
        }
    }

    private function point(string $link, string $target): void
    {
        @unlink($link.'.new');

        if (! symlink($target, $link.'.new') || ! rename($link.'.new', $link)) {
            throw new RuntimeException("Can't switch to {$target}.");
        }
    }
}

/**
 * One round at a time, until this process ends. The timer's and one started by hand would ask for the same certificates
 * and write over each other's notes.
 *
 * @return resource
 */
function turn(string $folder)
{
    $lock = @fopen("{$folder}/lock", 'c');

    if ($lock === false) {
        throw new RuntimeException("Can't write in {$folder}: only root can do this.");
    }

    if (! flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Another round is under way; waiting for it.\n");
        flock($lock, LOCK_EX);
    }

    return $lock;
}

/**
 * @param  list<string>  $arguments
 */
function main(array $arguments): int
{
    try {
        $settings = Settings::read((string) (getenv('NORTHNAME_BOX_CONFIG') ?: '/etc/northname/service-box/agent.env'));
        $task = $arguments[1] ?? 'sync';
        // Before the agent reads its notes: the round before this one may still be writing them.
        $turn = in_array($task, ['sync', 'retry'], true) ? turn($settings->folder) : null;
        $agent = new Agent($settings, new RealMachine);

        switch ($task) {
            case 'sync':
                $agent->sync();

                return 0;
            case 'retry':
                $agent->forgetFailures();
                $agent->sync();
                echo $agent->status();

                return 0;
            case 'status':
                echo $agent->status();

                return 0;
            case 'test-mail':
                echo $agent->testMail($arguments[2] ?? '');

                return 0;
        }

        fwrite(STDERR, "Usage: northname-box [sync|retry|status|test-mail <address>]\n");
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage()."\n");
    }

    return 1;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(main(array_values($_SERVER['argv'] ?? [])));
}
