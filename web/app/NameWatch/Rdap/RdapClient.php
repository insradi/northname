<?php

namespace App\NameWatch\Rdap;

use App\NameWatch\NothingLearned;
use App\NameWatch\QuestionBudget;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Asks the public record of a name (P65): the registry's RDAP server, and the registrar's for the one thing only it knows.
 * RDAP took the place of whois (RFC 9082, 9083). Every registry forbids high volume, so each question waits for its turn
 * (QuestionBudget): there is a budget for each server, and one for all of them together, because many a server with a
 * name of its own is the same machine as its neighbours. A server that turns a question down is left alone for a while.
 */
class RdapClient
{
    /** How long a server that said no is left alone when it doesn't say for how long, in seconds. */
    private const REST = 3600;

    public function __construct(
        private readonly RdapServers $servers,
        private readonly PublicHost $hosts,
        private readonly QuestionBudget $budget,
    ) {}

    /**
     * Whether an ending has a public record we may ask.
     */
    public function covers(string $ending): bool
    {
        return $this->servers->for($ending) !== null;
    }

    /**
     * @throws NothingLearned
     */
    public function domain(string $name, string $ending): RdapRecord
    {
        $server = $this->servers->for($ending) ?? throw new NothingLearned("There is no public record to ask for .{$ending}.");
        $response = $this->ask($server.'domain/'.$name);

        // "Nobody has it" is the one thing the standard says with a status alone.
        if ($response->notFound()) {
            return RdapRecord::nobody();
        }

        return RdapRecord::from($this->read($response, $server));
    }

    /**
     * When the registrar of a name says it runs out, or null when it doesn't say.
     *
     * @param  string  $address  Of the registrar's own record, from the registry's (RdapRecord::$registrar)
     *
     * @throws NothingLearned
     */
    public function registrarExpiry(string $address): ?CarbonImmutable
    {
        $host = (string) parse_url($address, PHP_URL_HOST);

        // The connection below is held to the address that was looked at, on this one port (P51).
        if (parse_url($address, PHP_URL_PORT) !== null || parse_url($address, PHP_URL_USER) !== null) {
            throw new NothingLearned("{$host} can't be asked: its address isn't an ordinary one.");
        }

        $at = $this->hosts->address($host) ?? throw new NothingLearned("{$host} can't be asked: it leads nowhere on the public internet.");
        $answer = $this->read($this->ask($address, ["{$host}:443:{$at}"]), $host);

        return RdapRecord::event($answer, 'registrar expiration');
    }

    /**
     * @param  list<string>  $resolve  Where the host is, when that was looked up already
     *
     * @throws NothingLearned
     */
    private function ask(string $address, array $resolve = []): Response
    {
        $host = (string) parse_url($address, PHP_URL_HOST);

        if (! $this->budget->take("rdap_server:{$host}", 'rdap')) {
            throw new NothingLearned("{$host} has been asked enough for now.");
        }

        try {
            $response = Http::accept('application/rdap+json, application/json')
                ->withoutRedirecting()
                ->withOptions($resolve === [] ? [] : ['curl' => [CURLOPT_RESOLVE => $resolve]])
                ->connectTimeout(4)
                ->timeout(8)
                ->get($address);
        } catch (ConnectionException) {
            throw new NothingLearned("{$host} didn't answer.");
        }

        // Too many questions (some say 403 for it), or out of order.
        if (in_array($response->status(), [403, 429, 503], true)) {
            $wait = $response->header('Retry-After');
            $this->budget->rest("rdap_server:{$host}", is_numeric($wait) ? min(86400, max(60, (int) $wait)) : self::REST);

            throw new NothingLearned("{$host} turned the question down ({$response->status()}).");
        }

        return $response;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws NothingLearned
     */
    private function read(Response $response, string $from): array
    {
        $answer = $response->ok() ? $response->json() : null;

        if (! is_array($answer) || ! (is_array($answer['status'] ?? null) || is_array($answer['events'] ?? null))) {
            throw new NothingLearned("{$from} answered {$response->status()} with nothing that can be read.");
        }

        return $answer;
    }
}
