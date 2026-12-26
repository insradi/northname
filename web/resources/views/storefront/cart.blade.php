@extends('layouts.storefront')

@section('title', __('Your cart').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ __('Your cart') }}</h1>
            @include('storefront.partials.ordering-for')
            <livewire:storefront.cart-page :locale="app()->getLocale()" />
        </div>
    </section>
@endsection
