<?php

namespace App\Monitoring\Checks;

use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use Illuminate\Support\Facades\Process;

/**
 * The public nameservers (P04): ns1 and ns2 answer the SOA of the shop's domain over IPv4 and IPv6, with the same serial. From
 * server their IPv6 addresses are reached through the upstream gateway, so IPv6 failing at both usually means the
 * gateway pin needs a new MAC (infra/scripts/09-ipv6-gateway.sh).
 */
class Nameservers extends BaseCheck
{
    public function key(): string
    {
        return 'nameservers';
    }

    public function label(): string
    {
        return 'Nameservers ns1 and ns2';
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function confirmMinutes(): int
    {
        return 10;
    }

    public function run(): CheckResult
    {
        $zone = config()->string('northname.monitoring.dns_zone');
        $serials = [];
        $silent = [];
        $silentV6 = 0;
        $v6 = 0;

        foreach (config()->array('northname.monitoring.nameservers') as $name => $addresses) {
            foreach ((array) $addresses as $address) {
                $address = (string) $address;
                $where = $name.' ('.$address.')';
                $isV6 = str_contains($address, ':');
                $v6 += $isV6 ? 1 : 0;
                $result = Process::timeout(15)->run(['dig', '+norecurse', '+short', '+time=3', '+tries=2', '@'.$address, $zone, 'SOA']);

                if ($result->exitCode() === 127) {
                    return CheckResult::unknown('dig isn’t installed on server (bind9-dnsutils), so the nameservers can’t be asked.');
                }

                // "ns1.northname.example. hostmaster.northname.example. 2026092901 10800 3600 604800 3600"
                $fields = preg_split('/\s+/', trim($result->output())) ?: [];
                $serial = $fields[2] ?? '';

                if (! $result->successful() || count($fields) < 7 || ! ctype_digit($serial)) {
                    $silent[] = $where;
                    $silentV6 += $isV6 ? 1 : 0;

                    continue;
                }

                $serials[$where] = $serial;
            }
        }

        if ($silent !== []) {
            $hint = $v6 > 0 && $silentV6 === $v6 && count($silent) === $v6
                ? ' Only IPv6 fails, everywhere: check the upstream gateway pin on server (ip -6 neigh, infra/scripts/09-ipv6-gateway.sh).'
                : '';

            return CheckResult::failing("No answer for {$zone} SOA from ".implode(', ', $silent).'.'.$hint);
        }

        if (count(array_unique($serials)) > 1) {
            $listed = [];

            foreach ($serials as $where => $serial) {
                $listed[] = $where.' '.$serial;
            }

            return CheckResult::warning('The nameservers serve different versions of '.$zone.': '.implode(', ', $listed).'.');
        }

        return CheckResult::ok('All '.count($serials).' addresses answer, serial '.(string) reset($serials).'.');
    }
}
