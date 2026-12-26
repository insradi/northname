<?php

namespace Tests\Support;

use Northname\ServiceBox\Message;
use Northname\ServiceBox\Relay;
use Throwable;

require_once dirname(__DIR__, 2).'/service-box/mail.php';

/**
 * The outgoing mail server as the service box's mail.php sees it (P62): it takes everything and remembers it, or refuses
 * with $refuses. The real one, over TLS, is tried in BoxMailTest.
 */
final class FakeRelay implements Relay
{
    /** @var list<array{server: string, from: string, to: string, header: string, body: string}> */
    public array $sent = [];

    public ?Throwable $refuses = null;

    public function send(array $server, string $name, string $from, string $to, Message $message): void
    {
        if ($this->refuses !== null) {
            throw $this->refuses;
        }

        $body = '';

        foreach ($message->body() as $text) {
            $body .= $text;
        }

        $this->sent[] = ['server' => $server['host'], 'from' => $from, 'to' => $to, 'header' => $message->header(), 'body' => $body];
    }

    /**
     * A field of the last message, in one line; null when it isn't there, and everything it holds when it is there twice.
     */
    public function field(string $name): ?string
    {
        $header = (string) preg_replace('/\r\n[ \t]+/', ' ', $this->sent[count($this->sent) - 1]['header'] ?? '');
        preg_match_all('/^'.preg_quote($name, '/').':[ \t]*(.*?)\r$/mi', $header, $values);

        return $values[1] === [] ? null : implode(' | ', $values[1]);
    }
}
