<?php

namespace App\Livewire\Concerns;

use App\Checkout\ContactRules;
use App\Enums\ContactType;
use App\Enums\RegistryBackend;
use App\Models\Account;
use App\Models\Contact;
use App\Models\User;
use App\Privacy\HolderUse;
use App\Support\Brand;
use App\Support\Localization\Countries;
use Illuminate\Support\Facades\Auth;

/**
 * The form that says who holds a domain: one of the account's holders, or a new one. Checkout asks for it (P30), and so do
 * a move to another account and a change of holder (P66). The view is livewire/partials/holder.blade.php.
 */
trait ChoosesHolder
{
    /** A contact ID, or "new". */
    public string $contactChoice = 'new';

    /** @var array<string, string|null> */
    public array $contact = [];

    /** A Finnish identity code is already stored for the chosen contact (it is never sent back to the browser). */
    public bool $identityOnFile = false;

    abstract protected function holderAccount(): ?Account;

    public function updatedContactChoice(string $value): void
    {
        $contact = $value === 'new' ? null : $this->holderAccount()?->contacts()->own()->whereKey((int) $value)->first();
        $this->contactChoice = $contact === null ? 'new' : (string) $contact->id;
        $this->fillContact($contact);
        $this->resetErrorBag();
    }

    protected function startWithHolder(?Contact $contact): void
    {
        $this->contactChoice = $contact === null ? 'new' : (string) $contact->id;
        $this->fillContact($contact);
    }

    /**
     * The holder as the form has it, checked against the rules of every registry in question and saved. Null when something
     * is wrong; the fields then say what.
     *
     * @param  list<RegistryBackend>  $backends
     */
    protected function saveHolder(array $backends): ?Contact
    {
        $account = $this->holderAccount();

        if ($account === null) {
            return null;
        }

        $existing = $this->contactChoice === 'new' ? null : $account->contacts()->own()->whereKey((int) $this->contactChoice)->first();
        $registryData = $existing?->getAttribute('registry_data');
        $registryData = is_array($registryData) ? $registryData : [];
        $input = $this->contact;

        // A stored identity code is kept unless the customer types a new one.
        if (blank($input['fi_identity'] ?? null) && isset($registryData['fi_identity'])) {
            $input['fi_identity'] = (string) $registryData['fi_identity'];
        }

        $check = app(ContactRules::class)->check($input, $backends, $registryData);

        if ($check['errors'] !== []) {
            foreach ($check['errors'] as $field => $message) {
                $this->addError("contact.{$field}", $message);
            }

            return null;
        }

        // Somebody else's name written over a holder whose domains are with us is a new holder, not a correction.
        if ($existing !== null && ! (self::isAnother($existing, $check['attributes']) && HolderUse::inUse($existing))) {
            $existing->update($check['attributes']);

            return $existing;
        }

        $contact = $account->contacts()->create($check['attributes'] + ['is_default' => ! $account->contacts()->own()->exists()]);
        $this->contactChoice = (string) $contact->id;

        return $contact;
    }

    /**
     * What the form's view needs.
     *
     * @param  list<RegistryBackend>  $backends
     * @return array{needsFi: bool, contacts: array<int, string>, countries: array<string, string>, holderTypes: array<int, string>}
     */
    protected function holderForm(array $backends, string $locale): array
    {
        $choices = [];

        foreach ($this->holderAccount()?->contacts()->own()->orderBy('id')->get() ?? [] as $contact) {
            $choices[$contact->id] = $contact->displayName().', '.$contact->city;
        }

        return [
            'needsFi' => in_array(RegistryBackend::FiEpp, $backends, true),
            'contacts' => $choices,
            'countries' => Countries::options($locale),
            'holderTypes' => ContactRules::holderTypes(),
        ];
    }

    private function fillContact(?Contact $contact): void
    {
        $user = Auth::user();
        $registryData = $contact?->getAttribute('registry_data');
        $registryData = is_array($registryData) ? $registryData : [];
        $type = $contact?->getAttribute('type');

        $this->contact = [
            'type' => $type instanceof ContactType ? $type->value : ContactType::Person->value,
            'first_name' => $contact?->first_name,
            'last_name' => $contact?->last_name,
            'organization' => $contact?->organization,
            'registration_number' => $contact?->registration_number,
            'email' => $contact === null ? ($user instanceof User ? $user->email : null) : $contact->email,
            'phone' => $contact?->phone,
            'address_line1' => $contact?->address_line1,
            'address_line2' => $contact?->address_line2,
            'city' => $contact?->city,
            'postal_code' => $contact?->postal_code,
            'state' => $contact?->state,
            'country_code' => $contact === null ? Brand::country() : $contact->country_code,
            'fi_identity' => null,
            'fi_birth_date' => isset($registryData['fi_birth_date']) ? (string) $registryData['fi_birth_date'] : null,
            'fi_holder_type' => isset($registryData['fi_holder_type']) ? (string) $registryData['fi_holder_type'] : '1',
        ];
        $this->identityOnFile = isset($registryData['fi_identity']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function isAnother(Contact $contact, array $attributes): bool
    {
        $before = $contact->getAttribute('registry_data');
        $after = $attributes['registry_data'] ?? null;
        $identity = fn (mixed $data): array => [is_array($data) ? ($data['fi_identity'] ?? null) : null, is_array($data) ? ($data['fi_birth_date'] ?? null) : null];

        // An identity code or birth date that was missing until now belongs to the same person.
        $known = array_filter($identity($before));
        $sameIdentity = $known === [] || array_filter($identity($after)) === $known;

        foreach (['type', 'first_name', 'last_name', 'organization', 'registration_number'] as $field) {
            if ($contact->getAttribute($field) != ($attributes[$field] ?? null)) {
                return true;
            }
        }

        return ! $sameIdentity;
    }
}
