@extends('layouts.storefront')

{{--
    Support (P58): the public form for anyone not signed in; a signed-in customer writes from the client area instead,
    so the request carries their account. No captcha: the hidden "website" field and the timing stop robots,
    routes/web.php the flood, and a daily limit per email address anyone using us to flood someone else's mailbox.
--}}
@php
    $sent = session('support_sent');
    $messageError = $errors->first('message');
    $period = \App\Privacy\Period::minutes(config('northname.support.response_hours') * 60);
@endphp

@section('title', __('Support').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ __('Support') }}</h1>

            @if ($sent !== null)
                <p class="flash" role="status">
                    {{ $sent === '' ? __('Thank you. Your message has been sent.') : __('Thank you. We received your request :reference and emailed you a link to the conversation.', ['reference' => $sent]) }}
                </p>
            @endif

            <p class="lede">{{ __('Questions about a domain, an order or your account? Write to us. We usually answer within :period.', ['period' => $period]) }}</p>

            @if ($customer)
                <section class="panel" aria-labelledby="account-heading">
                    <h2 id="account-heading">{{ __('Write from your account') }}</h2>
                    <p>{{ __('You are signed in. Write to us from your account, so we see your domains and orders and can answer faster.') }}</p>
                    <p class="actions"><a class="btn" href="{{ route('account.support.create') }}">{{ __('New support request') }}</a></p>
                </section>
            @else
                <section class="panel" aria-labelledby="form-heading">
                    <h2 id="form-heading">{{ __('Your message') }}</h2>
                    <p>
                        {{ __('Already a customer? Sign in and write from your account, so we see your domains and orders.') }}
                        <a href="{{ url('/login') }}">{{ __('Sign in') }}</a>
                    </p>

                    <form method="POST" action="{{ route('support.store') }}" class="form-grid">
                        @csrf
                        <input type="hidden" name="started" value="{{ $started }}">
                        <div class="trap" aria-hidden="true">
                            <label for="website">{{ __('Leave this empty') }}</label>
                            <input id="website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
                        </div>

                        <x-field name="name" :label="__('Your name')" :value="old('name')" required maxlength="150" autocomplete="name" />
                        <x-field name="email" type="email" :label="__('Your email')" :value="old('email')" required maxlength="254" autocomplete="email"
                            :hint="__('We send the confirmation and our answers here.')" />
                        <x-field name="subject" :label="__('Subject')" :value="old('subject')" required maxlength="200" wide />
                        <x-field name="domain" :label="__('Domain it is about (optional)')" :value="old('domain')" maxlength="253" wide
                            :hint="__('For example example.fi')" />

                        <div class="field wide">
                            <label for="message">{{ __('Message') }}</label>
                            <textarea id="message" name="message" rows="8" required maxlength="{{ config('northname.support.max_message_length') }}" class="prose"
                                aria-describedby="message-hint{{ $messageError ? ' message-error' : '' }}"
                                @if ($messageError) aria-invalid="true" @endif>{{ old('message') }}</textarea>
                            <p class="fine" id="message-hint">{{ __('Text only: no attachments. Never send passwords or card numbers.') }}</p>
                            @if ($messageError)
                                <p class="error" id="message-error">{{ $messageError }}</p>
                            @endif
                        </div>

                        <p class="field wide"><button type="submit" class="btn">{{ __('Send') }}</button></p>
                    </form>
                    <p class="fine">{{ __('We keep what you send, and the address it came from, to answer you and to stop misuse of this form.') }}</p>
                </section>
            @endif

            <section class="panel" aria-labelledby="abuse-heading">
                <h2 id="abuse-heading">{{ __('Reporting abuse?') }}</h2>
                <p>
                    {{ __('For a domain used for phishing, malware, spam or other abuse, use the abuse form: those reports have their own queue and deadlines.') }}
                    <a href="{{ route('abuse.create') }}">{{ __('Report abuse') }}</a>
                </p>
            </section>
        </div>
    </section>
@endsection
