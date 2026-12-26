@extends('layouts.account')

{{-- Account → Invite others (P71): the account's own link and what has come of it. Who came is never shown. --}}
@php
    $money = \App\Support\Localization\LocaleFormat::money(...);
    $facts = ['inviter' => $money($terms['inviter_cents']), 'invited' => $money($terms['invited_cents']), 'least' => $money(max(1, $terms['least_order_cents'])), 'time' => $hold];
@endphp

@section('page-title', __('Invite others'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'invite'])
@endsection

@section('page')
    <p class="intro">{{ match (true) {
        $terms['inviter_cents'] === 0 => __('Whoever opens an account through your link gets :invited of account credit, once an order of theirs worth at least :least has been paid for :time.', $facts),
        $terms['invited_cents'] === 0 => __('When somebody opens an account through your link, this account gets :inviter of credit, once an order of theirs worth at least :least has been paid for :time.', $facts),
        default => __('When somebody opens an account through your link, this account gets :inviter of credit and theirs gets :invited, once an order of theirs worth at least :least has been paid for :time.', $facts),
    } }}</p>

    <section class="panel" aria-labelledby="link-heading">
        <h2 id="link-heading">{{ __('Your link') }}</h2>
        <div class="filters">
            <div class="field">
                <label for="invitation-link">{{ __('Send it to whoever you like, or put it on your website') }}</label>
                <input id="invitation-link" type="text" value="{{ $link }}" readonly>
            </div>
            <button type="button" class="btn ghost" aria-live="polite" data-copy="invitation-link" data-copied="{{ __('Copied') }}" hidden>{{ __('Copy') }}</button>
        </div>
    </section>

    <section class="panel" aria-labelledby="numbers-heading">
        <h2 id="numbers-heading">{{ __('What has come of it') }}</h2>
        <dl class="facts">
            <div><dt>{{ __('Accounts opened') }}</dt><dd>{{ $numbers['joined'] }}</dd></div>
            <div><dt>{{ __('Still waiting') }}</dt><dd>{{ $numbers['waiting'] }}</dd></div>
            <div><dt>{{ __('Credit you got') }}</dt><dd>{{ $money($numbers['earned_cents']) }}</dd></div>
        </dl>
        <p class="fine">{{ __('We don’t say who has come, and we don’t tell them who invited them.') }}</p>
    </section>

    <section class="panel" aria-labelledby="rules-heading">
        <h2 id="rules-heading">{{ __('The rules') }}</h2>
        <ul>
            <li>{{ __('Only new customers count. Inviting yourself doesn’t: we compare the two accounts, and in doubt a person decides.') }}</li>
            <li>{{ __('An order that fails or is refunded doesn’t count, but the next one can.') }}</li>
            <li>{{ __('This credit pays for orders and renewals, and is used before the rest. It isn’t paid out, and it goes when the account is closed.') }}</li>
            <li>{{ __('We may change this offer or end it. What was promised when an account was opened stays promised.') }}</li>
        </ul>
        <p class="fine"><a href="{{ route('legal.terms', ['locale' => app()->getLocale()]) }}#payment">{{ __('Terms of service') }}</a></p>
    </section>
@endsection
