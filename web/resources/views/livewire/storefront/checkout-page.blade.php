<div>
    @if ($rows === [])
        <p class="lede">{{ __('Your cart is empty.') }}</p>
        <p class="checkout"><a class="btn" href="{{ route('home') }}#search">{{ __('Find a domain') }}</a></p>
    @else
        <form wire:submit="place" class="checkout-form" novalidate>
            <section class="panel">
                <h2>{{ __('Your order') }}</h2>
                <div class="table-wrap">
                    <table class="cart-table rows" role="table">
                        <tbody role="rowgroup">
                            @foreach ($rows as $row)
                                <tr role="row">
                                    <td role="cell">@domain($row['domain'])@if ($row['transfer'])<br><small class="fine">{{ __('Move to :brand') }}</small>@endif</td>
                                    <td role="cell">@include('storefront.partials.period', ['transfer' => $row['transfer'], 'years' => $row['years']])</td>
                                    <td role="cell">@include('livewire.partials.cart-price')</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot role="rowgroup">
                            <tr role="row"><th scope="row" role="rowheader">{{ __('Total') }}</th><td role="cell"></td><td role="cell">@money($total)</td></tr>
                        </tfoot>
                    </table>
                </div>
                <p class="fine"><a href="{{ route('cart') }}">{{ __('Change the cart') }}</a></p>
                @include('livewire.partials.promo-codes')
            </section>

            <section class="panel">
                <h2>{{ __('Domain holder') }}</h2>
                <p class="fine">{{ __('The domains are registered to this person or organisation. What the public record shows about them depends on the ending.') }}
                    <a href="{{ route('legal.privacy') }}#recipients" target="_blank" rel="noopener">{{ __('Who gets the details') }}</a></p>
                @if ($transfers)
                    <p class="fine">{{ __('For a domain that moves to us, name the holder it has now. If the registry has somebody else on record for a .fi domain, the holder changes only with a key that Traficom emails to them.') }}</p>
                @endif

                @include('livewire.partials.holder')

                {{-- What the public record will show about the holder (P67), where the ending leaves it to them. --}}
                @if ($privacy['choice'] !== [])
                    <div class="field privacy">
                        <label class="choice"><input type="checkbox" wire:model.live="hidden" aria-describedby="privacy-hint"> {{ __('Keep the holder’s details private (WHOIS privacy, free of charge)') }}</label>
                        <p class="fine" id="privacy-hint">
                            @if ($hidden)
                                {{ __('The public record of :domains will show nothing about the holder. You can change this on the domain’s page.', ['domains' => implode(', ', $privacy['choice'])]) }}
                            @elseif (($contact['type'] ?? '') === 'organization')
                                {{ __('Everyone will be able to look up the organisation’s name and these contact details for :domains. Give a general email address and phone number, not a person’s own.', ['domains' => implode(', ', $privacy['choice'])]) }}
                            @else
                                {{ __('Everyone will be able to look up the holder’s name, address, email address and phone number for :domains. The holder has to agree to that.', ['domains' => implode(', ', $privacy['choice'])]) }}
                            @endif
                        </p>
                    </div>
                @endif
                @if ($privacy['never'] !== [])
                    <p class="fine">{{ __('WHOIS privacy isn’t possible for :domains. The registry decides what the public record shows, and that can be the holder’s name, address, email address and phone number.', ['domains' => implode(', ', $privacy['never'])]) }}</p>
                @endif
            </section>

            @if (($contact['type'] ?? '') === 'organization')
                <section class="panel">
                    <h2>{{ __('Billing details') }}</h2>
                    <p class="fine">{{ __('Only for businesses. These go on your invoice, not into any public registry.') }}</p>

                    <div class="form-grid">
                        <x-storefront.field name="vat_id" model="billing" :label="__('VAT ID (optional)')"
                            :hint="__('With the country code first, e.g. FI12345678. A confirmed EU VAT ID outside Finland means no VAT is charged.')" wide />

                        @if ($eInvoicing)
                            <x-storefront.field name="einvoice_address" model="billing" :label="__('E-invoice address (optional)')"
                                :hint="__('If your company receives invoices electronically.')" />
                            <x-storefront.field name="einvoice_operator" model="billing" :label="__('Operator (optional)')" />
                        @endif
                    </div>
                </section>
            @endif

            @if ($agreements !== [])
                <section class="panel">
                    <h2>{{ __('Terms') }}</h2>
                    {{-- The advice registrars give before a .fi or .ax name is registered (M68 § 3.3, P53). --}}
                    @if ($registers && (isset($agreements['traficom_fi']) || isset($agreements['ax_regulation'])))
                        <p class="fine">{{ __('Before registering a .fi or .ax name, check that it isn’t someone else’s protected name or trademark.') }}
                            <a href="{{ route('domain-rules') }}#before" target="_blank" rel="noopener">{{ __('The rules, and the registers to check') }}</a></p>
                    @endif
                    @foreach ($agreements as $key => $agreement)
                        <label class="choice agreement">
                            <input type="checkbox" wire:model="accepted.{{ $key }}">
                            <span>{{ $agreement['sentence'] }}</span>
                        </label>
                    @endforeach
                    <p class="fine"><a href="{{ route('prices') }}" target="_blank" rel="noopener">{{ __('All prices, including renewal and restore fees') }}</a></p>
                </section>
            @endif

            <section class="panel">
                <h2>{{ __('Payment') }}</h2>
                @if ($free)
                    <p>{{ __('There is nothing to pay. We start as soon as you order.') }}</p>
                @elseif ($methods === [])
                    <p class="notice">{{ __('Online payment is not open yet. Please check back soon.') }}</p>
                @else
                    @foreach ($methods as $value => $label)
                        <label class="choice"><input type="radio" wire:model="gateway" value="{{ $value }}"> {{ $label }}</label>
                    @endforeach
                    <p class="fine">{{ __('You pay on the next page. We start when the payment arrives.') }}</p>
                @endif
            </section>

            @if ($problem)
                <p class="problem" role="alert">{{ $problem }}</p>
            @endif

            {{-- What a customer must see right before ordering: what renews by itself, and that the button orders and binds them to pay (Consumer Protection Act 6:12 §, P50). --}}
            <p class="fine">{{ __('The price covers the whole period shown for each domain. Automatic renewal is on from the start: we renew a domain for a year from your account credit, if it covers the price, :period before it expires. We never charge anything else by ourselves, and you can turn it off at any time.', ['period' => $renewalLead]) }}</p>
            <div class="checkout">
                <button class="btn" type="submit" @disabled((! $free && $methods === []) || ! $orderable) wire:loading.attr="disabled">
                    @if ($free)
                        {{ __('Order') }}
                    @else
                        {{ __('Order and pay') }} · @money($total)
                    @endif
                </button>
                <span wire:loading wire:target="place">{{ __('Checking with the registries…') }}</span>
            </div>
        </form>
    @endif
</div>
