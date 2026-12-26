@extends('layouts.account')

{{-- One thing for many domains, under way or done (P66). --}}
@section('page-title', $title)
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains') }}">{{ __('Back to your domains') }}</a></p>
    <livewire:client-area.bulk-progress :bulk-run="$run" />
@endsection
