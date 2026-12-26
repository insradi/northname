@extends('layouts.tool')

{{-- The DNS lookup (P70). $result is an App\Tools\Dns\DnsResult, $type the type chosen, or null for the usual ones. --}}
@php
    $results = \App\Tools\Dns\DnsResult::class;
    $texts = \App\Tools\ToolTexts::class;
    $record = \App\Dns\Records\RecordText::class;
    $types = \App\Enums\DnsRecordType::class;
    $read = \App\Support\Localization\LocaleFormat::domain(...);
@endphp

@section('fields')
    <div class="field">
        <label for="type">{{ __('Records') }}</label>
        <select id="type" name="type">
            <option value="">{{ __('The usual ones') }}</option>
            @foreach (\App\Tools\Dns\DnsTool::TYPES as $choice)
                <option value="{{ $choice }}" @selected($choice === $type)>{{ $choice }}</option>
            @endforeach
        </select>
    </div>
@endsection

{{-- Blade runs a section whether or not the page shows it. --}}
@if ($result !== null)
@section('result')
    <h2 id="records">{{ __('The records of :name', ['name' => $read($result->name)]) }}</h2>
    @if ($result->state === $results::FOUND)
        <p>{{ match (true) {
            $result->direct => __('Read just now from the domain’s own nameservers.'),
            $result->servers === [] => __('Read from a public resolver, because they aren’t kept on the domain’s own nameservers.'),
            default => __('None of the domain’s own nameservers answered us. This is what a public resolver still remembers.'),
        } }}</p>
        <div class="table-wrap">
            <table class="records fields rows" role="table">
                <thead role="rowgroup">
                    <tr role="row"><th scope="col" role="columnheader">{{ __('Name') }}</th><th scope="col" role="columnheader">{{ __('Type') }}</th><th scope="col" role="columnheader">{{ __('Value') }}</th><th scope="col" role="columnheader">{{ __('Remembered for') }}</th></tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($result->records as $line)
                        <tr role="row">
                            <td role="cell" class="name">{{ $read($line->name) }}</td>
                            <td role="cell">{{ $line->type }}</td>
                            <td role="cell" class="value">{{ ($known = $types::tryFrom($line->type)) === null ? rtrim($line->data, '.') : $record::value($known, $line->data) }}</td>
                            <td role="cell">{{ $texts::remembered($line->ttl) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="fine">{{ __('“Remembered for” is how long others may keep an answer before they ask again. A change can take that long to reach everybody.') }}</p>
    @elseif ($result->state === $results::NOTHING)
        <p class="info">{{ $result->type === null ? __('The name exists, but has no records of the usual kinds.') : __('The name exists, but has no :type records.', ['type' => $result->type]) }}</p>
    @elseif ($result->state === $results::NO_NAME)
        <p class="warning">{{ __('There is no such name in the DNS. Either nobody has registered the domain, or it isn’t connected to any nameservers, or this name isn’t set up in it.') }}
            <a href="{{ route('tools.whois', ['name' => $typed]) }}" rel="nofollow">{{ __('Is the domain registered?') }}</a></p>
    @else
        <p class="warning">{{ __('No usable answer came back. The domain’s nameservers may be out of order.') }}
            <a href="{{ route('tools.dnssec', ['name' => $typed]) }}" rel="nofollow">{{ __('Check the nameservers and DNSSEC') }}</a></p>
    @endif

    @if ($result->servers !== [])
        <h2 id="nameservers">{{ __('What each nameserver says') }}</h2>
        @unless ($result->agree())
            <p>{{ __('They don’t all say the same. After a change that is normal for a while; some services also do it on purpose, to send visitors to the nearest server.') }}</p>
        @endunless
        <ul class="findings">
            @foreach ($result->servers as $server)
                <li><span class="dom-name">{{ $server->host }}</span> @if ($server->address !== null)<span class="muted">{{ $server->address }}</span>@endif <span class="badge {{ $texts::nameserver($server)[1] }}">{{ $texts::nameserver($server)[0] }}</span></li>
            @endforeach
        </ul>
    @endif
@endsection
@endif

@section('about')
    <h2 id="about">{{ __('What it shows') }}</h2>
    <p>{{ __('The DNS tells the internet where a domain’s website is and who takes its email. This page asks the domain’s own nameservers, so you see what stands there now, not what your internet provider still remembers.') }}</p>
    <ul>
        <li>{{ __('A and AAAA are the addresses of the website’s server. CNAME says that a name is another name for something else.') }}</li>
        <li>{{ __('MX names the servers that take the domain’s email, and TXT holds texts, such as who may send email in its name.') }}</li>
        <li>{{ __('NS names the nameservers, and CAA the authorities that may issue certificates for the domain.') }}</li>
    </ul>
    <p>{{ __('You can also write a name inside a domain, such as www.example.com or _dmarc.example.com, or an IP address to see what it is called.') }}</p>
    <p>{{ __('With a domain on our nameservers you change its records in your account, and can take any change back.') }}</p>
@endsection
