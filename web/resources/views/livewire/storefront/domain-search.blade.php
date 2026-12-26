{{-- While an answer is still coming, the page asks again every second (P29). --}}
<div class="search" @if ($checking) wire:poll.1s="resolve" @endif>
    <form wire:submit="search" role="search">
        <label for="q" class="visually-hidden">{{ __('Find a domain') }}</label>
        <input id="q" wire:model="query" type="text" autocomplete="off" spellcheck="false" maxlength="253"
               placeholder="{{ __('Find your name') }}">
        <button class="btn" type="submit" wire:loading.attr="disabled">{{ __('Search') }}</button>
    </form>

    <p @class(['hint', 'err' => $error]) aria-live="polite">{{ $message }}</p>

    @if ($over !== '')
        <p class="hint">{{ __('No new names are given out under .:ending any more. Those that exist go on as before.', ['ending' => $over]) }}</p>
    @endif

    @if ($results !== [])
        @unless ($ordersOpen)
            <p class="warning">{{ \App\Checkout\NewOrders::closedText() }}</p>
        @endunless
        <ul class="results">
            @foreach ($results as $row)
                @php
                    $added = in_array($row['domain'], $inCart, true);
                    $watched = in_array($row['domain'], $watching, true);
                    $orderable = $ordersOpen && $row['status'] === 'available' && $row['price_cents'] !== null;
                    // Somebody has it: we can look whether it becomes free (P65).
                    $watchable = $canWatch && $row['status'] === 'taken';
                    $unavailable = match ($row['status']) {
                        'available' => $ordersOpen ? __('Price soon') : __('Free'),
                        'premium' => __('Premium'),
                        'taken' => __('Taken'),
                        'checking' => __('Checking…'),
                        default => __('Try later'),
                    };
                @endphp
                <li wire:key="result-{{ $row['domain'] }}" @class(['row', 'taken' => ! $orderable, 'checking' => $row['status'] === 'checking'])>
                    <span class="dom">{{ $row['label'] }}<span>.{{ $row['tld'] }}</span></span>
                    <span @class(['chan', 'direct' => $row['direct']])>{{ $row['direct'] ? __('Direct') : __('Partner') }}</span>
                    <span class="price">
                        @if ($orderable)
                            @money($row['price_cents'])<small> {{ __('/yr') }}</small>
                            @if (!empty($row['renewal_cents']))
                                <small class="renewal">{{ __('then :price/yr', ['price' => \App\Support\Localization\LocaleFormat::money($row['renewal_cents'])]) }}</small>
                            @endif
                        @else
                            <small>{{ $watchable ? $unavailable : '—' }}</small>
                        @endif
                    </span>
                    @if ($watchable && $signedIn)
                        <button class="add" type="button" wire:click="watchName(@js($row['domain']))"
                                aria-pressed="{{ $watched ? 'true' : 'false' }}">{{ $watched ? __('Watching') : __('Watch') }}<span class="visually-hidden"> {{ $row['label'] }}.{{ $row['tld'] }}</span></button>
                    @elseif ($watchable)
                        <a class="add" href="{{ route('account.watched-names', ['name' => $row['label'].'.'.$row['tld']]) }}">{{ __('Watch') }}<span class="visually-hidden"> {{ $row['label'] }}.{{ $row['tld'] }}</span></a>
                    @elseif ($orderable)
                        <button class="add" type="button" wire:click="toggle(@js($row['domain']))"
                                aria-pressed="{{ $added ? 'true' : 'false' }}">{{ $added ? __('Added') : __('Add') }}</button>
                    @else
                        <button class="add" type="button" disabled
                                @if ($row['status'] === 'checking') aria-busy="true" @endif>{{ $unavailable }}</button>
                    @endif
                </li>
            @endforeach
        </ul>

        @if ($canWatch && in_array('taken', array_column($results, 'status'), true))
            <p class="more" role="status">
                @if ($watchMessage !== '')
                    <small @class(['fine', 'err' => $watchFailed])>{{ $watchMessage }} <a href="{{ route('account.watched-names') }}">{{ __('See the names you watch') }}</a></small>
                @else
                    <small class="fine">{{ __('Watch a taken name, and we write to you when it can be registered.') }}</small>
                @endif
            </p>
        @endif

        @if ($hasMore)
            <p class="more">
                <button class="btn ghost" type="button" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">
                    {{ __('More endings') }}
                </button>
                <small class="fine">{{ __(':shown of :total endings shown.', ['shown' => count($results), 'total' => $total]) }}</small>
            </p>
        @endif
    @endif
</div>
