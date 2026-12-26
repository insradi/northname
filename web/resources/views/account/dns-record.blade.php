@extends('layouts.account')

@php
    $name = \App\Support\Localization\LocaleFormat::domain($domain->name);
@endphp

@section('page-title', __('Change a record'))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.dns', $domain) }}">{{ __('Back to the DNS of :domain', ['domain' => $name]) }}</a></p>

    <section class="panel" aria-labelledby="record-heading">
        <h2 id="record-heading">{{ $record->type->value }} {{ \App\Dns\Records\RecordText::fullName($record->name, $domain->name) }}</h2>
        <form method="POST" action="{{ route('account.domains.dns.records.update', [$domain, $record]) }}" class="stack">
            @csrf
            @method('PUT')
            @include('account.partials.dns-record-fields', ['bag' => 'dnsRecordEdit', 'prefix' => 'edit', 'record' => $record])
            <p><button type="submit" class="btn">{{ __('Save the record') }}</button></p>
        </form>
    </section>
@endsection
