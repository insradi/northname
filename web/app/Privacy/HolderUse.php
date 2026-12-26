<?php

namespace App\Privacy;

use App\Enums\DomainStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Models\Contact;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Stringable;

/**
 * Whether a holder's details are still needed, and when they last were (P57): a domain still with Northname, an order not
 * finished yet, or a domain on its way to them (P66) needs them. By query, so soft-deleted rows count too.
 */
final class HolderUse
{
    /** Domains still with Northname, or on their way to it. */
    public const LIVE = [
        DomainStatus::PendingPayment, DomainStatus::Provisioning, DomainStatus::Active, DomainStatus::TransferPending,
        DomainStatus::Expired, DomainStatus::Redemption,
    ];

    /** Orders that may still register, renew or move a domain. */
    public const OPEN_ORDERS = [OrderStatus::PendingPayment, OrderStatus::Paid, OrderStatus::Provisioning];

    /**
     * @param  list<RegistryBackend>|null  $backends  Only domains and orders at these registries
     */
    public static function inUse(Contact $contact, ?array $backends = null): bool
    {
        return self::domains($contact, $backends)->whereIn('domains.status', self::values(self::LIVE))->exists()
            || self::orders($contact, $backends)->whereIn('orders.status', self::values(self::OPEN_ORDERS))->exists()
            || self::changes($contact, $backends)->whereIn('holder_changes.status', self::values(HolderChangeStatus::OPEN))->exists();
    }

    /**
     * The latest of: the contact's own last change, the day one of its domains left, its orders' last change, and the last
     * time a domain was to become theirs.
     *
     * @param  list<RegistryBackend>|null  $backends
     */
    public static function lastUsed(Contact $contact, ?array $backends = null): CarbonImmutable
    {
        $latest = null;

        foreach ([
            $contact->getAttribute('updated_at'),
            self::domains($contact, $backends)->max('domains.left_at'),
            self::orders($contact, $backends)->max('orders.updated_at'),
            self::changes($contact, $backends)->max('holder_changes.updated_at'),
        ] as $date) {
            if ($date === null) {
                continue;
            }

            $date = CarbonImmutable::parse(is_scalar($date) || $date instanceof Stringable ? (string) $date : 'now');
            $latest = $latest === null || $date->greaterThan($latest) ? $date : $latest;
        }

        return $latest ?? CarbonImmutable::now();
    }

    /**
     * @param  list<RegistryBackend>|null  $backends
     */
    private static function domains(Contact $contact, ?array $backends): Builder
    {
        return DB::table('domain_contacts')
            ->join('domains', 'domains.id', '=', 'domain_contacts.domain_id')
            ->where('domain_contacts.contact_id', $contact->id)
            ->when($backends !== null, fn (Builder $query) => $query
                ->join('tlds', 'tlds.id', '=', 'domains.tld_id')
                ->whereIn('tlds.backend', self::values($backends ?? [])));
    }

    /**
     * @param  list<RegistryBackend>|null  $backends
     */
    private static function orders(Contact $contact, ?array $backends): Builder
    {
        return DB::table('orders')
            ->where('orders.contact_id', $contact->id)
            ->when($backends !== null, fn (Builder $query) => $query->whereExists(fn (Builder $items) => $items
                ->select(DB::raw(1))
                ->from('order_items')
                ->join('tlds', 'tlds.id', '=', 'order_items.tld_id')
                ->whereColumn('order_items.order_id', 'orders.id')
                ->whereIn('tlds.backend', self::values($backends ?? []))));
    }

    /**
     * Domains that were to become this contact's.
     *
     * @param  list<RegistryBackend>|null  $backends
     */
    private static function changes(Contact $contact, ?array $backends): Builder
    {
        return DB::table('holder_changes')
            ->where('holder_changes.contact_id', $contact->id)
            ->when($backends !== null, fn (Builder $query) => $query
                ->join('domains', 'domains.id', '=', 'holder_changes.domain_id')
                ->join('tlds', 'tlds.id', '=', 'domains.tld_id')
                ->whereIn('tlds.backend', self::values($backends ?? [])));
    }

    /**
     * @param  list<BackedEnum>  $cases
     * @return list<string>
     */
    private static function values(array $cases): array
    {
        return array_map(fn (BackedEnum $case): string => (string) $case->value, $cases);
    }
}
