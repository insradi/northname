@extends('layouts.storefront')

{{-- The withdrawal function (P50, WithdrawalController; Consumer Protection Act 6:14 a §). --}}
@php
    $sent = session('withdrawal_sent');
    $numberError = $errors->first('order_number');
    $domainsError = $errors->first('domains');
    $chosen = old('order_number', $number);
@endphp

@section('title', __('Withdraw from a contract').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap">
            <h1>{{ __('Withdraw from a contract') }}</h1>

            @if ($sent !== null)
                <p class="flash" role="status">{{ __('We received your withdrawal :reference, and emailed you a confirmation with what you sent, the date and the time.', ['reference' => $sent]) }}</p>
            @endif

            <p class="lede">{{ __('If you are a consumer, you can withdraw from an order within 14 days, without giving a reason. For a domain, the right ends when it has been registered, renewed or restored.') }}</p>
            <p class="fine"><a href="{{ route('legal.refunds') }}#withdrawal">{{ __('Refunds and right of withdrawal') }}</a></p>

            <section class="panel" aria-labelledby="form-heading">
                <h2 id="form-heading">{{ __('Your notice') }}</h2>
                @error('website')
                    <p class="problem" role="alert">{{ $message }}</p>
                @enderror
                <form method="POST" action="{{ route('withdraw.store') }}" class="form-grid">
                    @csrf
                    <div class="trap" aria-hidden="true">
                        <label for="website">{{ __('Leave this empty') }}</label>
                        <input id="website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
                    </div>

                    @if ($customer)
                        <div class="field wide">
                            <p>{{ __('Your name: :name. We send the confirmation to :email.', ['name' => $customer->name, 'email' => $customer->email]) }}</p>
                        </div>
                    @else
                        <x-field name="name" :label="__('Your name')" :value="old('name')" required maxlength="150" autocomplete="name" />
                        <x-field name="email" type="email" :label="__('Your email')" :value="old('email')" required maxlength="254" autocomplete="email"
                            :hint="__('We send the confirmation here.')" />
                    @endif

                    <div class="field wide">
                        <label for="order_number">{{ __('Order number') }}</label>
                        <input id="order_number" name="order_number" type="text" value="{{ $chosen }}" maxlength="12" autocomplete="off" spellcheck="false"
                            @if ($orders !== []) list="own-orders" @endif
                            aria-describedby="order-number-hint{{ $numberError ? ' order-number-error' : '' }}" @if ($numberError) aria-invalid="true" @endif>
                        @if ($orders !== [])
                            <datalist id="own-orders">
                                @foreach ($orders as $own => $names)
                                    <option value="{{ $own }}">{{ $names }}</option>
                                @endforeach
                            </datalist>
                        @endif
                        <p class="fine" id="order-number-hint">{{ __('Eight letters and digits, in the order confirmation we emailed you. If you can’t find it, give the domains instead.') }}</p>
                        @if ($numberError)
                            <p class="error" id="order-number-error">{{ $numberError }}</p>
                        @endif
                    </div>

                    <div class="field wide">
                        <label for="domains">{{ __('Only these domains (optional)') }}</label>
                        <textarea id="domains" name="domains" rows="3" maxlength="5000" spellcheck="false" autocapitalize="off"
                            aria-describedby="domains-hint{{ $domainsError ? ' domains-error' : '' }}" @if ($domainsError) aria-invalid="true" @endif>{{ old('domains') }}</textarea>
                        <p class="fine" id="domains-hint">{{ __('Leave this empty to withdraw from the whole order. Otherwise list the domains, one per line.') }}</p>
                        @if ($domainsError)
                            <p class="error" id="domains-error">{{ $domainsError }}</p>
                        @endif
                    </div>

                    <p class="field wide"><button type="submit" class="btn">{{ __('Confirm withdrawal') }}</button></p>
                </form>
            </section>

            <section class="panel" aria-labelledby="next-heading">
                <h2 id="next-heading">{{ __('What happens then') }}</h2>
                <p>{{ __('We email you a confirmation at once. If the order hasn’t been paid, it is cancelled. If it has, we cancel what hasn’t been carried out yet and pay that money back within 14 days, the same way you paid.') }}</p>
                <p class="fine">{{ __('You can also tell us in any other clear way, for example by email.') }} <a href="{{ route('legal.contact') }}">{{ __('Contact') }}</a></p>
            </section>
        </div>
    </section>
@endsection
