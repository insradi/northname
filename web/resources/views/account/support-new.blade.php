@extends('layouts.account')

{{-- A new support request (P58). It carries the account; a domain or an order when the customer picks one. --}}
@php
    $messageError = $errors->first('message');
    $domainError = $errors->first('domain');
    $orderError = $errors->first('order');
@endphp

@section('page-title', __('New support request'))
@section('section', 'support')

@section('page')
    <p class="intro">{{ __('Tell us what you need. If it is about a domain or an order, choose it, so we see it at once. We usually answer within :period.', ['period' => \App\Privacy\Period::minutes(config('northname.support.response_hours') * 60)]) }}</p>

    <form method="POST" action="{{ route('account.support.store') }}" class="form-grid panel">
        @csrf
        <x-field name="subject" :label="__('Subject')" :value="old('subject')" required maxlength="200" wide />

        <div class="field">
            <label for="domain">{{ __('Domain (optional)') }}</label>
            <select id="domain" name="domain" @if ($domainError) aria-invalid="true" aria-describedby="domain-error" @endif>
                <option value="">{{ __('None') }}</option>
                @foreach ($domains as $choice)
                    <option value="{{ $choice->id }}" @selected((string) old('domain', $domain) === (string) $choice->id)>@domain($choice->name)</option>
                @endforeach
            </select>
            @if ($domainError)
                <p class="error" id="domain-error">{{ $domainError }}</p>
            @endif
        </div>

        <div class="field">
            <label for="order">{{ __('Order (optional)') }}</label>
            <select id="order" name="order" @if ($orderError) aria-invalid="true" aria-describedby="order-error" @endif>
                <option value="">{{ __('None') }}</option>
                @foreach ($orders as $choice)
                    <option value="{{ $choice->id }}" @selected((string) old('order', $order) === (string) $choice->id)>
                        {{ __('Order :number', ['number' => \App\Notifications\OrderPlaced::number($choice)]) }}@if ($choice->placed_at) · {{ \App\Support\Localization\LocaleFormat::date($choice->placed_at) }}@endif
                    </option>
                @endforeach
            </select>
            @if ($orderError)
                <p class="error" id="order-error">{{ $orderError }}</p>
            @endif
        </div>

        <div class="field wide">
            <label for="message">{{ __('Message') }}</label>
            <textarea id="message" name="message" rows="9" required maxlength="{{ config('northname.support.max_message_length') }}" class="prose"
                aria-describedby="message-hint{{ $messageError ? ' message-error' : '' }}"
                @if ($messageError) aria-invalid="true" @endif>{{ old('message') }}</textarea>
            <p class="fine" id="message-hint">{{ __('Text only: no attachments. Never send passwords or card numbers.') }}</p>
            @if ($messageError)
                <p class="error" id="message-error">{{ $messageError }}</p>
            @endif
        </div>

        <p class="field wide"><button type="submit" class="btn">{{ __('Send') }}</button></p>
    </form>
@endsection
