<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\File;
use Northname\ServiceBox\Agent;
use Northname\ServiceBox\Api;
use Northname\ServiceBox\Forwarder;
use Northname\ServiceBox\Machine;
use Northname\ServiceBox\Notes;
use Northname\ServiceBox\Relay;
use Northname\ServiceBox\Settings;
use Northname\ServiceBox\ShopMail;
use Tests\TestCase;

// The agent and what handles mail are files outside the app's autoloader, as they are on the box.
require_once dirname(__DIR__, 2).'/service-box/agent.php';
require_once dirname(__DIR__, 2).'/service-box/mail.php';

/**
 * The service box as its agent sees it (P60), with the real API at the other end of the tunnel: nginx, Postfix and the
 * certificate authority are played here, and everything the agent started is in `commands`.
 */
final class FakeBoxMachine implements Machine
{
    /** @var list<string> */
    public array $commands = [];

    /** What `nginx -t` says when it refuses, or null while it is content. */
    public ?string $nginxRefuses = null;

    /** What the certificate authority says when it refuses, or null while it issues. */
    public ?string $acmeRefuses = null;

    /** @var array<string, list<string>> Where names lead */
    public array $names = [];

    /** @var list<string> The names it looked up */
    public array $looked = [];

    public string $services = "active\nactive\nactive\n";

    /** What `journalctl` says of the spam filter since the last look. */
    public string $journal = '';

    /** What `postqueue -j` says: one message a line. */
    public string $queue = '';

    public string $mail = '';

    public int $clock;

    public int $daysOfCertificates = 90;

    /** Changes the answer on its way, as somebody inside the tunnel could. */
    public ?string $tamper = null;

    /** @var (Closure(array<string, mixed>): array<string, mixed>)|null Makes the answer what another version of the app would send, signed as the app signs it */
    public ?Closure $anotherApp = null;

    public readonly string $folder;

    public function __construct(private readonly TestCase $test)
    {
        $this->clock = now()->getTimestamp();
        $this->folder = sys_get_temp_dir().'/nn-box-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->folder.'/mail', recursive: true);
    }

    public function agent(?string $secret = null): Agent
    {
        return new Agent($this->settings($secret), $this);
    }

    /**
     * What Postfix starts for a message to a forwarded address (P62), with an outgoing mail server to hand it to.
     */
    public function forwarder(Relay $relay): Forwarder
    {
        return new Forwarder($this->folder, $relay, $this, new Notes($this->folder, $this));
    }

    /**
     * What it starts for mail to the shop itself.
     */
    public function shopMail(Relay $relay): ShopMail
    {
        return new ShopMail($this->folder, new Api($this->settings(), $this), $relay, $this);
    }

    private function settings(?string $secret = null): Settings
    {
        return new Settings('http://10.77.1.1:8090/internal/box/v1/', $secret ?? config()->string('northname.service_box.secret'), $this->folder);
    }

    public function file(string $name): string
    {
        return (string) @file_get_contents($this->folder.'/'.$name);
    }

    public function ran(string $part): int
    {
        return count(array_filter($this->commands, fn (string $line): bool => str_contains($line, $part)));
    }

    public function run(array $command, int $timeout = 60, string $input = ''): array
    {
        $line = implode(' ', $command);
        $this->commands[] = $line;

        if ($line === 'nginx -t' && $this->nginxRefuses !== null) {
            return ['code' => 1, 'output' => $this->nginxRefuses];
        }

        // What the agent has the mail user do.
        if (preg_match('#^runuser -u nn-mail -- php .*/mail\.php (told|tidy) ?(\d*)$#', $line, $task) === 1) {
            $notes = new Notes($this->folder, $this);
            $task[1] === 'tidy' ? $notes->tidy() : $notes->told((int) $task[2]);

            return ['code' => 0, 'output' => ''];
        }

        if (str_starts_with($line, 'systemctl is-active')) {
            return ['code' => 0, 'output' => $this->services];
        }

        if ($command[0] === 'journalctl' || $command[0] === 'postqueue') {
            return ['code' => 0, 'output' => $command[0] === 'postqueue' ? $this->queue : $this->journal];
        }

        if (str_contains($line, '--register')) {
            File::ensureDirectoryExists($this->folder.'/acme/accounts/test');
            touch($this->folder.'/acme/accounts/test/account_key.pem');
        }

        if (preg_match('/--cron --domain (\S+)$/', $line, $host) === 1) {
            if ($this->acmeRefuses !== null) {
                return ['code' => 1, 'output' => $this->acmeRefuses];
            }

            $this->certificate($host[1], $this->daysOfCertificates);
        }

        if (str_starts_with($line, 'rm -rf -- '.$this->folder)) {
            File::deleteDirectory(substr($line, 10));
        }

        if ($command[0] === 'sendmail') {
            $this->mail = $input;
        }

        return ['code' => 0, 'output' => ''];
    }

    public function post(string $url, array $headers, string $body): array
    {
        $server = ['NORTHNAME_BOX_API' => '1'];

        foreach ($headers as $name => $value) {
            $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $response = $this->test->call('POST', (string) parse_url($url, PHP_URL_PATH), [], [], [], $server, $body);
        $status = $response->getStatusCode();
        $answer = (string) $response->getContent();
        $signature = (string) $response->headers->get('X-Server-Signature');

        if ($this->anotherApp !== null) {
            $answer = (string) json_encode(($this->anotherApp)((array) json_decode($answer, true)));
            $signature = hash_hmac('sha256', implode("\n", [$status, $headers['X-Node-Nonce'], hash('sha256', $answer)]), config()->string('northname.service_box.secret'));
        }

        return ['status' => $status, 'signature' => $signature, 'body' => $this->tamper ?? $answer];
    }

    public function addressesOf(string $name): array
    {
        $this->looked[] = $name;

        return $this->names[$name] ?? [];
    }

    public function now(): int
    {
        return $this->clock;
    }

    /**
     * A certificate as dehydrated leaves it.
     */
    public function certificate(string $host, int $days): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $request = openssl_csr_new(['commonName' => $host], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, $days), $certificate);
        openssl_pkey_export($key, $private);

        File::ensureDirectoryExists("{$this->folder}/certs/{$host}");
        File::put("{$this->folder}/certs/{$host}/fullchain.pem", $certificate);
        File::put("{$this->folder}/certs/{$host}/privkey.pem", $private);
    }
}
