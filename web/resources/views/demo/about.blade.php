@extends('layouts.storefront')

{{-- What there is to try in a demo (P76). --}}
@section('noindex', 'yes')
@section('title', __('What you can try').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            <h1>{{ __('What you can try') }}</h1>
            <p>{{ __('This shop works like a real one. Only the registry, the payments and the mailbox are made up, so nothing you do here costs anything or reaches anybody.') }}</p>
            <p>{{ __('Everybody who can open this page can also read the demo’s emails. Use names and addresses you make up.') }}</p>

            <h2>{{ __('Buy a domain') }}</h2>
            <p>{{ __('Search for any name on the front page, put it in the cart and make an account. The link that confirms your address is among the emails.') }}
                {{ __('A few names belong to somebody else: :names, and all of one or two characters.', ['names' => implode(', ', $taken)]) }}</p>
            <p>{{ __('Pay with “Test payment”, and say whether all of it arrives, half of it or nothing.') }}</p>

            <h2>{{ __('See what goes wrong') }}</h2>
            <p>{{ __('Order a name with “:word” in it. The registry turns it down, and the money comes back as account credit.', ['word' => $refused]) }}</p>

            <h2>{{ __('Move a domain here') }}</h2>
            <p>{{ __('A name that belongs to somebody else can be moved here with the transfer code :code. It arrives within two minutes.', ['code' => $code]) }}
                <a href="{{ route('account.transfer-in') }}">{{ __('Transfer domains in') }}</a></p>

            <h2>{{ __('Look after domains') }}</h2>
            <p>{{ __('One customer has domains already: one that is fine, one that runs out in days, one that has run out and one that can only be restored.') }}</p>
            <dl class="whois">
                <dt>{{ __('Email address') }}</dt>
                <dd>{{ $customer }}</dd>
                <dt>{{ __('Password') }}</dt>
                <dd>{{ $password }}</dd>
            </dl>
            <p><a href="{{ url('/login') }}">{{ __('Sign in') }}</a></p>

            <h2>{{ __('Read the emails') }}</h2>
            <p>{{ __('Everything the shop would have sent, to customers and to staff.') }}
                <a href="{{ route('demo.emails', ['locale' => app()->getLocale()]) }}">{{ __('The emails') }}</a></p>
        </div>
    </section>
@endsection
