@extends('layouts.account')

@section('page-title', __('Orders'))
@section('section', 'orders')

@section('page')
    <nav class="tabs" aria-label="{{ __('Show') }}">
        <a href="{{ route('account.orders') }}" @if (! $waiting) aria-current="page" @endif>{{ __('All') }}</a>
        <a href="{{ route('account.orders', ['status' => 'waiting']) }}" @if ($waiting) aria-current="page" @endif>{{ __('Waiting for payment') }}</a>
    </nav>

    @if ($orders->isEmpty())
        <div class="panel">
            <p>{{ $waiting ? __('No order is waiting for payment.') : __('No orders yet.') }}</p>
        </div>
    @else
        <div class="table-wrap">
            <table class="rows" role="table">
                <caption class="visually-hidden">{{ __('Orders') }}</caption>
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader">{{ __('Order') }}</th>
                        <th scope="col" role="columnheader">{{ __('Placed') }}</th>
                        <th scope="col" role="columnheader">{{ __('Status') }}</th>
                        <th scope="col" role="columnheader">{{ __('Total') }}</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($orders as $order)
                        <tr role="row">
                            <td role="cell">
                                <a href="{{ route('account.orders.show', $order->uuid) }}">{{ __('Order :number', ['number' => \App\Notifications\OrderPlaced::number($order)]) }}</a>
                                <br><small class="muted">{{ $order->items->map(fn ($item) => $item->type === \App\Enums\OrderItemType::CreditTopUp ? __('Account credit') : \App\Support\Localization\LocaleFormat::domain((string) $item->domain_name))->implode(', ') }}</small>
                            </td>
                            <td role="cell">{{ $order->placed_at ? \App\Support\Localization\LocaleFormat::date($order->placed_at) : '–' }}</td>
                            <td role="cell"><x-badge :status="\App\ClientArea\Labels::orderStatus($order)" /></td>
                            <td role="cell">@money($order->total_cents)</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @include('account.partials.pager', ['paginator' => $orders])
    @endif
@endsection
