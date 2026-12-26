@extends('layouts.storefront')

{{-- The customer API for people (P74): what it is and how to start, in the reader's language. The rest is in English. --}}
@section('title', __('API for developers').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules developers">
            <h1>{{ __('API for developers') }}</h1>
            <p class="lede">{{ __('Let your own programs look after your domains: register and renew them, change their nameservers and DNS records, and hear about what happens to them.') }}</p>

            @include('storefront.partials.developers-nav')

            <h2 id="who">{{ __('What it is for') }}</h2>
            <p>{{ __('The API does what you can do in your account, with the same rules and at the same prices, for your account alone. It costs nothing extra.') }}</p>
            <ul>
                <li>{{ __('Check whether names are free, and register, renew or move domains here. Orders are paid from your account credit.') }}</li>
                <li>{{ __('Change nameservers, DS records, the transfer lock, automatic renewal, WHOIS privacy and holder details.') }}</li>
                <li>{{ __('Edit DNS zones and records, set up services with templates, and undo changes.') }}</li>
                <li>{{ __('Get invoices and see your credit.') }}</li>
                <li>{{ __('Have us tell your server when something happens: webhooks.') }}</li>
            </ul>

            <h2 id="start">{{ __('How to start') }}</h2>
            <ol>
                <li>{{ __('Make a token in your account, under Account and API. Choose what it may do, and give it no more than it needs.') }}
                    <a href="{{ route('account.api') }}">{{ __('Your tokens') }}</a></li>
                <li>{{ __('Copy it at once: it is shown only then. Keep it like a password, on your server and never in a web page or an app.') }}</li>
                <li>{{ __('Make a first call. This one tells which account the token works in:') }}</li>
            </ol>
            <pre tabindex="0" lang="en"><code>{{ \App\Api\Spec\Examples::curl(\App\Api\Spec\Endpoints::of('getAccount')) }}</code></pre>

            <h2 id="safety">{{ __('How it is kept safe') }}</h2>
            <ul>
                <li>{{ __('A token can never do more than the person who made it, and it stops working when they leave the account.') }}</li>
                <li>{{ __('You can let a token end on a certain day, and let it work only from your own addresses.') }}</li>
                <li>{{ __('The account’s owners get an email when a token is made or revoked, when one is used from a new address, and each time one reads a transfer key.') }}</li>
                <li>{{ __('Changes that wait for the owners when you make them in your account wait here too.') }}</li>
            </ul>

            <h2 id="more">{{ __('Everything else') }}</h2>
            <p>{{ __('The pages about each call are in English. There is also a description for programs, in the OpenAPI format, from which you can generate a client in most languages.') }}</p>
            <ul>
                @foreach ($sections as $key => $name)
                    <li><a href="{{ route('developers.section', ['section' => $key]) }}" lang="en" hreflang="en">{{ $name }}</a></li>
                @endforeach
                <li><a href="{{ route('api.v1.description') }}">openapi.json</a></li>
            </ul>
            <p>{{ __('There is no separate system for trying things out: calls work on your real domains. Start with a token that can only read.') }}
                <a href="{{ route('support.create') }}">{{ __('Questions? Write to us.') }}</a></p>
        </div>
    </section>
@endsection
