<?php

namespace App\MailForwarding;

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsZones;
use App\Dns\Records\RecordRules;
use App\Dns\Records\RecordText;
use App\Dns\Templates\Template;
use App\Dns\Templates\TemplateApplier;
use App\Dns\Templates\TemplatePlan;
use App\Dns\Templates\TemplatePlanner;
use App\Enums\DnsRecordType;
use App\Enums\DnsZoneStatus;
use App\Models\DnsTemplateApplication;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\User;
use App\ServiceBox\BoxConfiguration;
use App\Support\Brand;

/**
 * The DNS records that bring a domain's email here (P62): an MX record that names the service box. They are ordinary
 * records of the zone, put in like a template's (P63), so the customer sees what changes first and can undo it. SPF and
 * DMARC, which say that nobody sends email in the domain's name, are added only where the zone has nothing that says
 * otherwise: a customer who sends through somebody else must not lose that.
 */
class MailRecords
{
    public const TEMPLATE = 'email-forwarding';

    private const SPF = 'v=spf1 -all';

    private const DMARC = 'v=DMARC1; p=reject;';

    public function __construct(
        private readonly TemplateApplier $applier,
        private readonly TemplatePlanner $planner,
    ) {}

    /**
     * The mail server that takes the domain's email.
     */
    public static function host(): string
    {
        return BoxConfiguration::ownHosts()['mail'];
    }

    /**
     * What would change in the zone; empty when it brings email here already.
     *
     * @throws ClientAreaProblem
     */
    public function plan(DnsZone $zone): TemplatePlan
    {
        return $this->applier->plan($zone, self::template($zone), '', []);
    }

    /**
     * @param  string|null  $shown  The fingerprint of the plan the customer saw
     *
     * @throws ClientAreaProblem
     */
    public function apply(DnsZone $zone, User $user, ?string $shown): DnsTemplateApplication
    {
        return $this->applier->apply($zone, $user, self::template($zone), '', [], null, $shown);
    }

    /**
     * The records to add where the domain's DNS is somebody else's.
     *
     * @throws ClientAreaProblem
     */
    public function elsewhere(Domain $domain): TemplatePlan
    {
        return $this->planner->plan(self::template(null), $domain->name);
    }

    /**
     * Whether the zone brings the domain's email here, and nowhere else.
     */
    public static function inZone(DnsZone $zone): bool
    {
        $servers = $zone->records()->where('name', '@')->where('type', DnsRecordType::MX->value)->pluck('content');

        return $servers->isNotEmpty() && $servers->every(fn (mixed $content): bool => is_string($content) && self::serverIn($content) === self::host());
    }

    /**
     * Whether this installation itself receives the email of a domain: one with forwarded addresses, on our nameservers,
     * whose zone says so.
     */
    public static function arrivesHere(string $domain): bool
    {
        $found = Domain::query()->where('name', $domain)->whereHas('mailAliases')->latest('id')->first();
        $zone = $found?->dnsZone()->where('status', DnsZoneStatus::Active->value)->first();

        return $found !== null && $zone instanceof DnsZone && DnsZones::usesNorthnameDns($found) && self::inZone($zone);
    }

    /**
     * The mail server in an MX record's content ("10 mx1.example.").
     */
    public static function serverIn(string $content): string
    {
        $parts = preg_split('/\s+/', trim($content)) ?: [];

        return strtolower(rtrim((string) end($parts), '.'));
    }

    private static function template(?DnsZone $zone): Template
    {
        $records = [['type' => 'MX', 'host' => '@', 'pointsTo' => self::host(), 'priority' => 10, 'ttl' => 3600]];

        foreach (self::missing($zone) as $host => $data) {
            $records[] = ['type' => 'TXT', 'host' => $host, 'data' => $data, 'ttl' => 3600];
        }

        return Template::fromArray([
            'providerId' => Brand::domain(),
            'providerName' => Brand::name(),
            'serviceId' => self::TEMPLATE,
            'serviceName' => __('Email forwarding'),
            'description' => 'Brings the domain\'s email to the service box, which forwards it.',
            'records' => $records,
            'northname' => ['category' => 'email', 'variables' => []],
        ], Template::BUILT_IN);
    }

    /**
     * SPF and DMARC for a domain that only receives, where the zone has neither them nor a DKIM key: with one of those,
     * somebody sends email for it.
     *
     * @return array<string, string> Name => text
     */
    private static function missing(?DnsZone $zone): array
    {
        $wanted = ['@' => self::SPF, '_dmarc' => self::DMARC];

        foreach ($zone?->records()->get() ?? [] as $record) {
            $sends = str_ends_with($record->name, '._domainkey')
                || ($record->name === '@' && $record->type === DnsRecordType::TXT && RecordRules::isSpf($record->content) && RecordText::decodeTxt($record->content) !== self::SPF);

            if ($sends) {
                return [];
            }

            if ($record->name === '@' && $record->type === DnsRecordType::TXT && RecordRules::isSpf($record->content)) {
                unset($wanted['@']);
            }

            if ($record->name === '_dmarc') {
                unset($wanted['_dmarc']);
            }
        }

        return $wanted;
    }
}
