<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Reply;
use App\Api\Resources\ZoneResource;
use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHosting;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordInput;
use App\Enums\ApiErrorCode;
use App\Enums\DnsRecordType;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use Illuminate\Http\JsonResponse;

/**
 * The records of a zone through the customer API (P74). What is sent is read like the form on the DNS page (RecordInput), and
 * must go together with the rest of the zone (RecordRules).
 */
class RecordController
{
    public function __construct(private readonly DnsHosting $hosting) {}

    public function index(ApiCall $call, string $domain): JsonResponse
    {
        $zone = $call->zone($domain);
        $query = $zone->records()->orderBy('name')->orderBy('type')->orderBy('id');

        if (is_string($call->query['type'] ?? null)) {
            $query->where('type', $call->query['type']);
        }

        if (is_string($call->query['name'] ?? null)) {
            $query->where('name', $this->name($call->query['name'], $zone));
        }

        return Reply::page($call, $query, ZoneResource::record(...));
    }

    public function show(ApiCall $call, string $domain, string $record): JsonResponse
    {
        return Reply::with(ZoneResource::record($this->find($call->zone($domain), $record)));
    }

    public function store(ApiCall $call, string $domain): JsonResponse
    {
        $zone = $call->zone($domain);
        $draft = $this->draft($call, $zone);

        return Reply::with(ZoneResource::record(ApiProblem::translate(fn (): DnsRecord => $this->hosting->addRecord($zone, $call->user, $draft), ApiErrorCode::RecordConflict)), 201);
    }

    public function update(ApiCall $call, string $domain, string $record): JsonResponse
    {
        $zone = $call->zone($domain);
        $found = $this->find($zone, $record);
        $draft = $this->draft($call, $zone);

        return Reply::with(ZoneResource::record(ApiProblem::translate(fn (): DnsRecord => $this->hosting->updateRecord($found, $call->user, $draft), ApiErrorCode::RecordConflict)));
    }

    public function destroy(ApiCall $call, string $domain, string $record): JsonResponse
    {
        $found = $this->find($call->zone($domain), $record);
        $was = ZoneResource::record($found);
        ApiProblem::translate(fn () => $this->hosting->deleteRecord($found, $call->user));

        return Reply::with($was);
    }

    private function draft(ApiCall $call, DnsZone $zone): RecordDraft
    {
        $name = (string) $zone->getAttribute('name');
        $this->name($call->text('name'), $zone);

        try {
            return RecordInput::parse($name, $call->text('name'), DnsRecordType::from($call->text('type')), $call->text('value'), $call->whole('ttl', config()->integer('northname.dns.default_ttl')));
        } catch (ClientAreaProblem $problem) {
            throw ApiProblem::invalid(['value' => [$problem->getMessage()]]);
        }
    }

    private function name(string $typed, DnsZone $zone): string
    {
        try {
            return RecordInput::owner($typed, (string) $zone->getAttribute('name'));
        } catch (ClientAreaProblem $problem) {
            throw ApiProblem::invalid(['name' => [$problem->getMessage()]]);
        }
    }

    private function find(DnsZone $zone, string $id): DnsRecord
    {
        return (ctype_digit($id) ? $zone->records()->whereKey((int) $id)->first() : null)
            ?? throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such record in this zone.');
    }
}
