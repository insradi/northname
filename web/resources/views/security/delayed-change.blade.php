{{-- The confirm and cancel links in a change-delay notice (P49). Opening one changes nothing; the button does. --}}
@extends('layouts.auth')

@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $requester = $change->requestedBy()->first();
    $statuses = \App\Enums\DelayedChangeStatus::class;
@endphp

@section('page-title', __('A change waiting for the owners'))

@section('card')
    <h1>{{ __('A change waiting for the owners') }}</h1>
    <p class="intro">{{ \App\Security\ChangeDelay::describe($change) }}</p>

    <dl class="whois">
        <dt>{{ __('Account') }}</dt>
        <dd>{{ $account->name }}</dd>
        <dt>{{ __('Asked by') }}</dt>
        <dd>{{ $requester?->name ?? '–' }}</dd>
        <dt>{{ __('Goes ahead') }}</dt>
        <dd>{{ $format::dateTime($change->effective_at) }}</dd>
    </dl>

    @if ($problem)
        <p class="problem" role="alert">{{ $problem }}</p>
    @endif

    @if ($change->status === $statuses::Applied)
        <p class="flash" role="status">{{ __('The change has been made.') }}</p>
    @elseif ($change->status === $statuses::Cancelled)
        <p class="flash" role="status">{{ __('The change was cancelled, so it will not be made.') }}</p>
    @elseif ($change->status === $statuses::Failed)
        <p class="warning">{{ __('The change could not be made when its time came.') }}</p>
    @elseif (! $allowed)
        <p class="warning">{{ $action === 'confirm' ? __('Only the account’s owners can confirm a waiting change.') : __('Only the account’s owners, or whoever asked for the change, can cancel it.') }}</p>
    @elseif ($action === 'confirm' && $confirmed)
        <p class="flash" role="status">{{ __('You have confirmed it. It goes ahead once every owner has confirmed it, or when its time comes.') }}</p>
    @elseif ($action === 'confirm')
        <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
            @csrf
            <x-button>{{ __('Confirm the change') }}</x-button>
        </form>
    @else
        <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
            @csrf
            <x-button class="danger">{{ __('Cancel the change') }}</x-button>
        </form>
    @endif
@endsection
