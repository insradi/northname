{{--
    Who holds the domains (App\Livewire\Concerns\ChoosesHolder): one of the account's holders or a new one, with what the
    registries in question want to know.
--}}
<div class="stack">
<div class="field">
    <label for="contactChoice">{{ __('Holder') }}</label>
    <select id="contactChoice" wire:model.live="contactChoice">
        @foreach ($contacts as $id => $label)
            <option value="{{ $id }}">{{ $label }}</option>
        @endforeach
        <option value="new">{{ __('A new holder') }}</option>
    </select>
</div>

<fieldset class="field">
    <legend>{{ __('The holder is') }}</legend>
    <label class="choice"><input type="radio" wire:model.live="contact.type" value="person"> {{ __('a person') }}</label>
    <label class="choice"><input type="radio" wire:model.live="contact.type" value="organization"> {{ __('an organisation') }}</label>
    @error('contact.type') <p class="error">{{ $message }}</p> @enderror
</fieldset>

<div class="form-grid">
    @if (($contact['type'] ?? '') === 'organization')
        <x-storefront.field name="organization" :label="__('Organisation name')" autocomplete="organization" wide />
        <x-storefront.field name="registration_number" :label="__('Business ID')" />
        @if ($needsFi)
            <div class="field">
                <label for="contact-fi_holder_type">{{ __('Kind of organisation') }}</label>
                <select id="contact-fi_holder_type" wire:model="contact.fi_holder_type">
                    @foreach ($holderTypes as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                @error('contact.fi_holder_type') <p class="error">{{ $message }}</p> @enderror
            </div>
        @endif
    @endif

    <x-storefront.field name="first_name" :label="($contact['type'] ?? '') === 'organization' ? __('Contact person’s first name') : __('First name')" autocomplete="given-name" />
    <x-storefront.field name="last_name" :label="($contact['type'] ?? '') === 'organization' ? __('Contact person’s last name') : __('Last name')" autocomplete="family-name" />
    <x-storefront.field name="email" type="email" :label="__('Email')" autocomplete="email" />
    <x-storefront.field name="phone" type="tel" :label="__('Phone')" autocomplete="tel" :hint="__('With the country code, e.g. +358 40 123 4567.')" />
    <x-storefront.field name="address_line1" :label="__('Street address')" autocomplete="address-line1" wide />
    <x-storefront.field name="address_line2" :label="__('Address line 2 (optional)')" autocomplete="address-line2" wide />
    <x-storefront.field name="postal_code" :label="__('Postcode')" autocomplete="postal-code" />
    <x-storefront.field name="city" :label="__('City')" autocomplete="address-level2" />

    <div class="field">
        <label for="contact-country_code">{{ __('Country') }}</label>
        <select id="contact-country_code" wire:model.live="contact.country_code" autocomplete="country">
            @foreach ($countries as $code => $name)
                <option value="{{ $code }}">{{ $name }}</option>
            @endforeach
        </select>
        @error('contact.country_code') <p class="error">{{ $message }}</p> @enderror
    </div>

    @if ($needsFi && ($contact['type'] ?? '') === 'person')
        @if (($contact['country_code'] ?? '') === 'FI')
            <x-storefront.field name="fi_identity" :label="__('Personal identity code')" autocomplete="off"
                :hint="$identityOnFile ? __('Already on file. Leave empty to keep it.') : __('Traficom requires it for a .fi domain held by a person in Finland. It is not published.')" />
        @else
            <x-storefront.field name="fi_birth_date" type="date" :label="__('Date of birth')"
                :hint="__('Traficom requires it for a .fi domain held by a person outside Finland. It is not published.')" />
        @endif
    @endif
</div>
</div>
