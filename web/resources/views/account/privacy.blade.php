@extends('layouts.account')

{{-- Account → Your data (P57): download it, or close the account. --}}
@section('page-title', __('Your data'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'privacy'])
@endsection

@section('page')
    <p class="intro">
        {{ __('Download what we hold about you, or close your :brand account.') }}
        <a href="{{ route('legal.privacy', ['locale' => app()->getLocale()]) }}#retention">{{ __('How long we keep your data') }}</a>
    </p>

    <section class="panel" aria-labelledby="export-heading">
        <h2 id="export-heading">{{ __('Download your data') }}</h2>
        <p>{{ __('One file with your details and every account you are in: its holders, domains, DNS zones, orders, invoices, payments, credit and support requests, the security log about you and the emails we sent you. Identity codes, dates of birth and transfer codes are left out, for your safety.') }}</p>
        <form method="POST" action="{{ route('account.privacy.export') }}" class="form-grid">
            @csrf
            <x-field name="password" type="password" id="export-password" :label="__('Your password')" bag="export" required autocomplete="current-password" />
            @if ($user->hasEnabledTwoFactorAuthentication())
                <x-field name="code" id="export-code" :label="__('Authenticator code')" bag="export" inputmode="numeric" required autocomplete="one-time-code" />
            @endif
            <p class="field wide"><button type="submit" class="btn">{{ __('Download') }}</button></p>
        </form>
    </section>

    <section class="panel" aria-labelledby="close-heading">
        <h2 id="close-heading">{{ __('Close your account') }}</h2>
        <p>{{ __('You can no longer sign in, and we remove your details within :period. You leave every account you share with another owner; an account only you are in closes with you.', ['period' => \App\Privacy\Period::days($days)]) }}</p>
        <p>{{ __('What the law has us keep stays as long as it says: invoices and payment records under the bookkeeping rules, and the record of the emails we sent you.') }}</p>

        @if ($bonusLost > 0)
            <p>{{ __('Your bonus of :amount for invitations goes with the account. We don’t pay it out.', ['amount' => \App\Support\Localization\LocaleFormat::money($bonusLost)]) }}</p>
        @endif

        @if ($blockers !== [])
            <p>{{ __('Before you can close it:') }}</p>
            <ul class="blockers">
                @foreach ($blockers as $blocker)
                    <li>{{ $blocker }}</li>
                @endforeach
            </ul>
        @else
            <form method="POST" action="{{ route('account.privacy.close') }}" class="form-grid">
                @csrf
                <x-field name="password" type="password" id="close-password" :label="__('Your password')" bag="close" required autocomplete="current-password" />
                @if ($user->hasEnabledTwoFactorAuthentication())
                    <x-field name="code" id="close-code" :label="__('Authenticator code')" bag="close" inputmode="numeric" required autocomplete="one-time-code" />
                @endif
                <div class="field wide">
                    <label class="choice">
                        <input type="checkbox" name="confirm" value="1" required
                            @if ($errors->getBag('close')->has('confirm')) aria-invalid="true" aria-describedby="close-confirm-error" @endif>
                        <span>{{ __('I understand that this can’t be undone.') }}</span>
                    </label>
                    @if ($errors->getBag('close')->has('confirm'))
                        <p class="error" id="close-confirm-error">{{ $errors->getBag('close')->first('confirm') }}</p>
                    @endif
                </div>
                <p class="field wide"><button type="submit" class="btn danger">{{ __('Close my account') }}</button></p>
            </form>
        @endif
    </section>
@endsection
