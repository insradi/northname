@extends('layouts.account')

{{-- Account → API (P74): tokens for the customer's own programs, and webhooks that tell their server what happens. --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $use = \App\Http\Controllers\AccountApiController::class;
    $bag = $errors->getBag('apiToken');
    // Reading is ticked to start with, and nothing else ever is.
    $ticked = $bag->isNotEmpty() ? (array) old('scopes', []) : ['domains:read', 'dns:read', 'billing:read'];
@endphp

@section('page-title', __('API'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'api'])
@endsection

@section('page')
    <p class="intro">
        {{ __('Let your own programs work with :account: they can register domains, change DNS records and more.', ['account' => $account->name]) }}
        <a href="{{ route('developers') }}">{{ __('How it works') }}</a>
    </p>

    <section class="panel" aria-labelledby="tokens-heading">
        <h2 id="tokens-heading">{{ __('API tokens') }}</h2>

        @if ($errors->getBag('apiTokenRevoke')->has('token'))
            <p class="error" role="alert">{{ $errors->getBag('apiTokenRevoke')->first('token') }}</p>
        @endif

        @if ($tokens->isEmpty())
            <p class="muted">{{ __('None yet.') }}</p>
        @else
            <ul class="list">
                @foreach ($tokens as $token)
                    <li>
                        <span class="token">
                            <strong>{{ $token->name }}</strong>
                            @if ($token->isExpired())
                                <x-badge :status="[__('Expired'), 'bad']" />
                            @endif
                            <br>
                            <span class="muted">{{ $use::lastUse($token) }}
                                @if ($token->expires_at !== null && ! $token->isExpired())
                                    · {{ __('Works until :date', ['date' => $format::date($token->expires_at)]) }}
                                @endif
                                @if ($token->allowed_ips !== null)
                                    · {{ __('Only from :addresses', ['addresses' => implode(', ', $token->allowed_ips)]) }}
                                @endif
                                @if ($isOwner && $token->tokenable_id !== $user->id)
                                    · {{ __('Made by :name', ['name' => $token->user?->name ?? '–']) }}
                                @endif
                            </span><br>
                            @foreach ($token->abilities as $scope)
                                <code>{{ $scope }}</code>
                            @endforeach
                        </span>
                        <form method="POST" action="{{ route('account.api.tokens.destroy', $token) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn danger small">{{ __('Revoke') }}<span class="visually-hidden"> {{ $token->name }}</span></button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="panel" aria-labelledby="new-token-heading">
        <h2 id="new-token-heading">{{ __('Make a token') }}</h2>
        <p class="fine">{{ __('Make one for each program, and let it do no more than the program needs. It can never do more than you can.') }}</p>
        <form method="POST" action="{{ route('account.api.tokens.store') }}" class="stack">
            @csrf
            <div class="form-grid">
                <x-field name="name" id="token-name" :label="__('Name')" bag="apiToken" :value="old('name')" required maxlength="100" autocomplete="off" :hint="__('What it is for, such as the program’s name.')" />
                <x-field name="expires_on" id="token-expires" type="date" :label="__('Last day')" bag="apiToken" :value="old('expires_on')" :min="now()->addDay()->toDateString()" :hint="__('Leave it empty for a token that doesn’t end.')" />
            </div>

            <fieldset class="field" @if ($bag->has('scopes')) aria-describedby="token-scopes-error" @endif>
                <legend>{{ __('What it may do') }}</legend>
                @foreach ($scopes as $scope)
                    <label class="choice">
                        <input type="checkbox" name="scopes[]" value="{{ $scope->value }}" @checked(in_array($scope->value, $ticked, true))>
                        <span>{{ $scope->label() }} <code>{{ $scope->value }}</code>
                            @if ($scope === \App\Enums\ApiScope::TransferKey)
                                <br><small class="muted">{{ __('Whoever has such a key can take the domain away. The account’s owners get an email each time one is read.') }}</small>
                            @endif
                        </span>
                    </label>
                @endforeach
                @if ($bag->has('scopes'))
                    <p class="error" id="token-scopes-error">{{ $bag->first('scopes') }}</p>
                @endif
            </fieldset>

            <div class="field">
                <label for="token-addresses">{{ __('Works only from these addresses') }}</label>
                <textarea id="token-addresses" name="addresses" rows="2" maxlength="2000" spellcheck="false" autocapitalize="off"
                    aria-describedby="token-addresses-hint{{ $bag->has('addresses') ? ' token-addresses-error' : '' }}"
                    @if ($bag->has('addresses')) aria-invalid="true" @endif>{{ old('addresses') }}</textarea>
                <p class="fine" id="token-addresses-hint">{{ __('IP addresses or networks, one a line, such as 203.0.113.7 or 203.0.113.0/24. Leave it empty for any address.') }}</p>
                @if ($bag->has('addresses'))
                    <p class="error" id="token-addresses-error">{{ $bag->first('addresses') }}</p>
                @endif
            </div>

            <div class="form-grid">
                <x-field name="password" type="password" id="token-password" :label="__('Your password')" bag="apiToken" required autocomplete="current-password" />
                @if ($user->hasEnabledTwoFactorAuthentication())
                    <x-field name="code" id="token-code" :label="__('Authenticator code')" bag="apiToken" inputmode="numeric" required autocomplete="one-time-code" />
                @endif
            </div>
            <p class="actions"><button type="submit" class="btn">{{ __('Make the token') }}</button></p>
        </form>
    </section>

    <section class="panel" aria-labelledby="webhooks-heading">
        <h2 id="webhooks-heading">{{ __('Webhooks') }}</h2>
        <p>{{ __('We can tell a server of yours when something happens in the account, so that your programs needn’t keep asking.') }}</p>

        @if ($webhooks->isNotEmpty())
            <ul class="list">
                @foreach ($webhooks as $webhook)
                    <li>
                        <a class="dom-name" href="{{ route('account.webhooks.show', $webhook) }}">{{ $webhook->url }}</a>
                        <x-badge :status="\App\ClientArea\Labels::webhook($webhook)" />
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($canManageWebhooks)
            <h3 id="new-webhook-heading">{{ __('Add a webhook') }}</h3>
            <form method="POST" action="{{ route('account.webhooks.store') }}" class="stack" aria-labelledby="new-webhook-heading">
                @csrf
                @include('account.partials.webhook-fields', ['url' => old('url', ''), 'chosen' => (array) old('events', []), 'id' => 'new-webhook'])
                <p class="actions"><button type="submit" class="btn">{{ __('Add the webhook') }}</button></p>
            </form>
        @elseif ($webhooks->isEmpty())
            <p class="muted">{{ __('Only the account’s owners and technical members can do this.') }}</p>
        @endif
    </section>
@endsection
