@extends('layouts.storefront')

{{--
    The page of an ending (P70, App\Guides\EndingPages): its prices of this moment, what the catalogue knows about it, and for
    some a text of their own (resources/guides/{locale}/endings).
--}}
@php
    $money = \App\Support\Localization\LocaleFormat::money(...);
    $data = \App\Storefront\StructuredData::class;
    $prices = $page->prices;
    $title = __('Register a :ending domain', ['ending' => $page->name]);
    $price = match (true) {
        ! $page->isSold() => __('New :ending names can’t be ordered right now.', ['ending' => $page->name]),
        $prices['register'] === $prices['renew'] => __('A :ending name costs :price a year.', ['ending' => $page->name, 'price' => $money($prices['register'])]),
        default => __('A :ending name costs :price for the first year and :renewal for each year after that.', ['ending' => $page->name, 'price' => $money($prices['register']), 'renewal' => $money($prices['renew'])]),
    };
    $address = route('domains.ending', ['ending' => $page->tld->name]);
    $description = trim($page->summary.' '.$price);
@endphp

@section('title', __(':ending domains: price and rules', ['ending' => $page->name]).' · '.config('app.name'))
@section('description', $description)
@section('structured', $data::script($data::registration($title, $description, $address, $page->isSold() ? $prices['register'] : null), $data::breadcrumbs([__('Prices') => route('prices'), $page->name => $address])))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            @include('storefront.partials.crumbs', ['crumbs' => [__('Prices') => route('prices')], 'here' => $page->name])
            <h1>{{ $page->guide->title ?? $title }}</h1>
            @if ($page->summary !== '')
                <p class="lede">{{ $page->summary }}</p>
            @endif
            <p class="price-line">{{ $price }}</p>

            <div class="search">
                <form method="GET" action="{{ route('home') }}" role="search">
                    <label for="name" class="visually-hidden">{{ __('Find a :ending name', ['ending' => $page->name]) }}</label>
                    <input id="name" name="q" type="text" autocomplete="off" spellcheck="false" maxlength="253" required placeholder="{{ __('yourname') }}{{ $page->name }}">
                    <input type="hidden" name="ending" value="{{ $page->tld->name }}">
                    <button class="btn" type="submit">{{ __('Search') }}</button>
                </form>
            </div>

            <h2 id="cost">{{ __('What it costs') }}</h2>
            <div class="table-wrap">
                <table class="cost">
                    <caption class="visually-hidden">{{ __('Prices of :ending', ['ending' => $page->name]) }}</caption>
                    <tbody>
                        <tr><th scope="row">{{ __('Register, for a year') }}</th><td>{{ $prices['register'] === null ? '–' : $money($prices['register']) }}</td></tr>
                        <tr><th scope="row">{{ __('Renew, for a year') }}</th><td>{{ $prices['renew'] === null ? '–' : $money($prices['renew']) }}</td></tr>
                        <tr><th scope="row">{{ __('Move to :brand') }}</th><td>{{ match ($prices['transfer']) { null => '–', 0 => __('No charge'), default => $money($prices['transfer']) } }}</td></tr>
                        @if ($prices['restore'] !== null)
                            <tr><th scope="row">{{ __('Restore from redemption') }}</th><td>{{ $money($prices['restore']) }}</td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
            <p class="fine">{{ $vatCharged ? __('Without VAT, which is added at checkout where it applies.') : __('No VAT is charged.') }}</p>
            @if (count($page->periods) > 1)
                <details class="more-choices">
                    <summary>{{ __('Registering for longer') }}</summary>
                    <ul class="names">
                        @foreach ($page->periods as $years => $cents)
                            <li>{{ \App\Privacy\Period::years($years) }}: {{ $money($cents) }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif

            @if ($page->guide !== null)
                {!! $page->guide->html !!}
            @endif

            <h2 id="facts">{{ __('At a glance') }}</h2>
            <dl class="facts">
                @foreach ($page->facts as $heading => $text)
                    <div><dt>{{ $heading }}</dt><dd>{{ $text }}</dd></div>
                @endforeach
            </dl>
            <p><a href="https://www.iana.org/domains/root/db/{{ last(explode('.', $page->tld->name)) }}.html" rel="noopener">{{ __('Who runs the ending: its record at IANA') }}</a></p>

            <h2 id="expiry">{{ __('If it isn’t renewed in time') }}</h2>
            <p>{{ implode(' ', $page->afterExpiry) }}</p>
            <p>{{ __('We write to you well before, and automatic renewal takes care of it if you want.') }}
                <a href="{{ route('prices') }}#reminders-heading">{{ __('Our reminders') }}</a></p>

            <h2 id="move">{{ __('Moving a :ending name to :brand', ['ending' => $page->name]) }}</h2>
            <p>{{ __('Keep your website and email running while the domain changes its registrar.') }}
                <a href="{{ route('guides.show', ['guide' => 'transfer']) }}">{{ __('How to move a domain') }}</a></p>

            @if ($others !== [])
                <h2 id="others">{{ __('Other endings') }}</h2>
                <ul class="endings">
                    @foreach ($others as $other)
                        <li><a href="{{ route('domains.ending', ['ending' => $other]) }}">.{{ \App\Support\Localization\LocaleFormat::domain($other) }}</a></li>
                    @endforeach
                    <li><a href="{{ route('prices') }}">{{ __('All endings and prices') }}</a></li>
                </ul>
            @endif
        </div>
    </section>
@endsection
