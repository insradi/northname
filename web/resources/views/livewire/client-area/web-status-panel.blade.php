{{--
    What visitors get on each forwarded or parked name (P61). Tried once the page has loaded, and every eight seconds
    while something is on its way; the summary line is a polite live region, so screen readers hear when it works.
--}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $webHost = \App\Forwarding\WebHost::class;
    $target = \App\Forwarding\ForwardTarget::class;
@endphp

<section class="panel" aria-labelledby="visitors-heading" wire:init="check" @if ($waiting) wire:poll.8s="check" @endif>
    <h2 id="visitors-heading">{{ __('What visitors get') }}</h2>

    @if ($hosts === [])
        <p>{{ __(':domain isn’t forwarded, and we show no page for it.', ['domain' => $format::domain($domain->name)]) }}</p>
    @else
        <p role="status">
            @if ($results === null)
                <span class="muted">{{ __('Trying it out…') }}</span>
            @elseif ($waiting)
                <span class="muted">{{ __('Something is still on its way. This page looks again by itself.') }}</span>
            @else
                <span class="muted">{{ __('Tried just now, as a visitor.') }}</span>
            @endif
        </p>
        <ul class="findings">
            @foreach ($hosts as $host)
                @php($result = $results[$host->host] ?? null)
                <li>
                    <p>
                        @if ($result)
                            <x-badge :status="$result['status']" />
                        @endif
                        <span class="dom-name">{{ $format::domain($host->host) }}</span>
                        @switch($host->shows)
                            @case($webHost::FORWARD)
                                → {{ $target::readable($host->forward->target) }}
                                @break
                            @case($webHost::SALE)
                                · {{ __('our page, saying the domain is for sale') }}
                                @break
                            @case($webHost::SUSPENDED)
                                · {{ __('our page, saying the domain is suspended') }}
                                @break
                            @default
                                · {{ __('our page, saying the domain is registered here') }}
                        @endswitch
                    </p>
                    @if ($host->forward)
                        <p class="fine">{{ $host->forward->permanent ? __('Permanent') : __('Temporary') }} · {{ $host->forward->keep_path ? __('what comes after the name goes along') : __('everything leads to the same address') }}</p>
                    @endif
                    @if ($result)
                        <p class="fine">{{ $result['text'] }}</p>
                    @endif
                    @if ($host->forward && $canManage)
                        <div class="actions">
                            <a href="{{ route('account.domains.web', [$domain, 'name' => $host->forward->name]) }}#forward-heading">{{ __('Change') }}<span class="visually-hidden"> {{ $format::domain($host->host) }}</span></a>
                            <form method="POST" action="{{ route('account.domains.web.forwards.destroy', [$domain, $host->forward]) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="linkbtn">{{ __('Switch off') }}<span class="visually-hidden"> {{ $format::domain($host->host) }}</span></button>
                            </form>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
        <p><button type="button" class="btn ghost small" wire:click="check">{{ __('Try again now') }}</button></p>
    @endif
</section>
