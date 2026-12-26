{{-- A link from a security email that is past its time or was changed on the way (P49). --}}
@extends('layouts.auth')

@section('page-title', __('This link has expired'))

@section('card')
    <h1>{{ __('This link has expired') }}</h1>
    <p class="intro">{{ __('Links in our security emails work only for a limited time, and only exactly as they were sent. Sign in to your account to see where things stand, or contact us.') }}</p>

    <p><a class="btn" href="{{ route('account') }}">{{ __('Open your account') }}</a></p>
@endsection
