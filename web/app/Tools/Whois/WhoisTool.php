<?php

namespace App\Tools\Whois;

use App\Models\Tld;
use App\NameWatch\Rdap\RdapRecord;
use App\NameWatch\Rdap\RdapServers;
use App\Registry\Ax\AxWhois;
use App\Registry\RegistryError;
use App\Tools\LookupLimits;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The WHOIS lookup (P70). Whois itself is on its way out; the registries publish the same through RDAP (RFC 9082, 9083), and
 * almost all of them let a web page ask. So **the reader's own browser asks**: the answer goes from the registry to the reader
 * without passing through us, the registry's terms are between the two of them, and nobody can use up our own questions.
 *
 * We ask ourselves only where a browser can't (`northname.tools.rdap_by_us`, tested on 2026-12-24), .fi among them, and
 * whois.ax, which has no RDAP. Everybody together gets so many of those questions (LookupLimits::mayAsk()).
 */
class WhoisTool
{
    private const AX = 'whois.ax';

    public function __construct(
        private readonly RdapServers $servers,
        private readonly AxWhois $ax,
        private readonly LookupLimits $limits,
    ) {}

    public function look(string $name): WhoisAnswer
    {
        [$domain, $ending, $sold] = $this->registered($name);
        $top = substr($ending, (int) strrpos('.'.$ending, '.'));
        $answer = fn (string $kind, ?string $source = null, ?string $address = null, ?WhoisRecord $record = null): WhoisAnswer => new WhoisAnswer(
            // Below co.uk or uk.com, and for a name with more parts than we know of, "not found" can mean other things too.
            $kind, $domain, $ending, $sold, substr_count($domain, '.') === 1, $source, $address, $record,
        );

        if ($ending === 'ax') {
            return $this->inAx($domain, $answer);
        }

        // Names below co.uk are in the .uk registry's record; those below uk.com in that of nobody who publishes one.
        $server = $ending === $top || strlen($top) === 2 ? $this->servers->address($top) : null;

        if ($server === null) {
            return $answer(WhoisAnswer::ELSEWHERE);
        }

        $host = (string) parse_url($server, PHP_URL_HOST);
        $address = $server.'domain/'.$domain;

        return in_array($host, config()->array('northname.tools.rdap_by_us'), true)
            ? $this->ask($host, $address, $answer)
            : $answer(WhoisAnswer::ASK, $host, $address);
    }

    /**
     * @param  callable(string, ?string=, ?string=, ?WhoisRecord=): WhoisAnswer  $answer
     */
    private function ask(string $host, string $address, callable $answer): WhoisAnswer
    {
        if (! $this->limits->mayAsk($host)) {
            return $answer(WhoisAnswer::LATER, $host);
        }

        try {
            $response = Http::accept('application/rdap+json, application/json')->withoutRedirecting()->connectTimeout(4)->timeout(8)->get($address);
        } catch (ConnectionException) {
            return $answer(WhoisAnswer::SILENT, $host);
        }

        $found = $response->ok() ? $response->json() : null;

        return match (true) {
            $response->notFound(), is_array($found) && ! RdapRecord::from($found)->registered => $answer(WhoisAnswer::FREE, $host),
            is_array($found) && (isset($found['status']) || isset($found['events'])) => $answer(WhoisAnswer::RECORD, $host, null, WhoisRecord::fromRdap($found)),
            default => $answer(WhoisAnswer::SILENT, $host),
        };
    }

    /**
     * @param  callable(string, ?string=, ?string=, ?WhoisRecord=): WhoisAnswer  $answer
     */
    private function inAx(string $domain, callable $answer): WhoisAnswer
    {
        if (! $this->limits->mayAsk(self::AX)) {
            return $answer(WhoisAnswer::LATER, self::AX);
        }

        try {
            $record = $this->ax->lookup($domain);
        } catch (RegistryError) {
            return $answer(WhoisAnswer::SILENT, self::AX);
        }

        return $record->registered
            ? $answer(WhoisAnswer::RECORD, self::AX, null, WhoisRecord::fromAx($record))
            : $answer(WhoisAnswer::FREE, self::AX);
    }

    /**
     * The part of a name that somebody registers: "www.example.co.uk" → "example.co.uk". What the endings are is in our
     * catalogue; of an ending that isn't, a name is taken as it is written, without "www".
     *
     * @return array{0: string, 1: string, 2: bool} The domain, its ending, and whether new names under it can be ordered here
     */
    private function registered(string $name): array
    {
        $labels = explode('.', $name);
        $endings = [];

        for ($at = 1; $at < count($labels); $at++) {
            $endings[implode('.', array_slice($labels, $at))] = $at;
        }

        $known = Tld::query()->whereIn('name', array_keys($endings))->get()->sortByDesc(fn (Tld $tld): int => strlen($tld->name))->first();

        if ($known !== null) {
            return [$labels[$endings[$known->name] - 1].'.'.$known->name, $known->name, $known->isOpen()];
        }

        $domain = count($labels) > 2 && $labels[0] === 'www' ? implode('.', array_slice($labels, 1)) : $name;

        return [$domain, (string) end($labels), false];
    }
}
