<?php

namespace App\OwnRenewals;

use App\Drills\Drills;
use App\Enums\DomainStatus;
use App\Enums\OwnRenewalCategory;
use App\Enums\RegistryBackend;
use App\Enums\TlsState;
use App\Filament\Dashboard\DashboardFigures;
use App\Health\Tls\TlsProbe;
use App\Models\Domain;
use App\Models\OwnRenewal;
use App\Models\TldCost;
use App\Support\Localization\LocaleFormat;
use App\Support\ServerRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Finds what Northname itself must renew or pay without anyone typing it in (P55). Each part reads the thing itself
 * (whois, the certificate, the signatures) and says so when it can't, never guessing a date.
 */
class Detection
{
    public function __construct(
        private readonly WhoisQuery $whois,
        private readonly TlsProbe $tls,
        private readonly DashboardFigures $figures,
    ) {}

    /**
     * @return list<DetectedRenewal>
     */
    public function all(): array
    {
        return [
            ...$this->domains(),
            ...$this->tlsCertificates(),
            ...$this->eppCertificates(),
            ...$this->dnssecSignatures(),
            $this->dynadotBalance(),
            // The server and its backups belong to one environment.
            ...(ServerRole::ownsServer() ? [$this->recoveryDrill()] : []),
        ];
    }

    /**
     * The next time to practise bringing the shop back from its backup (P56): half a year after it last worked, or a month after
     * this was first looked at when it never has.
     */
    public function recoveryDrill(): DetectedRenewal
    {
        $key = 'drill:recovery';
        $last = Drills::lastRecovery();
        $known = OwnRenewal::query()->where('detector_key', $key)->first()?->due_on;
        $due = match (true) {
            $last !== null => $last->done_on->addMonths(config()->integer('northname.drills.every_months')),
            $known !== null => CarbonImmutable::parse($known->toDateString(), 'UTC'),
            default => CarbonImmutable::now('UTC')->startOfDay()->addMonth(),
        };

        return new DetectedRenewal(
            $key,
            OwnRenewalCategory::Drill,
            'Recovery drill',
            $due,
            detail: ($last === null ? 'The shop has never been rebuilt from its backup.' : "Last done on {$last->done_on->format('Y-m-d')}: ".$last->result->getLabel().'.').' How to practise: docs/runbooks/drills.md. Write it down in System → Drills.',
        );
    }

    /**
     * The shop's own domains, from their registry's whois (whois.fi for a .fi one).
     *
     * @return list<DetectedRenewal>
     */
    public function domains(): array
    {
        $found = [];

        foreach ((array) config('northname.own_renewals.domains', []) as $domain) {
            $domain = (string) $domain;
            $tld = Str::afterLast($domain, '.');
            $server = config('northname.own_renewals.whois_servers.'.$tld);
            $key = 'domain:'.$domain;
            $title = 'Domain '.$domain;

            if (! is_string($server)) {
                $found[] = new DetectedRenewal($key, OwnRenewalCategory::Domain, $title, problem: "No whois server is known for .{$tld}.");

                continue;
            }

            $answer = $this->whois->query($server, $domain);

            // whois.fi: "expires............: 15.9.2027 18:11:27"
            if ($answer === null || preg_match('/^expires\.*:\s*(\d{1,2})\.(\d{1,2})\.(\d{4})/m', $answer, $match) !== 1) {
                $found[] = new DetectedRenewal($key, OwnRenewalCategory::Domain, $title, problem: "{$server} gave no expiry date this time.");

                continue;
            }

            $found[] = new DetectedRenewal(
                $key,
                OwnRenewalCategory::Domain,
                $title,
                CarbonImmutable::parse(sprintf('%04d-%02d-%02d', $match[3], $match[2], $match[1]), 'UTC'),
                detail: "Expiry read from {$server}. Renew it where it is registered.",
            );
        }

        return $found;
    }

    /**
     * The certificates the web server shows. Let's Encrypt renews them by itself, 30 days ahead.
     *
     * @return list<DetectedRenewal>
     */
    public function tlsCertificates(): array
    {
        $found = [];

        foreach ((array) config('northname.own_renewals.tls_hosts', []) as $host => $address) {
            $host = (string) $host;
            $key = 'tls:'.$host;
            $title = 'TLS certificate for '.$host;
            $result = $this->tls->inspect($host, is_string($address) ? $address : gethostbyname($host));

            if ($result->expiresAt === null) {
                $found[] = new DetectedRenewal($key, OwnRenewalCategory::TlsCertificate, $title, renewsItself: true, problem: 'No certificate could be read this time.');

                continue;
            }

            $found[] = new DetectedRenewal(
                $key,
                OwnRenewalCategory::TlsCertificate,
                $title,
                CarbonImmutable::parse($result->expiresAt->toDateString(), 'UTC'),
                renewsItself: true,
                detail: 'Issued by '.($result->issuer ?? 'an unknown issuer').'. certbot renews it 30 days ahead, so a reminder means certbot is failing.'
                    .($result->state === TlsState::Valid ? '' : ' Browsers see it as '.$result->state->value.'.'),
            );
        }

        return $found;
    }

