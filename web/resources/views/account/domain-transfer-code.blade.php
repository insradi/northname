@extends('layouts.account')

@php($name = \App\Support\Localization\LocaleFormat::domain($domain->name))
@php($isFi = $tld->backend === \App\Enums\RegistryBackend::FiEpp)

@section('page-title', $isFi ? __('Transfer key for :domain', ['domain' => $name]) : __('Transfer code for :domain', ['domain' => $name]))
@section('section', 'domains')

@section('page')
    <section class="panel">
        <p>{{ __('Give this code to the registrar you are moving to. Anyone who has it can move the domain away, so keep it to yourself.') }}</p>
        <p class="label">{{ $isFi ? __('Transfer key') : __('Transfer code') }}</p>
        <p class="secret">{{ $code }}</p>
        @if (! $isFi && $domain->transfer_lock)
            <p class="warning">{{ __('The domain is still locked. Unlock it on the domain page before the new registrar asks for it.') }}</p>
        @endif
        <p class="fine">{{ __('To see the code again later, confirm it is you again on the domain page.') }}</p>
    </section>

    <p class="fine"><a href="{{ route('account.domains.show', $domain) }}">{{ __('Back to :domain', ['domain' => $name]) }}</a></p>
@endsection
