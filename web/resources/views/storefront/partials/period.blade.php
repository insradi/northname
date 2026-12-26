{{-- What an order adds to a domain's registration. A .fi or .ax domain keeps its expiry date when it changes registrars. --}}
@if (! $transfer)
    {{ trans_choice(':count year|:count years', $years ?? 1, ['count' => $years ?? 1]) }}
@elseif ($years === null)
    {{ __('Keeps its expiry date') }}
@else
    {{ trans_choice('Adds :count year|Adds :count years', $years, ['count' => $years]) }}
@endif
