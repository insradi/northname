{{-- The deny link in a transfer-away alert (P49). Opening it changes nothing; the button does. --}}
@extends('layouts.auth')

@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $name = $format::domain($domain->name);
    $status = $transfer->status;
@endphp

@section('page-title', __('Deny the transfer of :domain', ['domain' => $name]))

@section('card')
    <h1>{{ __('Deny the transfer of :domain', ['domain' => $name]) }}</h1>
    <p class="intro">{{ __('A request to move :domain to another registrar reached the registry on :date.', ['domain' => $name, 'date' => $format::dateTime($transfer->detected_at)]) }}</p>

    @if ($problem)
        <p class="problem" role="alert">{{ $problem }}</p>
    @endif

    @if ($status === \App\Enums\TransferAwayStatus::Denied)
        <p class="flash" role="status">{{ __('The transfer was denied, and the domain is locked again.') }}</p>
    @elseif ($status === \App\Enums\TransferAwayStatus::Denying)
        <p class="flash" role="status">{{ __('The transfer is being denied, and the domain is being locked again.') }}</p>
    @elseif (! $allowed)
        <p class="warning">{{ __('Only the account’s owners and technical members can do this.') }}</p>
    @elseif ($canDeny)
        <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
            @csrf
            <x-button>{{ __('Deny the transfer') }}</x-button>
        </form>
        <p class="fine">{{ __('Denying also locks the domain, so the transfer can’t be asked for again until someone unlocks it.') }}</p>
    @else
        <p class="warning">{{ __('This transfer is no longer waiting, so it can’t be denied here. Contact us if it is still going ahead.') }}</p>
    @endif
@endsection
