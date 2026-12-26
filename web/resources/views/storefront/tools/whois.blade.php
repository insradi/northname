@extends('layouts.tool')

{{--
    The WHOIS lookup (P70). $result is an App\Tools\Whois\WhoisAnswer. When the registry lets a web page ask it, the reader's own
    browser does (resources/js/whois.js): it fills in the record below and shows the part that fits the answer.
--}}
@php
    $answers = \App\Tools\Whois\WhoisAnswer::class;
    $format = \App\Support\Localization\LocaleFormat::class;
    $domain = $result === null ? '' : $format::domain($result->domain);
    $record = $result?->record;
    $statuses = \App\Tools\ToolTexts::statuses();
    $asks = $result?->kind === $answers::ASK;
    $shows = fn (string $kind): bool => $result?->kind === $kind;
    $words = [
        'locale' => \App\Support\Localization\Locales::intl(),
        'statuses' => $statuses,
        'signed' => __('On'),
        'unsigned' => __('Off'),
    ];
    $day = fn ($date): string => $date === null ? '' : $format::date($date);
    // What the record says goes into these; whois.js finds them by their names.
    $fields = [
        'registrar' => [__('Registrar'), [$record?->registrar]],
        'holder' => [__('Holder'), [$record?->holder]],
        'registered' => [__('Registered'), [$day($record?->registeredAt)]],
        'changed' => [__('Last changed'), [$day($record?->changedAt)]],
        'expires' => [__('Expires'), [$day($record?->expiresAt)]],
        'statuses' => [__('Status'), $record->statuses ?? []],
        'nameservers' => [__('Nameservers'), $record->nameservers ?? []],
        'dnssec' => ['DNSSEC', [match ($record?->signed) { true => __('On'), false => __('Off'), null => '' }]],
    ];
@endphp

@if ($asks)
    @section('scripts')
        @vite('resources/js/whois.js')
    @endsection
@endif

{{-- Blade runs a section whether or not the page shows it. --}}
@if ($result !== null)
@section('result')
    <h2 id="result">{{ $domain }}</h2>

    <div @if ($asks) data-rdap="{{ $result->address }}" @endif aria-live="polite">
        @if ($asks)
            <script type="application/json" data-words>{!! json_encode($words, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
            <p data-state="asking" class="info">{{ __('Asking :registry…', ['registry' => $result->source]) }}</p>
            <noscript><p class="warning">{{ __('Your browser asks the registry itself here, and for that it needs JavaScript.') }}</p></noscript>
        @endif

        @if ($asks || $shows($answers::RECORD))
            <div data-state="record" @if ($asks) hidden @endif>
                <p>{{ __('This domain is taken. The registry’s public record says:') }}</p>
                <dl class="facts" data-record>
                    @foreach ($fields as $name => [$label, $lines])
                        @if ($asks || array_filter($lines) !== [])
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd data-field="{{ $name }}">
                                    @foreach (array_filter($lines) as $line)
                                        @if ($name === 'statuses' || $name === 'nameservers')
                                            <span class="dom-name">{{ $line }}</span>@if ($name === 'statuses' && isset($statuses[$line])) <span class="muted">{{ $statuses[$line] }}</span>@endif<br>
                                        @else
                                            {{ $line }}
                                        @endif
                                    @endforeach
                                </dd>
                            </div>
                        @endif
                    @endforeach
                </dl>
                <p class="fine">{{ __('Answered by :registry.', ['registry' => $result->source]) }} <a data-field="terms" rel="noopener nofollow" hidden>{{ __('The registry’s terms') }}</a>
                    {{ __('Most registries keep a private person’s details out of the public record.') }}</p>
                @if ($result->sold)
                    <p><a href="{{ route('account.watched-names', ['name' => $result->domain]) }}">{{ __('Tell me when it becomes free') }}</a></p>
                @endif
            </div>
        @endif

        @if ($asks || $shows($answers::FREE))
            <div data-state="free" @if ($asks) hidden @endif>
                @if ($result->sure)
                    <p class="flash">{{ __('The registry has no record of it, so nobody seems to have it.') }}</p>
                    @if ($result->sold)
                        <p><a class="btn small" href="{{ route('home', ['q' => $result->domain]) }}">{{ __('See whether you can register it') }}</a></p>
                    @endif
                @else
                    <p class="info">{{ __('The registry has no record of exactly this name. Look up the domain alone, without anything in front of it.') }}</p>
                @endif
            </div>
        @endif

        @if ($asks || $shows($answers::SILENT) || $shows($answers::LATER) || $shows($answers::ELSEWHERE))
            <div data-state="silent" @if ($asks) hidden @endif>
                <p @class(['info' => $shows($answers::ELSEWHERE), 'warning' => ! $shows($answers::ELSEWHERE)])>{{ match ($result->kind) {
                    $answers::ELSEWHERE => __('The registry of .:ending has no public record that this page could read.', ['ending' => $format::domain($result->ending)]),
                    $answers::LATER => __('The registry has had enough questions from us for the moment. Try again in a few minutes.'),
                    default => __('The registry gave no usable answer. Try again in a few minutes.'),
                } }}</p>
                <ul>
                    <li><a href="https://www.iana.org/domains/root/db/{{ last(explode('.', $result->ending)) }}.html" rel="noopener">{{ __('Who runs the ending, and where they keep their record') }}</a></li>
                    @if ($result->sold)
                        <li><a href="{{ route('home', ['q' => $result->domain]) }}">{{ __('See whether you can register it') }}</a></li>
                    @endif
                    <li><a href="{{ route('tools.dns', ['name' => $result->domain]) }}" rel="nofollow">{{ __('See what the DNS says about it') }}</a></li>
                </ul>
            </div>
        @endif
    </div>
@endsection
@endif

@section('about')
    <h2 id="about">{{ __('What it tells you') }}</h2>
    <p>{{ __('Every registry publishes a record of each domain: whether somebody has it, through which registrar, since when and until when. It used to be called WHOIS; today it is RDAP, which says the same in a form that programs can read.') }}</p>
    <p>{{ __('Of the holder it seldom says anything. Most registries keep a private person’s details out of it, and name an organisation at most.') }}</p>
    <h2 id="who-asks">{{ __('Who asks') }}</h2>
    <p>{{ __('For most endings your own browser asks the registry, so the registry sees your internet address, and the answer doesn’t pass through us. For a few, .fi and .ax among them, our server asks. We keep no list of what you look up.') }}</p>
@endsection
