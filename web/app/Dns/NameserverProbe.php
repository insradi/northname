<?php

namespace App\Dns;

use App\Registry\Data\DnskeyData;
use Illuminate\Support\Facades\Process;

/**
 * Asks Northname's public nameservers directly what they serve (P41), with `dig` from bind9-dnsutils (installed on
 * server by infra/scripts/05). A DS record goes to a registry only once every nameserver serves the key it points
 * at: published any earlier, validating resolvers would call the domain bogus.
 */
class NameserverProbe
{
    /**
     * Whether ns1 and ns2 (`northname.dns.nameserver_addresses`) both serve this key for the zone. Any doubt is a no.
     */
    public function servesKey(string $zone, DnskeyData $key): bool
    {
        $addresses = array_values(array_filter(config()->array('northname.dns.nameserver_addresses'), is_string(...)));

        if ($addresses === []) {
            return false;
        }

        foreach ($addresses as $address) {
            $result = Process::timeout(20)->run(['dig', '+norec', '+short', '+time=3', '+tries=2', '@'.$address, $zone.'.', 'DNSKEY']);

            if (! $result->successful()) {
                return false;
            }

            $served = false;

            foreach (preg_split('/\R/', trim($result->output())) ?: [] as $line) {
                $dnskey = DnskeyData::fromPresentation($line);

                if ($dnskey !== null && $dnskey->equals($key)) {
                    $served = true;

                    break;
                }
            }

            if (! $served) {
                return false;
            }
        }

        return true;
    }
}
