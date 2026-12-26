<?php

namespace App\Registry\Dynadot;

use App\Enums\RegistryBackend as BackendName;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\Zones;
use App\Models\Tld;
use App\Support\Audit;
use Illuminate\Support\Str;

/**
 * Whether names with an ending can use DNSSEC (P70). Dynadot's price list doesn't say, but the DNS does: a name can be
 * signed only where the zone it stands in is signed, and then the zone above has a DS record for that one.
 *
 * Only a "yes" is kept. A registry that doesn't sign its zone today may do so tomorrow, so such an ending is looked at again
 * every night; to say "no" is up to staff. What they have set is never touched.
 */
class EndingDnssec
{
    public function __construct(
        private readonly DnsLookup $dns,
        private readonly Zones $zones,
    ) {}

    /**
     * @return array{signed: list<string>, unsigned: list<string>, unanswered: list<string>}
     */
    public function learn(): array
    {
        $found = ['signed' => [], 'unsigned' => [], 'unanswered' => []];

        foreach (Tld::query()->where('backend', BackendName::Dynadot->value)->whereNull('supports_dnssec')->orderBy('name')->get() as $tld) {
            $signed = $this->isSigned($tld->name);
            $found[match ($signed) {
                true => 'signed',
                false => 'unsigned',
                null => 'unanswered',
            }][] = $tld->name;

            if ($signed === true) {
                // Quietly: there is one entry for all of them below.
                $tld->forceFill(['supports_dnssec' => true])->saveQuietly();
            }
        }

        if ($found['signed'] !== []) {
            Audit::record('catalogue.dnssec_learned', null, ['signed' => count($found['signed']), 'endings' => Str::limit(implode(', ', $found['signed']), 500)]);
        }

        return $found;
    }

    /**
     * Whether the zone that holds an ending's names is signed; null when nobody could say.
     */
    private function isSigned(string $ending): ?bool
    {
        $zone = $this->zones->ofEnding($ending);
        $answer = $zone === null ? null : $this->dns->resolve($zone, 'DS');

        return $answer?->status === DnsAnswer::NOERROR ? $answer->data('DS', $zone) !== [] : null;
    }
}
