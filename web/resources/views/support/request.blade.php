@extends('layouts.storefront')

{{-- A support request for someone without an account (P58), through the signed link in its emails. Private: no index. --}}
@section('private', 'yes')

@section('title', $ticket->reference().' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ __('Support request :reference', ['reference' => $ticket->reference()]) }}</h1>

            @if (session('status'))
                <p class="flash" role="status">{{ session('status') }}</p>
            @endif

            <p class="support-subject">
                <x-badge :status="\App\ClientArea\Labels::supportStatus($ticket)" />
                {{ $ticket->subject }}
            </p>

            @include('support.partials.conversation', ['messages' => $messages, 'ticket' => $ticket])

            @include('support.partials.reply-form', [
                'action' => request()->getRequestUri(),
                'bag' => 'default',
                'closed' => $ticket->status === \App\Enums\SupportTicketStatus::Closed,
            ])
        </div>
    </section>
@endsection
