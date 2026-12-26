@extends('layouts.auth')

@section('page-title', __('Create an account'))

@section('card')
    <h1>{{ __('Create an account') }}</h1>
    <p class="intro">{{ __('You need an account to order domains. We send you a link to confirm your email address.') }}</p>

    <form method="POST" action="{{ url('/register') }}" class="stack">
        @csrf
        <x-field name="name" :label="__('Name')" :value="old('name')" required autofocus autocomplete="name" />
        <x-field name="email" type="email" :label="__('Email')" :value="old('email')" required autocomplete="email" />
        <x-field name="password" type="password" :label="__('Password')" required autocomplete="new-password" />
        <x-field name="password_confirmation" type="password" :label="__('Confirm password')" required autocomplete="new-password" />

        <p class="fine">
            {{ __('By creating an account you accept our terms.') }}
            <a href="{{ route('legal.terms', ['locale' => app()->getLocale()]) }}" target="_blank" rel="noopener">{{ __('Terms of service') }}</a>
            · <a href="{{ route('legal.privacy', ['locale' => app()->getLocale()]) }}" target="_blank" rel="noopener">{{ __('Privacy policy') }}</a>
        </p>

        <x-button>{{ __('Create account') }}</x-button>
    </form>

    <p class="auth-links">
        <span>{{ __('Already have an account?') }} <a href="{{ url('/login') }}">{{ __('Sign in') }}</a></span>
    </p>
@endsection
