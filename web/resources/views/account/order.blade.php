@extends('layouts.account')

@php
    $number = \App\Notifications\OrderPlaced::number($order);
    $format = \App\Support\Localization\LocaleFormat::class;
@endphp

@section('page-title', __('Order :number', ['number' => $number]))
@section('section', 'orders')

@section('page')
    <p class="intro">
        <x-badge :status="\App\ClientArea\Labels::orderStatus($order)" />
        @if ($order->placed_at) {{ __('Placed :date', ['date' => $format::dateTime($order->placed_at)]) }} @endif
    </p>

    {{-- An order being checked (P47). It says what is happening and no more: why is between us and the checks. --}}
    @if ($order->awaitsReview())
        <p class="info">
            {{ __('We are checking this order before registering it. It usually takes a few hours, and we will email you if there is a problem. Your payment has arrived.') }}
        </p>
    @endif

    <livewire:client-area.order-items :of="$order" />

    @if ($order->status === \App\Enums\OrderStatus::PendingPayment && $paymentRequest)
        <section class="panel" aria-labelledby="pay-heading">
            <h2 id="pay-heading">{{ __('Please pay with :method by :date.', ['method' => \App\Checkout\PaymentMethods::label($paymentRequest->gateway), 'date' => $format::dateTime($paymentRequest->expires_at)]) }}</h2>
            @if ($paidCents > 0)
                <p>{{ __('Received so far: :paid. Still due: :due.', ['paid' => $format::money($paidCents), 'due' => $format::money(max(0, $paymentRequest->amount_cents - $paidCents))]) }}</p>
            @endif
            @if ($instructions)
                <p>{{ $instructions->summary }}</p>
                @if ($instructions->details !== [])
                    <dl class="whois">
                        @foreach ($instructions->details as $label => $value)
                            <dt>{{ $label }}</dt>
                            <dd>{{ $value }}</dd>
                        @endforeach
                    </dl>
                @endif
                @if ($instructions->redirectUrl)
                    <p><a class="btn" href="{{ $instructions->redirectUrl }}">{{ __('Continue to payment') }}</a></p>
                @endif
            @else
                <p class="muted">{{ __('Payment instructions will appear here as soon as this payment method is switched on.') }}</p>
            @endif
        </section>
    @elseif ($order->paid_at && $order->total_cents > 0)
        <p class="fine">
            {{ __('Paid :date', ['date' => $format::dateTime($order->paid_at)]) }}
            @if ($paymentRequest)
                · {{ \App\Checkout\PaymentMethods::label($paymentRequest->gateway) }}
            @endif
        </p>
    @endif

    @if ($withdrawBy)
        <section class="panel" aria-labelledby="withdraw-heading">
            <h2 id="withdraw-heading">{{ __('Right of withdrawal') }}</h2>
            <p>{{ __('If you are a consumer, you can withdraw from this order until :date, for whatever hasn’t been carried out yet.', ['date' => $format::date($withdrawBy)]) }}
                <a href="{{ route('legal.refunds', ['locale' => app()->getLocale()]) }}#withdrawal">{{ __('Refunds and right of withdrawal') }}</a></p>
            <p><a class="btn ghost small" href="{{ route('withdraw', ['locale' => app()->getLocale(), 'order' => $number]) }}">{{ __('Withdraw from this order') }}</a></p>
        </section>
    @endif

    @if ($order->contact)
        <section class="panel" aria-labelledby="holder-heading">
            <h2 id="holder-heading">{{ __('Domain holder') }}</h2>
            <p>{{ $order->contact->displayName() }}, {{ $order->contact->city }}</p>
        </section>
    @endif

    @if ($order->agreements->isNotEmpty())
        <section class="panel" aria-labelledby="terms-heading">
            <h2 id="terms-heading">{{ __('Terms you accepted') }}</h2>
            <ul>
                @foreach ($order->agreements as $agreement)
                    <li><a href="{{ $agreement->url }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::ucfirst(\App\Checkout\Agreements::label($agreement->key)) }}</a> ({{ $agreement->version }})</li>
                @endforeach
            </ul>
        </section>
    @endif

    <p class="fine">
        <a href="{{ route('account.support.create', ['order' => $order->uuid]) }}">{{ __('Ask us about this order') }}</a>
        · <a href="{{ route('account.orders') }}">{{ __('All orders') }}</a>
    </p>
@endsection
