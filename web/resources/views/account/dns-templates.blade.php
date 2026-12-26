@extends('layouts.account')

@php
    $name = \App\Support\Localization\LocaleFormat::domain($domain->name);
    $texts = \App\Dns\Templates\TemplateTexts::class;
@endphp

@section('page-title', __('Services for :domain', ['domain' => $name]))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.dns', $domain) }}">{{ __('Back to the DNS of :domain', ['domain' => $name]) }}</a></p>
    <p class="intro">{{ $zone
        ? __('Pick the service and fill in what it gave you. You see exactly which records change before anything does, and every change can be undone on the DNS page.')
        : __('Pick the service to see the records it needs. The domain’s DNS is hosted elsewhere, so add them there. With :brand DNS they go in with one click.') }}</p>

    @if (\App\Forwarding\WebForwards::offered())
        <section class="panel" aria-labelledby="ours-heading">
            <h2 id="ours-heading">{{ __('From us') }}</h2>
            <ul class="templates">
                <li>
                    <a href="{{ route('account.domains.web', $domain) }}">
                        <b>{{ __('Web forwarding') }}</b>
                        <small>{{ __('Send the domain’s visitors to a website you have at another address.') }}</small>
                    </a>
                </li>
                <li>
                    <a href="{{ route('account.domains.email', $domain) }}">
                        <b>{{ __('Email forwarding') }}</b>
                        <small>{{ __('Have the domain’s email go on to mailboxes you already have.') }}</small>
                    </a>
                </li>
            </ul>
        </section>
    @endif

    @foreach ($categories as $group)
        <section class="panel" aria-labelledby="category-{{ $group['category']->value }}">
            <h2 id="category-{{ $group['category']->value }}">{{ $group['label'] }}</h2>
            <ul class="templates">
                @foreach ($group['templates'] as $template)
                    <li>
                        <a href="{{ route('account.domains.dns.templates.show', [$domain, $template->serviceId]) }}">
                            <b>{{ $template->serviceName }}</b>
                            <small>{{ $texts::description($template) }}</small>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
@endsection
