<?php

namespace Northname\EppWorker;

/**
 * One JSON object per line on stdout; systemd keeps it in the journal (90 days on node).
 *
 * Only what helps later: the event, the command, the job ID, a result code, a duration. Payloads, results, EPP
 * frames, passwords and auth codes never reach a log line (node protocol §10). As a second line of defence, context
 * keys that sound secret or bulky are dropped here, and only scalar values are written.
 */
final class Log
{
    private const DROPPED_KEYS = ['password', 'pw', 'secret', 'auth', 'auth_code', 'token', 'lease_token', 'payload', 'result', 'xml', 'frame', 'sealed', 'key'];

    /** @var resource */
    private $stream;

    /**
     * @param  resource|null  $stream
     */
    public function __construct($stream = null, private readonly string $instance = '')
    {
        $this->stream = $stream ?? STDOUT;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function info(string $event, array $context = []): void
    {
        $this->write('info', $event, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function warning(string $event, array $context = []): void
    {
        $this->write('warning', $event, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function error(string $event, array $context = []): void
    {
        $this->write('error', $event, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(string $level, string $event, array $context): void
    {
        $line = ['ts' => gmdate('Y-m-d\TH:i:s\Z'), 'level' => $level, 'event' => $event];

        if ($this->instance !== '') {
            $line['instance'] = $this->instance;
        }

        foreach ($context as $key => $value) {
            if (in_array(strtolower($key), self::DROPPED_KEYS, true)) {
                continue;
            }

            if (is_string($value)) {
                $line[$key] = mb_substr($value, 0, 300);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $line[$key] = $value;
            }
        }

        fwrite($this->stream, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
    }
}
