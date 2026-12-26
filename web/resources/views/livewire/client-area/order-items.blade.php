{{--
    An order's domains (P66): what each costs and, once it is paid, where each stands. It asks again every five seconds
    while the registries work on it.
--}}
@php
    $labels = \App\ClientArea\Labels::class;
    $format = \App\Support\Localization\LocaleFormat::class;
@endphp

<div @if ($asking) wire:poll.5s="look" @endif>
    <p role="status" class="fine">
        @if ($running && $items->count() > 1)
            {{ __(':done of :all done. This page goes on by itself, and we email you when it is all over.', ['done' => $over, 'all' => $items->count()]) }}
        @elseif ($running)
            {{ __('It is on its way. This page goes on by itself, and we email you when it is done.') }}
        @endif
    </p>
    <div class="table-wrap">
        <table class="rows" role="table">
            <caption class="visually-hidden">{{ __('Your order') }}</caption>
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">{{ __('Description') }}</th>
                    @if ($shown)
                        <th scope="col" role="columnheader">{{ __('Status') }}</th>
                    @endif
                    <th scope="col" role="columnheader">{{ __('Price') }}</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($items as $item)
                    <tr role="row" wire:key="order-item-{{ $item->id }}">
                        <td role="cell">
                            @if ($item->type === \App\Enums\OrderItemType::CreditTopUp)
                                {{ __('Account credit') }}
                            @else
                                <span class="dom-name">@domain((string) $item->domain_name)</span>
                                · {{ $labels::orderItemKind($item) }}
                                @if ($item->years !== null || $item->type !== \App\Enums\OrderItemType::Transfer)
                                    · {{ trans_choice(':count year|:count years', $item->years ?? 1, ['count' => $item->years ?? 1]) }}
                                @endif
                                @if (($renewals[$item->id] ?? null) !== null)
                                    <br><small class="muted">{{ __('then :price/yr', ['price' => $format::money($renewals[$item->id])]) }}</small>
                                @endif
                            @endif
                        </td>
                        @if ($shown)
                            <td role="cell"><x-badge :status="$labels::orderItem($item)" /></td>
                        @endif
                        <td role="cell">
                            @money($item->amount_cents)
                            @if ($item->discount_cents > 0)
                                <br><small class="muted">{{ __('instead of :price', ['price' => $format::money($item->amount_cents + $item->discount_cents)]) }} ({{ $item->discounts->pluck('code')->implode(', ') }})</small>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot role="rowgroup">
                <tr role="row">
                    <th scope="row" role="rowheader">{{ __('Total') }}</th>
                    @if ($shown)
                        <td role="cell"></td>
                    @endif
                    <td role="cell"><strong>@money($placed->total_cents)</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
