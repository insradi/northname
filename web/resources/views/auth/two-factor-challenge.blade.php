@extends('layouts.auth')

@section('page-title', __('Two-factor authentication'))

@section('card')
    <h1>{{ __('Two-factor authentication') }}</h1>
    <p class="intro">{{ __('Enter the 6-digit code from your authenticator app, or one of your recovery codes.') }}</p>

    <form method="POST" action="{{ url('/two-factor-challenge') }}" class="stack">
        @csrf
        <x-field name="code" :label="__('Code')" inputmode="numeric" autocomplete="one-time-code" autofocus />
        <x-field name="recovery_code" :label="__('Or a recovery code')" autocomplete="off" />

        <x-button>{{ __('Continue') }}</x-button>
    </form>
@endsection
