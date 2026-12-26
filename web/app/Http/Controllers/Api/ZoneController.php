<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Reply;
use App\Api\Resources\ZoneResource;
use App\Dns\DnsHistory;
use App\Dns\DnsHosting;
use App\Dns\Templates\Template;
use App\Dns\Templates\TemplateApplier;
use App\Dns\Templates\TemplateLibrary;
use App\Enums\ApiErrorCode;
use App\Enums\DnsZoneStatus;
use App\Models\DnsZone;
use App\Models\DnsZoneChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * DNS zones through the customer API (P74): hosting, DNSSEC, templates and history, by the services the client area uses.
 */
class ZoneController
{
    public function __construct(
        private readonly DnsHosting $hosting,
        private readonly TemplateLibrary $library,
        private readonly TemplateApplier $applier,
        private readonly DnsHistory $history,
    ) {}

    public function index(ApiCall $call): JsonResponse
    {
        return Reply::page($call, DnsZone::query()->where('account_id', $call->account->id)->with('domain')->withCount('records')->orderBy('name'), ZoneResource::of(...));
    }

    public function show(ApiCall $call, string $domain): JsonResponse
    {
        return Reply::with(ZoneResource::of($call->zone($domain)));
    }

    public function store(ApiCall $call): JsonResponse
    {
        $domain = $call->domain($call->text('domain'), 'domain');
        $isNew = ! $domain->dnsZone()->exists();
        $zone = ApiProblem::translate(fn (): DnsZone => $this->hosting->host($domain, $call->user));

        return Reply::with(ZoneResource::of($zone->refresh()), $isNew ? 201 : 200);
    }

    public function destroy(ApiCall $call, string $domain): JsonResponse
    {
        $zone = $call->zone($domain);
        ApiProblem::translate(fn () => $this->hosting->deleteZone($zone, $call->user), ApiErrorCode::ZoneInUse);
        $zone->setAttribute('status', DnsZoneStatus::Deleting);

        return Reply::with(ZoneResource::of($zone), 202);
    }

    public function dnssec(ApiCall $call, string $domain): JsonResponse
    {
        $zone = $call->zone($domain);

        try {
            ApiProblem::translate(fn () => $call->flag('on') ? $this->hosting->turnOnDnssec($zone, $call->user) : $this->hosting->turnOffDnssec($zone, $call->user));
        } catch (ApiProblem $problem) {
            return $problem->reason === ApiErrorCode::NothingToChange ? Reply::with(ZoneResource::of($zone)) : throw $problem;
        }

        return Reply::with(ZoneResource::of($zone->refresh()), 202);
    }

    public function templates(): JsonResponse
    {
        return Reply::with(array_map(ZoneResource::template(...), array_values($this->library->all())));
    }

    public function template(string $template): JsonResponse
    {
        return Reply::with(ZoneResource::template($this->find($template)));
    }

    public function applyTemplate(ApiCall $call, string $domain, string $template): JsonResponse
    {
        $zone = $call->zone($domain);
        $found = $this->find($template);
        $values = [];

        foreach ((array) ($call->input['values'] ?? []) as $name => $value) {
            if (! isset($found->variables[$name])) {
                throw ApiProblem::invalid(["values.{$name}" => ['The template has no such variable.']]);
            }

            $values[(string) $name] = (string) $value;
        }

        return ApiProblem::translate(function () use ($call, $zone, $found, $values): JsonResponse {
            $plan = $this->applier->plan($zone, $found, $call->text('host'), $values);

            if ($call->flag('preview')) {
                $this->hosting->guardZone($zone, $call->user);

                return Reply::with(ZoneResource::result($plan, null));
            }

            $expected = $call->text('fingerprint');
            $application = $this->applier->apply($zone, $call->user, $found, $call->text('host'), $values, null, $expected === '' ? $plan->fingerprint() : $expected);

            return Reply::with(ZoneResource::result($plan, $application->change()->first()));
        }, ApiErrorCode::RecordConflict);
    }

    public function history(ApiCall $call, string $domain): JsonResponse
    {
        $since = now()->subMonths(config()->integer('northname.dns.history_months'));

        return Reply::page($call, $call->zone($domain)->changes()->where('created_at', '>=', $since)->with(['user', 'undoes']), ZoneResource::change(...));
    }

    public function undo(ApiCall $call, string $domain, string $change): JsonResponse
    {
        $zone = $call->zone($domain);
        $found = Str::isUuid($change) ? $zone->changes()->where('uuid', $change)->first() : null;

        if ($found === null) {
            throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such change to this zone.');
        }

        return Reply::with(ZoneResource::change(ApiProblem::translate(fn (): DnsZoneChange => $this->history->undo($found, $call->user), ApiErrorCode::CannotUndo)->refresh()));
    }

    private function find(string $template): Template
    {
        return $this->library->find($template) ?? throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such template.');
    }
}
