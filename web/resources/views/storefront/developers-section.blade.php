@extends('layouts.storefront')

{{-- One page of the API's documentation (P74), in English, drawn from App\Api\Spec. --}}
@section('title', $heading.' · '.__('API for developers').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules developers">
            <h1 lang="en">{{ $heading }}</h1>
            @if (app()->getLocale() !== 'en')
                <p class="lede">{{ __('This part is in English.') }}</p>
            @endif

            @include('storefront.partials.developers-nav')

            <div lang="en">
                @include('storefront.developers.'.$view)
            </div>
        </div>
    </section>
@endsection
