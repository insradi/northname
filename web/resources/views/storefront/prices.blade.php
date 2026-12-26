@extends('layouts.storefront')

{{-- Prices of every ending, and how renewal reminders are sent (P53, ICANN ERRP 4.1.2 and 4.2.3). --}}
@php($format = \App\Support\Localization\LocaleFormat::class)

@section('title', __('Prices').' · '.config('app.name'))
@section('description', __('What each ending costs a year, in euros: to register, to renew, to move to :brand and to restore from redemption.'))
@if ($page > 1 && $search === '')
    @section('canonical', route('prices', ['page' => $page]))
@endif

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ __('Prices') }}</h1>
            <p class="lede">{{ __('What each ending costs a year, in euros: to register, to renew, to move to :brand and to restore from redemption.') }}</p>

            <form method="GET" action="{{ route('prices') }}" class="actions" role="search">
                <div class="field">
                    <label for="q">{{ __('Find an ending') }}</label>
                    <input id="q" name="q" type="search" value="{{ $search }}" placeholder=".fi">
                </div>
                <button type="submit" class="btn small">{{ __('Search') }}</button>
            </form>

            <div class="table-wrap">
                <table class="prices">
                    <caption class="visually-hidden">{{ __('Prices per ending for one year') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Ending') }}</th>
                            <th scope="col">{{ __('Registration') }}</th>
                            <th scope="col">{{ __('Renewal') }}</th>
                            <th scope="col">{{ __('Move to :brand') }}</th>
                            <th scope="col">{{ __('Restore from redemption') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <th scope="row">@if ($row['page'])<a href="{{ route('domains.ending', ['ending' => $row['name']]) }}">.{{ \App\Support\Localization\LocaleFormat::domain($row['name']) }}</a>@else.{{ \App\Support\Localization\LocaleFormat::domain($row['name']) }}@endif</th>
                                @foreach (['register', 'renew', 'transfer', 'restore'] as $action)
                                    <td>{{ $row[$action] === null ? '–' : $format::money($row[$action]) }}</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="5">{{ __('No ending matches that.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($pages > 1)
                <nav class="pager" aria-label="{{ __('Pages') }}">
                    @if ($page > 1)
                        <a href="{{ route('prices', array_filter(['q' => $search, 'page' => $page - 1])) }}" rel="prev">{{ __('Previous') }}</a>
                    @else
                        <span></span>
                    @endif
                    <span>{{ __('Page :page of :pages', ['page' => $page, 'pages' => $pages]) }}</span>
                    @if ($page < $pages)
                        <a href="{{ route('prices', array_filter(['q' => $search, 'page' => $page + 1])) }}" rel="next">{{ __('Next') }}</a>
                    @else
                        <span></span>
                    @endif
                </nav>
            @endif

            <p class="fine">
                {{ $vatCharged
                    ? __('Prices are for one year and without VAT, which is added at checkout where it applies.')
                    : __('Prices are for one year. No VAT is charged.') }}
                {{ __('Renewing after expiry, during the grace period, costs the same as renewing before. Restoring a domain from redemption costs the registry’s restore fee and a year’s renewal, as shown. “–” means the ending has no such step, or it can’t be ordered online right now.') }}
                @if ($privacy)
                    {{ __('WHOIS privacy is free for every ending that allows it.') }} <a href="{{ route('domain-rules') }}#privacy">{{ __('How WHOIS privacy works') }}</a>
                @endif
            </p>

            <section class="panel" aria-labelledby="reminders-heading">
                <h2 id="reminders-heading">{{ __('Renewal reminders') }}</h2>
                <p>{{ __('We email renewal reminders 60, 30, 7 and 1 days before a domain expires, on the day it expires, and during its grace and redemption periods. They go to the account’s owners and billing members, and to the domain’s holder when the holder isn’t one of them.') }}</p>
                <p>{{ __('The emails come from :brand; replies reach our staff. With automatic renewal on, the domain is renewed from your account credit two weeks before it expires (three for .ax). You can renew any time in your account.') }}</p>
            </section>
        </div>
    </section>
@endsection
