<?php

namespace App\Forwarding;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Dns\DnsHistory;
use App\Dns\DnsZones;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordInput;
use App\Dns\Records\RecordRules;
use App\Dns\Records\RecordText;
use App\Dns\ZoneAccess;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Enums\DnsZoneStatus;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\User;
use App\Models\WebForward;
use App\ServiceBox\ServiceBox;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\DB;

/**
 * What customers do with web forwarding and the parked page (P61): send a name's visitors to another address, stop
 * doing it, and choose what a domain without a website shows. The same people may do it as may edit the domain's
 * records (ZoneAccess). On our DNS a forward takes the place of the name's address records, which the zone's history
 * keeps, so undoing brings them back. Elsewhere the customer adds the records the page shows.
 *
 * Nothing here waits for the service box: it fetches its configuration by itself, within half a minute.
 */
class WebForwards
{
    /** How many of our own forwards one visitor may be sent through before it counts as a circle. */
    private const LONGEST_WAY = 5;

    public function __construct(
        private readonly DnsZones $zones,
        private readonly DnsHistory $history,
    ) {}

    /**
     * Sends the visitors of a name, and of www when it is the domain itself and $www is on, to $target. A name that is
     * forwarded already gets the new address.
     *
     * @return list<WebForward>
     *
     * @throws ClientAreaProblem
     */
    public function set(Domain $domain, User $user, string $name, string $target, bool $permanent, bool $keepPath, bool $www = false): array
    {
        $this->guard($domain, $user);
        $target = ForwardTarget::parse($target);

        if ($keepPath && ! ForwardTarget::takesPath($target)) {
            throw new ClientAreaProblem(__('An address with ? or # in it can’t take the rest of what the visitor typed. Switch that off, or leave that part of the address out.'));
        }

        $names = $this->names($domain, $name, $target, $www);

        return DB::transaction(function () use ($domain, $user, $names, $target, $permanent, $keepPath): array {
            Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $zone = $this->zone($domain);
            $before = [];
            $removed = [];
            $staying = [];
            $forwards = [];

            foreach (WebForward::query()->where('domain_id', $domain->id)->whereIn('name', $names)->orderBy('name')->get() as $forward) {
                $before[] = ForwardDraft::fromForward($forward);
            }

            // The forwards take the place of what leads these names' visitors somewhere now.
            foreach ($zone === null ? [] : self::records($zone) as $record) {
                if (in_array($record->name, $names, true) && in_array($record->type, WebHosts::WEBSITE_TYPES, true)) {
                    $removed[] = $record;
                } else {
                    $staying[] = $record;
                }
            }

            foreach ($names as $name) {
                $forwards[] = self::put($domain, new ForwardDraft($name, $target, $permanent, $keepPath), $staying);
            }

            $after = array_map(ForwardDraft::fromForward(...), $forwards);

            // Saved as it was: nothing to publish, and nothing for the history.
            if ($removed === [] && $before == $after) {
                return $forwards;
            }

            $hosts = implode(', ', array_map(fn (WebForward $forward): string => $forward->host, $forwards));

            if ($zone !== null) {
                $this->history->write($zone, $removed, []);
                DnsHistory::record(
                    $zone,
                    $user,
                    DnsChangeKind::ForwardingOn,
                    $removed,
                    [],
                    ['hosts' => $hosts, 'target' => $target],
                    forwardsBefore: $before,
                    forwardsAfter: $after,
                );
                $this->zones->changed($zone);
            }

            Audit::record('web.forwarding_set', $user, ['domain' => $domain->name, 'names' => $hosts, 'target' => $target, 'permanent' => $permanent, 'keep_path' => $keepPath], $domain->account_id);

            return $forwards;
        });
    }

    /**
     * @throws ClientAreaProblem
     */
    public function remove(WebForward $forward, User $user): void
    {
        $domain = $forward->domain()->firstOrFail();
        $this->guard($domain, $user);

        DB::transaction(function () use ($forward, $domain, $user): void {
            $zone = $this->zone($domain);
            $forward->delete();

            if ($zone !== null) {
                DnsHistory::record($zone, $user, DnsChangeKind::ForwardingOff, [], [], ['hosts' => $forward->host], forwardsBefore: [ForwardDraft::fromForward($forward)]);
                $this->zones->changed($zone);
            }

            Audit::record('web.forwarding_removed', $user, ['domain' => $domain->name, 'names' => $forward->host, 'target' => $forward->target], $domain->account_id);
        });
    }

    /**
     * What visitors see while the domain has no website: nothing, a page saying it is registered here, or that page
     * saying it is for sale.
     *
     * @throws ClientAreaProblem
     */
    public function setPage(Domain $domain, User $user, bool $page, bool $forSale): void
    {
        $this->guard($domain, $user);

        DB::transaction(function () use ($domain, $user, $page, $forSale): void {
            $domain->update(['parked_page' => $page, 'for_sale' => $page && $forSale]);
            $zone = $this->zone($domain);

            if ($zone !== null && $domain->wasChanged('parked_page')) {
                $this->zones->changed($zone);
            }

            if ($domain->wasChanged(['parked_page', 'for_sale'])) {
                Audit::record('web.parked_page_changed', $user, ['domain' => $domain->name, 'page' => match (true) {
                    ! $page => 'none',
                    $forSale => 'for_sale',
                    default => 'registered',
                }], $domain->account_id);
            }
        });
    }

