@extends('layouts.auth')

@section('page-title', __('Confirm your password'))

@section('card')
    <h1>{{ __('Confirm your password') }}</h1>
    <p class="intro">{{ __('This is a protected area. Enter your password to continue.') }}</p>

    <form method="POST" action="{{ url('/user/confirm-password') }}" class="stack">
        @csrf
        <x-field name="password" type="password" :label="__('Password')" required autofocus autocomplete="current-password" />
        <x-button>{{ __('Confirm') }}</x-button>
    </form>
@endsection
