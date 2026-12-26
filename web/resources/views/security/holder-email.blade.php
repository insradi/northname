{{-- The link that checks a .fi or .ax holder's email works (P53, M68 § 3.4). The button confirms. --}}
@extends('layouts.auth')

@section('page-title', __('Confirm the email address'))

@section('card')
    <h1>{{ __('Confirm the email address') }}</h1>

    @if ($done)
        <p class="flash" role="status">{{ __('Thank you. :email is confirmed.', ['email' => $email]) }}</p>
    @else
        <p class="intro">{{ __(':email was given as the email of a domain holder. Confirm that you receive email here.', ['email' => $email]) }}</p>
        <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
            @csrf
            <x-button>{{ __('Confirm this email address') }}</x-button>
        </form>
    @endif
@endsection
