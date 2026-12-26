@extends('layouts.account')

@section('page-title', __('Profile'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'profile'])
@endsection

@section('page')
    <section class="panel" aria-labelledby="details-heading">
        <h2 id="details-heading">{{ __('Your details') }}</h2>
        <form method="POST" action="{{ url('/user/profile-information') }}" class="form-grid">
            @csrf
            @method('PUT')
            <x-field name="name" :label="__('Name')" bag="updateProfileInformation" :value="old('name', $user->name)" required autocomplete="name" />
            <x-field name="email" type="email" :label="__('Email')" bag="updateProfileInformation" :value="old('email', $user->email)" required autocomplete="email"
                :hint="__('If you change it, we send a link to the new address and you confirm it before you continue.')" />
            <x-field name="identity_password" type="password" :label="__('Your password')" bag="updateProfileInformation" autocomplete="current-password"
                :hint="__('Only needed for a new email address.')" />
            @if ($user->hasEnabledTwoFactorAuthentication())
                <x-field name="identity_code" :label="__('Authenticator code')" bag="updateProfileInformation" inputmode="numeric" autocomplete="one-time-code"
                    :hint="__('Only needed for a new email address.')" />
            @endif
            <p class="field wide"><button type="submit" class="btn">{{ __('Save') }}</button></p>
        </form>
    </section>

    <section class="panel" aria-labelledby="password-heading">
        <h2 id="password-heading">{{ __('Password') }}</h2>
        <form method="POST" action="{{ url('/user/password') }}" class="form-grid">
            @csrf
            @method('PUT')
            <x-field name="current_password" type="password" :label="__('Current password')" bag="updatePassword" required autocomplete="current-password" wide />
            <x-field name="password" type="password" :label="__('New password')" bag="updatePassword" required autocomplete="new-password" />
            <x-field name="password_confirmation" type="password" :label="__('Confirm new password')" bag="updatePassword" required autocomplete="new-password" />
            <p class="field wide"><button type="submit" class="btn">{{ __('Change password') }}</button></p>
        </form>
    </section>

    <section class="panel" aria-labelledby="language-heading">
        <h2 id="language-heading">{{ __('Language') }}</h2>
        <p>{{ __('Emails and this site use the language you choose at the top of the page. Now: :language.', ['language' => \App\Support\Localization\Locales::name($user->preferredLocale())]) }}</p>
    </section>
@endsection
