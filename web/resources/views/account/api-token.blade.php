@extends('layouts.account')

{{-- A new API token (P74), shown this once. --}}
@section('page-title', __('Your new API token'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'api'])
@endsection

@section('page')
    <section class="panel">
        <p>{{ __('Copy the token “:name” now: we don’t keep it, so we can’t show it again.', ['name' => $token->name]) }}</p>
        <p class="secret">{{ $secret }}</p>
        <p>{{ __('Whoever has it can do in your account what you have allowed it. Keep it on your server, out of web pages, apps and program code that others see. If it gets out, revoke it.') }}</p>
        <p class="fine">{{ __('The account’s owners have been told about it by email.') }}</p>
    </section>

    <section class="panel" aria-labelledby="try-heading">
        <h2 id="try-heading">{{ __('Try it') }}</h2>
        <p>{{ __('This call tells which account the token works in and what it may do:') }}</p>
        <pre class="snippet" tabindex="0"><code>curl "{{ url('/api/v1/account') }}" \
  -H "Authorization: Bearer {{ __('YOUR-TOKEN') }}"</code></pre>
        <p><a href="{{ route('developers') }}">{{ __('How it works') }}</a></p>
    </section>

    <p class="fine"><a href="{{ route('account.api') }}">{{ __('Back to your tokens') }}</a></p>
@endsection
