@extends('layouts.storefront')

{{-- The test payment of a demo (P76, App\Payments\Gateways\DemoGateway). --}}
@section('private', 'yes')
@section('title', __('Test payment').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            <h1>{{ __('Test payment') }}</h1>
            <p>{{ __('A real shop would send you to a payment company now, or show you its bank details. Here you say what happens.') }}</p>
            <p>{{ __('To pay: :amount', ['amount' => \App\Support\Localization\LocaleFormat::money($dueCents)]) }}</p>
            <form method="POST" action="{{ route('payments.demo.pay', $paymentRequest->uuid) }}" class="demo-pay">
                @csrf
                <button type="submit" class="btn" name="arrives" value="all">{{ __('All of it arrives') }}</button>
                <button type="submit" class="btn ghost" name="arrives" value="half">{{ __('Half of it arrives') }}</button>
                <button type="submit" class="btn ghost" name="arrives" value="nothing">{{ __('Nothing arrives') }}</button>
            </form>
        </div>
    </section>
@endsection
