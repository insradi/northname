<?php

namespace App\MailForwarding;

use App\Dns\DnsZones;
use App\Enums\DnsZoneStatus;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Models\DnsZone;
use App\Models\Domain;

/**
 * Where a domain's email goes right now (P62), asked the way another mail server would: its MX records. On our DNS the
 * nameserver itself is asked, because a resolver may still remember what was there before.
 *
 * @phpstan-type Result array{status: array{0: string, 1: string}, text: string, here: bool, settled: bool}
 */
class MailLiveCheck
{
    public function __construct(private readonly DnsLookup $dns) {}

    /**
     * In the reader's language. `settled` is false while a change is only on its way.
     *
     * @return Result
     */
    public function run(Domain $domain): array
    {
        $zone = $domain->dnsZone()->where('status', DnsZoneStatus::Active->value)->first();
        $ours = $zone instanceof DnsZone && DnsZones::usesNorthnameDns($domain);
        $server = $ours ? config()->array('northname.dns.nameserver_addresses')[0] ?? null : null;
        $answer = is_string($server) ? $this->dns->ask($server, $domain->name, 'MX') : $this->dns->resolve($domain->name, 'MX');

        if (! in_array($answer->status, [DnsAnswer::NOERROR, DnsAnswer::NXDOMAIN], true)) {
            return ['status' => [__('Not checked'), 'muted'], 'text' => __('It couldn’t be checked just now. Try again in a moment.'), 'here' => false, 'settled' => true];
        }

        $servers = array_values(array_unique(array_map(MailRecords::serverIn(...), $answer->data('MX', $domain->name))));
        $here = $servers === [MailRecords::host()];
        // Our nameservers take a minute or two to publish what the zone says.
        $wanted = $ours && MailRecords::inZone($zone);

        if ($here !== $wanted && $ours) {
            return ['status' => [__('On its way'), 'busy'], 'text' => __('Our nameservers publish it within a minute or two.'), 'here' => $here, 'settled' => false];
        }

        return match (true) {
            $here => ['status' => [__('Works'), 'ok'], 'text' => __('The domain’s email comes to us.'), 'here' => true, 'settled' => true],
            array_filter($servers) === [] => ['status' => [__('Takes no email'), 'muted'], 'text' => __('The domain has no mail server yet, so nobody can write to it.'), 'here' => false, 'settled' => true],
            in_array(MailRecords::host(), $servers, true) => ['status' => [__('Leads elsewhere too'), 'bad'], 'text' => __('Some of the domain’s email goes to :servers. Only one of the two services should have an MX record.', ['servers' => implode(', ', array_diff($servers, [MailRecords::host()]))]), 'here' => false, 'settled' => true],
            default => ['status' => [__('Goes elsewhere'), 'muted'], 'text' => __('The domain’s email goes to :servers now.', ['servers' => implode(', ', $servers)]), 'here' => false, 'settled' => true],
        };
    }
}
