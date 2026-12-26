@extends('layouts.storefront')

{{-- Reporting abuse (P48). No captcha: the hidden "website" field and the timing stop robots, routes/web.php the flood. --}}
@php
    $sent = session('abuse_sent');
    $categoryError = $errors->first('category');
    $evidenceError = $errors->first('evidence');
@endphp

@section('title', __('Report abuse').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ __('Report abuse') }}</h1>

            @if ($sent !== null)
                <p class="flash" role="status">
                    {{ $sent === '' ? __('Thank you. Your report has been sent.') : __('Thank you. Your report :reference has been sent.', ['reference' => $sent]) }}
                </p>
            @endif

            <p class="lede">{{ __('Tell us about a domain registered through :brand that is used for phishing, malware, spam or other abuse. We look at every report, and we never tell the domain holder who reported it.') }}
                <a href="{{ route('legal.abuse') }}">{{ __('How we handle reports') }}</a></p>

            <section class="panel" aria-labelledby="csam-heading">
                <h2 id="csam-heading">{{ __('Child sexual abuse material') }}</h2>
                <p>{{ __('Never send images or files of it, to us or to anyone. Tell us the address where you saw it, and report it to the police or to a hotline as well.') }}</p>
                <p>
                    <a href="{{ config('northname.abuse.csam_hotlines.fi') }}" rel="noopener">{{ __('Nettivihje, the hotline in Finland') }}</a>
                    · <a href="{{ config('northname.abuse.csam_hotlines.international') }}" rel="noopener">{{ __('INHOPE hotlines in other countries') }}</a>
                </p>
            </section>

            <section class="panel" aria-labelledby="form-heading">
                <h2 id="form-heading">{{ __('Your report') }}</h2>
                <form method="POST" action="{{ route('abuse.store') }}" class="form-grid">
                    @csrf
                    <input type="hidden" name="started" value="{{ $started }}">
                    <div class="trap" aria-hidden="true">
                        <label for="website">{{ __('Leave this empty') }}</label>
                        <input id="website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
                    </div>

                    <div class="field wide">
                        <label for="category">{{ __('What is the domain used for?') }}</label>
                        <select id="category" name="category" required @if ($categoryError) aria-invalid="true" aria-describedby="category-error" @endif>
                            <option value="">{{ __('Choose one') }}</option>
                            @foreach ($categories as $value => $label)
                                <option value="{{ $value }}" @selected(old('category') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @if ($categoryError)
                            <p class="error" id="category-error">{{ $categoryError }}</p>
                        @endif
                    </div>

                    <x-field name="domain" :label="__('Domain or web address')" :value="old('domain')" required wide
                        :hint="__('For example example.com or https://example.com/login')" />

                    <div class="field wide">
                        <label for="evidence">{{ __('What did you see?') }}</label>
                        <textarea id="evidence" name="evidence" rows="7" required maxlength="5000"
                            aria-describedby="evidence-hint{{ $evidenceError ? ' evidence-error' : '' }}"
                            @if ($evidenceError) aria-invalid="true" @endif>{{ old('evidence') }}</textarea>
                        <p class="fine" id="evidence-hint">{{ __('The addresses of the pages or emails, when you saw them, and anything else that shows the abuse. Text only: no attachments.') }}</p>
                        @if ($evidenceError)
                            <p class="error" id="evidence-error">{{ $evidenceError }}</p>
                        @endif
                    </div>

                    <x-field name="name" :label="__('Your name (optional)')" :value="old('name')" autocomplete="name" />
                    <x-field name="email" type="email" :label="__('Your email (optional)')" :value="old('email')" autocomplete="email"
                        :hint="__('We confirm the report and tell you when it is closed.')" />
                    <x-field name="organisation" :label="__('Organisation (optional)')" :value="old('organisation')" autocomplete="organization" wide />

                    <div class="field wide">
                        <label class="choice">
                            <input type="checkbox" name="authority" value="1" @checked(old('authority'))>
                            <span>{{ __('I report for the police or another public authority') }}</span>
                        </label>
                    </div>

                    <p class="field wide"><button type="submit" class="btn">{{ __('Send report') }}</button></p>
                </form>
                <p class="fine">{{ __('We keep what you send, and the address it came from, to handle the report and to stop misuse of this form.') }}</p>
            </section>
        </div>
    </section>
@endsection
