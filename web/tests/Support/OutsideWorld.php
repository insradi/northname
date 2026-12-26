<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The world as outside/watch.sh sees it (P56): web servers whose pages answer as they are told, nameservers played by a `dig` of
 * our own, and a clock. The script is the real one, and so are bash and curl.
 */
final class OutsideWorld
{
    public const ROOTS = ['192.36.148.17', '192.5.5.241', '2001:7fe::53', '2001:500:2f::f'];

    public readonly string $folder;

    /** The shop's web server, and one elsewhere: the page that is always there, and where push messages go. */
    public readonly int $port;

    public readonly int $elsewhere;

    public int $clock = 1_800_000_000;

    /** @var array<string, array{int, string}> What a page answers, by its address on the server */
    public array $pages = ['/' => [200, 'Welcome']];

    /** @var array<int, Process> */
    private array $servers = [];

    public function __construct()
    {
        $this->folder = sys_get_temp_dir().'/nn-outside-'.bin2hex(random_bytes(6));

        foreach (['bin', 'dns', 'memory'] as $folder) {
            File::makeDirectory("{$this->folder}/{$folder}", recursive: true);
        }

        $this->program('date', 'if [ "$*" = +%s ]; then cat "$WATCHED_WORLD/clock"; else exec /usr/bin/date "$@"; fi');
        // One file for each question: <server>-<udp|tcp>-<name>-<type>, and "-cd" for an answer without checking signatures.
        $this->program('dig', <<<'SH'
            server=system how=udp cd='' name='' type=A
            while [ $# -gt 0 ]; do
              case "$1" in @*) server=${1#@} ;; +tcp) how=tcp ;; +cd) cd=-cd ;; -q) name=$2; shift ;; -t) type=$2; shift ;; esac
              shift
            done
            cat "$WATCHED_WORLD/dns/$server-$how-$name-$type$cd" 2>/dev/null || { echo ';; no servers could be reached'; exit 9; }
            SH);

        foreach (['system', ...self::ROOTS] as $server) {
            foreach (['udp', 'tcp'] as $how) {
                $this->answers($server, $how, '.', 'NS', self::reply('NOERROR', 'qr aa', '. 518400 IN NS a.root-servers.net.'));
            }
        }

        $this->port = $this->serve();
        $this->elsewhere = $this->serve();
    }

    public static function reply(string $status, string $flags = 'qr aa', string $answer = ''): string
    {
        return ";; Got answer:\n;; ->>HEADER<<- opcode: QUERY, status: {$status}, id: 4711\n;; flags: {$flags}; QUERY: 1, ANSWER: 1, AUTHORITY: 0, ADDITIONAL: 1\n\n".($answer === '' ? '' : ";; ANSWER SECTION:\n{$answer}\n");
    }

    /**
     * What a nameserver says when it is asked; null for one that says nothing.
     */
    public function answers(string $server, string $how, string $name, string $type, ?string $reply): self
    {
        $file = "{$this->folder}/dns/{$server}-{$how}-{$name}-{$type}";
        $reply === null ? File::delete($file) : File::put($file, $reply);

        return $this;
    }

    /**
     * A nameserver that has example.org, or answers something else for it.
     */
    public function nameserver(string $address, ?string $reply = null): self
    {
        foreach (['udp', 'tcp'] as $how) {
            $this->answers($address, $how, 'example.org', 'SOA', $reply ?? self::reply('NOERROR', 'qr aa', 'example.org. 3600 IN SOA ns1.example.org. hostmaster.example.org. 2026122401 10800 3600 604800 3600'));
        }

        return $this;
    }

    public function program(string $name, string $does): void
    {
        File::put("{$this->folder}/bin/{$name}", "#!/bin/bash\n{$does}\n");
        chmod("{$this->folder}/bin/{$name}", 0755);
    }

    /**
     * @param  list<string>  $lines  Settings, one a line
     * @param  array<string, string>  $environment
     */
    public function watch(string $does, array $lines, array $environment = []): Process
    {
        File::put($this->folder.'/settings', implode("\n", $lines)."\n");
        File::put($this->folder.'/clock', (string) $this->clock);
        File::put($this->folder.'/pages.json', (string) json_encode($this->pages));
        $process = new Process(['bash', base_path('outside/watch.sh'), $does, $this->folder.'/settings'], $this->folder, $environment + [
            'PATH' => $this->folder.'/bin:'.getenv('PATH'),
            'WATCHED_WORLD' => $this->folder,
            'STATE_DIRECTORY' => $this->folder.'/memory',
        ], timeout: 60);
        $process->run();

        return $process;
    }

    /**
     * The push messages so far, and none of them again.
     */
    public function pushed(): string
    {
        $pushed = File::exists($this->folder.'/pushed') ? File::get($this->folder.'/pushed') : '';
        File::delete($this->folder.'/pushed');

        return $pushed;
    }

    public function memory(): string
    {
        return File::get($this->folder.'/memory/wrong');
    }

    public function stop(int $port): void
    {
        $this->servers[$port]->stop(1);
    }

    public function serve(?int $port = null): int
    {
        if ($port === null) {
            $free = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
            fclose($free);
        }

        $this->servers[$port] = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", base_path('tests/Support/watched-web.php')], $this->folder, ['WATCHED_WORLD' => $this->folder]);
        $this->servers[$port]->start();

        for ($i = 0; $i < 100; $i++) {
            $line = @fsockopen('127.0.0.1', $port, timeout: 1);

            if ($line !== false) {
                fclose($line);

                return $port;
            }

            usleep(50_000);
        }

        throw new RuntimeException('The web server of the test does not start: '.$this->servers[$port]->getErrorOutput());
    }

    public function end(): void
    {
        foreach ($this->servers as $server) {
            $server->stop(1);
        }

        File::deleteDirectory($this->folder);
    }
}
