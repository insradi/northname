@extends('layouts.account')

@section('page-title', __('Security'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'security'])
@endsection

@section('page')
    <section class="panel" aria-labelledby="two-factor-heading">
        <h2 id="two-factor-heading">{{ __('Two-factor authentication') }}</h2>

        @if (! $user->two_factor_secret)
            <p>{{ __('Protect your account with a code from an authenticator app in addition to your password.') }}</p>
            <form method="POST" action="{{ url('/user/two-factor-authentication') }}">
                @csrf
                <p><x-button>{{ __('Turn on two-factor authentication') }}</x-button></p>
            </form>
        @elseif (! $user->two_factor_confirmed_at)
            <p>{{ __('Scan this QR code with your authenticator app, then enter the 6-digit code it shows.') }}</p>
            <div class="qr">{!! $user->twoFactorQrCodeSvg() !!}</div>
            <p class="fine">{{ __('Setup key: :key', ['key' => decrypt($user->two_factor_secret)]) }}</p>

            <form method="POST" action="{{ url('/user/confirmed-two-factor-authentication') }}" class="stack">
                @csrf
                <x-field name="code" :label="__('Code')" bag="confirmTwoFactorAuthentication" inputmode="numeric" autocomplete="one-time-code" required autofocus />
                <p><x-button>{{ __('Confirm') }}</x-button></p>
            </form>
        @else
            <p>{{ __('Two-factor authentication is on.') }}</p>

            @if (in_array(session('status'), ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true))
                <div class="info">
                    <p>{{ __('Recovery codes: each works once if you lose your authenticator app. Store them somewhere safe.') }}</p>
                    <ul class="codes">
                        @foreach ($user->recoveryCodes() as $code)
                            <li>{{ $code }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="actions">
                <form method="POST" action="{{ url('/user/two-factor-recovery-codes') }}">
                    @csrf
                    <x-button class="ghost small">{{ __('Generate new recovery codes') }}</x-button>
                </form>
                <form method="POST" action="{{ url('/user/two-factor-authentication') }}">
                    @csrf
                    @method('DELETE')
                    <x-button class="danger small">{{ __('Turn off two-factor authentication') }}</x-button>
                </form>
            </div>
            <p class="fine">{{ __('Turning it off tells the owners and technical members of your accounts by email.') }}</p>
        @endif
    </section>

    {{-- The account's change delay (P49). --}}
    <section class="panel" aria-labelledby="change-delay-heading">
        <h2 id="change-delay-heading">{{ __('Change delay') }}</h2>
        <p>{{ __('With the change delay on, changes that could hand this account or its domains to someone else wait :hours hours before they are made: new nameservers, transfer codes, unlocking a domain, a new holder, giving domains to another account, removing someone and taking the owner role from someone. Every owner gets an email with links to confirm or cancel each one.', ['hours' => $delayHours]) }}</p>
        <p><strong>{{ $account->delaysChanges() ? __('The change delay is on.') : __('The change delay is off.') }}</strong></p>

        @if ($errors->getBag('changeDelay')->has('on'))
            <p class="error">{{ $errors->getBag('changeDelay')->first('on') }}</p>
        @endif

        @if ($isOwner)
            <form method="POST" action="{{ route('account.change-delay') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="on" value="{{ $account->delaysChanges() ? 0 : 1 }}">
                <x-button class="ghost small">{{ $account->delaysChanges() ? __('Turn the change delay off') : __('Turn the change delay on') }}</x-button>
            </form>
            @if ($account->delaysChanges())
                <p class="fine">{{ __('Turning it off is a change like the others: it waits :hours hours too.', ['hours' => $delayHours]) }}</p>
            @endif
        @else
            <p class="muted">{{ __('Only the account’s owners can switch the change delay.') }}</p>
        @endif
    </section>

    @if ($waitingChanges->isNotEmpty())
        @include('account.partials.waiting-changes', ['changes' => $waitingChanges, 'isOwner' => $isOwner])
    @endif
@endsection
