@extends('layouts.auth')

@section('page-title', __('Reset your password'))

@section('card')
    <h1>{{ __('Reset your password') }}</h1>
    <p class="intro">{{ __('Enter your email address and we will send you a link to choose a new password.') }}</p>

    <form method="POST" action="{{ url('/forgot-password') }}" class="stack">
        @csrf
        <x-field name="email" type="email" :label="__('Email')" :value="old('email')" required autofocus autocomplete="username" />
        <x-button>{{ __('Send reset link') }}</x-button>
    </form>

    <p class="auth-links"><a href="{{ url('/login') }}">{{ __('Back to sign in') }}</a></p>
@endsection
