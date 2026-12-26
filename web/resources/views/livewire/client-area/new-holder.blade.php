{{-- Asking for a new holder of a domain (P66). --}}
<form wire:submit="ask" class="stack" novalidate>
    @include('livewire.partials.holder')

    <div class="form-grid">
        <div class="field">
            <label for="holder-password">{{ __('Your password') }}</label>
            <input id="holder-password" type="password" wire:model="password" autocomplete="current-password">
        </div>
        @if ($twoFactor)
            <div class="field">
                <label for="holder-code">{{ __('Authenticator code') }}</label>
                <input id="holder-code" type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code">
            </div>
        @endif
    </div>

    @if ($problem)
        <p class="problem" role="alert">{{ $problem }}</p>
    @endif

    <p><button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Change the holder') }}</button></p>
</form>
