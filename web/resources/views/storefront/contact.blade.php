@extends('layouts.storefront')

{{--
    How to reach us and how to complain (P50): who runs Northname (Act 917/2014 § 176, Consumer Protection Act 6:9 §),
    customer service and complaints (ICANN RAA 3.7.11), and the contact points of the Digital Services Act (11 and 12).
--}}
@php
    $seller = app(\App\Legal\LegalFacts::class)->seller();
    $period = \App\Privacy\Period::minutes(config('northname.support.response_hours') * 60);
    $sites = [
        'en' => ['board' => 'https://www.kuluttajariita.fi/en/', 'advice' => 'https://www.kkv.fi/en/consumer-affairs/consumer-advisory-services/', 'ecc' => 'https://www.ecc.fi/en/', 'data' => 'https://www.tietosuoja.fi/en/', 'traficom' => 'https://www.traficom.fi/en'],
        'fi' => ['board' => 'https://www.kuluttajariita.fi/', 'advice' => 'https://www.kkv.fi/kuluttaja-asiat/kuluttajaneuvonta/', 'ecc' => 'https://www.ecc.fi/', 'data' => 'https://www.tietosuoja.fi/', 'traficom' => 'https://www.traficom.fi/fi'],
        'sv' => ['board' => 'https://www.kuluttajariita.fi/sv/', 'advice' => 'https://www.kkv.fi/sv/konsumentarenden/konsumentradgivning/', 'ecc' => 'https://www.ecc.fi/sv/', 'data' => 'https://www.tietosuoja.fi/sv/', 'traficom' => 'https://www.traficom.fi/sv'],
    ];
    $sites = $sites[app()->getLocale()] ?? $sites['en'];
    $direct = \App\Storefront\Registrars::direct();
@endphp

@section('title', __('Contact').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules">
            <h1>{{ __('Contact') }}</h1>
            <p class="lede">{{ __('How to reach us, how to complain, and who can help if we don’t agree.') }}</p>

            <h2 id="write">{{ __('Write to us') }}</h2>
            <p>{{ __('The support form is the quickest way. A person reads your message, and we usually answer within :period. You can write in English, Finnish or Swedish.', ['period' => $period]) }}</p>
            <p><a class="btn" href="{{ route('support.create') }}">{{ __('Open the support form') }}</a></p>

            <h2 id="seller">{{ __('Who runs :brand') }}</h2>
            <dl class="whois">
                <dt>{{ __('Name') }}</dt>
                <dd>{{ $seller['name'] ?? '–' }}</dd>
                <dt>{{ __('Address') }}</dt>
                <dd>{{ $seller['address'] ?? '–' }}</dd>
                <dt>{{ __('Email') }}</dt>
                <dd>@if ($seller['email'] !== null)<a href="mailto:{{ $seller['email'] }}">{{ $seller['email'] }}</a>@else–@endif</dd>
                @if ($seller['phone'] !== null)
                    <dt>{{ __('Phone') }}</dt>
                    <dd><a href="tel:{{ preg_replace('/[^0-9+]/', '', $seller['phone']) }}">{{ $seller['phone'] }}</a></dd>
                @endif
                @if ($seller['business_id'] !== null)
                    <dt>{{ __('Business ID') }}</dt>
                    <dd>{{ $seller['business_id'] }}</dd>
                @endif
            </dl>

            <h2 id="complaints">{{ __('If something is wrong') }}</h2>
            <ol>
                <li>{{ __('Tell us what is wrong and what you would like us to do. Use the support form, email or a letter, and give the domain or the order number.') }}</li>
                <li>{{ __('We confirm it at once, and a person looks into it. You get our decision and the reasons for it within 14 days.') }}</li>
                <li>{{ __('If you don’t agree with the decision, you can take the matter further:') }}
                    <ul>
                        <li>{{ __('Consumers, in this order:') }} <a href="{{ $sites['advice'] }}" rel="noopener">{{ __('Consumer Advisory Services') }}</a>, <a href="{{ $sites['board'] }}" rel="noopener">{{ __('Consumer Disputes Board') }}</a></li>
                        <li>{{ __('Consumers in another EU country:') }} <a href="{{ $sites['ecc'] }}" rel="noopener">{{ __('European Consumer Centre') }}</a></li>
                        @if (in_array('fi', $direct, true))
                            <li>{{ __('A .fi domain:') }} <a href="{{ $sites['traficom'] }}" rel="noopener">Traficom</a></li>
                        @endif
                        @if (in_array('ax', $direct, true))
                            <li>{{ __('A .ax domain:') }} <a href="https://whois.ax/" rel="noopener">{{ __('The Government of Åland’s registry') }}</a></li>
                        @endif
                        <li>{{ __('A domain registered through Dynadot:') }} <a href="https://www.icann.org/compliance/complaint" rel="noopener">{{ __('ICANN’s complaint form') }}</a></li>
                        <li>{{ __('How we use your personal data:') }} <a href="{{ $sites['data'] }}" rel="noopener">{{ __('Data Protection Ombudsman') }}</a></li>
                    </ul>
                </li>
            </ol>

            <h2 id="requests">{{ __('Your domain, in writing') }}</h2>
            <p>{{ __('You can ask for a transfer key, a new holder or the removal of a domain with the support form too. We check that you may do so.') }}
                <a href="{{ route('domain-rules') }}#keys">{{ __('How the transfer keys work') }}</a></p>

            <h2 id="abuse">{{ __('Reporting abuse') }}</h2>
            <p>{{ __('For phishing, malware, spam or other abuse of a domain, use the report form. Those reports have a queue and deadlines of their own.') }}
                <a href="{{ route('abuse.create') }}">{{ __('The report form') }}</a>
                · <a href="{{ route('legal.abuse') }}">{{ __('How we handle reports') }}</a></p>

            <h2 id="authorities">{{ __('Authorities, and the Digital Services Act') }}</h2>
            <p>{{ __('This is our single point of contact under the EU’s Digital Services Act, for the authorities of EU countries, the European Commission and the European Board for Digital Services, and for everyone who uses our service: the support form, or the email address above. You can write in English, Finnish or Swedish.') }}</p>
            <p>{{ __('Requests for registration data come with the report form. We answer them within 72 hours.') }}
                <a href="{{ route('domain-rules') }}#requests">{{ __('Asking for registration data') }}</a></p>
        </div>
    </section>
@endsection
