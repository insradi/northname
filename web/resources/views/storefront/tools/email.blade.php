@extends('layouts.tool')

{{-- The check of a domain's email records (P70). $result is an App\Tools\CheckResult. --}}
@php
    $texts = \App\Tools\ToolTexts::class;
    $read = \App\Support\Localization\LocaleFormat::domain(...);
    $mail = $result?->context?->mail;
@endphp

{{-- Blade runs a section whether or not the page shows it. --}}
@if ($result !== null)
@section('result')
    <h2 id="result">{{ $read($result->domain) }}</h2>
    @if ($result->report === null)
        <p class="warning">{{ __('There is no such domain in the DNS. Either nobody has registered it, or it isn’t connected to any nameservers.') }}
            <a href="{{ route('tools.whois', ['name' => $typed]) }}" rel="nofollow">{{ __('Is the domain registered?') }}</a></p>
    @else
        @include('storefront.tools.findings')

        @if ($mail !== null)
            <h3>{{ __('Its records') }}</h3>
            <dl class="facts">
                <div>
                    <dt>{{ __('Mail servers (MX)') }}</dt>
                    <dd>
                        {{-- "0 .": the domain says that it takes no email (RFC 7505). --}}
                        @forelse (array_diff($mail->servers, ['0 .']) as $server)
                            <span class="dom-name">{{ \App\Dns\Records\RecordText::value(\App\Enums\DnsRecordType::MX, $server) }}</span><br>
                        @empty
                            {{ $mail->servers === [] ? __('None') : __('None: it says that it takes no email.') }}
                        @endforelse
                    </dd>
                </div>
                <div>
                    <dt>{{ __('Who may send (SPF)') }}</dt>
                    <dd>
                        @forelse ($mail->spf as $spf)
                            <span class="dom-name">{{ $spf }}</span><br>
                        @empty
                            {{ __('None') }}
                        @endforelse
                        @if (count($mail->spf) === 1 && ($rest = $texts::spfRest($mail->spf[0])) !== null)
                            <span class="muted">{{ $rest }}</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt>{{ __('What becomes of forgeries (DMARC)') }}</dt>
                    <dd>
                        @forelse ($mail->dmarc as $dmarc)
                            <span class="dom-name">{{ $dmarc }}</span><br>
                        @empty
                            {{ __('None') }}
                        @endforelse
                        @if (count($mail->dmarc) === 1 && ($policy = $texts::dmarcPolicy($mail->dmarc[0])) !== null)
                            <span class="muted">{{ $policy }}</span>
                        @endif
                    </dd>
                </div>
            </dl>
            <p class="fine">{{ __('DKIM, the signature on each message, can’t be found from outside, because every service gives its record a name of its own. You can look up the one your email service names, such as selector._domainkey.:domain.', ['domain' => $read($result->domain)]) }}
                <a href="{{ route('tools.dns') }}">{{ \App\Tools\Tool::Dns->title() }}</a></p>
        @endif
        <p><a href="{{ route('guides.show', ['guide' => 'email']) }}">{{ __('How to set up email on a domain') }}</a></p>
    @endif
@endsection
@endif

@section('about')
    <h2 id="about">{{ __('What it looks at') }}</h2>
    <p>{{ __('Anybody can write any sender on a message. Two records in a domain’s DNS tell the receivers which messages really come from it:') }}</p>
    <ul>
        <li>{{ __('SPF lists the servers that may send its email.') }}</li>
        <li>{{ __('DMARC says what to do with a message that fails the check, and where to send reports.') }}</li>
    </ul>
    <p>{{ __('Without them, a domain’s own email lands in spam more often, and others can write in its name. Large email providers expect both.') }}</p>
    <p>{{ __('This page reads both records and the mail servers, and says what is missing or wrong. A mistake that is easy to miss: an SPF record may cost its reader only ten lookups, and each service you add to it uses some up.') }}</p>
    <p>{{ __('A domain that sends no email needs them too, to say exactly that.') }}</p>
    <p><a href="{{ route('guides.show', ['guide' => 'email']) }}">{{ __('How to set up email on a domain') }}</a></p>
@endsection
