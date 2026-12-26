@extends('layouts.account')

@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\Dns\Templates\TemplateTexts::class;
    $text = \App\Dns\Records\RecordText::class;
    $name = $format::domain($domain->name);
    $service = ['service' => $template->serviceName];
@endphp

@section('page-title', $template->serviceName)
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.dns.templates', $domain) }}">{{ __('Back to the services for :domain', ['domain' => $name]) }}</a></p>
    <p class="intro">{{ $texts::description($template) }}</p>

    <section class="panel" aria-labelledby="values-heading">
        <h2 id="values-heading">{{ $template->variables === [] ? __('Where to set it up') : __('What :service gave you', $service) }}</h2>
        @if ($template->docsUrl)
            <p><a href="{{ $template->docsUrl }}" target="_blank" rel="noopener noreferrer">{{ __('The instructions of :service', $service) }}<span class="visually-hidden"> ({{ __('opens in a new tab') }})</span></a></p>
        @endif

        <form method="POST" action="{{ route('account.domains.dns.templates.preview', [$domain, $template->serviceId]) }}" class="stack">
            @csrf
            @include('account.partials.template-fields', ['name' => $name])
            <p><button type="submit" class="btn">{{ __('Show the changes') }}</button></p>
        </form>
    </section>

    @if ($plan)
        <section class="panel" aria-labelledby="changes-heading">
            @if ($zone)
                <h2 id="changes-heading">{{ __('Changes to the zone') }}</h2>
                @if ($plan->isEmpty())
                    <p>{{ __('The zone already has every record this template adds. Nothing would change.') }}</p>
                @else
                    @include('account.partials.dns-changes', ['plan' => $plan])
                    @if (! $onNorthnameDns)
                        <p class="info">{{ __(':domain doesn’t use :brand DNS yet, so these records take effect once it does.', ['domain' => $name]) }}</p>
                    @endif
                    @if ($canApply)
                        <form method="POST" action="{{ route('account.domains.dns.templates.apply', [$domain, $template->serviceId]) }}">
                            @csrf
                            <input type="hidden" name="host" value="{{ $plan->host }}">
                            @foreach ($plan->values as $variableName => $variableValue)
                                <input type="hidden" name="values[{{ $variableName }}]" value="{{ $variableValue }}">
                            @endforeach
                            <input type="hidden" name="fingerprint" value="{{ $plan->fingerprint() }}">
                            <button type="submit" class="btn">{{ __('Apply the changes') }}</button>
                        </form>
                        <p class="fine">{{ __('You can undo it on the DNS page.') }}</p>
                    @else
                        <p class="muted">{{ __('Only the account’s owners and technical members can apply it, while the domain is active.') }}</p>
                    @endif
                @endif
            @else
                <h2 id="changes-heading">{{ __('Records to add where the DNS is hosted') }}</h2>
                <p>{{ __(':domain doesn’t use a zone on :brand DNS, so add these records at its DNS host yourself. Remove the records of the same name and type that they replace.', ['domain' => $name]) }}</p>
                <div class="table-wrap">
                    <table class="records">
                        <caption class="visually-hidden">{{ __('Records :service needs', $service) }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Name') }}</th>
                                <th scope="col">{{ __('Type') }}</th>
                                <th scope="col">{{ __('Value') }}</th>
                                <th scope="col">{{ __('TTL') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($plan->adds as $record)
                                <tr>
                                    <td class="name">{{ $record->name }}<span class="fine-name">{{ $format::domain($text::fullName($record->name, $domain->name)) }}</span></td>
                                    <td>{{ $record->type->value }}</td>
                                    <td class="value">{{ $text::value($record->type, $record->content) }}</td>
                                    <td>{{ $text::ttl($record->ttl) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="fine">{{ __('@ is the domain itself; the full name is shown under each. Some DNS hosts want the name without the domain, others in full.') }}</p>
                @if (collect($plan->adds)->contains(fn ($record) => $record->type === \App\Enums\DnsRecordType::TXT && \App\Dns\Records\RecordRules::isSpf($record->content)))
                    <p class="fine">{{ __('If the domain already has an SPF record (one starting with v=spf1), don’t add a second one: add the new senders to it instead.') }}</p>
                @endif
            @endif
        </section>
    @endif
@endsection
