{{-- The way in. Staff share this sign-in with the admin panel and have no client area (P40). --}}
@auth
    @if (auth()->user()->is_staff)
        <a class="account-link" href="{{ url('/admin') }}">Admin</a>
    @else
        <a class="account-link" href="{{ route('account') }}">{{ __('Your account') }}</a>
    @endif
@else
    <a class="account-link" href="{{ url('/login') }}">{{ __('Sign in') }}</a>
@endauth
