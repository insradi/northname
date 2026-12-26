@extends('layouts.tool')

{{-- The DNSSEC check (P70). $result is an App\Tools\CheckResult. --}}
@php
    $read = \App\Support\Localization\LocaleFormat::domain(...);
    $algorithm = \App\Tools\ToolTexts::algorithm(...);
    $ds = $result?->context?->ds ?? [];
    $keys = $result?->context?->keys ?? [];
    $matches = fn ($record): ?bool => $keys === [] ? null : \App\Health\Checks\DnssecCheck::matches($record, $keys, $result->domain);
@endphp

{{-- Blade runs a section whether or not the page shows it. --}}
@if ($result !== null)
@section('result')
    <h2 id="result">{{ $read($result->domain) }}</h2>
    @if ($result->report === null)
        <p class="warning">{{ __('There is no such domain in the DNS. Either nobody has registered it, or it isn’t connected to any nameservers.') }}
            <a href="{{ route('tools.whois', ['name' => $typed]) }}" rel="nofollow">{{ __('Is the domain registered?') }}</a></p>
    @else
        @include('storefront.tools.findings')

        @if ($ds !== [])
            <h3>{{ __('At the registry: DS records') }}</h3>
            <ul class="points">
                @foreach ($ds as $record)
                    <li><span class="dom-name">{{ $record->keyTag }}</span> · {{ $algorithm($record->algorithm) }}
                        @if ($matches($record) !== null)
                            <span class="badge {{ $matches($record) ? 'ok' : 'bad' }}">{{ $matches($record) ? __('Belongs to a key below') : __('No such key in the zone') }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($keys !== [])
            <h3>{{ __('On the nameservers: keys') }}</h3>
            <ul class="points">
                @foreach ($keys as $key)
                    <li><span class="dom-name">{{ $key->keyTag() }}</span> · {{ $algorithm($key->algorithm) }} · {{ $key->flags === 257 ? __('Key that the registry vouches for') : __('Key for the records') }}</li>
                @endforeach
            </ul>
        @endif
    @endif
@endsection
@endif

@section('about')
    <h2 id="about">{{ __('What DNSSEC does') }}</h2>
    <p>{{ __('DNSSEC signs a domain’s DNS records, so that nobody can answer in its name and send its visitors or its email somewhere else. The domain’s nameservers sign the records with a key, and the registry vouches for the key with a DS record.') }}</p>
    <p>{{ __('The two have to match. If they don’t, or the signatures have run out, resolvers that check them don’t find the domain at all: its website and email are gone for most people. That happens most often when a domain moves to other nameservers while its old DS record stays at the registry.') }}</p>
    <p>{{ __('This page follows the chain from the registry to the domain’s own nameservers, checks the signatures from the top of the DNS down, and says where it breaks.') }}</p>
    <p>{{ __('With a domain on our nameservers you switch DNSSEC on in your account. We sign the records, send the DS record to the registry and keep the two in step.') }}</p>
@endsection
