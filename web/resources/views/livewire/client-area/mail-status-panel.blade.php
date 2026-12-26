{{-- Where the domain's email goes (P62). A polite live region, so screen readers hear when it changes. --}}
<section class="panel" aria-labelledby="goes-heading" wire:init="check" @if ($waiting) wire:poll.8s="check" @endif>
    <h2 id="goes-heading">{{ __('Where the domain’s email goes') }}</h2>
    <p role="status">
        @if ($result === null)
            <span class="muted">{{ __('Looking it up…') }}</span>
        @else
            <x-badge :status="$result['status']" /> {{ $result['text'] }}
            @if ($waiting)
                <span class="muted">{{ __('This page looks again by itself.') }}</span>
            @endif
        @endif
    </p>
    <p><button type="button" class="btn ghost small" wire:click="check">{{ __('Look again') }}</button></p>
</section>
