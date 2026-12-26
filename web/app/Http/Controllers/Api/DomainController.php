<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Reply;
use App\Api\Resources\ChangeResource;
use App\Api\Resources\DomainResource;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\ClientArea\NameserverInput;
use App\Enums\ApiErrorCode;
use App\Http\Controllers\AccountDomainController;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Registry\Data\DsData;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Domains through the customer API (P74). Every change goes through DomainActions, as on the domain's page: it is queued for the
 * registry, or held for the owners, and the answer says how to follow it.
 */
class DomainController
{
    public function __construct(private readonly DomainActions $actions) {}

    public function index(ApiCall $call): JsonResponse
    {
        $query = $call->account->domains()->with(DomainResource::relations())->orderBy('name');
        $status = $call->query['status'] ?? null;
        $search = $call->query['search'] ?? null;
        $before = $call->query['expires_before'] ?? null;

        if (is_string($status)) {
            $query->where('status', $status);
        } else {
            $query->whereIn('status', AccountDomainController::CURRENT);
        }

        if (is_string($search)) {
            $like = '%'.addcslashes(mb_strtolower($search), '\\%_').'%';
            $query->where(fn ($where) => $where->where('name', 'like', $like)->orWhere('unicode_name', 'like', $like));
        }

        if (is_string($before)) {
            $query->where('expires_at', '<', $before);
        }

        return Reply::page($call, $query, DomainResource::of(...));
    }

    public function show(ApiCall $call, string $domain): JsonResponse
    {
        return Reply::with(DomainResource::detail($call->domain($domain)));
    }

    public function changes(ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);
        $query = $found->registryOperations()->whereIn('type', array_keys(ChangeResource::OPERATIONS))->orderByDesc('id');

        return Reply::page($call, $query, fn (RegistryOperation $operation): array => ChangeResource::of($operation, $found));
    }

    public function change(ApiCall $call, string $domain, string $change): JsonResponse
    {
        $found = $call->domain($domain);
        $isId = Str::isUuid($change);
        $operation = $isId ? $found->registryOperations()->whereIn('type', array_keys(ChangeResource::OPERATIONS))->where('uuid', $change)->first() : null;

        if ($operation !== null) {
            return Reply::with(ChangeResource::of($operation, $found));
        }

        $held = $isId ? $found->delayedChanges()->where('uuid', $change)->first() : null;

        return $held === null
            ? throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such change to this domain.')
            : Reply::with(ChangeResource::held($held, $found));
    }

    public function nameservers(ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);
        $lines = [];

        foreach ($call->many('nameservers') as $nameserver) {
            $nameserver = is_array($nameserver) ? $nameserver : [];
            $lines[] = trim(implode(' ', [(string) ($nameserver['host'] ?? ''), ...array_map(strval(...), (array) ($nameserver['addresses'] ?? []))]));
        }

        try {
            $nameservers = NameserverInput::parse(implode("\n", $lines), $found, NameserverInput::most($found->tld()->firstOrFail()));
        } catch (ClientAreaProblem $problem) {
            throw ApiProblem::invalid(['nameservers' => [$problem->getMessage()]]);
        }

        return $this->asked($found, 'nameservers', fn () => $this->actions->setNameservers($found, $call->user, $nameservers));
    }

    public function addDs(ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);
        $type = $call->whole('digest_type');
        $length = AccountDomainController::DS_DIGESTS[$type === 4 ? 4 : 2][1];

        if (strlen($call->text('digest')) !== $length) {
            throw ApiProblem::invalid(['digest' => ["A digest of this type is {$length} hexadecimal characters long."]]);
        }

        $ds = new DsData($call->whole('key_tag'), $call->whole('algorithm'), $type, $call->text('digest'));

        return $this->asked($found, 'ds_added', fn () => $this->actions->addDs($found, $call->user, $ds));
    }

    public function removeDs(ApiCall $call, string $domain, string $record): JsonResponse
    {
        $found = $call->domain($domain);
        $ds = ctype_digit($record) ? $found->dsRecords()->whereKey((int) $record)->first() : null;

        if ($ds === null) {
            throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such DS record for this domain.');
        }

        return $this->asked($found, 'ds_removed', fn () => $this->actions->removeDs($found, $call->user, $ds));
    }

    public function lock(ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);
        $locked = $call->flag('locked');

        return $this->asked($found, $locked ? 'lock' : 'unlock', fn () => $this->actions->setLock($found, $call->user, $locked));
    }

    public function autoRenew(ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);
        $on = $call->flag('auto_renew');
        $same = (bool) $found->auto_renew === $on;
        ApiProblem::translate(fn () => $this->actions->setAutoRenew($found, $call->user, $on));

        return Reply::with(ChangeResource::settled($found, 'auto_renew', $same ? ChangeResource::UNCHANGED : ChangeResource::DONE));
    }

    public function privacy(ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);

        return $this->asked($found, 'privacy', fn () => $this->actions->setPrivacy($found, $call->user, $call->flag('hidden'), $call->flag('holder_agrees')));
    }

    public function askForTransferKey(ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);

        return $this->asked($found, 'transfer_key', fn () => $this->actions->requestTransferCode($found, $call->user));
    }

    public function transferKey(Request $request, ApiCall $call, string $domain): JsonResponse
    {
        $found = $call->domain($domain);

        return Reply::with([
            'domain' => $found->name,
            'transfer_key' => ApiProblem::translate(fn (): string => $this->actions->transferCodeForToken($found, $call->user, $call->token, $request->ip())),
        ]);
    }

    /**
     * On its way to the registry or held for the owners (202), or like that already (200).
     *
     * @param  Closure(): (RegistryOperation|DelayedChange)  $do
     */
    private function asked(Domain $domain, string $kind, Closure $do): JsonResponse
    {
        try {
            $change = ApiProblem::translate($do);
        } catch (ApiProblem $problem) {
            return $problem->reason === ApiErrorCode::NothingToChange
                ? Reply::with(ChangeResource::settled($domain, $kind, ChangeResource::UNCHANGED))
                : throw $problem;
        }

        return Reply::with($change instanceof DelayedChange ? ChangeResource::held($change, $domain) : ChangeResource::of($change->refresh(), $domain), 202);
    }
}
