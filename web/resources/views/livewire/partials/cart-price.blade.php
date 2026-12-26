{{-- What one domain in the cart costs, what it would without promo codes (P71), and what it costs to keep (P72). $row from App\Storefront\CartRows. --}}
@php($money = \App\Support\Localization\LocaleFormat::money(...))
@if ($row['price_cents'] !== null)
    {{ $money($row['price_cents']) }}
    @if ($row['list_cents'] !== $row['price_cents'])
        <br><small class="fine">{{ __('instead of :price', ['price' => $money($row['list_cents'])]) }}</small>
    @endif
    @if ($row['changed_from'] !== null)
        <br><small class="notice">{{ __('Price changed from :old.', ['old' => $money($row['changed_from'])]) }}</small>
    @endif
    @if ($row['renewal_cents'] !== null)
        <br><small class="fine">{{ __('then :price/yr', ['price' => $money($row['renewal_cents'])]) }}</small>
    @endif
@else
    <small class="notice">{{ __('Not available to order right now.') }}</small>
@endif
