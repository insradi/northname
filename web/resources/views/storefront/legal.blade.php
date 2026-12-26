@extends('layouts.storefront')

{{-- A legal text (P50): resources/legal/{locale}/{document}.md, read by App\Legal\LegalDocuments. --}}
@php
    $text = app(\App\Legal\LegalDocuments::class)->get($document);
@endphp

@section('title', $text->title.' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            <h1>{{ $text->title }}</h1>
            <p class="lede">{{ $text->summary }}</p>
            <p class="fine">{{ __('In force since :date.', ['date' => \App\Support\Localization\LocaleFormat::date(\Illuminate\Support\Carbon::parse($text->version))]) }}</p>

            @unless (\App\Legal\LegalDocuments::reviewed())
                <p class="info">{{ __('This is a draft. A lawyer hasn’t checked it yet.') }}</p>
            @endunless

            @if (count($text->sections) > 5)
                <nav class="contents" aria-label="{{ __('On this page') }}">
                    <ul>
                        @foreach ($text->sections as $id => $heading)
                            <li><a href="#{{ $id }}">{{ $heading }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif

            {!! $text->html !!}
        </div>
    </section>
@endsection
