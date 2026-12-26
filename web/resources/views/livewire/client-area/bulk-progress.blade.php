{{--
    Where each domain of a bulk run stands (P66). It asks again every three seconds while something is on its way; the
    summary is a polite live region, so screen readers hear how it goes on.
--}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\Portfolio\BulkTexts::class;
    $order = is_string($bulk->details['order'] ?? null) ? $bulk->details['order'] : null;
    $move = is_string($bulk->details['move'] ?? null) ? $bulk->details['move'] : null;
@endphp

<section class="panel" aria-labelledby="progress-heading" @if ($asking) wire:poll.3s="look" @endif>
@if ($order || $move)
    <h2 id="progress-heading">{{ __('The domains') }}</h2>
    @if ($order)
        <p>{{ __('They are in one order, and its page shows where each stands.') }} <a href="{{ route('account.orders.show', $order) }}">{{ __('See the order') }}</a></p>
    @else
        <p>{{ __('They are in one offer, and its page shows where it stands.') }} <a href="{{ route('account.moves.show', $move) }}">{{ __('See the move') }}</a></p>
    @endif
    <ul class="names">
        @foreach ($items as $item)
            <li class="dom-name">{{ $format::domain($item->domain_name) }}</li>
        @endforeach
    </ul>
@else
    <h2 id="progress-heading">{{ __('How it goes') }}</h2>

    <p role="status">
        @if ($bulk->status === \App\Enums\BulkRunStatus::Held)
            {{ __('This account waits before a change like this. The owners have been emailed; it starts once they have all confirmed it, or when the time is over.') }}
        @elseif ($bulk->status === \App\Enums\BulkRunStatus::Cancelled)
            {{ __('An owner cancelled it. Nothing was changed.') }}
        @elseif ($running)
            {{ __(':done of :all done. This page goes on by itself, and you can leave it.', ['done' => $over, 'all' => $items->count()]) }}
        @else
            {{ $refused === 0 ? __('All done.') : trans_choice('Done, except for :count domain.|Done, except for :count domains.', $refused, ['count' => $refused]) }}
        @endif
    </p>


    <div class="table-wrap">
        <table class="rows" role="table">
            <caption class="visually-hidden">{{ __('How it goes') }}</caption>
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">{{ __('Domain') }}</th>
                    <th scope="col" role="columnheader">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($items as $item)
                    <tr role="row" wire:key="item-{{ $item->id }}">
                        <td role="cell">
                            @if ($item->domain)
                                <a class="dom-name" href="{{ route('account.domains.show', $item->domain) }}">{{ $format::domain($item->domain_name) }}</a>
                            @else
                                <span class="dom-name">{{ $format::domain($item->domain_name) }}</span>
                            @endif
                        </td>
                        <td role="cell">
                            <x-badge :status="$texts::status($item)" />
                            @if ($item->problem)
                                <br><small class="fine">{{ $item->problem }}</small>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
</section>
