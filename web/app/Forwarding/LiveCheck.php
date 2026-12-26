<?php

namespace App\Forwarding;

use App\Dns\DnsZones;
use App\Enums\DnsZoneStatus;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Models\Domain;
use App\Models\ServiceBoxStatus;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Whether a domain's forwarded and parked names work right now (P61), tried the way a visitor's browser would: does
 * the name lead to the service box, does it answer over HTTPS, and does it send the visitor where it should? On our DNS
 * the nameserver itself is asked, because a resolver may still remember what was there before. Only the box's own
 * addresses are ever connected to.
 *
 * @phpstan-type Result array{status: array{0: string, 1: string}, text: string, settled: bool}
 */
class LiveCheck
{
    private const SECONDS = 6;

    public function __construct(
        private readonly WebHosts $hosts,
        private readonly DnsLookup $dns,
    ) {}

    /**
     * What a visitor of each name gets, in the reader's language. `settled` is false while the name is only on its way.
     *
     * @return array<string, Result>
     */
    public function run(Domain $domain): array
    {
        $hosts = $this->hosts->of($domain);
        $ours = DnsZones::usesNorthnameDns($domain) && $domain->dnsZone()->where('status', DnsZoneStatus::Active->value)->exists();
        $results = [];
        $arriving = [];

        foreach ($hosts as $host) {
            $problem = $this->astray($host->host, $ours);

            if ($problem === null) {
                $arriving[] = $host;
            }

            // Kept in the order of the list, whatever is filled in later.
            $results[$host->host] = $problem ?? self::onItsWay();
        }

        return [...$results, ...$this->visit($arriving)];
    }

    /**
     * Why the name's visitors don't reach the box, or null when they do.
     *
     * @return Result|null
     */
    private function astray(string $host, bool $ours): ?array
    {
        $server = $ours ? config()->array('northname.dns.nameserver_addresses')[0] ?? null : null;
        $found = [];
        $answered = false;

        foreach (['A', 'AAAA'] as $type) {
            $answer = is_string($server) ? $this->dns->ask($server, $host, $type) : $this->dns->resolve($host, $type);
            $answered = $answered || in_array($answer->status, [DnsAnswer::NOERROR, DnsAnswer::NXDOMAIN], true);
            array_push($found, ...$answer->data($type));
        }

        if (! $answered) {
            return ['status' => [__('Not checked'), 'muted'], 'text' => __('It couldn’t be checked just now. Try again in a moment.'), 'settled' => true];
        }

        if ($found === []) {
            return $ours
                ? ['status' => [__('On its way'), 'busy'], 'text' => __('Our nameservers publish it within a minute or two.'), 'settled' => false]
                : ['status' => [__('Doesn’t lead to us'), 'bad'], 'text' => __('The name has no address yet. Add the records below where the domain’s DNS is.'), 'settled' => true];
        }

        $box = array_map(fn (mixed $address): string|false => is_string($address) ? inet_pton($address) : false, config()->array('northname.service_box.addresses'));
        $others = array_values(array_filter($found, fn (string $address): bool => ! in_array(@inet_pton($address), $box, true)));

        if ($others === []) {
            return null;
        }

        return $ours
            ? ['status' => [__('On its way'), 'busy'], 'text' => __('Our nameservers publish it within a minute or two.'), 'settled' => false]
            : ['status' => [__('Leads elsewhere'), 'bad'], 'text' => __('The name leads to :addresses. Put the records below in the place of those.', ['addresses' => implode(', ', $others)]), 'settled' => true];
    }

    /**
     * Opens each name's front page at the box, over HTTPS and, where that doesn't work, without it.
     *
     * @param  list<WebHost>  $hosts
     * @return array<string, Result>
     */
    private function visit(array $hosts): array
    {
        $results = [];
        $secure = $this->open($hosts, 'https');
        $unanswered = array_values(array_filter($hosts, fn (WebHost $host): bool => ! isset($secure[$host->host])));
        $plain = $this->open($unanswered, 'http');

        foreach ($hosts as $host) {
            $results[$host->host] = match (true) {
                isset($secure[$host->host]) => self::isRight($host, $secure[$host->host])
                    ? ['status' => [__('Works'), 'ok'], 'text' => self::arrival($host), 'settled' => true]
                    : self::onItsWay(),
                isset($plain[$host->host]) && self::isRight($host, $plain[$host->host]) => $this->withoutHttps($host),
                default => self::onItsWay(),
            };
        }

        return $results;
    }

    /**
     * @param  list<WebHost>  $hosts
     * @return array<string, Response>
     */
    private function open(array $hosts, string $scheme): array
    {
        $box = config()->array('northname.service_box.published')[0] ?? null;

        if ($hosts === [] || ! is_string($box)) {
            return [];
        }

        $address = str_contains($box, ':') ? "[{$box}]" : $box;
        $answers = Http::pool(fn (Pool $pool): array => array_map(
            fn (WebHost $host) => $pool->as($host->host)
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host->host}:443:{$address}", "{$host->host}:80:{$address}"]]])
                ->timeout(self::SECONDS)
                ->get("{$scheme}://{$host->host}/"),
            $hosts,
        ));

        // A name that couldn't be opened (no certificate yet, no answer) comes back as the error it met.
        return array_filter($answers, fn (mixed $answer): bool => $answer instanceof Response);
    }

    private static function isRight(WebHost $host, Response $answer): bool
    {
        if ($host->forward === null || $host->shows !== WebHost::FORWARD) {
            return $answer->status() === 200;
        }

        return $answer->status() === ($host->forward->permanent ? 301 : 302)
            && $answer->header('Location') === ForwardTarget::location($host->forward->target, $host->forward->keep_path);
    }

    private static function arrival(WebHost $host): string
    {
        return $host->forward === null || $host->shows !== WebHost::FORWARD
            ? __('Visitors see our page.')
            : __('Visitors arrive at :target.', ['target' => ForwardTarget::readable($host->forward->target)]);
    }

    /**
     * It works, but the certificate is missing: on its way, or refused.
     *
     * @return Result
     */
    private function withoutHttps(WebHost $host): array
    {
        $certificate = collect(ServiceBoxStatus::current()->certificates ?? [])->firstWhere('host', $host->host);
        $refused = $certificate !== null && $certificate['state'] === 'failed';

        return [
            'status' => [__('Works, not over HTTPS yet'), 'busy'],
            'text' => $refused
                ? __('The name could not get a certificate, and we try again by ourselves. If the domain has CAA records, one of them has to allow letsencrypt.org.')
                : __('The certificate is on its way, usually within a few minutes.'),
            'settled' => $refused,
        ];
    }

    /**
     * @return Result
     */
    private static function onItsWay(): array
    {
        return ['status' => [__('On its way'), 'busy'], 'text' => __('The change reaches our servers within a minute.'), 'settled' => false];
    }
}