    /**
     * Forwards one name: for the form, and for an undo in the zone's history (DnsHistory). The caller holds the lock.
     *
     * @param  list<RecordDraft>  $records  What the domain's zone holds besides, where its DNS is ours
     *
     * @throws ClientAreaProblem
     */
    public static function put(Domain $domain, ForwardDraft $draft, array $records): WebForward
    {
        $host = RecordText::fullName($draft->name, $domain->name);
        self::assertNoCircle($host, $draft->target);

        if (array_any($records, fn (RecordDraft $record): bool => $record->name === $draft->name && in_array($record->type, WebHosts::WEBSITE_TYPES, true))) {
            throw new ClientAreaProblem(__(':name has A, AAAA or CNAME records now.', ['name' => LocaleFormat::domain($host)]));
        }

        // A name handed to other nameservers can't be led anywhere from here.
        RecordRules::assertFits($records, new RecordDraft($draft->name, DnsRecordType::A, config()->integer('northname.forwarding.ttl'), '192.0.2.1'), $domain->name);

        $forward = WebForward::query()->updateOrCreate(['domain_id' => $domain->id, 'name' => $draft->name], [
            'host' => $host,
            'target' => $draft->target,
            'permanent' => $draft->permanent,
            'keep_path' => $draft->keepPath,
        ]);
        $most = config()->integer('northname.forwarding.max_per_domain');

        if ($forward->wasRecentlyCreated && WebForward::query()->where('domain_id', $domain->id)->count() > $most) {
            throw new ClientAreaProblem(__('A domain can have at most :count forwarded names.', ['count' => $most]));
        }

        return $forward;
    }

    /**
     * Whether any of this can be offered: only a service box can do it.
     */
    public static function offered(): bool
    {
        return ServiceBox::inUse();
    }

    /**
     * A name as somebody types it, relative to the domain; "@" for the domain itself.
     *
     * @throws ClientAreaProblem
     */
    public static function name(Domain $domain, string $input): string
    {
        $name = RecordInput::owner($input, $domain->name);

        if (str_contains($name, '*') || str_contains($name, '_')) {
            throw new ClientAreaProblem(__('Write one name with letters, digits and hyphens, such as shop. A name with * or _ can’t be forwarded.'));
        }

        return $name;
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guard(Domain $domain, User $user): void
    {
        if (! self::offered()) {
            throw new ClientAreaProblem(__('Web forwarding isn’t available right now.'));
        }

        ZoneAccess::domain($domain, $user);

        if ($domain->isSuspended()) {
            throw new ClientAreaProblem(DomainActions::suspendedMessage($domain));
        }
    }

    /**
     * The names to forward, relative to the domain. The one visitors are sent to is never among them: "example.com and
     * www, to www.example.com" means the domain itself only.
     *
     * @return list<string>
     *
     * @throws ClientAreaProblem
     */
    private function names(Domain $domain, string $name, string $target, bool $www): array
    {
        $name = self::name($domain, $name);
        $names = array_values(array_filter(
            $name === '@' && $www ? ['@', 'www'] : [$name],
            fn (string $name): bool => RecordText::fullName($name, $domain->name) !== ForwardTarget::host($target),
        ));

        if ($names === []) {
            throw new ClientAreaProblem(__(':name can’t be forwarded to itself.', ['name' => LocaleFormat::domain(RecordText::fullName($name, $domain->name))]));
        }

        return $names;
    }

    /**
     * Follows our own forwards from where the visitor would arrive: they mustn't lead back to where the visitor came
     * from.
     *
     * @throws ClientAreaProblem
     */
    private static function assertNoCircle(string $host, string $target): void
    {
        $next = ForwardTarget::host($target);

        for ($steps = 0; $steps < self::LONGEST_WAY; $steps++) {
            if ($next === $host) {
                break;
            }

            $forward = WebForward::query()->where('host', $next)->latest('id')->first();

            if ($forward === null) {
                return;
            }

            $next = ForwardTarget::host($forward->target);
        }

        throw new ClientAreaProblem(__('Visitors would go round in a circle: :target is itself forwarded, and leads back to :name.', [
            'target' => LocaleFormat::domain(ForwardTarget::host($target)),
            'name' => LocaleFormat::domain($host),
        ]));
    }

    /**
     * @return list<RecordDraft>
     */
    private static function records(DnsZone $zone): array
    {
        return array_values($zone->records()->orderBy('id')->get()->map(fn (DnsRecord $record): RecordDraft => RecordDraft::fromRecord($record))->all());
    }

    private function zone(Domain $domain): ?DnsZone
    {
        return DnsZone::query()->where('domain_id', $domain->id)->where('status', DnsZoneStatus::Active->value)->lockForUpdate()->first();
    }
}
