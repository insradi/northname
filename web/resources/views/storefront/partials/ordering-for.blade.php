{{-- Whose order this will be, for somebody who works in several accounts (P51). --}}
@php
    $orderingUser = auth()->user();
    $orderingFor = $orderingUser instanceof \App\Models\User && ! $orderingUser->is_staff && $orderingUser->accounts()->count() > 1
        ? app(\App\ClientArea\CurrentAccount::class)->for($orderingUser)
        : null;
@endphp
@if ($orderingFor !== null)
    <p>{{ __('You are ordering for the account :account.', ['account' => $orderingFor->name]) }}
        <a href="{{ route('account') }}">{{ __('Choose another account') }}</a></p>
@endif
