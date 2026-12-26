<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Reply;
use App\Api\Resources\ContactResource;
use App\Checkout\ContactRules;
use App\ClientArea\HolderDetails;
use App\Enums\ApiErrorCode;
use App\Enums\RegistryBackend;
use App\Models\Contact;
use App\Models\Tld;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;

/**
 * Holders through the customer API (P74): the same rules as the forms (ContactRules), and corrections that go to the registries
 * (HolderDetails).
 */
class ContactController
{
    public function __construct(
        private readonly ContactRules $rules,
        private readonly HolderDetails $details,
    ) {}

    public function index(ApiCall $call): JsonResponse
    {
        return Reply::page($call, $call->account->contacts()->own()->orderBy('id'), ContactResource::of(...));
    }

    public function show(ApiCall $call, string $contact): JsonResponse
    {
        return Reply::with(ContactResource::of($this->find($call, $contact)));
    }

    public function store(ApiCall $call): JsonResponse
    {
        $backends = [];

        foreach ($call->texts('endings') as $index => $ending) {
            $tld = Tld::query()->where('name', mb_strtolower(ltrim($ending, '.')))->where('is_active', true)->first();
            $backends[] = $tld === null ? throw ApiProblem::invalid(["endings.{$index}" => ['We don’t sell this ending.']]) : $tld->backend;
        }

        // Whoever sends what only .fi asks for means .fi.
        if (array_intersect(['fi_identity', 'fi_birth_date', 'fi_holder_type'], array_keys($call->input)) !== []) {
            $backends[] = RegistryBackend::FiEpp;
        }

        $check = $this->rules->check($call->input, array_values(array_unique($backends, SORT_REGULAR)));

        if ($check['errors'] !== []) {
            throw ApiProblem::invalid(array_map(fn (string $problem): array => [$problem], $check['errors']));
        }

        $contact = $call->account->contacts()->create($check['attributes'] + ['is_default' => ! $call->account->contacts()->own()->exists()]);
        Audit::record('contact.created', $call->user, ['contact' => $contact->id], $call->account->id);

        return Reply::with(ContactResource::of($contact), 201);
    }

    public function update(ApiCall $call, string $contact): JsonResponse
    {
        $found = $this->find($call, $contact);

        if (! $call->role->managesTeam()) {
            throw new ApiProblem(ApiErrorCode::RoleForbidden, 'Only the account’s owners can do this.');
        }

        if ($this->details->holders($call->account)->contains(fn (array $row): bool => $row['contact']->id === $found->id)) {
            ApiProblem::translate(fn (): int => $this->details->correct($found, $call->account, $call->user, $call->input));

            return Reply::with(ContactResource::of($found->refresh()));
        }

        return Reply::with(ContactResource::of($this->correctUnused($call, $found)));
    }

    /**
     * One that holds no domain yet: no registry has to hear of it.
     */
    private function correctUnused(ApiCall $call, Contact $contact): Contact
    {
        $data = $contact->getAttribute('registry_data');
        $check = $this->rules->check([
            ...$contact->only(HolderDetails::STAFF_CORRECTABLE),
            'type' => $contact->type->value,
            'registration_number' => $contact->registration_number,
            ...$call->input,
        ], [], is_array($data) ? $data : []);
        $errors = array_intersect_key($check['errors'], array_flip(HolderDetails::CORRECTABLE));

        if ($errors !== []) {
            throw ApiProblem::invalid(array_map(fn (string $problem): array => [$problem], $errors));
        }

        $contact->update(array_intersect_key($check['attributes'], array_intersect_key(array_flip(HolderDetails::CORRECTABLE), $call->input)));
        Audit::record('contact.corrected', $call->user, ['contact' => $contact->id, 'fields' => array_keys($call->input), 'domains' => 0], $call->account->id);

        return $contact;
    }

    private function find(ApiCall $call, string $id): Contact
    {
        return (ctype_digit($id) ? $call->account->contacts()->whereKey((int) $id)->first() : null)
            ?? throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such contact in this account.');
    }
}
