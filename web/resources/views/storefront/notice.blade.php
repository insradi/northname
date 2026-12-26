@extends('layouts.storefront')

{{-- A notice to customers (P56), as App\Notices\NoticeSender has sent it. It isn't for search engines: it is news for a while. --}}
@section('noindex', 'yes')
@section('title', $text->subject.' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            <h1>{{ $text->subject }}</h1>
            <p class="fine">{{ __('A notice to our customers, :date.', ['date' => \App\Support\Localization\LocaleFormat::date($notice->started_at)]) }}</p>

            {{ $text->html() }}
        </div>
    </section>
@endsection