    /**
     * The EPP client certificates uploaded to Traficom (public copies in resources/certificates).
     *
     * @return list<DetectedRenewal>
     */
    public function eppCertificates(): array
    {
        $found = [];

        foreach (glob(rtrim((string) config('northname.own_renewals.epp_certificates'), '/').'/*.crt') ?: [] as $path) {
            $environment = Str::afterLast(basename($path, '.crt'), '-');
            $key = 'epp_certificate:'.$environment;
            $title = "Traficom EPP client certificate ({$environment})";
            $pem = (string) file_get_contents($path);
            $parsed = openssl_x509_parse($pem);
            $fingerprint = openssl_x509_fingerprint($pem, 'sha256');

            if ($parsed === false || ! isset($parsed['validTo_time_t']) || $fingerprint === false) {
                $found[] = new DetectedRenewal($key, OwnRenewalCategory::EppCertificate, $title, problem: 'The certificate file could not be read.');

                continue;
            }

            $found[] = new DetectedRenewal(
                $key,
                OwnRenewalCategory::EppCertificate,
                $title,
                CarbonImmutable::createFromTimestampUTC((int) $parsed['validTo_time_t'])->startOfDay(),
                detail: 'SHA-256 '.strtoupper(substr($fingerprint, 0, 8)).'…. Make a new one on node (infra/scripts/14), upload it to Traficom, then replace the copy in web/resources/certificates.',
            );
        }

        return $found;
    }

    /**
     * How long the signatures ns1 and ns2 serve stay valid. PowerDNS signs anew every week, so the date moves by
     * itself; if it stops moving, the secondaries aren't getting the zone.
     *
     * @return list<DetectedRenewal>
     */
    public function dnssecSignatures(): array
    {
        $found = [];

        foreach ((array) config('northname.own_renewals.dnssec_zones', []) as $zone) {
            $zone = (string) $zone;
            $expiries = [];
            $keyTags = [];
            $silent = [];

            foreach ((array) config('northname.own_renewals.dnssec_nameservers', []) as $server) {
                $server = (string) $server;
                $result = Process::timeout(15)->run(['dig', '+dnssec', '+norecurse', '+time=3', '+tries=1', '@'.$server, $zone, 'SOA']);

                // "northname.example. 3600 IN RRSIG SOA 13 2 3600 20261008000000 20260917000000 10768 northname.example. …"
                if ($result->successful() && preg_match('/\sRRSIG\s+SOA\s+\d+\s+\d+\s+\d+\s+(\d{4})(\d{2})(\d{2})\d{6}\s+\d{14}\s+(\d+)\s/', $result->output(), $match) === 1) {
                    $expiries[] = CarbonImmutable::parse("{$match[1]}-{$match[2]}-{$match[3]}", 'UTC');
                    $keyTags[$match[4]] = true;
                } else {
                    $silent[] = $server;
                }
            }

            $earliest = $expiries === [] ? null : min($expiries);

            $found[] = new DetectedRenewal(
                'dnssec:'.$zone,
                OwnRenewalCategory::Dnssec,
                "DNSSEC signatures of {$zone}",
                $earliest,
                renewsItself: true,
                detail: $keyTags === [] ? null : 'Key tag '.implode(', ', array_keys($keyTags)).'. PowerDNS signs anew every week; no key rollover is planned.',
                problem: $silent === [] ? null : implode(' and ', $silent).' gave no signature this time.',
            );
        }

        return $found;
    }

    /**
     * When the Dynadot balance runs out: the day, three weeks before a renewal it can no longer pay (automatic
     * renewals start two weeks ahead), by the renewal costs of the Dynadot domains expiring within a year.
     */
    public function dynadotBalance(): DetectedRenewal
    {
        $key = 'registry_balance:dynadot';
        $title = 'Dynadot prepaid balance';
        $reading = $this->figures->dynadotBalance();

        if ($reading === null || $reading['balance_cents'] === null) {
            return new DetectedRenewal($key, OwnRenewalCategory::RegistryBalance, $title, problem: 'Not read yet: dynadot:check-balance reads it every morning.');
        }

        $balance = $reading['balance_cents'];
        $read = 'Balance '.LocaleFormat::money($balance, 'EUR', 'en').', read '.CarbonImmutable::parse($reading['checked_at'])->toDateString();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        if ($reading['low']) {
            return new DetectedRenewal($key, OwnRenewalCategory::RegistryBalance, $title, $today, detail: $read.': below the warning limit of '.LocaleFormat::money($reading['limit_cents'], 'EUR', 'en').'.');
        }

        $costs = TldCost::query()->where('action', 'renew')->where('years', 1)->pluck('cost_cents', 'tld_id');
        $domains = Domain::query()
            ->whereHas('tld', fn (Builder $tld): Builder => $tld->where('backend', RegistryBackend::Dynadot->value))
            ->whereIn('status', [DomainStatus::Active->value, DomainStatus::Expired->value])
            ->where('expires_at', '<=', $today->addYear())
            ->orderBy('expires_at')
            ->get(['id', 'tld_id', 'expires_at']);

        $spent = 0;
        $unpriced = 0;

        foreach ($domains as $domain) {
            $cost = $costs[$domain->tld_id] ?? null;

            if ($cost === null) {
                $unpriced++;

                continue;
            }

            $spent += (int) $cost;

            if ($spent > $balance) {
                $due = max($today, CarbonImmutable::parse((string) $domain->getAttribute('expires_at'), 'UTC')->startOfDay()->subWeeks(3));

                return new DetectedRenewal($key, OwnRenewalCategory::RegistryBalance, $title, $due, detail: $read.': not enough for the renewals due by then ('.LocaleFormat::money($spent, 'EUR', 'en').').'.self::unpriced($unpriced));
            }
        }

        return new DetectedRenewal($key, OwnRenewalCategory::RegistryBalance, $title, detail: $read.': enough for every Dynadot renewal in the next 12 months ('.LocaleFormat::money($spent, 'EUR', 'en').').'.self::unpriced($unpriced));
    }

    private static function unpriced(int $count): string
    {
        return $count === 0 ? '' : " {$count} domain(s) with no renewal cost in the catalogue are not counted.";
    }
}
