{{-- All in one order: a price for each, one total, one payment. --}}
<section class="panel" aria-labelledby="period-heading">
    <h2 id="period-heading">{{ __('Your order') }}</h2>
    @if (count($periods) > 1)
        <form method="GET" action="{{ route('account.bulk.show', $run) }}" class="filters">
            @if ($promo['codes'] !== [])
                <input type="hidden" name="code" value="{{ $promo['typed'] }}">
            @endif
            <div class="field">
                <label for="bulk-years">{{ __('Period') }}</label>
                <select id="bulk-years" name="years">
                    @foreach ($periods as $period)
                        <option value="{{ $period }}" @selected($period === $years)>{{ trans_choice(':count year|:count years', $period, ['count' => $period]) }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn ghost">{{ __('Show the prices') }}</button>
        </form>
    @endif

    <div class="table-wrap">
        <table class="rows" role="table">
            <caption class="visually-hidden">{{ __('Your order') }}</caption>
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">{{ __('Domain') }}</th>
                    <th scope="col" role="columnheader">{{ __('Expires') }}</th>
                    <th scope="col" role="columnheader">{{ trans_choice('For :count year|For :count years', $years, ['count' => $years]) }}</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($items as $item)
                    @php($quote = $quotes[$item->domain_id] ?? __('The domain is no longer in this account.'))
                    <tr role="row">
                        <td role="cell" class="dom-name">{{ $format::domain($item->domain_name) }}</td>
                        <td role="cell" data-label="{{ __('Expires') }}">{{ $item->domain?->expires_at ? $format::date($item->domain->expires_at) : '–' }}</td>
                        <td role="cell">
                            @if (is_string($quote))
                                <small class="notice">{{ $quote }}</small>
                            @else
                                @money($quote->priceCents)
                                @if ($quote->discount !== null)
                                    <br><small class="muted">{{ __('instead of :price', ['price' => $format::money($quote->listCents())]) }} ({{ $quote->discount->names() }})</small>
                                @endif
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot role="rowgroup">
                <tr role="row"><th scope="row" role="rowheader">{{ __('Total') }}</th><td role="cell"></td><td role="cell"><strong>@money($total)</strong></td></tr>
            </tfoot>
        </table>
    </div>
    @if (count(array_filter($quotes, is_string(...))) > 0)
        <p class="fine">{{ __('Those without a price are left out of the order.') }}</p>
    @endif
    @if ($orderable)
        @include('account.partials.promo-code', ['action' => route('account.bulk.show', $run), 'keep' => ['years' => $years]])
    @endif
</section>

@if ($orderable)
    <section class="panel" aria-labelledby="pay-heading">
        <h2 id="pay-heading">{{ __('Payment') }}</h2>
        @if ($total > 0 && $methods === [])
            <p class="notice">{{ __('Online payment is not open yet. Please check back soon.') }}</p>
        @else
            <form method="POST" action="{{ route('account.bulk.start', $run) }}" class="stack">
                @csrf
                <input type="hidden" name="years" value="{{ $years }}">
                <input type="hidden" name="total" value="{{ $total }}">
                @if ($promo['codes'] !== [])
                    <input type="hidden" name="code" value="{{ $promo['typed'] }}">
                @endif
                @if ($total === 0)
                    <p>{{ __('There is nothing to pay. We start as soon as you order.') }}</p>
                @else
                    <div class="field">
                        <label for="bulk-gateway">{{ __('Pay with') }}</label>
                        <select id="bulk-gateway" name="gateway" required>
                            <option value="">{{ __('Choose a payment method') }}</option>
                            @foreach ($methods as $value => $label)
                                <option value="{{ $value }}" @selected(old('gateway') === $value)>{{ $label }}@if ($value === \App\Enums\PaymentGateway::AccountCredit->value) ({{ $format::money($credit) }})@endif</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @include('account.partials.start-now', ['id' => 'bulk-start', 'sentence' => __('I ask you to renew the domains at once, and I accept that my right of withdrawal ends for each when it is renewed.')])
                <p><button type="submit" class="btn">{{ $total === 0 ? __('Renew') : __('Renew and pay') }} · @money($total)</button></p>
            </form>
        @endif
    </section>
@endif
