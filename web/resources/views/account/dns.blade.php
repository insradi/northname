@extends('layouts.account')

@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $labels = \App\ClientArea\Labels::class;
    $text = \App\Dns\Records\RecordText::class;
    $name = $format::domain($domain->name);
    // Why the forms that change the zone are not shown, if they aren't.
    $blocked = match (true) {
        ! $canManage => __('Only the account’s owners and technical members can do this.'),
        ! $changeable => __(':domain can’t be changed while it is not active.', ['domain' => $name]),
        default => null,
    };
    $deleting = $zone?->status === \App\Enums\DnsZoneStatus::Deleting;
    $state = $zone?->dnssec_state;
    $domainConnect = \App\Dns\DnsZones::domainConnectRecord();
    // Forwarded and parked names lead to the service box (P61).
    $leads = $zone ? \App\Forwarding\BoxRecords::names($zone) : [];
@endphp

@section('page-title', __('DNS for :domain', ['domain' => $name]))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.show', $domain) }}">{{ __('Back to :domain', ['domain' => $name]) }}</a></p>

    @if (! $zone)
        <section class="panel" aria-labelledby="host-heading">
            <h2 id="host-heading">{{ __(':brand DNS') }}</h2>
            <p>{{ __('Host the domain’s DNS with us: the records for your website and email, and DNSSEC with one switch. It comes with the domain.') }}</p>
            <p>{{ __('Setting up the zone changes nothing yet. The domain keeps its current nameservers until you point it here.') }}</p>
            @if ($errors->getBag('dnsZone')->has('zone'))
                <p class="error">{{ $errors->getBag('dnsZone')->first('zone') }}</p>
            @endif
            @if ($blocked)
                <p class="muted">{{ $blocked }}</p>
            @else
                <form method="POST" action="{{ route('account.domains.dns.host', $domain) }}">
                    @csrf
                    <button type="submit" class="btn">{{ __('Set up the zone') }}</button>
                </form>
            @endif
        </section>

        <section class="panel" aria-labelledby="services-heading">
            <h2 id="services-heading">{{ __('Records for common services') }}</h2>
            <p>{{ __('See the records a service such as Google Workspace or Shopify needs, to add them where the domain’s DNS is now.') }}</p>
            <p><a href="{{ route('account.domains.dns.templates', $domain) }}">{{ __('See the records for a service') }}</a></p>
        </section>
    @else
        <section class="panel" aria-labelledby="zone-heading">
            <h2 id="zone-heading">{{ __('Zone') }}</h2>
            <dl class="whois">
                <dt>{{ __('Zone') }}</dt>
                <dd>{{ $domain->name }} <x-badge :status="$labels::zone($zone)" /></dd>
                <dt>{{ __('Our nameservers') }}</dt>
                <dd>@foreach ($nameservers as $host){{ $host }}<br>@endforeach</dd>
                <dt>{{ __('Points here') }}</dt>
                <dd>{{ $onNorthnameDns ? __('Yes: the registry lists our nameservers.') : __('No: the registry lists other nameservers.') }}</dd>
                <dt>DNSSEC</dt>
                <dd><x-badge :status="$labels::dnssec($zone)" /></dd>
            </dl>

            @if (! $onNorthnameDns && ! $deleting)
                <h3>{{ __('Point :domain here', ['domain' => $name]) }}</h3>
                @if ($nameserversPending)
                    <p class="info">{{ __('A nameserver change is on its way to the registry.') }}</p>
                @else
                    <p>{{ __('Add the records your website and email need first. Pointing the domain here changes its nameservers at the registry to :ns1 and :ns2; from then on these records are the ones the internet sees.', \App\Support\Brand::nameservers()) }}</p>
                    @if ($errors->getBag('dnsDelegate')->has('delegate'))
                        <p class="error">{{ $errors->getBag('dnsDelegate')->first('delegate') }}</p>
                    @endif
                    @if ($blocked)
                        <p class="muted">{{ $blocked }}</p>
                    @else
                        <form method="POST" action="{{ route('account.domains.dns.delegate', $domain) }}">
                            @csrf
                            <button type="submit" class="btn">{{ __('Use :brand DNS') }}</button>
                        </form>
                    @endif
                @endif
            @endif
        </section>

        <section class="panel" aria-labelledby="records-heading">
            <h2 id="records-heading">{{ __('Records') }}</h2>
            @if ($errors->getBag('dnsRecordDelete')->has('record'))
                <p class="error">{{ $errors->getBag('dnsRecordDelete')->first('record') }}</p>
            @endif
            <div class="table-wrap">
                <table class="records">
                    <caption class="visually-hidden">{{ __('Records in the zone of :domain', ['domain' => $name]) }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Name') }}</th>
                            <th scope="col">{{ __('Type') }}</th>
                            <th scope="col">{{ __('Value') }}</th>
                            <th scope="col">{{ __('TTL') }}</th>
                            <th scope="col"><span class="visually-hidden">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($nameservers as $host)
                            <tr>
                                <td class="name">@</td>
                                <td>NS</td>
                                <td class="value">{{ $host }}</td>
                                <td>{{ $text::ttl((int) config('northname.dns.default_ttl')) }}</td>
                                <td class="actions muted">{{ \App\Support\Brand::name() }}</td>
                            </tr>
                        @endforeach
                        @if ($domainConnect)
                            <tr>
                                <td class="name">_domainconnect</td>
                                <td>TXT</td>
                                <td class="value">{{ $domainConnect }}</td>
                                <td>{{ $text::ttl((int) config('northname.dns.default_ttl')) }}</td>
                                <td class="actions muted">{{ \App\Support\Brand::name() }}</td>
                            </tr>
                        @endif
                        @foreach ($leads as $leading => $why)
                            @foreach (\App\Forwarding\BoxRecords::addresses() as $type => $addresses)
                                @foreach ($addresses as $address)
                                    <tr>
                                        <td class="name">{{ $leading }}</td>
                                        <td>{{ $type }}</td>
                                        <td class="value">{{ $address }}</td>
                                        <td>{{ $text::ttl((int) config('northname.forwarding.ttl')) }}</td>
                                        <td class="actions"><a href="{{ route('account.domains.web', $domain) }}">{{ $why === \App\Forwarding\WebHost::FORWARD ? __('Web forwarding') : __('Our page') }}<span class="visually-hidden"> {{ $type }} {{ $text::fullName((string) $leading, $domain->name) }}</span></a></td>
                                    </tr>
                                @endforeach
                            @endforeach
                        @endforeach
                        @foreach ($records as $record)
                            @php($full = $text::fullName($record->name, $domain->name))
                            <tr>
                                <td class="name">{{ $record->name }}</td>
                                <td>{{ $record->type->value }}</td>
                                <td class="value">{{ $text::value($record->type, $record->content) }}</td>
                                <td>{{ $text::ttl($record->ttl) }}</td>
                                <td class="actions">
                                    @if (! $blocked && ! $deleting)
                                        <a href="{{ route('account.domains.dns.records.edit', [$domain, $record]) }}">{{ __('Edit') }}<span class="visually-hidden"> {{ $record->type->value }} {{ $full }}</span></a>
                                        <form method="POST" action="{{ route('account.domains.dns.records.destroy', [$domain, $record]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="linkbtn">{{ __('Remove') }}<span class="visually-hidden"> {{ $record->type->value }} {{ $full }}</span></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="fine">{{ $domainConnect
                ? __('The records marked :brand are ours and can’t be changed: the NS records, and _domainconnect, which lets services set up their records once you agree. Records of one name and type share a TTL.')
                : __('The NS records at the top are ours and can’t be changed. Records of one name and type share a TTL.') }}</p>
            @if (in_array(\App\Forwarding\WebHost::PARKED, $leads, true))
                <p class="fine">{{ __('While :domain has no website, its visitors see a page of ours. The page and its records go as soon as you add an A, AAAA or CNAME record for the domain or www.', ['domain' => $name]) }}</p>
            @endif
            @if ($records->contains(fn ($record) => $record->type === \App\Enums\DnsRecordType::MX && $record->content === '0 .'))
                <p class="fine">{{ __('The zone says the domain sends and receives no email (MX 0 ., SPF -all, DMARC reject), so nobody can send email in its name. Remove those records when you set up email.') }}</p>
            @endif
            <p class="fine"><a href="{{ route('account.domains.dns.history', $domain) }}">{{ __('Change history, with undo') }}</a></p>
        </section>

        @if (! $deleting)
            <section class="panel" aria-labelledby="services-heading">
                <h2 id="services-heading">{{ __('Services') }}</h2>
                <p>{{ __('Email, websites, shops and verification: pick a service and its records are added in one go. You see every change first, and you can undo it here.') }}</p>
                <p><a class="btn ghost" href="{{ route('account.domains.dns.templates', $domain) }}">{{ __('Set up a service') }}</a></p>
                @if ($errors->getBag('dnsUndo')->has('undo'))
                    <p class="error" role="alert">{{ $errors->getBag('dnsUndo')->first('undo') }}</p>
                @endif
                @if ($applications->isNotEmpty())
                    <h3>{{ __('Set up recently') }}</h3>
                    <ul class="list">
                        @foreach ($applications as $application)
                            <li>
                                <span>
                                    <b>{{ $application->service_name }}</b>
                                    @if ($application->host !== '')
                                        <span class="dom-name">{{ $format::domain($application->host.'.'.$domain->name) }}</span>
                                    @endif
                                    <span class="muted">· @dateTime($application->created_at)</span>
                                    @if ($application->undone_at)
                                        <x-badge :status="[__('Undone'), 'muted']" />
                                    @endif
                                </span>
                                @if (! $application->undone_at && ! $blocked)
                                    <form method="POST" action="{{ route('account.domains.dns.applications.undo', [$domain, $application]) }}">
                                        @csrf
                                        <button type="submit" class="linkbtn">{{ __('Undo') }}<span class="visually-hidden"> {{ $application->service_name }}</span></button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="panel" aria-labelledby="add-heading">
                <h2 id="add-heading">{{ __('Add a record') }}</h2>
                @if ($blocked)
                    <p class="muted">{{ $blocked }}</p>
                @else
                    <form method="POST" action="{{ route('account.domains.dns.records.store', $domain) }}" class="stack">
                        @csrf
                        @include('account.partials.dns-record-fields', ['bag' => 'dnsRecord', 'prefix' => 'add', 'record' => null])
                        <p><button type="submit" class="btn">{{ __('Add the record') }}</button></p>
                    </form>

                    <h3>{{ __('Examples') }}</h3>
                    <dl class="examples">
                        <dt>A</dt><dd>{{ __('An IPv4 address') }}: <code>192.0.2.1</code></dd>
                        <dt>AAAA</dt><dd>{{ __('An IPv6 address') }}: <code>2001:db8::1</code></dd>
                        <dt>CNAME</dt><dd>{{ __('Another name this one stands for') }}: <code>shops.example.net</code></dd>
                        <dt>MX</dt><dd>{{ __('A mail server and its priority') }}: <code>10 mail.example.net</code></dd>
                        <dt>TXT</dt><dd>{{ __('Text, such as SPF, DKIM or a verification code') }}: <code>v=spf1 include:_spf.example.net -all</code></dd>
                        <dt>SRV</dt><dd>{{ __('A service’s server, under a name such as _sip._tcp') }}: <code>10 5 5060 sip.example.net</code></dd>
                        <dt>CAA</dt><dd>{{ __('Who may issue certificates for the domain') }}: <code>0 issue "letsencrypt.org"</code></dd>
                        <dt>NS</dt><dd>{{ __('Hands a name below the domain to other nameservers') }}: <code>ns1.example.net</code></dd>
                        <dt>TLSA</dt><dd>{{ __('A certificate fingerprint for DANE, under a name such as _25._tcp.mail') }}: <code>3 1 1 …</code></dd>
                    </dl>
                @endif
            </section>

            <section class="panel" aria-labelledby="dnssec-heading">
                <h2 id="dnssec-heading">DNSSEC</h2>
                @if (! $tld->supports_dnssec)
                    <p class="muted">{{ __('DNSSEC is not available for this ending.') }}</p>
                @else
                    @switch($state)
                        @case(\App\Enums\DnssecState::Off)
                            <p>{{ __('DNSSEC signs the zone, so resolvers that check signatures can tell its answers are genuine. We publish the DS record at the registry for you.') }}</p>
                            @break
                        @case(\App\Enums\DnssecState::Signing)
                            <p class="info">{{ __('The zone is signed. Its DS record goes to the registry once our nameservers serve the key, usually within an hour or two.') }}</p>
                            @break
                        @case(\App\Enums\DnssecState::Publishing)
                            <p class="info">{{ __('The DS record is on its way to the registry.') }}</p>
                            @break
                        @case(\App\Enums\DnssecState::On)
                            <p>{{ __('DNSSEC is on: the zone is signed and the registry publishes its DS record.') }}</p>
                            @if ($zone->key())
                                <p class="fine">{{ __('DS record') }}: <code class="dom-name">{{ $zone->key()->ds->keyTag }} {{ $zone->key()->ds->algorithm }} {{ $zone->key()->ds->digestType }} {{ $zone->key()->ds->digest }}</code></p>
                            @endif
                            @break
                        @case(\App\Enums\DnssecState::Unpublishing)
                            <p class="info">{{ __('DNSSEC is being switched off. The DS record leaves the registry first, and the zone stays signed for two more days so no resolver is caught out.') }}</p>
                            @break
                        @case(\App\Enums\DnssecState::Failed)
                            <p class="warning">{{ $zone->getAttribute('dnssec_problem') === \App\Models\DnsZone::PROBLEM_NOT_DELEGATED
                                ? __('DNSSEC was not switched on, because the domain no longer uses :brand DNS.')
                                : __('The registry did not take the DS record, so DNSSEC is not on. The zone is signed, which does no harm. Try again, or contact us.') }}</p>
                            @break
                    @endswitch

                    @if ($zone->getAttribute('dnssec_problem') === \App\Models\DnsZone::PROBLEM_REMOVE_FAILED)
                        <p class="warning">{{ __('The registry did not remove the DS record, so DNSSEC stays on. We are looking into it.') }}</p>
                    @endif

                    @if ($errors->getBag('dnssec')->has('on'))
                        <p class="error">{{ $errors->getBag('dnssec')->first('on') }}</p>
                    @endif

                    @if ($blocked)
                        <p class="muted">{{ $blocked }}</p>
                    @elseif (in_array($state, [\App\Enums\DnssecState::Off, \App\Enums\DnssecState::Failed], true))
                        @if (! $onNorthnameDns)
                            <p class="muted">{{ __('DNSSEC can be switched on once the domain uses :brand DNS.') }}</p>
                        @else
                            <form method="POST" action="{{ route('account.domains.dns.dnssec', $domain) }}">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="on" value="1">
                                <button type="submit" class="btn">{{ $state === \App\Enums\DnssecState::Failed ? __('Try again') : __('Switch DNSSEC on') }}</button>
                            </form>
                        @endif
                    @endif

                    @if (! $blocked && in_array($state, [\App\Enums\DnssecState::Signing, \App\Enums\DnssecState::On, \App\Enums\DnssecState::Failed], true))
                        <form method="POST" action="{{ route('account.domains.dns.dnssec', $domain) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="on" value="0">
                            <button type="submit" class="btn danger small">{{ __('Switch DNSSEC off') }}</button>
                        </form>
                        <p class="fine">{{ __('While DNSSEC is on, the nameservers can’t be changed away from :brand DNS: switch it off first.') }}</p>
                    @endif
                @endif
            </section>

            <section class="panel" aria-labelledby="delete-zone-heading">
                <h2 id="delete-zone-heading">{{ __('Delete the zone') }}</h2>
                @if ($errors->getBag('dnsZoneDelete')->has('zone'))
                    <p class="error">{{ $errors->getBag('dnsZoneDelete')->first('zone') }}</p>
                @endif
                @if (! $canManage)
                    <p class="muted">{{ __('Only the account’s owners and technical members can do this.') }}</p>
                @elseif ($onNorthnameDns && $changeable)
                    <p class="muted">{{ __('The domain uses this zone. To stop using :brand DNS, give it other nameservers on the domain page first; then the zone can be deleted here.') }}</p>
                @else
                    <p>{{ __('The zone and its records are removed from our nameservers.') }}</p>
                    <form method="POST" action="{{ route('account.domains.dns.destroy', $domain) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn danger small">{{ __('Delete the zone') }}</button>
                    </form>
                @endif
            </section>
        @endif
    @endif
@endsection
