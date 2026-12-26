@extends('layouts.account')

{{-- One thing for many domains (P66): what is to be done, before anything is. $run is a draft App\Models\BulkRun. --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $bag = $errors->getBag('bulk');
@endphp

@section('page-title', $title)
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains') }}">{{ __('Back to your domains') }}</a></p>
    <p class="intro">{{ \App\Portfolio\BulkTexts::about($run->action) }}</p>

    @if ($bag->any())
        <p class="problem" role="alert">{{ $bag->first() }}</p>
    @endif

    @if (! $allowed)
        <p class="warning">{{ __('Your role in this account doesn’t allow that.') }}</p>
    @elseif ($run->action === \App\Enums\BulkAction::Renew)
        @include('account.bulk.renew')
    @elseif ($run->action === \App\Enums\BulkAction::Nameservers)
        @include('account.bulk.nameservers')
    @elseif ($run->action === \App\Enums\BulkAction::Template)
        @include('account.bulk.template')
    @elseif ($run->action === \App\Enums\BulkAction::Move)
        @include('account.bulk.move')
    @else
        <section class="panel" aria-labelledby="chosen-heading">
            <h2 id="chosen-heading">{{ __('The domains') }}</h2>
            @include('account.bulk.names')
            <form method="POST" action="{{ route('account.bulk.start', $run) }}" class="actions">
                @csrf
                <button type="submit" class="btn">{{ \App\Portfolio\BulkTexts::choice($run->action) }}</button>
            </form>
        </section>
    @endif
@endsection
