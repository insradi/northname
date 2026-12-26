{{-- Shown to staff who open a customer page (EnsureCustomer, P40). Staff-only, so plain English like the admin panel. --}}
@extends('layouts.auth')

@section('page-title', 'Signed in as staff')

@section('card')
    <h1>Signed in as staff</h1>
    <p class="intro">You are signed in with the staff account {{ $user->email }}. The client area and checkout are for customer accounts, so staff can't open them.</p>
    <p class="intro">To see the client area as a customer does, open a private window and sign in there with a customer account.</p>

    <p><a class="btn" href="{{ url('/admin') }}">Open the admin panel</a></p>

    <form method="POST" action="{{ url('/logout') }}" class="auth-links">
        @csrf
        <button type="submit" class="linkbtn">Sign out</button>
    </form>
@endsection
