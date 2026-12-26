{{-- A support link that is past its time or was changed on the way (P58). --}}
@extends('layouts.auth')

@section('page-title', __('This link has expired'))

@section('card')
    <h1>{{ __('This link has expired') }}</h1>
    <p class="intro">{{ __('The links in our support emails work for :period, and only exactly as they were sent. Write to us again and mention your request number.', ['period' => \App\Privacy\Period::days(config('northname.support.guest_link_days'))]) }}</p>

    <p><a class="btn" href="{{ route('support.create') }}">{{ __('Write to us') }}</a></p>
@endsection
