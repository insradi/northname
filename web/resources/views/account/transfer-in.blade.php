@extends('layouts.account')

{{-- Domains from another registrar (P66). --}}
@section('page-title', __('Move domains here'))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains') }}">{{ __('Back to your domains') }}</a></p>
    <p class="intro">{{ __('From another registrar to :brand. Websites and email keep working: the DNS stays where it is.') }}</p>

    <livewire:client-area.transfer-in />

    <section class="panel" aria-labelledby="how-heading">
        <h2 id="how-heading">{{ __('How it works') }}</h2>
        <ol class="points">
            <li>{{ __('At your present registrar, unlock the domain and ask for its transfer code. It is also called an auth code, an EPP code or, for .fi, a registrar transfer key.') }}</li>
            <li>{{ __('Paste the domains and their codes here, and order. We store the codes encrypted, and forget them once the domains have moved.') }}</li>
            <li>{{ __('A .fi domain moves within minutes. Most others take up to five days, less if your present registrar lets you approve the transfer. An .ax domain is moved by hand, usually within a working day.') }}</li>
        </ol>
        <p class="fine">{{ __('A .fi or .ax domain keeps its expiry date. With most other endings a year is added to it, and paid for with the transfer.') }}</p>
        <p class="fine">{{ __('DNSSEC: the .fi registry takes a domain’s DS record out when it changes registrars. Publish it again afterwards, on the domain’s page.') }}</p>
        <p class="fine">{{ __('If a code is wrong or a domain is locked, that domain stays where it is, and its price goes to your account credit.') }}</p>
    </section>
@endsection
