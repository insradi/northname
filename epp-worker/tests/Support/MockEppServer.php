<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Starts tests/Support/mock-epp-server.php as its own process and stops it again.
 */
final class MockEppServer
{
    public readonly int $port;

    public readonly string $transcriptFile;

    public readonly string $stateFile;

    /** @var resource */
    private $process;

    private string $errorLog;

    /**
     * @param  array<string, string|int>  $options  taken, foreign, poll, check-code, close-after, password, username, client
     */
    public function __construct(array $options = [])
    {
        $certificates = TestCertificates::get();
        $this->transcriptFile = tempnam(sys_get_temp_dir(), 'epp-transcript-');
        $this->stateFile = tempnam(sys_get_temp_dir(), 'epp-state-');
        $this->errorLog = tempnam(sys_get_temp_dir(), 'epp-mock-err-');

        $command = [
            PHP_BINARY,
            __DIR__.'/mock-epp-server.php',
            '--server-pem='.$certificates->path('server.pem'),
            '--client-fingerprint='.$certificates->fingerprint(($options['client'] ?? 'client').'.crt'),
            '--username='.($options['username'] ?? 'E1234'),
            '--password='.($options['password'] ?? 'correct horse battery'),
            '--transcript='.$this->transcriptFile,
            '--state='.$this->stateFile,
            '--taken='.($options['taken'] ?? ''),
            '--foreign='.($options['foreign'] ?? ''),
            '--poll='.($options['poll'] ?? ''),
            '--check-code='.($options['check-code'] ?? ''),
            '--close-after='.($options['close-after'] ?? ''),
        ];

        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->errorLog, 'a']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the mock EPP server.');
        }

        $this->process = $process;
        $read = [$pipes[1]];
        $write = null;
        $except = null;

        if (stream_select($read, $write, $except, 10) !== 1 || ! preg_match('/^LISTENING (\d+)/', (string) fgets($pipes[1]), $match)) {
            $this->stop();

            throw new RuntimeException('The mock EPP server did not start: '.file_get_contents($this->errorLog));
        }

        $this->port = (int) $match[1];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function transcript(): array
    {
        $events = [];

        foreach (file($this->transcriptFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $events[] = json_decode($line, true);
        }

        return $events;
    }

    /**
     * The registry as the mock holds it now (transfer keys only as "set" or null).
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return json_decode((string) file_get_contents($this->stateFile), true) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(string $name): array
    {
        return array_values(array_filter($this->transcript(), fn (array $event): bool => $event['event'] === $name));
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
