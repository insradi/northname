@extends('layouts.storefront')

{{-- A guide (P70): resources/guides/{locale}/{name}.md, read by App\Guides\Guides. --}}
@php
    $data = \App\Storefront\StructuredData::class;
    $address = route('guides.show', ['guide' => $guide->name]);
@endphp

@section('title', $guide->title.' · '.config('app.name'))
@section('description', $guide->summary)
@section('structured', $data::script($data::article($guide->title, $guide->summary, $address), $data::breadcrumbs([__('Guides') => route('guides'), $guide->title => $address])))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            @include('storefront.partials.crumbs', ['crumbs' => [__('Guides') => route('guides')], 'here' => $guide->title])
            <h1>{{ $guide->title }}</h1>
            <p class="lede">{{ $guide->summary }}</p>

            @if (count($guide->sections) > 3)
                <nav class="contents" aria-label="{{ __('On this page') }}">
                    <ul>
                        @foreach ($guide->sections as $id => $heading)
                            <li><a href="#{{ $id }}">{{ $heading }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif

            {!! $guide->html !!}
        </div>
    </section>
@endsection
