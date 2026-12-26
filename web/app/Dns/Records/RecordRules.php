<?php

namespace App\Dns\Records;

use App\ClientArea\ClientAreaProblem;
use App\Enums\ApiErrorCode;
use App\Enums\DnsRecordType;
use App\Forwarding\BoxRecords;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Collection;

/**
 * What a new or changed record must agree with in its zone (P41), so a zone is never published in a state DNS can't
 * serve or that breaks email:
 *
 * - a CNAME record is alone at its name, and never two of them;
 * - a name delegated with NS records keeps its records at the other nameservers (only A and AAAA glue below it);
 * - "0 ." (no email, RFC 7505) is the only MX record at its name;
 * - one SPF record per name, since two make every SPF check fail;
 * - a name whose visitors are sent elsewhere (P61) has no address of its own;
 * - no duplicates, and at most `northname.dns.max_records` records.
 *
 * Templates (P63) check the zone they would leave behind with the same rules (`assertFits`).
 */
final class RecordRules
{
    /**
     * @throws ClientAreaProblem
     */
    public static function check(DnsZone $zone, RecordDraft $draft, ?DnsRecord $replacing = null): void
    {
        $others = [];

        foreach ($zone->records()->get() as $record) {
            if ($replacing === null || $record->id !== $replacing->id) {
                $others[] = RecordDraft::fromRecord($record);
            }
        }

        if ($replacing === null) {
            self::assertRoom(count($others) + 1);
        }

        self::assertFits($others, $draft, $zone->name, BoxRecords::forwarded($zone));
    }

    /**
     * @throws ClientAreaProblem
     */
    public static function assertRoom(int $records): void
    {
        $max = config()->integer('northname.dns.max_records');

        if ($records > $max) {
            throw new ClientAreaProblem(__('A zone can hold at most :count records.', ['count' => $max]), ApiErrorCode::TooManyRecords);
        }
    }

    /**
     * Whether $draft can sit beside $others (the rest of the zone).
     *
     * @param  list<RecordDraft>  $others
     * @param  list<string>  $forwarded  The zone's names with web forwarding (BoxRecords::forwarded)
     *
     * @throws ClientAreaProblem
     */
    public static function assertFits(array $others, RecordDraft $draft, string $zone, array $forwarded = []): void
    {
        $records = collect($others);
        $name = LocaleFormat::domain(RecordText::fullName($draft->name, $zone));

        if ($records->contains(fn (RecordDraft $record): bool => $record->sameAs($draft))) {
            throw new ClientAreaProblem(__('That record is already in the zone.'));
        }

        self::forwarding($forwarded, $draft, $zone);
        $here = $records->filter(fn (RecordDraft $record): bool => $record->name === $draft->name);

        if ($draft->type === DnsRecordType::CNAME && $here->isNotEmpty()) {
            throw new ClientAreaProblem(__(':name already has other records, so it can’t have a CNAME record as well.', ['name' => $name]));
        }

        if ($draft->type !== DnsRecordType::CNAME && $here->contains(fn (RecordDraft $record): bool => $record->type === DnsRecordType::CNAME)) {
            throw new ClientAreaProblem(__(':name has a CNAME record, so it can’t have other records. Remove the CNAME record first.', ['name' => $name]));
        }

        self::delegation($records, $draft, $name);

        if ($draft->type === DnsRecordType::MX) {
            self::mail($here, $draft);
        }

        if ($draft->type === DnsRecordType::TXT && self::isSpf($draft->content)
            && $here->contains(fn (RecordDraft $record): bool => $record->type === DnsRecordType::TXT && self::isSpf($record->content))) {
            throw new ClientAreaProblem(__(':name already has an SPF record. Change that one instead: a name can have only one.', ['name' => $name]));
        }
    }

    public static function isSpf(string $content): bool
    {
        return preg_match('/^v=spf1(\s|$)/i', RecordText::decodeTxt($content)) === 1;
    }

    /**
     * A forwarded name leads to the service box: a record that leads it anywhere else would split its visitors.
     *
     * @param  list<string>  $forwarded
     *
     * @throws ClientAreaProblem
     */
    private static function forwarding(array $forwarded, RecordDraft $draft, string $zone): void
    {
        if (! in_array($draft->type, [DnsRecordType::A, DnsRecordType::AAAA, DnsRecordType::CNAME, DnsRecordType::NS], true)) {
            return;
        }

        foreach ($forwarded as $name) {
            if ($name === $draft->name || ($draft->type === DnsRecordType::NS && self::below($name, $draft->name))) {
                throw new ClientAreaProblem(__('The visitors of :name are sent to another address. Switch web forwarding off for it first.', [
                    'name' => LocaleFormat::domain(RecordText::fullName($name, $zone)),
                ]));
            }
        }
    }

    /**
     * @param  Collection<int, RecordDraft>  $records
     *
     * @throws ClientAreaProblem
     */
    private static function delegation(Collection $records, RecordDraft $draft, string $name): void
    {
        $glue = [DnsRecordType::A, DnsRecordType::AAAA];

        if ($draft->type === DnsRecordType::NS) {
            $hidden = $records->contains(fn (RecordDraft $record): bool => $record->type !== DnsRecordType::NS
                && ($record->name === $draft->name || (self::below($record->name, $draft->name) && ! in_array($record->type, $glue, true))));

            if ($hidden) {
                throw new ClientAreaProblem(__('Handing :name to other nameservers would hide the records it already has here. Remove them first.', ['name' => $name]));
            }

            return;
        }

        $delegations = $records->filter(fn (RecordDraft $record): bool => $record->type === DnsRecordType::NS)
            ->map(fn (RecordDraft $record): string => $record->name)
            ->unique();

        foreach ($delegations as $delegated) {
            if ($draft->name === $delegated || (self::below($draft->name, $delegated) && ! in_array($draft->type, $glue, true))) {
                throw new ClientAreaProblem(__(':name is handed to other nameservers, so its records belong there.', ['name' => $name]));
            }
        }
    }

    /**
     * @param  Collection<int, RecordDraft>  $here
     *
     * @throws ClientAreaProblem
     */
    private static function mail(Collection $here, RecordDraft $draft): void
    {
        $mx = $here->filter(fn (RecordDraft $record): bool => $record->type === DnsRecordType::MX);

        if ($draft->content === '0 .' && $mx->isNotEmpty()) {
            throw new ClientAreaProblem(__('Remove the other MX records before saying the domain receives no email.'));
        }

        if ($draft->content !== '0 .' && $mx->contains(fn (RecordDraft $record): bool => $record->content === '0 .')) {
            throw new ClientAreaProblem(__('The zone has a record saying the domain receives no email (MX 0 .). Remove it before adding a mail server.'));
        }
    }

    /**
     * Whether $name is strictly below $parent ("a.shop" is below "shop").
     */
    private static function below(string $name, string $parent): bool
    {
        return $parent !== '@' && str_ends_with($name, '.'.$parent);
    }
}
