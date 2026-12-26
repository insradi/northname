@extends('layouts.account')

{{--
    Domain Connect's consent page (P63): a service asks to set up its records on the customer's domain. Nothing
    changes until they agree; "Cancel" sends them back to the service with nothing changed.
--}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $name = $format::domain($sync->domain->name);
    $words = ['service' => $sync->template->serviceName, 'provider' => $sync->template->providerName, 'domain' => $name];
    $bag = $errors->getBag('domainConnect');
@endphp

@section('page-title', __('Connect :service to :domain', $words))
@section('section', 'domains')

@section('page')
    <p class="intro">{{ __(':provider asks to set up the DNS records :service needs on :domain. Check the changes: nothing changes until you agree.', $words) }}</p>

    @if ($sync->template->warnPhishing)
        <p class="warning">{{ __('Only agree if you started this yourself at :provider a moment ago. A link like this sent by someone else could be an attempt to take over the website or email of :domain.', $words) }}</p>
    @endif

    @if ($bag->has('apply'))
        <p class="error" role="alert">{{ $bag->first('apply') }}</p>
    @endif

    <section class="panel" aria-labelledby="changes-heading">
        <h2 id="changes-heading">{{ __('Changes to the zone') }}</h2>
        @if ($plan->host !== '')
            <p>{{ __('On :name, below the domain.', ['name' => $format::domain($plan->fqdn())]) }}</p>
        @endif

        @if ($plan->isEmpty())
            <p>{{ __('The zone already has every record :service asks for. Nothing would change.', $words) }}</p>
        @else
            @include('account.partials.dns-changes', ['plan' => $plan])
        @endif

        @if (! $onNorthnameDns)
            <p class="info">{{ __(':domain doesn’t use :brand DNS yet, so these records take effect once it does.', ['domain' => $name]) }}</p>
        @endif

        <form method="POST" action="{{ $action }}" class="actions">
            @csrf
            <input type="hidden" name="fingerprint" value="{{ $plan->fingerprint() }}">
            <button type="submit" name="decision" value="apply" class="btn">{{ $plan->isEmpty() ? __('Continue') : __('Connect :service', $words) }}</button>
            <button type="submit" name="decision" value="cancel" class="btn ghost">{{ __('Cancel') }}</button>
        </form>
        <p class="fine">{{ __('You can undo it later on the DNS page of :domain.', $words) }}</p>
    </section>
@endsection
