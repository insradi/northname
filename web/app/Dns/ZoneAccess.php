<?php

namespace App\Dns;

use App\ClientArea\ClientAreaProblem;
use App\Enums\ApiErrorCode;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\User;
use App\Support\Localization\LocaleFormat;

/**
 * Who may change a zone on Northname DNS right now (P41, shared since P64): owners and technical members of the
 * domain's account, while the domain is active and the zone isn't being deleted. Records, templates and undoing from
 * the history all ask here.
 */
final class ZoneAccess
{
    /**
     * @throws ClientAreaProblem
     */
    public static function domain(Domain $domain, User $user): void
    {
        $role = $user->roleIn($domain->account()->firstOrFail());

        if ($role === null || ! $role->managesDomains()) {
            throw new ClientAreaProblem(__('Only the account’s owners and technical members can do this.'), ApiErrorCode::RoleForbidden);
        }

        if ($domain->status !== DomainStatus::Active) {
            throw new ClientAreaProblem(__(':domain can’t be changed while it is not active.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::DomainNotActive);
        }
    }

    /**
     * The zone's domain, when $user may change the zone now.
     *
     * @throws ClientAreaProblem
     */
    public static function zone(DnsZone $zone, User $user): Domain
    {
        $domain = $zone->domain()->first();

        if (! $domain instanceof Domain) {
            throw new ClientAreaProblem(__('This zone no longer belongs to a domain in the account.'), ApiErrorCode::NotFound);
        }

        self::domain($domain, $user);

        if ($zone->status === DnsZoneStatus::Deleting) {
            throw new ClientAreaProblem(__('The zone of :domain is being deleted.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::ZoneBeingDeleted);
        }

        return $domain;
    }
}
