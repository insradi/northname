@extends('layouts.account')

{{-- One offer of domains, for whoever made it and whoever it is for (P66). --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\Portfolio\MoveTexts::class;
    $isOffered = $move->status === \App\Enums\DomainMoveStatus::Offered;
@endphp

@section('page-title', $giver ? trans_choice(':count domain to another account|:count domains to another account', $items->count(), ['count' => $items->count()]) : $texts::offer($move))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.moves') }}">{{ __('All moves between accounts') }}</a></p>

    @if ($errors->getBag('move')->has('move'))
        <p class="problem" role="alert">{{ $errors->getBag('move')->first('move') }}</p>
    @endif

    <section class="panel" aria-labelledby="move-heading">
        <h2 id="move-heading">{{ __('The move') }}</h2>
        <p><x-badge :status="$texts::status($move)" /> {{ $texts::about($move, $giver) }}</p>
        <dl class="whois">
            <dt>{{ __('Domains') }}</dt>
            <dd>
                @foreach ($items as $item)
                    @if ($item->domain && ($taker || ($giver && $move->status !== \App\Enums\DomainMoveStatus::Accepted)))
                        <a href="{{ route('account.domains.show', $item->domain) }}">{{ $format::domain($item->domain_name) }}</a><br>
                    @else
                        {{ $format::domain($item->domain_name) }}<br>
                    @endif
                @endforeach
            </dd>
            <dt>{{ __('From') }}</dt>
            <dd>{{ $move->fromAccount?->name ?? '–' }}@if ($move->startedBy) ({{ $move->startedBy->name }})@endif</dd>
            <dt>{{ __('To') }}</dt>
            <dd>{{ $move->to_email ?? '–' }}</dd>
            <dt>{{ __('Forwarded email') }}</dt>
            <dd>{{ $move->with_mail ? __('goes along') : __('ends with the move') }}</dd>
        </dl>

        @if ($giver && $canCancel && $isOffered)
            <form method="POST" action="{{ route('account.moves.cancel', $move) }}" class="actions">
                @csrf
                <button type="submit" class="btn danger small">{{ __('Call the offer off') }}</button>
            </form>
        @endif
    </section>

    @if ($waitingChanges->isNotEmpty())
        @include('account.partials.waiting-changes', ['changes' => $waitingChanges, 'isOwner' => $isOwner])
    @endif

    @if ($answers)
        <livewire:client-area.take-domains :domain-move="$move" />

        <section class="panel" aria-labelledby="decline-heading">
            <h2 id="decline-heading">{{ __('Not for you?') }}</h2>
            <p>{{ __('Turn the offer down, and the domains stay where they are. We tell the other side.') }}</p>
            <form method="POST" action="{{ route('account.moves.decline', $move) }}" class="actions">
                @csrf
                <button type="submit" class="btn ghost small">{{ __('Turn it down') }}</button>
            </form>
        </section>
    @endif

    @if ($taker && $changes->isNotEmpty())
        <section class="panel" aria-labelledby="holders-heading">
            <h2 id="holders-heading">{{ __('The new holder') }}</h2>
            <p>{{ __('The domains are in your account. Until the registry has made the change, each keeps the holder it had.') }}</p>
            <ul class="findings">
                @foreach ($changes as $change)
                    <li>
                        <p><a class="dom-name" href="{{ route('account.domains.holder', $change->domain) }}">{{ $format::domain($change->domain->name) }}</a> <x-badge :status="\App\Portfolio\HolderTexts::status($change)" /></p>
                        <p class="fine">{{ \App\Portfolio\HolderTexts::about($change) }}</p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
