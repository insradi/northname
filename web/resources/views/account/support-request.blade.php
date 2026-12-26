@extends('layouts.account')

{{-- One support request (P58): what it is about, the conversation, and writing again or closing it. --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $closed = $ticket->status === \App\Enums\SupportTicketStatus::Closed;
    $domain = $ticket->domain;
    $order = $ticket->order;
@endphp

@section('page-title', $ticket->subject)
@section('section', 'support')

@section('page')
    <p class="intro">
        <x-badge :status="\App\ClientArea\Labels::supportStatus($ticket)" />
        {{ __('Request :reference, sent :date', ['reference' => $ticket->reference(), 'date' => $format::dateTime($ticket->created_at)]) }}
    </p>

    @if (($domain && $domain->account_id === $ticket->account_id) || ($order && $order->account_id === $ticket->account_id))
        <dl class="whois support-about">
            @if ($domain && $domain->account_id === $ticket->account_id)
                <dt>{{ __('Domain') }}</dt>
                <dd><a href="{{ route('account.domains.show', $domain) }}">@domain($domain->name)</a></dd>
            @endif
            @if ($order && $order->account_id === $ticket->account_id)
                <dt>{{ __('Order') }}</dt>
                <dd><a href="{{ route('account.orders.show', $order->uuid) }}">{{ \App\Notifications\OrderPlaced::number($order) }}</a></dd>
            @endif
        </dl>
    @endif

    @if ($ticket->status === \App\Enums\SupportTicketStatus::Open)
        <p class="info">{{ __('We usually answer within :period, and we will email you when we do.', ['period' => \App\Privacy\Period::minutes(config('northname.support.response_hours') * 60)]) }}</p>
    @endif

    @include('support.partials.conversation', ['messages' => $messages, 'ticket' => $ticket])

    @include('support.partials.reply-form', ['action' => route('account.support.reply', $ticket->uuid), 'bag' => 'reply', 'closed' => $closed])

    @unless ($closed)
        <form method="POST" action="{{ route('account.support.close', $ticket->uuid) }}" class="actions support-close">
            @csrf
            <button type="submit" class="btn ghost small">{{ __('Solved: close the request') }}</button>
        </form>
    @endunless

    <p class="fine"><a href="{{ route('account.support') }}">{{ __('All support requests') }}</a></p>
@endsection
