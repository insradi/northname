@extends('layouts.account')

{{-- A webhook's secret (P74), shown when it is made and never again. --}}
@section('page-title', __('The secret of your webhook'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'api'])
@endsection

@section('page')
    <section class="panel">
        <p>{{ __('Copy the secret for :host now: we don’t show it again.', ['host' => $webhook->host()]) }}</p>
        <p class="secret">{{ $secret }}</p>
        <p>{{ __('We sign with it everything we send there. Your program checks the signature, and so knows that it is from us.') }}
            <a href="{{ route('developers.section', ['section' => 'webhooks']) }}#signature">{{ __('How to check it') }}</a></p>
        @if ($renewed)
            <p class="info">{{ __('For :period we sign with the old secret too, so that you can change over in peace.', ['period' => \App\Privacy\Period::minutes(config('northname.webhooks.old_secret_hours') * 60)]) }}</p>
        @endif
    </section>

    <p><a class="btn" href="{{ route('account.webhooks.show', $webhook) }}">{{ __('Go on to the webhook') }}</a></p>
@endsection
