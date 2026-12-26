@extends('layouts.storefront')

{{--
    One of the free tools (P70): its form, then what was found (`@section('result')`), and what the tool is good for
    (`@section('about')`) while nothing has been looked up. $tool, $typed, $result and $problem come from ToolController.
--}}
@php
    $data = \App\Storefront\StructuredData::class;
    $address = route($tool->route());
@endphp

@section('title', ($typed === '' ? '' : $typed.' · ').$tool->title().' · '.config('app.name'))
@section('description', $tool->summary())
@section('canonical', $address)
@if ($typed !== '')
    @section('noindex', 'yes')
@endif
@section('structured', $data::script($data::tool($tool->title(), $tool->summary(), $address), $data::breadcrumbs([__('Free tools') => route('tools'), $tool->title() => $address])))

@section('content')
    <section class="page">
        <div class="wrap rules legal tool">
            <h1>{{ $tool->title() }}</h1>
            <p class="lede">{{ $tool->summary() }}</p>

            <nav class="tabs" aria-label="{{ __('Free tools') }}">
                @foreach (\App\Tools\Tool::cases() as $other)
                    <a href="{{ $typed === '' || $problem !== null ? route($other->route()) : route($other->route(), ['name' => $typed]) }}" @if ($typed !== '') rel="nofollow" @endif @if ($other === $tool) aria-current="page" @endif>{{ $other->title() }}</a>
                @endforeach
            </nav>

            <form method="GET" action="{{ $address }}" class="filters" data-lookup>
                <div class="field">
                    <label for="name">{{ $tool->label() }}</label>
                    <input id="name" name="name" type="text" value="{{ $typed }}" required maxlength="300" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="example.com"
                           @if ($problem !== null) aria-invalid="true" aria-describedby="problem" @endif>
                </div>
                @yield('fields')
                <button type="submit" class="btn small">{{ __('Look up') }}</button>
            </form>

            @if ($problem !== null)
                <p class="problem" id="problem" role="alert">{{ $problem }}</p>
            @endif

            @if ($result !== null)
                @yield('result')
            @else
                @yield('about')
            @endif
        </div>
    </section>
@endsection
