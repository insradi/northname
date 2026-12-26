{{--
    A promo code for a renewal (P71, App\Http\Controllers\Concerns\ReadsPromoCodes): asking for the page again with the code shows
    the prices with it. $promo from the controller, $action the page's address, $keep what else belongs into it.
--}}
<details class="promo" @if ($promo['typed'] !== '') open @endif>
    <summary>{{ __('Have a promo code?') }}</summary>
    <form method="GET" action="{{ $action }}" class="filters">
        @foreach ($keep ?? [] as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <div class="field">
            <label for="renew-code">{{ __('Promo code') }}</label>
            <input id="renew-code" type="text" name="code" value="{{ $promo['typed'] }}" maxlength="100" autocomplete="off" autocapitalize="characters" spellcheck="false"
                   @if ($promo['problem'] !== null) aria-invalid="true" aria-describedby="renew-code-problem" @endif>
        </div>
        <button type="submit" class="btn ghost small">{{ __('Show the price with it') }}</button>
    </form>
    @if ($promo['problem'] !== null)
        <p class="error" id="renew-code-problem" role="alert">{{ $promo['problem'] }}</p>
    @endif
    @foreach ([...$promo['kept'], ...$promo['codes']] as $code)
        <p><span class="dom-name">{{ $code->code }}</span>: {{ \App\Promotions\PromoTexts::gives($code) }}</p>
    @endforeach
</details>
