{{-- The link in the yearly "confirm your details" email (P53). Opening it only shows; the button confirms. --}}
@extends('layouts.auth')

@section('page-title', __('Holder details'))

@section('card')
    <h1>{{ __('Holder details') }}</h1>

    @if ($done)
        <p class="flash" role="status">{{ __('Thank you. The holder details are confirmed.') }}</p>
    @else
        <p class="intro">{{ __('These are the details the registries have about the holder. If they are right, confirm them.') }}</p>
    @endif

    @foreach ($holders as $holder)
        <dl class="whois">
            <dt>{{ __('Holder') }}</dt>
            <dd>{{ $holder['organization'] ? $holder['organization'].' ('.$holder['name'].')' : $holder['name'] }}</dd>
            <dt>{{ __('Email') }}</dt>
            <dd>{{ $holder['email'] }}</dd>
            <dt>{{ __('Phone') }}</dt>
            <dd>{{ $holder['phone'] }}</dd>
            <dt>{{ __('Address') }}</dt>
            <dd>{{ implode(', ', [...$holder['address'], $holder['country']]) }}</dd>
            <dt>{{ __('Domains') }}</dt>
            <dd>{{ implode(', ', $holder['domains']) }}</dd>
        </dl>
    @endforeach

    @unless ($done)
        <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
            @csrf
            <x-button>{{ __('These details are correct') }}</x-button>
        </form>
        <p class="fine">{{ $forOwners
            ? __('To correct something, sign in and open Account → Holder details.')
            : __('To correct something, reply to our email or contact us.') }}</p>
    @endunless
@endsection
