{{-- After a customer closed their account (P57). They are signed out already. --}}
@extends('layouts.auth')

@section('page-title', __('Your account is closed'))

@section('card')
    <h1>{{ __('Your account is closed') }}</h1>
    <p class="intro">{{ __('You are signed out, and we remove your details within :period. We sent you an email about what we keep, and for how long.', ['period' => \App\Privacy\Period::days($days)]) }}</p>
    <p><a href="{{ route('home', ['locale' => app()->getLocale()]) }}">{{ __('Back to :brand') }}</a></p>
@endsection
