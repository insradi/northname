<?php

namespace App\NameWatch\Rdap;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Which registry keeps a public record for each ending (P65): IANA's list (RFC 9224), read once a week and kept while it
 * can't be read. Servers whose terms don't allow what we do with an answer are left out
 * (`northname.name_watch.rdap_left_out`).
 */
class RdapServers
{
    private const KEPT = 'name-watch:rdap-servers';

    private const NOT_NOW = 'name-watch:rdap-servers-not-now';

    /**
     * The address in front of "domain/…", or null when there is nobody to ask.
     */
    public function for(string $ending): ?string
    {
        $server = $this->address($ending);

        return $server === null || in_array(parse_url($server, PHP_URL_HOST), config()->array('northname.name_watch.rdap_left_out'), true) ? null : $server;
    }

    /**
     * The same, whatever its terms are about: for somebody who asks it with their own browser (P70).
     */
    public function address(string $ending): ?string
    {
        // The list is of the registries' own endings. Who keeps the names below co.uk or uk.com, it doesn't say.
        return str_contains($ending, '.') ? null : $this->all()[$ending] ?? null;
    }

    /**
     * @return array<string, string> Ending => address
     */
    private function all(): array
    {
        $kept = Cache::get(self::KEPT);
        $servers = is_array($kept) && is_array($kept['servers'] ?? null) ? $kept['servers'] : [];

        if ($servers !== [] && ($kept['read_at'] ?? 0) > now()->subWeek()->getTimestamp()) {
            return $servers;
        }

        if (Cache::has(self::NOT_NOW)) {
            return $servers;
        }

        $read = $this->read();

        if ($read === []) {
            Cache::put(self::NOT_NOW, true, now()->addHour());

            return $servers;
        }

        Cache::forever(self::KEPT, ['read_at' => now()->getTimestamp(), 'servers' => $read]);

        return $read;
    }

    /**
     * @return array<string, string> Empty when the list couldn't be read
     */
    private function read(): array
    {
        try {
            $list = Http::timeout(15)->connectTimeout(5)->get(config()->string('northname.name_watch.rdap_servers'))->json('services');
        } catch (ConnectionException) {
            return [];
        }

        $servers = [];

        foreach (is_array($list) ? $list : [] as $service) {
            $addresses = is_array($service) && is_array($service[1] ?? null) ? $service[1] : [];
            $secure = array_values(array_filter($addresses, fn (mixed $address): bool => is_string($address) && str_starts_with($address, 'https://')));

            foreach ($secure !== [] && is_array($service[0] ?? null) ? $service[0] : [] as $ending) {
                if (is_string($ending)) {
                    $servers[mb_strtolower($ending)] = rtrim($secure[0], '/').'/';
                }
            }
        }

        return $servers;
    }
}
