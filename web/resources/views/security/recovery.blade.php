{{-- The cancel link in a two-factor recovery notice (P49). Opening it changes nothing; the button does. --}}
@extends('layouts.auth')

@php($format = \App\Support\Localization\LocaleFormat::class)

@section('page-title', __('Removing two-factor authentication'))

@section('card')
    <h1>{{ __('Removing two-factor authentication') }}</h1>
    <p class="intro">{{ __(':brand support has been asked to remove two-factor authentication from the sign-in :email, because its second factor was lost.', ['email' => $customer->email]) }}</p>

    @if ($problem)
        <p class="problem" role="alert">{{ $problem }}</p>
    @endif

    @if ($waiting)
        <p>{{ __('It will be removed on :date unless someone cancels the request before then.', ['date' => $format::dateTime($recovery->completes_at)]) }}</p>
        <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
            @csrf
            <x-button class="danger">{{ __('Cancel the request') }}</x-button>
        </form>
    @elseif ($recovery->status === \App\Enums\AccountRecoveryStatus::Cancelled)
        <p class="flash" role="status">{{ __('The request was cancelled. Nothing was changed.') }}</p>
    @else
        <p class="warning">{{ __('Two-factor authentication has already been removed. Contact us if you did not expect this.') }}</p>
    @endif
@endsection
