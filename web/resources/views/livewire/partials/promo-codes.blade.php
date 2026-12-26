{{--
    Promo codes in a cart (P71, App\Livewire\Concerns\TakesPromoCodes): those it has, each with what it does, and a field for
    another. $codes as App\Storefront\CartRows::codes() gives them. Enter in the field adds the code; at checkout it must not order.
--}}
<div class="promo">
    @if ($codes !== [])
        <ul class="promo-codes" aria-label="{{ __('Promo codes') }}">
            @foreach ($codes as $code)
                <li wire:key="promo-{{ $code['id'] }}">
                    <span class="dom-name">{{ $code['code'] }}</span>
                    <span>{{ $code['text'] }}</span>
                    @if ($code['cents'] > 0)
                        <span class="badge ok">−@money($code['cents'])</span>
                    @endif
                    <button type="button" class="linkbtn" wire:click="removeCode({{ $code['id'] }})">{{ __('Remove') }}<span class="visually-hidden"> {{ $code['code'] }}</span></button>
                </li>
            @endforeach
        </ul>
    @endif
    <div class="filters">
        <div class="field">
            <label for="promo-code">{{ __('Promo code') }}</label>
            <input id="promo-code" type="text" wire:model="promoCode" wire:keydown.enter.prevent="addCode" maxlength="60" autocomplete="off" autocapitalize="characters" spellcheck="false"
                   @if ($promoProblem) aria-invalid="true" aria-describedby="promo-problem" @endif>
        </div>
        <button type="button" class="btn ghost small" wire:click="addCode" wire:loading.attr="disabled" wire:target="addCode">{{ __('Use the code') }}</button>
    </div>
    @if ($promoProblem)
        <p class="problem" id="promo-problem" role="alert">{{ $promoProblem }}</p>
    @endif
</div>
