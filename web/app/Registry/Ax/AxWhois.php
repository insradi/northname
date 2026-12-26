<?php

namespace App\Registry\Ax;

use App\Node\Sleeper;
use App\Registry\Data\Nameserver;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The .ax registry has no API, but it does run a public whois service. It is the only thing about an .ax domain the
 * app can ask by itself, so availability, expiry dates, nameservers and "is this domain ours" all come from here.
 *
 * It is a courtesy service, not an API: queries are serialised to one a second across the whole app and answers are
 * cached for a few minutes.
 */
class AxWhois
{
    private const LOCK = 'ax:whois';

    private const LAST_CALL = 'ax:whois:last-call-ms';

    public function __construct(
        private readonly AxWhoisTransport $transport,
        private readonly Sleeper $sleeper,
    ) {}

    /**
     * @throws RegistryError When whois can't be reached
     */
    public function lookup(string $domain): AxWhoisRecord
    {
        $domain = mb_strtolower(trim($domain, " \t\n\r\0\x0B."));
        $key = 'ax-whois:'.$domain;
        $cached = Cache::get($key);

        if (is_string($cached)) {
            return $this->parse($domain, $cached);
        }

        $answer = $this->serialised(fn (): string => $this->transport->query($domain));
        $record = $this->parse($domain, $answer);
        Cache::put($key, $answer, config()->integer('northname.ax.whois_cache_seconds'));

        return $record;
    }

    /**
     * @throws RegistryError When it is no answer: only the registry's own "not found" means that nobody has the name
     */
    public function parse(string $domain, string $answer): AxWhoisRecord
    {
        $answer = $this->utf8($answer);
        $fields = [];
        $nameservers = [];

        foreach (preg_split('/\R/', $answer) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z][A-Za-z ]*?)\.*\s*:\s*(.*?)\s*$/', $line, $match) !== 1 || $match[2] === '') {
                continue;
            }

            $key = mb_strtolower(trim($match[1]));

            if ($key === 'nserver') {
                $nameservers[] = new Nameserver(mb_strtolower($match[2]));

                continue;
            }

            $fields[$key] ??= $match[2];
        }

        $notFound = str_contains(mb_strtolower($answer), 'not found');
        $registered = mb_strtolower($fields['status'] ?? '') === 'registered' || (isset($fields['domain']) && ! $notFound);

        if (! $registered && ! $notFound) {
            throw RegistryError::retryable('ax_whois_unreadable', "whois.ax sent nothing that can be read about {$domain}.", 60);
        }

        if (! $registered) {
            return new AxWhoisRecord($domain, false);
        }

        return new AxWhoisRecord(
            domain: mb_strtolower($fields['domain'] ?? $domain),
            registered: true,
            createdAt: $this->date($fields['created'] ?? null),
            expiresAt: $this->date($fields['expires'] ?? null),
            nameservers: $nameservers,
            registrar: $fields['registrar'] ?? null,
            registryLock: mb_strtolower($fields['registrylock'] ?? 'no') === 'yes',
            availableAt: $this->date($fields['available'] ?? null),
        );
    }

    /**
     * Whois dates are Finnish: 08.09.2027.
     */
    private function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $value, $match) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::create((int) $match[3], (int) $match[2], (int) $match[1]);
        } catch (Throwable) {
            return null;
        }
    }

    private function utf8(string $answer): string
    {
        // The service sends UTF-8, but the copyright line has the only non-ASCII character, so a Latin-1 answer
        // would otherwise break the line splitting on some PHP builds.
        return mb_check_encoding($answer, 'UTF-8') ? $answer : mb_convert_encoding($answer, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * One query at a time, at most one a second across every worker.
     *
     * @param  Closure(): string  $query
     */
    private function serialised(Closure $query): string
    {
        $interval = config()->integer('northname.ax.whois_min_interval_ms');

        return Cache::lock(self::LOCK, 30)->block(20, function () use ($query, $interval): string {
            $last = Cache::get(self::LAST_CALL);
            $since = is_int($last) ? $this->now() - $last : $interval;

            if ($since < $interval) {
                $this->sleeper->sleep($interval - $since);
            }

            try {
                return $query();
            } finally {
                Cache::put(self::LAST_CALL, $this->now(), 60);
            }
        });
    }

    private function now(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
