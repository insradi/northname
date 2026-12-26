@extends('layouts.auth')

@section('page-title', __('Choose a new password'))

@section('card')
    <h1>{{ __('Choose a new password') }}</h1>

    <form method="POST" action="{{ url('/reset-password') }}" class="stack">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        <x-field name="email" type="email" :label="__('Email')" :value="old('email', $request->input('email'))" required autocomplete="username" />
        <x-field name="password" type="password" :label="__('New password')" required autofocus autocomplete="new-password" />
        <x-field name="password_confirmation" type="password" :label="__('Confirm new password')" required autocomplete="new-password" />

        <x-button>{{ __('Save new password') }}</x-button>
    </form>
@endsection
