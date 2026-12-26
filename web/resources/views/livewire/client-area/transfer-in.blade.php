{{-- One domain a line, with its transfer code (P66). What is fine is in the cart; what isn't stays in the box. --}}
<section class="panel" aria-labelledby="codes-heading">
    <h2 id="codes-heading">{{ __('Domains and transfer codes') }}</h2>

    <div role="status">
        @if ($added !== [])
            <p class="flash">{{ trans_choice(':domains is in your cart.|:domains are in your cart.', count($added), ['domains' => implode(', ', $added)]) }}
                <a href="{{ route('cart') }}">{{ __('See the cart') }}</a> · <a href="{{ route('checkout') }}">{{ __('Check out') }}</a></p>
        @endif
        @if ($problems !== [])
            <p class="warning">{{ trans_choice('This line needs another look. It is still in the box:|These lines need another look. They are still in the box:', count($problems)) }}</p>
            <ul class="blockers">
                @foreach ($problems as $row)
                    {{-- Some say which domain they are about, others only what is wrong with the line. --}}
                    <li>@unless (str_contains($row['problem'], mb_strtolower($row['name'])))<b class="dom-name">{{ $row['name'] }}</b>: @endunless{{ $row['problem'] }}</li>
                @endforeach
            </ul>
        @endif
    </div>

    @unless (\App\Checkout\NewOrders::open())
        <p class="warning">{{ \App\Checkout\NewOrders::closedText() }}</p>
    @else
    <form wire:submit="takeOver" class="stack" autocomplete="off">
        <div class="field">
            <label for="transfer-list">{{ __('One domain a line: the name, a space, and its code') }}</label>
            <textarea id="transfer-list" wire:model="list" rows="8" required spellcheck="false" autocapitalize="off" autocomplete="off" aria-describedby="transfer-list-hint{{ $problem ? ' transfer-list-error' : '' }}" @if ($problem) aria-invalid="true" @endif></textarea>
            <p class="fine" id="transfer-list-hint">{{ __('For example:') }} <code class="dom-name">example.com aB3-xY7!q</code></p>
            @if ($problem)
                <p class="error" id="transfer-list-error" role="alert">{{ $problem }}</p>
            @endif
        </div>
        <p><button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Put them in the cart') }}</button></p>
    </form>
    @endunless
</section>
