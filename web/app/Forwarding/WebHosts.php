<?php

namespace App\Forwarding;

use App\Dns\DnsZones;
use App\Dns\Records\RecordText;
use App\Enums\DnsRecordType;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Models\Domain;
use App\Support\Localization\LocaleFormat;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which customers' names the service box answers for on the web, and what each shows (P61): forwarded names, and the
 * parked page of a domain on our nameservers that has no website. A suspended domain (P48) shows that it is suspended
 * instead, wherever it used to lead.
 */
final class WebHosts
{
    /** Names a visitor may type for the domain itself. Both are parked, or neither. */
    public const PARKED_NAMES = ['@', 'www'];

    /** The records that lead a name's visitors somewhere. */
    public const WEBSITE_TYPES = [DnsRecordType::A, DnsRecordType::AAAA, DnsRecordType::CNAME];

    /** The registry takes domains in any other state out of the DNS. */
    private const LIVE = [DomainStatus::Active, DomainStatus::Expired];

    /**
     * Every customer's name, for the box's configuration.
     *
     * @return array<string, WebHost>
     */
    public function all(): array
    {
        $hosts = [];

        foreach ($this->live()->whereHas('webForwards')->with('webForwards')->get() as $domain) {
            $hosts += $this->forwarded($domain);
        }

        foreach ($this->parked($this->live())->get() as $domain) {
            $hosts += $this->pages($domain);
        }

        return $hosts;
    }

    /**
     * One domain's names.
     *
     * @return array<string, WebHost>
     */
    public function of(Domain $domain): array
    {
        if (! in_array($domain->status, self::LIVE, true)) {
            return [];
        }

        // As they are now, not as they were when the domain was read.
        $domain->load('webForwards');

        return $this->forwarded($domain) + ($this->isParked($domain) ? $this->pages($domain) : []);
    }

    public function isParked(Domain $domain): bool
    {
        return $this->parked($this->live())->whereKey($domain->id)->exists();
    }

    /**
     * Narrows a zone's records down to those that give the domain a website: an address for the domain, www or every
     * name (*), or www in the hands of other nameservers.
     *
     * @param  Builder<*>  $records
     */
    public static function website(Builder $records): void
    {
        $records->where(fn (Builder $some) => $some
            ->where(fn (Builder $address) => $address
                ->whereIn('name', [...self::PARKED_NAMES, '*'])
                ->whereIn('type', array_map(fn (DnsRecordType $type): string => $type->value, self::WEBSITE_TYPES)))
            ->orWhere(fn (Builder $elsewhere) => $elsewhere->where('name', 'www')->where('type', DnsRecordType::NS->value)));
    }

    /**
     * The domain by one of these names whose page says, right now, that it is for sale.
     *
     * @param  list<string>  $names
     */
    public function forSale(array $names): ?Domain
    {
        return $this->parked($this->live())
            ->whereIn('name', $names)
            ->where('for_sale', true)
            ->whereNull('suspended_at')
            ->first();
    }

    /**
     * @return array<string, WebHost>
     */
    private function forwarded(Domain $domain): array
    {
        $hosts = [];

        foreach ($domain->webForwards as $forward) {
            $hosts[$forward->host] = new WebHost(
                $forward->host,
                $domain->isSuspended() ? WebHost::SUSPENDED : WebHost::FORWARD,
                LocaleFormat::domain($domain->name),
                $forward,
            );
        }

        return $hosts;
    }

    /**
     * @return array<string, WebHost>
     */
    private function pages(Domain $domain): array
    {
        $hosts = [];
        $shows = match (true) {
            $domain->isSuspended() => WebHost::SUSPENDED,
            $domain->for_sale => WebHost::SALE,
            default => WebHost::PARKED,
        };

        foreach (self::PARKED_NAMES as $name) {
            $host = RecordText::fullName($name, $domain->name);
            $hosts[$host] = new WebHost($host, $shows, LocaleFormat::domain($domain->name));
        }

        return $hosts;
    }

    /**
     * @return Builder<Domain>
     */
    private function live(): Builder
    {
        return Domain::query()->whereIn('status', array_map(fn (DomainStatus $status): string => $status->value, self::LIVE));
    }

    /**
     * Domains whose visitors see our page: they want it, they are on our nameservers with a zone here, and neither a
     * record nor a forward leads the domain or www anywhere else.
     *
     * @param  Builder<Domain>  $query
     * @return Builder<Domain>
     */
    private function parked(Builder $query): Builder
    {
        $ours = DnsZones::nameservers();
        // As DnsZones::usesNorthnameDns() has it: these and no others, with or without a final dot.
        $spelled = [...$ours, ...array_map(fn (string $host): string => $host.'.', $ours)];

        return $query
            ->where('parked_page', true)
            ->whereDoesntHave('webForwards', fn (Builder $forwards) => $forwards->whereIn('name', self::PARKED_NAMES))
            ->whereHas('dnsZone', fn (Builder $zone) => $zone
                ->where('status', DnsZoneStatus::Active->value)
                ->whereDoesntHave('records', self::website(...)))
            ->has('nameservers', '=', count($ours))
            ->whereDoesntHave('nameservers', fn (Builder $nameservers) => $nameservers->whereNotIn('hostname', $spelled));
    }
}
