{{-- Sign-in, registration, password and two-factor pages (P40): the storefront's header and footer around one card. --}}
@extends('layouts.storefront')

@section('private', 'yes')

@section('title')@yield('page-title') · {{ config('app.name') }}@endsection

@section('content')
    <div class="auth">
        <div class="wrap">
            <div class="auth-card">
                @if (session('status'))
                    <p class="flash" role="status">{{ __(session('status')) }}</p>
                @endif

                @yield('card')
            </div>
        </div>
    </div>
@endsection
