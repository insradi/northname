@extends('layouts.storefront')

{{--
    Writing to the owner of a domain that is for sale (P61). No captcha: the hidden "website" field and the timing stop
    robots, routes/web.php and App\Forwarding\OwnerMessages the flood. Nothing sent here is kept.
--}}
@php
    $name = \App\Support\Localization\LocaleFormat::domain($domain->name);
    $messageError = $errors->first('message');
@endphp

@section('title', __('Write to the owner of :domain', ['domain' => $name]).' · '.config('app.name'))
@section('private', 'yes')

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ $name }}</h1>

            @if (session('owner_message_sent'))
                <p class="flash" role="status">{{ __('Thank you. Your message is on its way to the owner.') }}</p>
            @endif

            <p class="lede">{{ __('The owner of this domain has put it up for sale. Write what you have in mind, and we pass it on.') }}</p>

            <section class="panel" aria-labelledby="form-heading">
                <h2 id="form-heading">{{ __('Write to the owner') }}</h2>
                <form method="POST" action="{{ route('for-sale.send', ['domain' => $domain->name]) }}" class="form-grid">
                    @csrf
                    <input type="hidden" name="started" value="{{ $started }}">
                    <div class="trap" aria-hidden="true">
                        <label for="website">{{ __('Leave this empty') }}</label>
                        <input id="website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
                    </div>

                    <x-field name="name" :label="__('Your name')" :value="old('name')" required maxlength="150" autocomplete="name" />
                    <x-field name="email" type="email" :label="__('Your email')" :value="old('email')" required maxlength="254" autocomplete="email"
                        :hint="__('The owner answers you here.')" />

                    <div class="field wide">
                        <label for="message">{{ __('Message') }}</label>
                        <textarea id="message" name="message" rows="7" required maxlength="{{ config('northname.forwarding.max_message_length') }}" class="prose"
                            @if ($messageError) aria-invalid="true" aria-describedby="message-error" @endif>{{ old('message') }}</textarea>
                        @if ($messageError)
                            <p class="error" id="message-error">{{ $messageError }}</p>
                        @endif
                    </div>

                    <p class="field wide"><button type="submit" class="btn">{{ __('Send') }}</button></p>
                </form>
                <p class="fine">{{ __('Your name, email address and message go to the owner by email. We keep no copy, and we take no part in the sale.') }}
                    <a href="{{ route('legal.privacy') }}">{{ __('Privacy policy') }}</a></p>
            </section>
        </div>
    </section>
@endsection
