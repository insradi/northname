@extends('layouts.account')

{{-- One webhook (P74): how it is doing, what it was told, and its settings. --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $labels = \App\ClientArea\Labels::class;
    $state = $errors->getBag('webhookState');
    $changing = $errors->getBag('webhook')->isNotEmpty();
@endphp

@section('page-title', __('Webhook at :host', ['host' => $webhook->host()]))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'api'])
@endsection

@section('page')
    <p class="intro"><a href="{{ route('account.api') }}">{{ __('Back to the API page') }}</a></p>

    @if ($state->has('on'))
        <p class="problem" role="alert">{{ $state->first('on') }}</p>
    @endif

    <section class="panel" aria-labelledby="state-heading">
        <h2 id="state-heading">{{ __('How it is doing') }} <x-badge :status="$labels::webhook($webhook)" /></h2>
        @if ($webhook->switched_off_at !== null)
            <p class="warning">{{ __('We switched it off on :date, because nothing had got through for :period. Once your server answers again, switch it on, and send again what it has missed.', [
                'date' => $format::date($webhook->switched_off_at),
                'period' => \App\Privacy\Period::days(config('northname.webhooks.switch_off_after_days')),
            ]) }}</p>
        @elseif ($webhook->failing_since !== null)
            <p class="warning">{{ __('Nothing has got through since :date. We go on trying; the list below says what is wrong.', ['date' => $format::dateTime($webhook->failing_since)]) }}</p>
        @endif
        <p class="state">{{ $webhook->last_delivered_at === null
            ? __('Nothing has been delivered yet.')
            : __('Last delivered on :date.', ['date' => $format::dateTime($webhook->last_delivered_at)]) }}</p>

        @if ($canManage)
            <div class="actions">
                @if ($webhook->enabled)
                    <form method="POST" action="{{ route('account.webhooks.test', $webhook) }}">
                        @csrf
                        <button type="submit" class="btn small">{{ __('Send a test') }}</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('account.webhooks.switch', $webhook) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="on" value="{{ $webhook->enabled ? 0 : 1 }}">
                    <button type="submit" class="btn ghost small">{{ $webhook->enabled ? __('Switch it off') : __('Switch it on') }}</button>
                </form>
                <form method="POST" action="{{ route('account.webhooks.secret', $webhook) }}">
                    @csrf
                    <button type="submit" class="btn ghost small">{{ __('Make a new secret') }}</button>
                </form>
                <form method="POST" action="{{ route('account.webhooks.destroy', $webhook) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn danger small">{{ __('Remove it') }}</button>
                </form>
            </div>
        @endif
    </section>

    <section class="panel" aria-labelledby="log-heading">
        <h2 id="log-heading">{{ __('What we have sent') }}</h2>
        @if ($deliveries->isEmpty())
            <p class="muted">{{ __('Nothing yet.') }}</p>
        @else
            <div class="table-wrap">
                <table class="rows deliveries" role="table">
                    <caption class="visually-hidden">{{ __('What we have sent') }}</caption>
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">{{ __('Event') }}</th>
                            <th scope="col" role="columnheader">{{ __('When') }}</th>
                            <th scope="col" role="columnheader">{{ __('How it went') }}</th>
                            @if ($canManage)
                                <th scope="col" role="columnheader"><span class="visually-hidden">{{ __('Actions') }}</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($deliveries as $delivery)
                            <tr role="row">
                                <td role="cell"><code>{{ $delivery->event?->type->value }}</code></td>
                                <td role="cell">{{ $format::dateTime($delivery->created_at) }}</td>
                                <td role="cell">
                                    <x-badge :status="$labels::webhookDelivery($delivery)" />
                                    @if ($delivery->problem !== null)
                                        <br><small>{{ \App\Api\Webhooks\WebhookProblem::text($delivery) }}</small>
                                    @endif
                                    @if ($delivery->next_attempt_at !== null && $delivery->attempts > 0)
                                        <br><small class="muted">{{ trans_choice('Tried :count time, again on :date|Tried :count times, again on :date', $delivery->attempts, ['count' => $delivery->attempts, 'date' => $format::dateTime($delivery->next_attempt_at)]) }}</small>
                                    @endif
                                </td>
                                @if ($canManage)
                                    <td role="cell">
                                        @if ($webhook->enabled && $delivery->status !== \App\Enums\WebhookDeliveryStatus::Pending)
                                            <form method="POST" action="{{ route('account.webhooks.resend', [$webhook, $delivery->uuid]) }}">
                                                @csrf
                                                <button type="submit" class="linkbtn">{{ __('Send again') }}<span class="visually-hidden"> {{ $delivery->event?->type->value }}, {{ $format::dateTime($delivery->created_at) }}</span></button>
                                            </form>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('account.partials.pager', ['paginator' => $deliveries])
            <p class="fine">{{ __('The list goes back :period.', ['period' => \App\Privacy\Period::days(config('northname.retention.webhook_log_days'))]) }}</p>
        @endif
    </section>

    @if ($canManage)
        <section class="panel" aria-labelledby="settings-heading">
            <h2 id="settings-heading">{{ __('Settings') }}</h2>
            <form method="POST" action="{{ route('account.webhooks.update', $webhook) }}" class="stack">
                @csrf
                @method('PUT')
                @include('account.partials.webhook-fields', ['url' => $changing ? old('url', '') : $webhook->url, 'chosen' => $changing ? (array) old('events', []) : $webhook->events, 'id' => 'webhook'])
                <p class="actions"><button type="submit" class="btn">{{ __('Save') }}</button></p>
            </form>
        </section>
    @endif
@endsection
