@extends('layouts.storefront')

@section('title', __('Checkout').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ __('Checkout') }}</h1>
            @include('storefront.partials.ordering-for')
            @if (\App\Checkout\NewOrders::open())
                <livewire:storefront.checkout-page :locale="app()->getLocale()" />
            @else
                <p class="lede">{{ \App\Checkout\NewOrders::closedText() }}</p>
            @endif
        </div>
    </section>
@endsection
