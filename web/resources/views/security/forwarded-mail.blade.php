{{-- Whether email may be forwarded to a mailbox (P62): its reader says yes, or no at any time. --}}
@extends('layouts.auth')

@php
    $stopped = $destination->stopped_at !== null;
    $agreed = $destination->confirmed_at !== null && ! $stopped;
@endphp

@section('page-title', __('Forwarded email'))

@section('card')
    <h1>{{ __('Forwarded email') }}</h1>

    @if ($answered)
        <p class="flash" role="status">{{ $agreed ? __('Thank you. Email is forwarded to :address from now on.', ['address' => $destination->address]) : __('Nothing is forwarded to :address any more.', ['address' => $destination->address]) }}</p>
    @endif

    @if ($addresses === [])
        <p class="intro">{{ __('No address is forwarded to :address at the moment.', ['address' => $destination->address]) }}</p>
    @else
        <p class="intro">{{ match (true) {
            $agreed => __('Email that comes to these addresses is forwarded to :address:', ['address' => $destination->address]),
            $stopped => __('Email that comes to these addresses would be forwarded to :address, but you said no:', ['address' => $destination->address]),
            default => __('Shall email that comes to these addresses be forwarded to :address?', ['address' => $destination->address]),
        } }}</p>
        <ul>
            @foreach ($addresses as $address)
                <li class="dom-name">{{ $address }}</li>
            @endforeach
        </ul>
        <form method="POST" action="{{ request()->getRequestUri() }}" class="stack">
            @csrf
            @if ($agreed)
                <button type="submit" name="answer" value="no" class="btn danger">{{ __('Stop forwarding') }}</button>
            @else
                <button type="submit" name="answer" value="yes" class="btn">{{ __('Yes, forward it') }}</button>
                @if (! $stopped)
                    <button type="submit" name="answer" value="no" class="btn ghost">{{ __('No, don’t forward it') }}</button>
                @endif
            @endif
        </form>
        <p class="fine">{{ __('Keep the link to this page: with it you can change your answer.') }}</p>
    @endif
@endsection
