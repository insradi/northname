@extends('layouts.storefront')

{{-- The list of guides (P70): about some endings, how things are done, and the free tools. --}}
@php($intro = __('What is worth knowing before you register a domain, move one or set up email on it.'))

@section('title', __('Guides').' · '.config('app.name'))
@section('description', $intro)

@section('content')
    <section class="page">
        <div class="wrap rules">
            <h1>{{ __('Guides') }}</h1>
            <p class="lede">{{ $intro }}</p>

            <h2 id="how">{{ __('How it is done') }}</h2>
            <ul class="templates">
                @foreach ($guides as $guide)
                    <li><a href="{{ route('guides.show', ['guide' => $guide->name]) }}"><b>{{ $guide->title }}</b><small>{{ $guide->summary }}</small></a></li>
                @endforeach
            </ul>

            @if ($endings !== [])
                <h2 id="endings">{{ __('About endings') }}</h2>
                <ul class="templates">
                    @foreach ($endings as $ending => $guide)
                        <li><a href="{{ route('domains.ending', ['ending' => $ending]) }}"><b>{{ $guide->title }}</b><small>{{ $guide->summary }}</small></a></li>
                    @endforeach
                </ul>
            @endif
            <p>{{ trans_choice('We sell :count ending, and it has a page with its prices and rules.|We sell :count endings, and each has a page with its prices and rules.', $count) }}
                <a href="{{ route('prices') }}">{{ __('All endings and prices') }}</a></p>

            <h2 id="tools">{{ __('Free tools') }}</h2>
            <ul class="templates">
                @foreach ($tools as $tool)
                    <li><a href="{{ route($tool->route()) }}"><b>{{ $tool->title() }}</b><small>{{ $tool->summary() }}</small></a></li>
                @endforeach
            </ul>
        </div>
    </section>
@endsection
