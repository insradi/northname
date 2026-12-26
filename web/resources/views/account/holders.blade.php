@extends('layouts.account')

{{--
    Account → Holder details (P53): what the registries have, corrected and confirmed by the account's owners. Only
    PHP blocks here, never the one-line form: Blade would read from a one-liner to the end of the next block.
--}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
@endphp

@section('page-title', __('Holder details'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'holders'])
@endsection

@section('page')
    <p class="intro">{{ __('The registries record who holds each domain. Keep these details right: the law and the registries require it, and important notices go to the email address.') }}</p>

    @if ($errors->getBag('holder')->has('confirm'))
        <p class="problem" role="alert">{{ $errors->getBag('holder')->first('confirm') }}</p>
    @endif

    @forelse ($holders as $row)
        @php
            $contact = $row['contact'];
            $bag = 'holder'.$contact->id;
            $mine = (string) old('contact_id') === (string) $contact->id;
            $value = fn (string $field): ?string => $mine ? old($field) : $contact->getAttribute($field);
        @endphp
        <section class="panel" aria-labelledby="holder-{{ $contact->id }}">
            <h2 id="holder-{{ $contact->id }}">{{ $contact->organization ?: trim($contact->first_name.' '.$contact->last_name) }}</h2>

            @if ($errors->getBag($bag)->has('holder'))
                <p class="problem" role="alert">{{ $errors->getBag($bag)->first('holder') }}</p>
            @endif

            <dl class="whois">
                <dt>{{ __('Name') }}</dt>
                <dd>{{ trim($contact->first_name.' '.$contact->last_name) }}</dd>
                @if ($contact->organization)
                    <dt>{{ __('Organisation') }}</dt>
                    <dd>{{ $contact->organization }}</dd>
                @endif
                <dt>{{ __('Email') }}</dt>
                <dd>{{ $contact->email }}@if ($contact->email_verified_at) · {{ __('confirmed to work') }}@endif</dd>
                <dt>{{ __('Phone') }}</dt>
                <dd>{{ $contact->phone }}</dd>
                <dt>{{ __('Address') }}</dt>
                <dd>{{ implode(', ', array_filter([$contact->address_line1, $contact->address_line2, trim($contact->postal_code.' '.$contact->city), $contact->state, $contact->country_code])) }}</dd>
                <dt>{{ __('Domains') }}</dt>
                <dd>{{ implode(', ', array_map(fn ($domain) => $format::domain($domain->name), $row['domains'])) }}</dd>
            </dl>

            @if ($canEdit)
                <form method="POST" action="{{ route('account.holders.update', $contact) }}" class="form-grid" aria-label="{{ __('Correct the address or phone') }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="contact_id" value="{{ $contact->id }}">
                    <x-field name="phone" :id="'phone-'.$contact->id" :label="__('Phone')" :bag="$bag" :value="$value('phone')" required autocomplete="tel" wide />
                    <x-field name="address_line1" :id="'address1-'.$contact->id" :label="__('Street address')" :bag="$bag" :value="$value('address_line1')" required autocomplete="address-line1" wide />
                    <x-field name="address_line2" :id="'address2-'.$contact->id" :label="__('Address line 2 (optional)')" :bag="$bag" :value="$value('address_line2')" autocomplete="address-line2" wide />
                    <x-field name="postal_code" :id="'postcode-'.$contact->id" :label="__('Postcode')" :bag="$bag" :value="$value('postal_code')" required autocomplete="postal-code" />
                    <x-field name="city" :id="'city-'.$contact->id" :label="__('City')" :bag="$bag" :value="$value('city')" required autocomplete="address-level2" />
                    <x-field name="state" :id="'state-'.$contact->id" :label="__('State or region (optional)')" :bag="$bag" :value="$value('state')" autocomplete="address-level1" wide />
                    <p class="field wide"><button type="submit" class="btn ghost">{{ __('Correct the address or phone') }}</button></p>
                </form>
            @endif
        </section>
    @empty
        <p>{{ __('None of the account’s domains has a holder on file yet.') }}</p>
    @endforelse

    <p class="fine">{{ __('To correct the name, the email address or the country, contact us: a new email address has to be checked. To give a domain to another holder, go to the domain’s page.') }}</p>

    @if ($canEdit && $holders->isNotEmpty())
        <form method="POST" action="{{ route('account.holders.confirm') }}" class="actions">
            @csrf
            <x-button>{{ __('These details are correct') }}</x-button>
            @if ($lastConfirmed)
                <span class="fine">{{ __('Last confirmed on :date.', ['date' => $format::date($lastConfirmed)]) }}</span>
            @endif
        </form>
    @endif
@endsection
