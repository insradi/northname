{{--
    For somebody who came through a customer's link (P71), until they open an account: what there is to get, and who else gets
    something. The code itself waits in their session (App\Invitations\Invitations).
--}}
@php
    $invitations = app(\App\Invitations\Invitations::class);
    $promise = session()->has($invitations::SESSION_KEY) && $invitations->offered() ? $invitations->terms() : null;
@endphp
@if ($promise !== null)
    @php
        $facts = [
            'amount' => \App\Support\Localization\LocaleFormat::money($promise['invited_cents']),
            'least' => \App\Support\Localization\LocaleFormat::money(max(1, $promise['least_order_cents'])),
            'time' => \App\Privacy\Period::days(config()->integer('northname.invitations.hold_days')),
        ];
    @endphp
    <aside class="invited" aria-label="{{ __('Your invitation') }}">
        <div class="wrap">
            <p>
                <strong>{{ __('You have been invited.') }}</strong>
                @if ($promise['invited_cents'] > 0)
                    {{ __('Open an account, and you get :amount of account credit once your order of at least :least has been paid for :time.', $facts) }}
                @endif
                @if ($promise['inviter_cents'] > 0)
                    {{ $promise['invited_cents'] > 0 ? __('Whoever sent you the link gets credit too.') : __('Whoever sent you the link gets credit when you become a customer.') }}
                @endif
                <a href="{{ url('/register') }}">{{ __('Create an account') }}</a>
            </p>
        </div>
    </aside>
@endif
