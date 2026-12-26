<?php

namespace App\ClientArea;

use App\Checkout\ContactRules;
use App\Enums\ApiErrorCode;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\Contact;
use App\Models\DataConfirmation;
use App\Models\Domain;
use App\Models\User;
use App\Registry\Pipeline\OperationQueue;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The holder details the registries have (P53): who holds each of an account's domains, correcting them (the law has
 * registrars keep them current: Act 917/2014 § 170, M68 § 3.4, ICANN's RAA 3.7.7.1), and confirming they are right.
 * Owners correct the address and phone themselves; staff correct the name, email address or country of the same holder
 * on request. A different person or organisation is a change of holder (docs/runbooks/holder-requests.md).
 */
class HolderDetails
{
    /** What customers correct themselves. */
    public const CORRECTABLE = ['phone', 'address_line1', 'address_line2', 'city', 'postal_code', 'state'];

    /** What staff correct for the same holder. The type, business ID and identity data would make another holder. */
    public const STAFF_CORRECTABLE = ['first_name', 'last_name', 'organization', 'email', 'country_code', ...self::CORRECTABLE];

    /** Domains whose holder details still matter at the registry. */
    private const LIVE = [DomainStatus::Active, DomainStatus::Expired, DomainStatus::Redemption];

    public function __construct(
        private readonly ContactRules $rules,
        private readonly OperationQueue $operations,
        private readonly DomainActions $actions,
        private readonly HolderEmails $emails,
    ) {}

    /**
     * The holders of the account's live domains, each with the domains they hold, by name.
     *
     * @return Collection<int, array{contact: Contact, domains: list<Domain>}>
     */
    public function holders(Account $account): Collection
    {
        $domains = $account->domains()
            ->whereIn('status', array_map(fn (DomainStatus $status): string => $status->value, self::LIVE))
            ->with(['tld', 'contacts' => fn ($query) => $query->wherePivot('role', DomainContactRole::Registrant->value)])
            ->orderBy('name')
            ->get();

        $rows = [];

        foreach ($domains as $domain) {
            foreach ($domain->contacts as $contact) {
                $rows[$contact->id] ??= ['contact' => $contact, 'domains' => []];
                $rows[$contact->id]['domains'][] = $domain;
            }
        }

        /** @var Collection<int, array{contact: Contact, domains: list<Domain>}> $holders */
        $holders = collect(array_values($rows));

        return $holders;
    }

    /**
     * An owner corrects a holder's address or phone, which goes to the registries of every domain they hold. Returns
     * how many domains get the update.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ClientAreaProblem
     * @throws ValidationException with the error bag `holder`
     */
    public function correct(Contact $contact, Account $account, User $user, array $input): int
    {
        if (! ($user->roleIn($account)?->managesTeam() ?? false)) {
            throw new ClientAreaProblem(__('Only the account’s owners can do this.'), ApiErrorCode::RoleForbidden);
        }

        return $this->change($contact, $account, $user, $input, self::CORRECTABLE, null);
    }

    /**
     * Staff correct what customers can't themselves, on the holder's request: the name, the email address or the
     * country of the same holder. The owners and technical members hear of it through P49's alert when the registries
     * have it, and a new email address for .fi or .ax gets a confirmation link (M68 § 3.4).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ClientAreaProblem
     * @throws ValidationException with the error bag `holder`
     */
    public function correctByStaff(Contact $contact, User $staff, array $input, string $reason): int
    {
        return $this->change($contact, $contact->account()->firstOrFail(), $staff, $input, self::STAFF_CORRECTABLE, $reason);
    }

