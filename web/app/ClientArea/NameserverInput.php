<?php

namespace App\ClientArea;

use App\Models\Domain;
use App\Models\Tld;
use App\Registry\Data\Nameserver;
use App\Support\Localization\LocaleFormat;

/**
 * Nameservers as customers type them (P40), one per line: a name, and for a nameserver inside the domain itself its
 * public addresses after it ("ns1.example.fi 192.0.2.1 2001:db8::1"). Everything is checked here, before a
 * registry sees it, so a typing mistake is explained on the page instead of failing at the registry an hour later.
 */
final class NameserverInput
{
    /**
     * As many as the ending's registry takes.
     */
    public static function most(Tld $tld): int
    {
        return config()->integer('northname.client_area.max_nameservers.'.$tld->backend->value, 13);
    }

    /**
     * Nameservers for many domains at once (P66): names only, because an address belongs to one inside a single domain.
     * What each domain's registry makes of them is looked at when its turn comes.
     *
     * @return list<string>
     *
     * @throws ClientAreaProblem
     */
    public static function names(string $text): array
    {
        $names = [];

        foreach (preg_split('/[\s,;]+/', trim($text)) ?: [] as $name) {
            if ($name === '') {
                continue;
            }

            $host = self::host($name);

            if ($host === null) {
                throw new ClientAreaProblem(filter_var($name, FILTER_VALIDATE_IP) === false
                    ? __(':name is not a nameserver name.', ['name' => $name])
                    : __('Write names only, without IP addresses. A nameserver inside one of the domains is set on that domain’s page.'));
            }

            if (in_array($host, $names, true)) {
                throw new ClientAreaProblem(__(':name is listed twice.', ['name' => $host]));
            }

            $names[] = $host;
        }

        if (count($names) < 2) {
            throw new ClientAreaProblem(__('Give at least two nameservers, one per line.'));
        }

        return $names;
    }

    /**
     * @return list<Nameserver>
     *
     * @throws ClientAreaProblem
     */
    public static function parse(string $text, Domain $domain, int $max): array
    {
        $lines = array_values(array_filter(
            array_map(trim(...), preg_split('/\R/', $text) ?: []),
            fn (string $line): bool => $line !== '',
        ));

        if (count($lines) < 2) {
            throw new ClientAreaProblem(__('Give at least two nameservers, one per line.'));
        }

        if (count($lines) > $max) {
            throw new ClientAreaProblem(__('This ending takes at most :count nameservers.', ['count' => $max]));
        }

        $nameservers = [];
        $seen = [];

        foreach ($lines as $line) {
            $parts = preg_split('/[\s,]+/', $line) ?: [];
            $name = (string) array_shift($parts);
            $host = self::host($name);

            if ($host === null) {
                throw new ClientAreaProblem(__(':name is not a nameserver name.', ['name' => $name]));
            }

            if (isset($seen[$host])) {
                throw new ClientAreaProblem(__(':name is listed twice.', ['name' => $host]));
            }

            $inside = $host === $domain->name || str_ends_with($host, '.'.$domain->name);
            $addresses = [];

            foreach ($parts as $address) {
                // Glue must be a public address: a private, reserved or documentation one sends the internet nowhere.
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                    throw new ClientAreaProblem(__(':address is not a public IP address.', ['address' => $address]));
                }

                $addresses[] = $address;
            }

            if ($inside && $addresses === []) {
                throw new ClientAreaProblem(__(':name is inside :domain, so write its IP address after the name.', [
                    'name' => $host,
                    'domain' => LocaleFormat::domain($domain->name),
                ]));
            }

            if (! $inside && $addresses !== []) {
                throw new ClientAreaProblem(__('Only nameservers inside :domain take an IP address. Remove the one after :name.', [
                    'domain' => LocaleFormat::domain($domain->name),
                    'name' => $host,
                ]));
            }

            $seen[$host] = true;
            $nameservers[] = new Nameserver($host, $addresses);
        }

        return $nameservers;
    }

    /**
     * A nameserver goes by its name. An IP address would pass for one, being labels of digits with dots between them.
     */
    private static function host(string $typed): ?string
    {
        return filter_var($typed, FILTER_VALIDATE_IP) === false ? LocaleFormat::domainToAscii($typed) : null;
    }

    /**
     * The domain's nameservers as the form shows them: one per line, addresses after the in-domain ones.
     */
    public static function format(Domain $domain): string
    {
        $lines = [];

        foreach ($domain->nameservers as $nameserver) {
            $lines[] = trim(implode(' ', array_filter([$nameserver->hostname, $nameserver->ipv4, $nameserver->ipv6])));
        }

        return implode("\n", $lines);
    }
}
