@extends('layouts.account')

{{-- Domains on their way between accounts (P66). --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\Portfolio\MoveTexts::class;
@endphp

@section('page-title', __('Moves between accounts'))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains') }}">{{ __('Back to your domains') }}</a></p>
    <p class="intro">{{ __('To give domains to another account, tick them in the list of your domains and choose “Move them to another account”.') }}</p>

    @if ($offers->isNotEmpty())
        <section class="panel" aria-labelledby="offers-heading">
            <h2 id="offers-heading">{{ __('Offered to you') }}</h2>
            <ul class="list">
                @foreach ($offers as $move)
                    <li>
                        <a href="{{ route('account.moves.show', $move) }}">{{ $texts::offer($move) }}</a>
                        <span class="muted">{{ __('until :date', ['date' => $move->expires_at ? $format::date($move->expires_at) : '–']) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="panel" aria-labelledby="given-heading">
        <h2 id="given-heading">{{ __('From this account') }}</h2>
        @if ($given->isEmpty())
            <p class="muted">{{ __('None yet.') }}</p>
        @else
            <ul class="list">
                @foreach ($given as $move)
                    <li>
                        <a href="{{ route('account.moves.show', $move) }}">{{ trans_choice(':count domain to :email|:count domains to :email', $move->items_count, ['count' => $move->items_count, 'email' => $move->to_email ?? '–']) }}</a>
                        <span><span class="muted">{{ $format::date($move->created_at) }}</span> <x-badge :status="$texts::status($move)" /></span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($taken->isNotEmpty())
        <section class="panel" aria-labelledby="taken-heading">
            <h2 id="taken-heading">{{ __('To this account') }}</h2>
            <ul class="list">
                @foreach ($taken as $move)
                    <li>
                        <a href="{{ route('account.moves.show', $move) }}">{{ trans_choice(':count domain from :account|:count domains from :account', $move->items_count, ['count' => $move->items_count, 'account' => $move->fromAccount?->name ?? '–']) }}</a>
                        <span class="muted">{{ $move->ended_at ? $format::date($move->ended_at) : '–' }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
