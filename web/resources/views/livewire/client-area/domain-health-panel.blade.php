{{--
    The health panel on a domain's page (P64). While a check is running it refreshes itself every two seconds; the
    status line is a polite live region, so screen readers hear when the result arrives.
--}}
@php
    $texts = \App\Health\HealthTexts::class;
    $format = \App\Support\Localization\LocaleFormat::class;
@endphp

<section class="panel" aria-labelledby="health-heading" @if ($checking) wire:poll.2s @endif>
    <h2 id="health-heading">{{ __('Health') }}</h2>

    <p role="status">
        <x-badge :status="$texts::badge($report ? $check->status : null)" />
        @if ($checking)
            <span class="muted">{{ __('Checking now. This takes up to a minute.') }}</span>
        @elseif ($report)
            <span class="muted">{{ __('Checked :time', ['time' => $format::dateTime($check->checked_at)]) }}</span>
        @endif
    </p>

    @if ($report)
        <ul class="findings">
            @foreach ($report->sorted() as $finding)
                @php
                    [$title, $detail] = $texts::text($finding, $domain, $onNorthnameDns);
                    $fix = $texts::fix($finding, $domain, $onNorthnameDns);
                @endphp
                <li>
                    <p><x-badge :status="$texts::severity($finding->severity)" /> <span class="muted">{{ $texts::check($finding->check) }}:</span> {{ $title }}</p>
                    @if ($detail)
                        <p class="fine">{{ $detail }}</p>
                    @endif
                    @if ($fix)
                        <p class="fine"><a href="{{ $fix[1] }}">{{ $fix[0] }}</a></p>
                    @endif
                </li>
            @endforeach
        </ul>
    @else
        <p class="muted">{{ __('Not checked yet. Every domain is checked each night, and you can check this one now.') }}</p>
    @endif

    @if ($problem)
        <p class="error" role="alert">{{ $problem }}</p>
    @endif

    @if (! $checking && $domain->status === \App\Enums\DomainStatus::Active)
        <p><button type="button" class="btn ghost small" wire:click="check">{{ __('Check now') }}</button></p>
    @endif
</section>
