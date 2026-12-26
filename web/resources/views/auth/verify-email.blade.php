@extends('layouts.auth')

@section('page-title', __('Verify your email address'))

@section('card')
    <h1>{{ __('Verify your email address') }}</h1>
    <p class="intro">{{ __('We sent you a link. Open it to activate your account. No email? Send a new link.') }}</p>

    <form method="POST" action="{{ url('/email/verification-notification') }}">
        @csrf
        <x-button>{{ __('Send a new link') }}</x-button>
    </form>

    <form method="POST" action="{{ url('/logout') }}" class="auth-links">
        @csrf
        <button type="submit" class="linkbtn">{{ __('Sign out') }}</button>
    </form>
@endsection
