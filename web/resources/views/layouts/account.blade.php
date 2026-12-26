{{--
    The client area (P40): the storefront's header and footer, the account being worked in (with a switch for people in
    several), the navigation with its badges, and the page. Pages set `page-title`, optionally `section` (which nav item
    is current) and `page`.
--}}
@extends('layouts.storefront')

@section('private', 'yes')

@section('title')@yield('page-title') · {{ config('app.name') }}@endsection

@section('content')
    @php
        $shell = \App\ClientArea\AccountShell::for(auth()->user());
        $current = trim($__env->yieldContent('section', 'account'));
        $nav = [
            'domains' => [route('account.domains'), __('Domains'), $shell?->domainsNeedingAttention ?? 0, __('need attention')],
            'orders' => [route('account.orders'), __('Orders'), $shell?->ordersWaiting ?? 0, __('awaiting payment')],
            'invoices' => [route('account.invoices'), __('Invoices'), 0, ''],
            'credit' => [route('account.credit'), __('Credit'), 0, ''],
            'support' => [route('account.support'), __('Support'), $shell?->supportAnswered ?? 0, __('answered by us')],
            'account' => [route('account'), __('Account'), 0, ''],
        ];
    @endphp

    <div class="account">
        <div class="wrap">
            <div class="account-head">
                <p>
                    {{ __('Signed in as :email', ['email' => $shell?->user->email]) }}
                    @if ($shell && $shell->accounts->count() === 1)
                        · {{ $shell->account->name }}
                    @endif
                </p>

                @if ($shell && $shell->accounts->count() > 1)
                    <form method="POST" action="{{ route('account.switch') }}">
                        @csrf
                        <label for="account-switch">{{ __('Working in') }}</label>
                        <select id="account-switch" name="account">
                            @foreach ($shell->accounts as $choice)
                                <option value="{{ $choice->id }}" @selected($choice->id === $shell->account->id)>{{ $choice->name }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn ghost small">{{ __('Switch') }}</button>
                    </form>
                @endif

                <form method="POST" action="{{ url('/logout') }}">
                    @csrf
                    <button type="submit" class="linkbtn">{{ __('Sign out') }}</button>
                </form>
            </div>

            <nav class="account-nav" aria-label="{{ __('Your account') }}">
                @foreach ($nav as $key => [$href, $label, $count, $countLabel])
                    <a href="{{ $href }}" @if ($key === $current) aria-current="page" @endif>
                        {{ $label }}
                        @if ($count > 0)
                            <span class="badge busy">{{ $count }}<span class="visually-hidden"> {{ $countLabel }}</span></span>
                        @endif
                    </a>
                @endforeach
            </nav>

            @hasSection('subnav')
                @yield('subnav')
            @endif

            @if ($shell?->account->isFrozen())
                <p class="warning" role="alert">{{ __('This account is frozen after a payment was reversed. Its domains stay locked and can’t be moved away until it is sorted out. Contact us.') }}</p>
            @endif

            @if (session('status'))
                <p class="flash" role="status">{{ __(session('status')) }}</p>
            @endif

            <h1>@yield('page-title')</h1>

            @yield('page')
        </div>
    </div>
@endsection
