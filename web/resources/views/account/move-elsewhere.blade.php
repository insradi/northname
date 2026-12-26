@extends('layouts.account')

{{-- An offer of domains opened by somebody it wasn't sent to (P66). It says nothing about the offer. --}}
@section('page-title', __('This offer is for somebody else'))
@section('section', 'domains')

@section('page')
    <p class="intro">{{ __('You are signed in as :email, and the offer was sent to another address. Sign out, and sign in with the address the email came to. If you have no account with it yet, create one: that is free.', ['email' => auth()->user()->email]) }}</p>
    <p class="fine">{{ __('Or ask the sender to call it off, and to offer the domains to :email instead.', ['email' => auth()->user()->email]) }}</p>
@endsection
