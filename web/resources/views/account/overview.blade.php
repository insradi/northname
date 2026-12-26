@extends('layouts.account')

@section('page-title', __('Hello, :name', ['name' => auth()->user()->name]))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'overview'])
@endsection

@section('page')
    <p class="intro">{{ __('You are working in :account, as :role.', ['account' => $account->name, 'role' => auth()->user()->roleIn($account)?->label()]) }}</p>

    @foreach ($offers as $move)
        <p class="info"><a href="{{ route('account.moves.show', $move) }}">{{ \App\Portfolio\MoveTexts::offer($move) }}</a></p>
    @endforeach

    <div class="cards">
        <a class="card" href="{{ route('account.domains') }}">
            <span class="label">{{ __('Domains') }}</span>
            <b>{{ $domains }}</b>
        </a>
        <a class="card" href="{{ route('account.orders', ['status' => 'waiting']) }}">
            <span class="label">{{ __('Waiting for payment') }}</span>
            <b>{{ $waiting->count() }}</b>
        </a>
        <a class="card" href="{{ route('account.credit') }}">
            <span class="label">{{ __('Account credit') }}</span>
            <b>@money($credit)</b>
        </a>
    </div>

    <section class="panel" aria-labelledby="expiring-heading">
        <h2 id="expiring-heading">{{ __('Expiring soon') }}</h2>
        @if ($expiring->isEmpty())
            <p class="muted">{{ __('No domain expires in the next :days days.', ['days' => config('northname.client_area.expiring_days')]) }}</p>
        @else
            <ul class="list">
                @foreach ($expiring as $domain)
                    <li>
                        <a class="dom-name" href="{{ route('account.domains.show', $domain) }}">@domain($domain->name)</a>
                        <span>
                            <x-badge :status="\App\ClientArea\Labels::domainStatus($domain)" />
                            @if ($domain->expires_at)
                                {{ __('Expires :date', ['date' => \App\Support\Localization\LocaleFormat::date($domain->expires_at)]) }}
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($waiting->isNotEmpty())
        <section class="panel" aria-labelledby="waiting-heading">
            <h2 id="waiting-heading">{{ __('Waiting for payment') }}</h2>
            <ul class="list">
                @foreach ($waiting as $order)
                    <li>
                        <a href="{{ route('account.orders.show', $order->uuid) }}">{{ __('Order :number', ['number' => \App\Notifications\OrderPlaced::number($order)]) }}</a>
                        <span>@money($order->total_cents)</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="panel" aria-labelledby="recent-heading">
        <h2 id="recent-heading">{{ __('Recent orders') }}</h2>
        @if ($recent->isEmpty())
            <p class="muted">{{ __('No orders yet.') }} <a href="{{ route('home') }}#search">{{ __('Find a domain') }}</a></p>
        @else
            <ul class="list">
                @foreach ($recent as $order)
                    <li>
                        <a href="{{ route('account.orders.show', $order->uuid) }}">{{ __('Order :number', ['number' => \App\Notifications\OrderPlaced::number($order)]) }}</a>
                        <span><x-badge :status="\App\ClientArea\Labels::orderStatus($order)" /> @money($order->total_cents)</span>
                    </li>
                @endforeach
            </ul>
            <p class="fine"><a href="{{ route('account.orders') }}">{{ __('All orders') }}</a></p>
        @endif
    </section>

    @if ($notices->isNotEmpty())
        <section class="panel" aria-labelledby="notices-heading">
            <h2 id="notices-heading">{{ __('Notices from us') }}</h2>
            <ul class="list">
                @foreach ($notices as $notice)
                    <li>
                        <a href="{{ route('notices.show', ['locale' => app()->getLocale(), 'notice' => $notice->uuid]) }}">{{ $notice->text()->subject }}</a>
                        <span>{{ \App\Support\Localization\LocaleFormat::date($notice->started_at) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
