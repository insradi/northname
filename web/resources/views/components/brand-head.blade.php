{{-- Icons, web manifest and link previews (P46). Every file is ours; no third-party host is contacted. --}}
@props(['title' => null, 'description' => null, 'social' => true])

@php
    $brand = \App\Support\Brand::class;
    $pageTitle = $title ?? html_entity_decode(trim(strip_tags($__env->yieldContent('title', config('app.name')))), ENT_QUOTES | ENT_HTML5);
    $pageDescription = $description ?? $brand::tagline();
@endphp

<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
<link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
<link rel="manifest" href="{{ asset('site.webmanifest') }}">
<meta name="theme-color" content="{{ $brand::THEME_COLOR_LIGHT }}" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="{{ $brand::THEME_COLOR_DARK }}" media="(prefers-color-scheme: dark)">

@if ($social)
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ config('app.name') }}">
    <meta property="og:locale" content="{{ str_replace('-', '_', \App\Support\Localization\Locales::intl(app()->getLocale())) }}">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $pageDescription }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ $brand::socialImage(app()->getLocale()) }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="{{ config('app.name') }} — {{ $pageDescription }}">
    <meta name="twitter:card" content="summary_large_image">
@endif
