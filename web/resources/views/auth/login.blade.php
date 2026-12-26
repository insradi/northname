@extends('layouts.auth')

@section('page-title', __('Sign in'))

@section('card')
    <h1>{{ __('Sign in') }}</h1>
    <p class="intro">{{ __('Your domains, orders and invoices, in one place.') }}</p>

    <form method="POST" action="{{ url('/login') }}" class="stack">
        @csrf
        <x-field name="email" type="email" :label="__('Email')" :value="old('email')" required autofocus autocomplete="username" />
        <x-field name="password" type="password" :label="__('Password')" required autocomplete="current-password" />

        <label class="choice">
            <input type="checkbox" name="remember" value="1">
            <span>{{ __('Keep me signed in') }}</span>
        </label>

        <x-button>{{ __('Sign in') }}</x-button>
    </form>

    <p class="auth-links">
        <a href="{{ url('/forgot-password') }}">{{ __('Forgot your password?') }}</a>
        <a href="{{ url('/register') }}">{{ __('Create an account') }}</a>
    </p>
@endsection
