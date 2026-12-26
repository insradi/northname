<?php

namespace App\Dns\DomainConnect;

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHosting;
use App\Dns\Templates\Template;
use App\Enums\DnsZoneStatus;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\DomainConnectTemplate;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use Illuminate\Http\Request;

/**
 * Checks a service's Domain Connect link (P63) before the customer is shown anything, in this order: the template is
 * one staff approved; the link is signed with the service's key when the template says it must be; the address to
 * send the customer back to is one the template allows (any address, once signed); and the domain is in one of the
 * customer's accounts, on Northname DNS, and theirs to change. Anything wrong stops here, and nothing is changed.
 */
class SyncRequests
{
    /** Parameters Domain Connect itself defines; every other one is a template variable. */
    public const PARAMETERS = ['domain', 'host', 'redirect_uri', 'state', 'groupId', 'sig', 'key', 'providerName', 'serviceName'];

    public function __construct(
        private readonly SignatureVerifier $signatures,
        private readonly DnsHosting $hosting,
    ) {}

    /**
     * @throws DomainConnectProblem
     */
    public function parse(Request $request, User $user, string $providerId, string $serviceId): SyncRequest
    {
        $template = DomainConnectTemplate::approved($providerId, $serviceId)?->toTemplate();

        if (! config()->boolean('northname.dns.domain_connect.enabled') || $template === null || $template->syncBlock) {
            throw new DomainConnectProblem(__(':brand doesn’t support this service’s Domain Connect template, so nothing was changed. You can add the records it needs by hand on the DNS page.'));
        }

        $query = self::query($request);
        $service = ['service' => $template->serviceName];
        $signed = false;

        if ($template->syncPubKeyDomain !== null) {
            $raw = $request->server('QUERY_STRING');
            $signed = isset($query['sig'], $query['key'])
                && $this->signatures->verify(is_string($raw) ? $raw : '', $query['sig'], $query['key'], $template->syncPubKeyDomain);

            if (! $signed) {
                throw new DomainConnectProblem(__('The link from :service isn’t signed as it should be, so it can’t be trusted and nothing was changed. Start again at :service.', $service));
            }
        }

        $state = ($query['state'] ?? '') === '' ? null : $query['state'];
        $redirect = ($query['redirect_uri'] ?? '') === '' ? null : $query['redirect_uri'];

        if ($redirect !== null && ! $this->mayReturnTo($redirect, $template, $signed)) {
            throw new DomainConnectProblem(__('The link from :service would send you on to an address the service hasn’t registered, so it was stopped and nothing was changed.', $service));
        }

        $back = fn (string $error, string $description): ?string => $redirect === null ? null : SyncRequest::withParameters($redirect, [
            'error' => $error,
            'error_description' => $description,
            'state' => $state,
        ]);

        $name = LocaleFormat::domainToAscii($query['domain'] ?? '');
        $domain = $name === null ? null : Domain::query()->where('name', $name)->whereIn('account_id', $user->accounts()->pluck('accounts.id'))->first();

        if (! $domain instanceof Domain) {
            throw new DomainConnectProblem(__(':domain isn’t in your :brand accounts. Sign in as someone in the account that holds it.', [
                'domain' => LocaleFormat::domain($name ?? ($query['domain'] ?? '')),
            ]), $back('access_denied', 'domain_not_found'));
        }

        $zone = $domain->dnsZone()->first();

        if (! $zone instanceof DnsZone || $zone->status !== DnsZoneStatus::Active) {
            throw new DomainConnectProblem(__(':domain doesn’t use :brand DNS, so :service can’t set up its records here.', [
                'domain' => LocaleFormat::domain($domain->name),
                'service' => $template->serviceName,
            ]), $back('invalid_request', 'zone_not_hosted'));
        }

        try {
            $this->hosting->guardZone($zone, $user);
        } catch (ClientAreaProblem $problem) {
            throw new DomainConnectProblem($problem->getMessage(), $back('access_denied', 'not_allowed'));
        }

        $groups = null;

        if (($query['groupId'] ?? '') !== '') {
            $groups = array_values(array_filter(array_map(trim(...), explode(',', $query['groupId'])), fn (string $group): bool => $group !== ''));
        }

        return new SyncRequest(
            $template,
            $domain,
            $zone,
            trim($query['host'] ?? ''),
            array_diff_key($query, array_flip(self::PARAMETERS)),
            $groups,
            $redirect,
            $state,
            $signed,
        );
    }

    /**
     * The link's parameters, decoded; anything that isn't a single value is left out.
     *
     * @return array<string, string>
     */
    private static function query(Request $request): array
    {
        $query = [];

        foreach ($request->query() as $name => $value) {
            if (is_string($value)) {
                $query[(string) $name] = $value;
            }
        }

        return $query;
    }

    /**
     * Unless the link is signed, only the domains in the template's syncRedirectDomain (and names below them) may be
     * returned to. Always an https address.
     */
    private function mayReturnTo(string $url, Template $template, bool $signed): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if ($signed) {
            return true;
        }

        $host = strtolower($parts['host']);

        foreach (explode(',', (string) $template->syncRedirectDomain) as $allowed) {
            $allowed = strtolower(trim($allowed));

            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return true;
            }
        }

        return false;
    }
}
