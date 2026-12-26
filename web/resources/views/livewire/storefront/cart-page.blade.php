<div>
    @if ($rows === [])
        <p class="lede">{{ __('Your cart is empty.') }}</p>
        <p class="checkout"><a class="btn" href="{{ route('home') }}#search">{{ __('Find a domain') }}</a></p>
    @else
        <div class="table-wrap">
            <table class="cart-table rows" role="table">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader">{{ __('Domain') }}</th>
                        <th scope="col" role="columnheader">{{ __('Period') }}</th>
                        <th scope="col" role="columnheader">{{ __('Price') }}</th>
                        <th scope="col" role="columnheader"><span class="visually-hidden">{{ __('Remove') }}</span></th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($rows as $row)
                        <tr role="row" wire:key="item-{{ $row['id'] }}">
                            <td role="cell">@domain($row['domain'])@if ($row['transfer'])<br><small class="fine">{{ __('Move to :brand') }}</small>@endif</td>
                            <td role="cell">@include('storefront.partials.period', ['transfer' => $row['transfer'], 'years' => $row['years']])</td>
                            <td role="cell">@include('livewire.partials.cart-price')</td>
                            <td role="cell"><button type="button" class="linkbtn" wire:click="remove({{ $row['id'] }})">{{ __('Remove') }}</button></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot role="rowgroup">
                    <tr role="row">
                        <th scope="row" role="rowheader">{{ __('Total') }}</th>
                        <td role="cell"></td>
                        <td role="cell">@money($total)</td>
                        <td role="cell"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @include('livewire.partials.promo-codes')

        <div class="checkout">
            @if (! \App\Checkout\NewOrders::open())
                <p class="warning">{{ \App\Checkout\NewOrders::closedText() }}</p>
            @elseif (auth()->check())
                <a class="btn" href="{{ route('checkout') }}">{{ __('Check out') }}</a>
            @else
                <a class="btn" href="{{ url('/login') }}">{{ __('Sign in') }}</a>
                <span>{{ __('Sign in or create an account to check out.') }}</span>
            @endif
        </div>
    @endif
</div>