    /**
     * The account's holder details are right: from the client area (a signed-in owner) or through the yearly email's
     * link, where a holder may confirm only their own details ($only).
     */
    public function confirm(Account $account, ?User $user, ?DataConfirmation $request = null, ?Contact $only = null): void
    {
        $request ??= DataConfirmation::query()->where('account_id', $account->id)->whereNull('confirmed_at')->latest('id')->first();
        $contacts = $only !== null
            ? collect([$only])
            : $this->holders($account)->map(fn (array $row): Contact => $row['contact']);

        DB::transaction(function () use ($account, $user, $request, $only, $contacts): void {
            foreach ($contacts as $contact) {
                // Opening the link sent to a holder's own address shows the address works (M68 § 3.4). Not a change
                // of the details, so updated_at stays (DynadotContacts sends a contact again when it moves).
                Contact::withoutTimestamps(fn () => $contact->update(array_filter([
                    'details_confirmed_at' => now(),
                    'email_verified_at' => $only !== null ? ($contact->email_verified_at ?? now()) : null,
                ])));
            }

            if ($request !== null && $request->confirmed_at === null && $only === null) {
                $request->update(['confirmed_at' => now(), 'confirmed_by' => $user?->id]);
            }

            if ($request !== null && $only !== null && $request->confirmed_at === null) {
                $request->update(['confirmed_email' => $only->email]);
            }

            Audit::record('contact.details_confirmed', $user, array_filter([
                'contacts' => $contacts->pluck('id')->all(),
                'request' => $request?->uuid,
                'by_holder' => $only !== null ? true : null,
            ]), $account->id);
        });
    }

    /**
     * Checks the corrected contact against every registry its domains are at, saves what changed and sends it to them.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $fields  What may change
     * @param  ?string  $reason  Staff's note on the request; null when the customer corrects
     */
    private function change(Contact $contact, Account $account, User $actor, array $input, array $fields, ?string $reason): int
    {
        $row = $this->holders($account)->first(fn (array $row): bool => $row['contact']->id === $contact->id);

        if ($row === null) {
            throw new ClientAreaProblem(__('This contact holds none of the account’s domains.'));
        }

        foreach ($row['domains'] as $domain) {
            if ($domain->isSuspended()) {
                throw new ClientAreaProblem(DomainActions::suspendedMessage($domain), ApiErrorCode::DomainSuspended);
            }
        }

        $registryData = $contact->getAttribute('registry_data');
        $registryData = is_array($registryData) ? $registryData : [];
        $backends = array_values(array_unique(array_map(fn (Domain $domain): RegistryBackend => $domain->tld->backend, $row['domains']), SORT_REGULAR));
        $check = $this->rules->check([
            ...$contact->only(self::STAFF_CORRECTABLE),
            'type' => $contact->type->value,
            'registration_number' => $contact->registration_number,
            'fi_identity' => $registryData['fi_identity'] ?? null,
            'fi_birth_date' => $registryData['fi_birth_date'] ?? null,
            'fi_holder_type' => $registryData['fi_holder_type'] ?? null,
            ...array_intersect_key($input, array_flip($fields)),
        ], $backends, $registryData);

        $errors = array_intersect_key($check['errors'], array_flip($fields));

        if ($errors !== []) {
            throw ValidationException::withMessages($errors)->errorBag('holder');
        }

        if ($check['errors'] !== []) {
            throw new ClientAreaProblem($reason === null
                ? __('Some of the details on file need our help to check. Contact us to correct them.')
                : 'The registries need more than this change: '.implode(' ', $check['errors']));
        }

        $changes = array_filter(
            array_intersect_key($check['attributes'], array_flip($fields)),
            fn (mixed $value, string $field): bool => $value !== $contact->getAttribute($field),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($changes === []) {
            return 0;
        }

        $newEmail = array_key_exists('email', $changes);

        $queued = DB::transaction(function () use ($contact, $account, $actor, $changes, $row, $reason, $newEmail): int {
            // A new address hasn't been shown to work yet.
            $contact->update($changes + ['details_confirmed_at' => now()] + ($newEmail ? ['email_verified_at' => null] : []));
            $queued = 0;

            foreach ($row['domains'] as $domain) {
                // A contact update already on its way sends the details as they are when it runs.
                if (! $this->actions->pending($domain, [RegistryOperationType::SetContacts])) {
                    $this->operations->queue($domain->tld->backend, RegistryOperationType::SetContacts, [], $domain);
                }

                $queued++;
            }

            Audit::record('contact.corrected', $actor, array_filter([
                'contact' => $contact->id,
                'fields' => array_keys($changes),
                'domains' => $queued,
                'by_staff' => $reason !== null ? true : null,
                'reason' => $reason,
            ]), $account->id);

            return $queued;
        });

        $national = array_filter($row['domains'], fn (Domain $domain): bool => in_array($domain->tld->backend, [RegistryBackend::FiEpp, RegistryBackend::AxManual], true));

        if ($newEmail && $national !== []) {
            $this->emails->send($contact, $account->firstOwner()?->preferredLocale() ?? config()->string('app.locale'), $actor);
        }

        return $queued;
    }
}
