{{-- The present holder's page for the key the registry emailed them (P66). Opening it changes nothing. --}}
@extends('layouts.auth')

@php
    $format = \App\Support\Localization\LocaleFormat::class;
@endphp

@section('page-title', __('A new holder for your domain'))

@section('card')
    <h1>{{ __('A new holder for your domain') }}</h1>

    @if ($given)
        <p class="flash" role="status">{{ $given->status === \App\Enums\HolderChangeStatus::Done
            ? __('Thank you. :domain has its new holder.', ['domain' => $format::domain($given->domain->name)])
            : __('Thank you. The registry is checking the key for :domain. If it is wrong, you find the form here again.', ['domain' => $format::domain($given->domain->name)]) }}</p>
    @endif

    @if ($waiting === [])
        @if (! $given)
            <p class="intro">{{ __('Nothing waits for a key from you.') }}</p>
        @endif
    @else
        <p class="intro">{{ __('If you agree, enter the “Holder transfer key” from Traficom’s email. The domain is then no longer yours. If you don’t agree, close this page: without the key you stay the holder.') }}</p>

        @foreach ($waiting as $change)
            @php
                $wrong = $problem[$change->uuid] ?? ($change->problem === \App\Portfolio\HolderChanges::KEY_REFUSED ? __('The registry didn’t accept that key.') : null);
                $id = 'key-'.$change->id;
            @endphp
            <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
                @csrf
                <input type="hidden" name="change" value="{{ $change->uuid }}">
                <p><b class="dom-name">{{ $format::domain($change->domain->name) }}</b><br>{{ __('New holder: :name', ['name' => $change->contact->displayName()]) }}</p>
                <div class="field">
                    <label for="{{ $id }}">{{ __('Key for :domain', ['domain' => $format::domain($change->domain->name)]) }}</label>
                    <input id="{{ $id }}" name="key" type="text" required maxlength="200" autocomplete="off" autocapitalize="off" spellcheck="false" @if ($wrong) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>
                    @if ($wrong)
                        <p class="error" id="{{ $id }}-error">{{ $wrong }}</p>
                    @endif
                </div>
                <x-button>{{ __('I agree: send the key') }}</x-button>
            </form>
        @endforeach
    @endif
@endsection
