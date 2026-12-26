<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>@yield('title', config('app.name'))</title>
    <meta name="description" content="@yield('description', \App\Support\Brand::tagline())">
    <x-hreflang />
    {{-- Sign-in pages and the client area (P40) are private: no link previews, not for search engines. --}}
    @hasSection('private')
        <meta name="robots" content="noindex">
        <x-brand-head :social="false" />
    @else
        {{-- What a page is about, for search engines (P70): the address they should keep it under, whatever follows a "?", and
             its content in their own vocabulary. A page made for one reader isn't for them. --}}
        @if ($__env->hasSection('noindex') || \App\Demo\Demo::on())
            <meta name="robots" content="noindex">
        @else
            <link rel="canonical" href="@yield('canonical', url()->current())">
        @endif
        <x-brand-head :description="html_entity_decode($__env->yieldContent('description', \App\Support\Brand::tagline()), ENT_QUOTES | ENT_HTML5)" />
        @yield('structured')
    @endif
    @fonts
    @vite(['resources/css/storefront.css', 'resources/js/storefront.js'])
    @yield('scripts')
</head>
<body>
    @include('demo.mark')
    <header class="top">
        <div class="wrap">
            <a class="mark" href="{{ route('home') }}" aria-label="{{ __(':brand home') }}">
                <svg width="14" height="18" viewBox="0 0 14 18" aria-hidden="true"><path d="M7 0 L14 18 L7 13 L0 18 Z" fill="var(--accent)"/></svg>
                {{ \App\Support\Brand::name() }}
            </a>
            <nav class="nav" aria-label="{{ __('Main') }}">
                @include('storefront.partials.main-links')
            </nav>
            @include('storefront.partials.languages')
            @include('storefront.partials.account-link')
            <livewire:storefront.cart-counter :locale="app()->getLocale()" />
            {{-- What a narrow window has no room for beside the name (P73). It opens without a script; storefront.js closes it again. --}}
            <details class="menu" data-menu>
                <summary>
                    <svg width="18" height="14" viewBox="0 0 18 14" aria-hidden="true"><path class="lines" d="M0 1h18M0 7h18M0 13h18"/><path class="cross" d="M3 1l12 12M15 1L3 13"/></svg>
                    <span class="visually-hidden">{{ __('Menu') }}</span>
                </summary>
                <div class="menu-panel">
                    @include('storefront.partials.account-link')
                    <nav aria-label="{{ __('Main') }}">
                        @include('storefront.partials.main-links')
                    </nav>
                    @include('storefront.partials.languages')
                </div>
            </details>
        </div>
    </header>

    @include('storefront.partials.notices')
    @guest
        @include('storefront.partials.invited')
    @endguest

    <main>
        @yield('content')
    </main>

    <footer>
        <div class="wrap">
            <a class="mark" href="{{ route('home') }}">
                <svg width="12" height="15" viewBox="0 0 14 18" aria-hidden="true"><path d="M7 0 L14 18 L7 13 L0 18 Z" fill="var(--accent)"/></svg>
                {{ \App\Support\Brand::name() }}
            </a>
            <nav aria-label="{{ __('Footer') }}">
                <a href="{{ route('prices') }}">{{ __('Prices') }}</a>
                <a href="{{ route('home') }}#transfer">{{ __('Transfers') }}</a>
                <a href="{{ route('guides') }}">{{ __('Guides') }}</a>
                <a href="{{ route('tools') }}">{{ __('Free tools') }}</a>
                <a href="{{ route('domain-rules') }}">{{ __('Domain rules') }}</a>
                <a href="{{ route('legal.terms') }}">{{ __('Terms') }}</a>
                <a href="{{ route('legal.refunds') }}">{{ __('Refunds') }}</a>
                {{-- The law wants the withdrawal function easy to find on every page (Consumer Protection Act 6:14 a §, P50). --}}
                <a href="{{ route('withdraw') }}">{{ __('Withdraw from a contract') }}</a>
                <a href="{{ route('legal.privacy') }}">{{ __('Privacy') }}</a>
                <a href="{{ route('legal.cookies') }}">{{ __('Cookies') }}</a>
                <a href="{{ route('legal.contact') }}">{{ __('Contact') }}</a>
                <a href="{{ route('support.create') }}">{{ __('Support') }}</a>
                <a href="{{ route('developers') }}">{{ __('API for developers') }}</a>
                <a href="{{ route('abuse.create') }}">{{ __('Report abuse') }}</a>
                <a href="https://www.icann.org/resources/pages/educational-2012-02-25-en" rel="noopener">{{ __('Registrant rights (ICANN)') }}</a>
            </nav>
            @php($directText = \App\Storefront\Registrars::directText())
            <span>{{ $directText === null ? '' : __('Registrar for :endings', ['endings' => $directText]).' · ' }}{{ \App\Support\Localization\Countries::name(\App\Support\Brand::country()) }}</span>
        </div>
    </footer>
</body>
</html>
