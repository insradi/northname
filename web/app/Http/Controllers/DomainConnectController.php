<?php

namespace App\Http\Controllers;

use App\Dns\DnsZones;
use App\Enums\DnsZoneStatus;
use App\Models\DnsZone;
use App\Models\DomainConnectTemplate;
use App\Support\Localization\LocaleFormat;
use Illuminate\Http\JsonResponse;

/**
 * Domain Connect's public API (P63), which services call after finding `_domainconnect` in a zone: a domain's
 * settings (where to send the customer, Northname's nameservers), and whether Northname supports a template. No
 * session and nothing about the customer: a zone's nameservers are public anyway. Anyone's browser may read it
 * (CORS), as Domain Connect expects.
 */
class DomainConnectController
{
    public function settings(string $domain): JsonResponse
    {
        $name = LocaleFormat::domainToAscii($domain);
        $hosted = $name !== null && DnsZone::query()->where('name', $name)->where('status', DnsZoneStatus::Active->value)->exists();

        if (! config()->boolean('northname.dns.domain_connect.enabled') || ! $hosted) {
            return $this->json(['error' => 'not_found'], 404);
        }

        return $this->json([
            'providerId' => config()->string('northname.dns.domain_connect.provider_id'),
            'providerName' => config()->string('northname.dns.domain_connect.provider_name'),
            'providerDisplayName' => config()->string('northname.dns.domain_connect.provider_name'),
            'urlSyncUX' => config()->string('northname.dns.domain_connect.sync_ux_url'),
            'urlAPI' => config()->string('northname.dns.domain_connect.api_url'),
            'width' => config()->integer('northname.dns.domain_connect.width'),
            'height' => config()->integer('northname.dns.domain_connect.height'),
            'urlControlPanel' => config()->string('northname.dns.domain_connect.control_panel_url'),
            'nameServers' => DnsZones::nameservers(),
        ]);
    }

    public function template(string $providerId, string $serviceId): JsonResponse
    {
        $template = DomainConnectTemplate::approved($providerId, $serviceId)?->toTemplate();

        if (! config()->boolean('northname.dns.domain_connect.enabled') || $template === null || $template->syncBlock) {
            return $this->json(['error' => 'not_found'], 404);
        }

        return $this->json(['version' => $template->version]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Access-Control-Allow-Origin' => '*'], JSON_UNESCAPED_SLASHES);
    }
}
