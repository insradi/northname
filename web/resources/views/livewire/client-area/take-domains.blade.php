{{-- Accepting domains from another account (P66). --}}
<section class="panel" aria-labelledby="take-heading">
    <h2 id="take-heading">{{ __('Take the domains') }}</h2>

    @if ($accounts === [])
        <p>{{ __('You own no other account the domains could go to. Create one with another email address, or ask the owner of the account to accept them.') }}</p>
    @else
        <form wire:submit="takeOver" class="stack" novalidate>
            <div class="field">
                <label for="take-into">{{ __('Into which account?') }}</label>
                <select id="take-into" wire:model.live="into">
                    @foreach ($accounts as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>

            <fieldset class="field">
                <legend>{{ __('Who holds them from now on?') }}</legend>
                <label class="choice"><input type="radio" wire:model.live="holder" value="keep"> <span>{{ __('The same holder as now. For domains you look after for them, or that are yours already.') }}</span></label>
                <label class="choice"><input type="radio" wire:model.live="holder" value="replace"> <span>{{ __('Somebody else: you, your organisation or a customer of yours. For domains you have bought.') }}</span></label>
            </fieldset>

            @if ($holder === 'replace')
                <div>
                    <h3>{{ __('The new holder') }}</h3>
                    @if ($needsFi)
                        <p class="fine">{{ \App\Portfolio\HolderTexts::rules(\App\Enums\RegistryBackend::FiEpp) }}</p>
                    @endif
                    @include('livewire.partials.holder')
                </div>
            @endif

            <fieldset class="field">
                <legend>{{ __('Terms') }}</legend>
                @foreach ($agreements as $key => $agreement)
                    <label class="choice agreement">
                        <input type="checkbox" wire:model="accepted.{{ $key }}">
                        <span>{{ $agreement['sentence'] }}</span>
                    </label>
                @endforeach
            </fieldset>

            <p class="fine">{{ __('You take them as they are, with their DNS records. Automatic renewal stays as it is for each, and is paid from your account credit from now on.') }}</p>

            @if ($problem)
                <p class="problem" role="alert">{{ $problem }}</p>
            @endif

            <p><button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Take the domains') }}</button></p>
        </form>
    @endif
</section>
