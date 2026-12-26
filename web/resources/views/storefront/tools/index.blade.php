@extends('layouts.storefront')

{{-- The free tools (P70). --}}
@php($intro = __('Look into any domain, yours or somebody else’s. They cost nothing, and you needn’t sign in.'))

@section('title', __('Free tools').' · '.config('app.name'))
@section('description', $intro)

@section('content')
    <section class="page">
        <div class="wrap rules">
            <h1>{{ __('Free tools') }}</h1>
            <p class="lede">{{ $intro }}</p>
            <ul class="templates">
                @foreach ($tools as $tool)
                    <li><a href="{{ route($tool->route()) }}"><b>{{ $tool->title() }}</b><small>{{ $tool->summary() }}</small></a></li>
                @endforeach
            </ul>
            <p>{{ __('We keep no list of what you look up. Domains in your account get all of these checks every night, and more, and we tell you what to put right.') }}</p>
            <p><a href="{{ route('guides') }}">{{ __('Guides') }}</a></p>
        </div>
    </section>
@endsection
