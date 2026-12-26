@extends('layouts.account')

{{-- Giving a domain to another holder (P66): who has it, a change under way with the key it may need, and the form. --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\Portfolio\HolderTexts::class;
    $name = $format::domain($domain->name);
    $bag = $errors->getBag('holder');
@endphp

@section('page-title', __('Holder of :domain', ['domain' => $name]))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.show', $domain) }}">{{ __('Back to :domain', ['domain' => $name]) }}</a></p>
    <p class="intro">{{ __('The holder is who the domain belongs to, by the registry’s record. If the same holder only has a new address or phone number, correct that instead.') }}
        <a href="{{ route('account.holders') }}">{{ __('Correct the holder’s details') }}</a></p>

    <section class="panel" aria-labelledby="present-heading">
        <h2 id="present-heading">{{ __('Holder now') }}</h2>
        @if ($present)
            <p>{{ $present->displayName() }}, {{ $present->city }}</p>
        @else
            <p class="muted">{{ __('No holder is on file.') }}</p>
        @endif
        @if ($last)
            <p class="info">{{ $texts::about($last) }}</p>
        @endif
    </section>

    @if ($bag->has('change'))
        <p class="problem" role="alert">{{ $bag->first('change') }}</p>
    @endif

    @if ($waitingChanges->isNotEmpty())
        @include('account.partials.waiting-changes', ['changes' => $waitingChanges, 'isOwner' => $isOwner])
    @elseif ($change)
        <section class="panel" aria-labelledby="change-heading">
            <h2 id="change-heading">{{ __('The new holder') }}</h2>
            <p>{{ $change->contact?->displayName() }} <x-badge :status="$texts::status($change)" /></p>
            <p>{{ $texts::about($change) }}</p>

            @if ($change->status === \App\Enums\HolderChangeStatus::NeedsKey && $isOwner)
                <form method="POST" action="{{ route('account.domains.holder.key', $domain) }}" class="stack">
                    @csrf
                    <x-field name="key" id="holder-key" :label="__('Key')" bag="holder" required maxlength="200" autocomplete="off" autocapitalize="off" spellcheck="false" :hint="__('The “Holder transfer key” in Traficom’s email to the present holder.')" />
                    <p><button type="submit" class="btn">{{ __('Send the key') }}</button></p>
                </form>
                <div class="actions">
                    <form method="POST" action="{{ route('account.domains.holder.again', $domain) }}">
                        @csrf
                        <button type="submit" class="btn ghost small">{{ __('Have another key sent') }}</button>
                    </form>
                    <form method="POST" action="{{ route('account.domains.holder.cancel', $domain) }}">
                        @csrf
                        <button type="submit" class="btn danger small">{{ __('Cancel the change') }}</button>
                    </form>
                </div>
            @endif
        </section>
    @elseif (! $isOwner)
        <p class="muted">{{ __('Only the account’s owners can do this.') }}</p>
    @elseif ($obstacle)
        <p class="warning">{{ $obstacle }}</p>
    @else
        <section class="panel" aria-labelledby="new-heading">
            <h2 id="new-heading">{{ __('Give it to another holder') }}</h2>
            <p>{{ __('The domain stays in this account, with its DNS and its expiry date. To hand it to somebody else’s account as well, move it there: they can name the holder themselves.') }}</p>
            <p class="fine">{{ $rules }}</p>
            <livewire:client-area.new-holder :domain="$domain" />
        </section>
    @endif
@endsection
