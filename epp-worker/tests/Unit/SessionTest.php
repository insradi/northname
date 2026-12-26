<?php

use Northname\EppWorker\Epp\Connection;
use Northname\EppWorker\Epp\ConnectionFailed;
use Northname\EppWorker\Epp\RateLimiter;
use Northname\EppWorker\Epp\Session;
use Northname\EppWorker\Epp\TlsOptions;
use Northname\EppWorker\Epp\Xml;
use Northname\EppWorker\JobFailure;
use Northname\EppWorker\Log;
use Tests\Support\FakeClock;

/**
 * A scripted connection: answers in order, and can fail a send or a receive on cue.
 */
final class ScriptedConnection implements Connection
{
    /** @var list<string> */
    public array $sent = [];

    /**
     * @param  list<string|ConnectionFailed>  $answers
     */
    public function __construct(private array $answers, private ?int $failSendNumber = null) {}

    public function send(string $xml): void
    {
        if (count($this->sent) + 1 === $this->failSendNumber) {
            throw new ConnectionFailed('The EPP connection closed while sending.');
        }

        $this->sent[] = $xml;
    }

    public function receive(): string
    {
        $answer = array_shift($this->answers) ?? new ConnectionFailed('The EPP server closed the connection.');

        if ($answer instanceof ConnectionFailed) {
            throw $answer;
        }

        return $answer;
    }

    public function close(): void {}
}

function greeting(): string
{
    return Xml::document('<greeting><svID>Scripted</svID></greeting>');
}

function answer(int $code): string
{
    return Xml::document('<response><result code="'.$code.'"><msg>x</msg></result></response>');
}

/**
 * @param  list<ScriptedConnection>  $connections
 */
function scriptedSession(array $connections, FakeClock $clock, $log): Session
{
    $queue = $connections;

    return new Session(
        function (TlsOptions $options) use (&$queue): Connection {
            return array_shift($queue) ?? throw new ConnectionFailed('No more connections.');
        },
        $clock,
        new Log($log),
        new RateLimiter($clock, 25),
        120,
        144000,
    );
}

it('logs in again and sends a command once more when the connection dropped before the command went out', function () {
    $clock = new FakeClock;
    $log = fopen('php://memory', 'w+');
    $first = new ScriptedConnection([greeting(), answer(1000)], failSendNumber: 2);
    $second = new ScriptedConnection([greeting(), answer(1000), answer(1000)]);
    $session = scriptedSession([$first, $second], $clock, $log);

    $session->open(new TlsOptions('epp.example', 700, '/c', '/k'), 'E1234', 'secret-password');
    $response = $session->command(fn (string $tr): string => Xml::command('<check/>', $tr), 'domain:check');

    expect($response->code())->toBe(1000)
        ->and($first->sent)->toHaveCount(1)
        ->and($second->sent)->toHaveCount(2)
        ->and($second->sent[1])->toContain('<check/>')
        ->and(logText($log))->toContain('epp_reconnect_to_send')
        ->not->toContain('secret-password');
});

it('does not repeat a command whose answer was lost, because Traficom may already have acted', function () {
    $clock = new FakeClock;
    $log = fopen('php://memory', 'w+');
    $first = new ScriptedConnection([greeting(), answer(1000), new ConnectionFailed('The EPP server closed the connection.')]);
    $second = new ScriptedConnection([greeting(), answer(1000), answer(1000)]);
    $session = scriptedSession([$first, $second], $clock, $log);

    $session->open(new TlsOptions('epp.example', 700, '/c', '/k'), 'E1234', 'secret-password');

    expect(fn () => $session->command(fn (string $tr): string => Xml::command('<create/>', $tr), 'domain:create'))
        ->toThrow(fn (JobFailure $failure) => expect([$failure->kind, $failure->errorCode])->toBe([JobFailure::RETRYABLE, 'epp_connection_lost']))
        ->and($first->sent)->toHaveCount(2)
        ->and($second->sent)->toBe([])
        ->and($session->isOpen())->toBeFalse();
});

it('counts the EPP messages of the last minute', function () {
    $clock = new FakeClock;
    $limiter = new RateLimiter($clock, 25);

    $limiter->acquire();
    $limiter->acquire();
    $clock->advance(61);
    $limiter->acquire();

    expect($limiter->recent())->toBe(1);
});
