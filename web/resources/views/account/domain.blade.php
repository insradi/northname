@extends('layouts.account')

@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $labels = \App\ClientArea\Labels::class;
    $status = $labels::domainStatus($domain);
    $isFi = $tld->backend === \App\Enums\RegistryBackend::FiEpp;
    $name = $format::domain($domain->name);
    // Why the technical forms are not shown, if they aren't.
    $technicalBlocked = match (true) {
        ! $canManageDomain => __('Only the account’s owners and technical members can do this.'),
        ! $changeable => __(':domain can’t be changed while it is not active.', ['domain' => $name]),
        $domain->isSuspended() => \App\ClientArea\DomainActions::suspendedMessage($domain),
        default => null,
    };
    $nsError = $errors->getBag('nameservers')->first('nameservers');
    // Northname DNS signs its own zones and publishes their DS record (P41): no DS record is typed in for them.
    $managedDnssec = $zone !== null && $onNorthnameDns;
@endphp

@section('page-title', $name)
@section('section', 'domains')

@section('page')
    <p class="intro"><x-badge :status="$status" /> {{ $labels::registry($tld->backend) }}</p>

    @if ($domain->isSuspended())
        <p class="problem" role="status">{{ __('This domain is suspended because of a report of abuse: it and its email are offline, and it can’t be changed or moved. It stays registered to you. Reply to our email or contact us to resolve it.') }}</p>
    @endif

    <section class="panel" aria-labelledby="record-heading">
        <h2 id="record-heading">{{ __('Registry record') }}</h2>
        <dl class="whois">
            <dt>{{ __('Domain') }}</dt>
            <dd>{{ $domain->name }}@if ($name !== $domain->name) ({{ $name }})@endif</dd>
            <dt>{{ __('Status') }}</dt>
            <dd>{{ $status[0] }}</dd>
            <dt>{{ __('Registered') }}</dt>
            <dd>{{ $domain->registered_at ? $format::date($domain->registered_at) : '–' }}</dd>
            <dt>{{ __('Expires') }}</dt>
            <dd>{{ $domain->expires_at ? $format::date($domain->expires_at) : '–' }}</dd>
            <dt>{{ __('Registry') }}</dt>
            <dd>{{ $labels::registry($tld->backend) }}</dd>
            <dt>{{ __('Nameservers') }}</dt>
            <dd>
                @forelse ($domain->nameservers as $nameserver)
                    {{ $nameserver->hostname }}@if ($nameserver->ipv4 || $nameserver->ipv6) {{ trim($nameserver->ipv4.' '.$nameserver->ipv6) }}@endif<br>
                @empty
                    –
                @endforelse
            </dd>
            <dt>DNSSEC</dt>
            <dd>{{ $domain->dsRecords->isEmpty() ? __('Not signed') : trans_choice('Signed, :count DS record|Signed, :count DS records', $domain->dsRecords->count(), ['count' => $domain->dsRecords->count()]) }}</dd>
            <dt>{{ __('Transfer lock') }}</dt>
            <dd>{{ $isFi ? __('Moves only with a transfer key') : ($domain->transfer_lock ? __('On') : __('Off')) }}</dd>
            <dt>{{ __('Automatic renewal') }}</dt>
            <dd>{{ $domain->auto_renew ? __('On') : __('Off') }}</dd>
            <dt>{{ __('Holder') }}</dt>
            <dd>{{ $holder?->displayName() ?? '–' }}</dd>
            @if ($privacyOffered)
                <dt>{{ __('WHOIS privacy') }}</dt>
                <dd>{{ \App\Whois\PrivacyTexts::status($domain)[0] }}</dd>
            @endif
            @if ($domain->last_synced_at)
                <dt>{{ __('Checked') }}</dt>
                <dd>{{ $format::dateTime($domain->last_synced_at) }}</dd>
            @endif
        </dl>
    </section>

    <livewire:client-area.domain-health-panel :domain="$domain" />

    {{-- Someone asked to move the domain to another registrar (P49): the most urgent thing on the page. --}}
    @foreach ($transfersAway as $transfer)
        <section class="panel" aria-labelledby="transfer-away-{{ $transfer->id }}">
            <h2 id="transfer-away-{{ $transfer->id }}">{{ __('Someone asked to move :domain to another registrar', ['domain' => $name]) }}</h2>
            <p>{{ __('A request to move :domain to another registrar reached the registry on :date.', ['domain' => $name, 'date' => $format::dateTime($transfer->detected_at)]) }}</p>
            @if ($transfer->status === \App\Enums\TransferAwayStatus::Denying)
                <p class="info">{{ __('The transfer is being denied, and the domain is being locked again.') }}</p>
            @elseif ($canManageDomain)
                <p class="warning">{{ __('If you did not ask for it, deny it now. The registry lets the transfer go through by itself after five days.') }}</p>
                @if ($errors->getBag('transferAway')->has('deny'))
                    <p class="error">{{ $errors->getBag('transferAway')->first('deny') }}</p>
                @endif
                <form method="POST" action="{{ route('account.domains.transfers-away.deny', [$domain, $transfer]) }}">
                    @csrf
                    <button type="submit" class="btn danger small">{{ __('Deny the transfer') }}</button>
                </form>
            @else
                <p class="muted">{{ __('Only the account’s owners and technical members can do this.') }}</p>
            @endif
        </section>
    @endforeach

    @if ($waitingChanges->isNotEmpty())
        @include('account.partials.waiting-changes', ['changes' => $waitingChanges, 'isOwner' => $isOwner])
    @endif

    @if ($domain->status === \App\Enums\DomainStatus::TransferPending)
        <section class="panel" aria-labelledby="transfer-in-heading">
            <h2 id="transfer-in-heading">{{ __('Moving to :brand') }}</h2>
            @if ($transferIn)
                <p>{{ __('The transfer started :date.', ['date' => $format::dateTime($transferIn->created_at)]) }} <x-badge :status="$labels::operationStatus($transferIn)" /></p>
            @endif
            <p>{{ __('Transfers between registrars usually finish within five days. If the registrar the domain is leaving emails you to approve the transfer, approving it makes it quicker.') }}</p>
            @if ($transferChecked)
                <p class="fine">{{ __('Last checked with the registry :date.', ['date' => $format::dateTime(\Illuminate\Support\Carbon::parse($transferChecked))]) }}</p>
            @endif
        </section>
    @endif

    @php
        // Expiry and automatic renewal (P42): what happens next, at today's price.
        $expired = $domain->status === \App\Enums\DomainStatus::Expired;
        $deleted = $domain->status === \App\Enums\DomainStatus::Deleted;
        $renewBy = $dates?->renewBy();
        $restoreBy = $dates?->restoreBy();
        $autoFrom = $dates?->autoRenewFrom();
        $autoOn = $autoFrom !== null && $autoFrom->isFuture() ? $format::date($autoFrom) : null;
        $autoRenewText = match (true) {
            ! $domain->auto_renew => __('Off: :domain expires unless you renew it yourself.', ['domain' => $name]),
            $restorable => __('Automatic renewal doesn’t restore a domain in redemption: restoring is your decision.'),
            $deleted => __(':domain was not renewed, and the registry has deleted it.', ['domain' => $name]),
            ! $renewable => __('On: we renew :domain before it expires.', ['domain' => $name]),
            $yearPrice === null => __('On, but this ending can’t be renewed online right now. Contact us and we will sort it out.'),
            $credit >= $yearPrice && $autoOn !== null => __('On: on :date we renew :domain for a year from your account credit, at today’s price of :price.', ['date' => $autoOn, 'domain' => $name, 'price' => $format::money($yearPrice)]),
            $credit >= $yearPrice => __('On: we renew :domain for a year from your account credit, at today’s price of :price.', ['domain' => $name, 'price' => $format::money($yearPrice)]),
            $autoOn !== null => __('On: on :date we renew :domain from your account credit, but your credit (:credit) doesn’t cover the :price a year costs at today’s price yet.', ['date' => $autoOn, 'domain' => $name, 'credit' => $format::money($credit), 'price' => $format::money($yearPrice)]),
            default => __('On, but your account credit (:credit) doesn’t cover the :price a year costs at today’s price. Add credit, or renew it yourself.', ['credit' => $format::money($credit), 'price' => $format::money($yearPrice)]),
        };
        $creditShort = $domain->auto_renew && $renewable && $yearPrice !== null && $credit < $yearPrice;
    @endphp

    <div class="split">
        <section class="panel" id="renew" aria-labelledby="renew-heading">
            <h2 id="renew-heading">{{ $restorable ? __('Restore') : __('Renew') }}</h2>
            @if ($renewWaiting)
                <p class="info">{{ $renewWaiting->items()->where('type', \App\Enums\OrderItemType::Restore->value)->exists() ? __('A restore is waiting for payment.') : __('A renewal is waiting for payment.') }} <a href="{{ route('account.orders.show', $renewWaiting->uuid) }}">{{ __('Pay now') }}</a></p>
            @elseif ($restorePending)
                <p class="info">{{ __('A restore is on its way to the registry.') }}</p>
            @elseif ($renewPending)
                <p class="info">{{ __('A renewal is on its way to the registry.') }}</p>
            @elseif (! $canManageMoney)
                <p class="muted">{{ __('Only the account’s owners and billing members can do this.') }}</p>
            @elseif ($restorable)
                <p class="warning">{{ $restoreBy
                    ? __(':domain is in redemption: the registry keeps it until :date, and only a restore brings it back.', ['domain' => $name, 'date' => $format::date($restoreBy)])
                    : __(':domain is in redemption: only a restore brings it back.', ['domain' => $name]) }}</p>
                @if ($restoreQuote === null)
                    <p class="muted">{{ __('Restore prices for this ending are not available right now. Contact us and we will sort it out.') }}</p>
                @elseif ($restoreMethods === [])
                    <p class="muted">{{ __('Online payment is not open yet. Please check back soon.') }}</p>
                @else
                    <p>{{ __('Restoring it costs :price at today’s price: the registry’s restore fee and a year’s renewal.', ['price' => $format::money($restoreQuote->priceCents)]) }}</p>
                    @php($restoreError = $errors->getBag('restore')->first('gateway') ?: $errors->getBag('restore')->first('start_now'))
                    <form method="POST" action="{{ route('account.domains.restore', $domain) }}" class="stack">
                        @csrf
                        <div class="field">
                            <label for="restore-gateway">{{ __('Pay with') }}</label>
                            <select id="restore-gateway" name="gateway" required @if ($restoreError) aria-invalid="true" aria-describedby="restore-error" @endif>
                                <option value="">{{ __('Choose one') }}</option>
                                @foreach ($restoreMethods as $value => $label)
                                    <option value="{{ $value }}" @selected(old('gateway', $preselectedGateway) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @include('account.partials.start-now', ['id' => 'restore-start', 'sentence' => __('I ask you to restore the domain at once, and I accept that my right of withdrawal ends when it is restored.')])
                        @if ($restoreError)
                            <p class="error" id="restore-error">{{ $restoreError }}</p>
                        @endif
                        <p><button type="submit" class="btn">{{ __('Restore and pay') }}</button></p>
                    </form>
                @endif
            @elseif ($deleted)
                <p class="muted">{{ __(':domain was not renewed, and the registry has deleted it.', ['domain' => $name]) }}</p>
            @elseif (! $renewable)
                <p class="muted">{{ __(':domain can’t be renewed online right now. Contact us and we will sort it out.', ['domain' => $name]) }}</p>
            @else
                @if ($expired)
                    <p class="warning">{{ $renewBy
                        ? __(':domain expired on :date. Renew it by :deadline to keep it.', ['domain' => $name, 'date' => $format::date($domain->expires_at), 'deadline' => $format::date($renewBy)])
                        : __(':domain expired on :date. Renew it as soon as you can.', ['domain' => $name, 'date' => $format::date($domain->expires_at)]) }}</p>
                @endif
                @if ($renewOptions === [])
                    <p class="muted">{{ __('Renewal prices for this ending are not available right now. Contact us and we will sort it out.') }}</p>
                @elseif ($paymentMethods === [])
                    <p class="muted">{{ __('Online payment is not open yet. Please check back soon.') }}</p>
                @else
                    @php($renewError = $errors->getBag('renew')->first('years') ?: ($errors->getBag('renew')->first('gateway') ?: $errors->getBag('renew')->first('start_now')))
                    @php($somethingToPay = array_any($renewOptions, fn ($quote): bool => $quote->priceCents > 0))
                    @foreach ($keptCodes as $code)
                        <p class="fine">{{ __('This domain keeps a discount: :what (:code).', ['what' => \App\Promotions\PromoTexts::gives($code), 'code' => $code->code]) }}</p>
                    @endforeach
                    <form method="POST" action="{{ route('account.domains.renew', $domain) }}" class="stack">
                        @csrf
                        @if ($promo['codes'] !== [])
                            <input type="hidden" name="code" value="{{ $promo['typed'] }}">
                        @endif
                        <div class="field">
                            <label for="renew-years">{{ __('Period') }}</label>
                            <select id="renew-years" name="years" @if ($renewError) aria-invalid="true" aria-describedby="renew-error" @endif>
                                @foreach ($renewOptions as $years => $quote)
                                    <option value="{{ $years }}" @selected((int) old('years', array_key_first($renewOptions)) === $years)>{{ trans_choice(':count year|:count years', $years, ['count' => $years]) }} · {{ $format::money($quote->priceCents) }} · {{ __('until :date', ['date' => $format::date($domain->expires_at->copy()->addYears($years))]) }}</option>
                                @endforeach
                            </select>
                            @if (array_any($renewOptions, fn ($quote): bool => $quote->discount !== null))
                                <p class="fine">{{ __('Without the discount: :prices.', ['prices' => implode(', ', array_map(
                                    fn (int $years, $quote): string => trans_choice(':count year|:count years', $years, ['count' => $years]).' '.$format::money($quote->listCents()),
                                    array_keys($renewOptions),
                                    $renewOptions,
                                ))]) }}</p>
                            @endif
                        </div>
                        @if ($somethingToPay)
                            <div class="field">
                                <label for="renew-gateway">{{ __('Pay with') }}</label>
                                <select id="renew-gateway" name="gateway" required>
                                    <option value="">{{ __('Choose one') }}</option>
                                    @foreach ($paymentMethods as $value => $label)
                                        <option value="{{ $value }}" @selected(old('gateway', $preselectedGateway) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                        @include('account.partials.start-now', ['id' => 'renew-start', 'sentence' => __('I ask you to renew the domain at once, and I accept that my right of withdrawal ends when it is renewed.')])
                        @if ($renewError)
                            <p class="error" id="renew-error">{{ $renewError }}</p>
                        @endif
                        <p><button type="submit" class="btn">{{ $somethingToPay ? __('Renew and pay') : __('Renew') }}</button></p>
                    </form>
                    @if ($somethingToPay)
                        <p class="fine">{{ __('Paid from account credit, the renewal starts at once. With other methods it starts when the payment arrives.') }}</p>
                    @endif
                    @include('account.partials.promo-code', ['action' => route('account.domains.show', $domain).'#renew'])
                @endif
            @endif
        </section>

        <section class="panel" aria-labelledby="auto-renew-heading">
            <h2 id="auto-renew-heading">{{ __('Automatic renewal') }}</h2>
            <p>{{ $autoRenewText }}</p>
            @if ($creditShort && $canManageMoney)
                <p><a href="{{ route('account.credit') }}">{{ __('Add account credit') }}</a></p>
            @endif
            @if ($errors->getBag('autoRenew')->has('auto_renew'))
                <p class="error">{{ $errors->getBag('autoRenew')->first('auto_renew') }}</p>
            @endif
            @if ($canManageMoney && $renewable)
                <form method="POST" action="{{ route('account.domains.auto-renew', $domain) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="auto_renew" value="{{ $domain->auto_renew ? 0 : 1 }}">
                    <button type="submit" class="btn ghost small">{{ $domain->auto_renew ? __('Turn off automatic renewal') : __('Turn on automatic renewal') }}</button>
                </form>
            @endif
        </section>
    </div>

    <section class="panel" aria-labelledby="nameservers-heading">
        <h2 id="nameservers-heading">{{ __('Nameservers') }}</h2>
        @if ($nameserversPending)
            <p class="info">{{ __('A nameserver change is on its way to the registry.') }}</p>
        @elseif ($technicalBlocked)
            <p class="muted">{{ $technicalBlocked }}</p>
        @else
            <form method="POST" action="{{ route('account.domains.nameservers', $domain) }}" class="stack">
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="nameservers">{{ __('One nameserver per line') }}</label>
                    <textarea id="nameservers" name="nameservers" rows="4" spellcheck="false" autocapitalize="off"
                        aria-describedby="nameservers-hint{{ $nsError ? ' nameservers-error' : '' }}"
                        @if ($nsError) aria-invalid="true" @endif>{{ old('nameservers', $nameserverText) }}</textarea>
                    <p class="fine" id="nameservers-hint">{{ __('At least two and at most :count. A nameserver inside :domain itself also needs its IP address after the name, for example ns1.:domain 192.0.2.1.', ['count' => $maxNameservers, 'domain' => $domain->name]) }}</p>
                    @if ($nsError)
                        <p class="error" id="nameservers-error">{{ $nsError }}</p>
                    @endif
                </div>
                <p><button type="submit" class="btn">{{ __('Save nameservers') }}</button></p>
            </form>
        @endif
    </section>

    <section class="panel" aria-labelledby="dns-heading">
        <h2 id="dns-heading">{{ __('DNS hosting') }}</h2>
        @if ($zone?->status === \App\Enums\DnsZoneStatus::Deleting)
            <p>{{ __('The zone is being deleted from :brand DNS.') }}</p>
        @elseif ($zone && $onNorthnameDns)
            <p>{{ __(':domain uses :brand DNS.', ['domain' => $name]) }}</p>
        @elseif ($zone)
            <p>{{ __('The zone is ready at :brand DNS, but the domain still uses other nameservers.') }}</p>
        @elseif ($onNorthnameDns)
            <p>{{ __(':domain points at :brand DNS, but has no zone there yet.', ['domain' => $name]) }}</p>
        @else
            <p>{{ __('Host the domain’s DNS with us: the records for your website and email, and DNSSEC with one switch. It comes with the domain.') }}</p>
        @endif
        <p><a class="btn ghost small" href="{{ route('account.domains.dns', $domain) }}">{{ $zone ? __('Records and DNSSEC') : __('Use :brand DNS') }}</a></p>
    </section>

    {{-- Web forwarding and the parked page (P61). --}}
    @if ($web !== null)
        <section class="panel" aria-labelledby="web-heading">
            <h2 id="web-heading">{{ __('Web forwarding') }}</h2>
            @forelse ($web as $host)
                <p><span class="dom-name">{{ $format::domain($host->host) }}</span> {{ match ($host->shows) {
                    \App\Forwarding\WebHost::FORWARD => '→ '.\App\Forwarding\ForwardTarget::readable($host->forward->target),
                    \App\Forwarding\WebHost::SALE => '· '.__('our page, saying the domain is for sale'),
                    \App\Forwarding\WebHost::SUSPENDED => '· '.__('our page, saying the domain is suspended'),
                    default => '· '.__('our page, saying the domain is registered here'),
                } }}</p>
            @empty
                <p>{{ __('Send the domain’s visitors to a website you have at another address.') }}</p>
            @endforelse
            <p><a class="btn ghost small" href="{{ route('account.domains.web', $domain) }}">{{ $web === [] ? __('Forward the domain') : __('Change what visitors get') }}</a></p>
        </section>
    @endif

    {{-- Email forwarding (P62). --}}
    @if ($mail !== null)
        <section class="panel" aria-labelledby="email-heading">
            <h2 id="email-heading">{{ __('Email forwarding') }}</h2>
            @forelse ($mail as $alias)
                <p><span class="dom-name">{{ \App\MailForwarding\ForwardTexts::address($alias) }}</span> → {{ $alias->destinations->pluck('address')->implode(', ') }}</p>
            @empty
                <p>{{ __('Have email to addresses of the domain, such as info@:domain, go on to a mailbox you already have.', ['domain' => $name]) }}</p>
            @endforelse
            <p><a class="btn ghost small" href="{{ route('account.domains.email', $domain) }}">{{ $mail->isEmpty() ? __('Set up email forwarding') : __('Change the addresses') }}</a></p>
        </section>
    @endif

    <section class="panel" aria-labelledby="dnssec-heading">
        <h2 id="dnssec-heading">DNSSEC</h2>
        @if (! $tld->supports_dnssec)
            <p class="muted">{{ __('DNSSEC is not available for this ending.') }}</p>
        @else
            @if ($dsPending)
                <p class="info">{{ __('A DNSSEC change is on its way to the registry.') }}</p>
            @endif

            @if ($domain->dsRecords->isEmpty())
                <p>{{ __('No DS record is published, so the domain is not signed.') }}</p>
            @else
                <ul class="list">
                    @foreach ($domain->dsRecords as $record)
                        <li>
                            <code class="dom-name">{{ $record->key_tag }} {{ $record->algorithm }} {{ $record->digest_type }} {{ $record->digest }}</code>
                            @if (! $technicalBlocked && ! $dsPending && ! $managedDnssec)
                                <form method="POST" action="{{ route('account.domains.ds.destroy', [$domain, $record]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn danger small">{{ __('Remove') }}<span class="visually-hidden"> {{ __('DS record :tag', ['tag' => $record->key_tag]) }}</span></button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($errors->getBag('dsRemove')->has('ds'))
                <p class="error">{{ $errors->getBag('dsRemove')->first('ds') }}</p>
            @endif

            @if ($managedDnssec)
                <p>{{ __(':brand DNS publishes the DS record by itself.') }} <a href="{{ route('account.domains.dns', $domain) }}">{{ __('Switch DNSSEC on or off on the DNS page.') }}</a></p>
            @elseif ($technicalBlocked)
                <p class="muted">{{ $technicalBlocked }}</p>
            @elseif (! $dsPending)
                <h3>{{ __('Add a DS record') }}</h3>
                <p class="fine">{{ __('Your DNS provider shows the DS record once the zone is signed. Copy its four parts here.') }}</p>
                <form method="POST" action="{{ route('account.domains.ds.store', $domain) }}" class="form-grid">
                    @csrf
                    <x-field name="key_tag" :label="__('Key tag')" bag="ds" inputmode="numeric" :value="old('key_tag')" required autocomplete="off" />
                    <div class="field">
                        <label for="algorithm">{{ __('Algorithm') }}</label>
                        <select id="algorithm" name="algorithm">
                            @foreach ($algorithms as $number => $algorithm)
                                <option value="{{ $number }}" @selected((int) old('algorithm', 13) === $number)>{{ $number }} · {{ $algorithm }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="digest_type">{{ __('Digest type') }}</label>
                        <select id="digest_type" name="digest_type">
                            @foreach ($digests as $number => [$digestName])
                                <option value="{{ $number }}" @selected((int) old('digest_type', 2) === $number)>{{ $number }} · {{ $digestName }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-field name="digest" :label="__('Digest')" bag="ds" :value="old('digest')" required autocomplete="off" spellcheck="false" wide />
                    <p class="field wide"><button type="submit" class="btn">{{ __('Add DS record') }}</button></p>
                </form>
            @endif
        @endif
    </section>

    <section class="panel" aria-labelledby="away-heading">
        <h2 id="away-heading">{{ __('Moving to another registrar') }}</h2>
        @if ($isFi)
            <p>{{ __('A .fi domain moves with a transfer key. Ask for one here and give it to the new registrar. A new key replaces the old one.') }}</p>
        @else
            <p>{{ __('To move the domain, unlock it and give the new registrar its transfer code.') }}</p>
        @endif

        @if ($lockPending)
            <p class="info">{{ __('A change is on its way to the registry.') }}</p>
        @endif

        @php($awayError = $errors->getBag('lock')->first('locked') ?: $errors->getBag('transferCode')->first('request'))
        @if ($awayError)
            <p class="error">{{ $awayError }}</p>
        @endif

        @if ($account->isFrozen())
            <p class="muted">{{ __('This account is frozen, so no transfer codes are given. Contact us to sort it out.') }}</p>
        @elseif ($technicalBlocked)
            <p class="muted">{{ $technicalBlocked }}</p>
        @elseif (! $lockPending)
            @if (! $isFi)
                <p>{{ __('Transfer lock') }}: <strong>{{ $domain->transfer_lock ? __('On') : __('Off') }}</strong></p>
                <form method="POST" action="{{ route('account.domains.lock', $domain) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="locked" value="{{ $domain->transfer_lock ? 0 : 1 }}">
                    <button type="submit" class="btn ghost small">{{ $domain->transfer_lock ? __('Unlock for transfer') : __('Lock again') }}</button>
                </form>
            @endif

            <h3>{{ $isFi ? __('Transfer key') : __('Transfer code') }}</h3>
            @if ($transferCode->status === \App\ClientArea\TransferCodeState::PENDING)
                <p class="info">{{ __('The registry is preparing the code. This page shows it once it has arrived.') }}</p>
            @elseif ($transferCode->isReady())
                <p>{{ __('The code arrived :date. Confirm it is you to see it.', ['date' => $transferCode->fetchedAt ? $format::dateTime($transferCode->fetchedAt) : '–']) }}</p>
                <form method="POST" action="{{ route('account.domains.transfer-code.show', $domain) }}" class="form-grid">
                    @csrf
                    <x-field name="password" type="password" id="code-password" :label="__('Your password')" bag="transferCode" required autocomplete="current-password" />
                    @if (auth()->user()->hasEnabledTwoFactorAuthentication())
                        <x-field name="code" id="code-otp" :label="__('Authenticator code')" bag="transferCode" inputmode="numeric" required autocomplete="one-time-code" />
                    @endif
                    <p class="field wide"><button type="submit" class="btn">{{ __('Show the code') }}</button></p>
                </form>
                @if ($isFi)
                    <form method="POST" action="{{ route('account.domains.lock', $domain) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="locked" value="1">
                        <button type="submit" class="btn danger small">{{ __('Cancel the transfer key') }}</button>
                    </form>
                @endif
            @else
                @if ($transferCode->status === \App\ClientArea\TransferCodeState::FAILED)
                    <p class="warning">{{ __('The registry did not give a code. Try again, or contact us.') }}</p>
                @endif
                <form method="POST" action="{{ route('account.domains.transfer-code', $domain) }}">
                    @csrf
                    <button type="submit" class="btn ghost small">{{ $isFi ? __('Ask for a transfer key') : __('Ask for a transfer code') }}</button>
                </form>
            @endif
        @endif
    </section>

    <section class="panel" aria-labelledby="holder-heading">
        <h2 id="holder-heading">{{ __('Domain holder') }}</h2>
        @if ($holder)
            <p>
                {{ $holder->displayName() }}<br>
                {{ $holder->email }}<br>
                {{ $holder->city }}, {{ \App\Support\Localization\Countries::options()[$holder->country_code] ?? $holder->country_code }}
            </p>
        @else
            <p class="muted">–</p>
        @endif
        @if ($holderChange)
            <p><x-badge :status="\App\Portfolio\HolderTexts::status($holderChange)" /> {{ \App\Portfolio\HolderTexts::about($holderChange) }}
                <a href="{{ route('account.domains.holder', $domain) }}">{{ __('See the change') }}</a></p>
        @elseif ($isOwner)
            <p class="actions">
                <a class="btn ghost small" href="{{ route('account.domains.holder', $domain) }}">{{ __('Give it to another holder') }}</a>
                <a href="{{ route('account.holders') }}">{{ __('Correct the holder’s details') }}</a>
            </p>
        @endif
        <p class="fine">{{ __('To move the domain to somebody else’s account here, tick it in the list of your domains.') }} <a href="{{ route('account.domains', ['q' => $name]) }}">{{ __('Show it there') }}</a></p>
    </section>

    {{-- What the public record shows about the holder (P67). --}}
    <section class="panel" id="privacy" aria-labelledby="privacy-heading">
        <h2 id="privacy-heading">{{ __('WHOIS privacy') }}</h2>
        @if (! $privacyOffered)
            <p>{{ \App\Whois\PrivacyTexts::noSwitch($tld) }}</p>
        @else
            <p><x-badge :status="\App\Whois\PrivacyTexts::status($domain)" /> {{ \App\Whois\PrivacyTexts::about($domain) }}</p>
            @php($privacyError = $errors->getBag('privacy')->first('hidden'))
            @if ($privacyError)
                <p class="error" id="privacy-error">{{ $privacyError }}</p>
            @endif
            @if ($privacyPending)
                <p class="info">{{ __('A change is on its way to the registry.') }}</p>
            @elseif ($technicalBlocked)
                <p class="muted">{{ $technicalBlocked }}</p>
            @else
                @if ($domain->whois_privacy !== true)
                    <form method="POST" action="{{ route('account.domains.privacy', $domain) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="hidden" value="1">
                        <button type="submit" class="btn small">{{ __('Hide the holder’s details') }}</button>
                    </form>
                @endif
                @if ($domain->whois_privacy !== false && $isOwner)
                    <details class="more-choices" @if ($privacyError) open @endif>
                        <summary>{{ __('Show the holder to everyone') }}</summary>
                        <p>{{ __('Everyone can then look up the holder’s name, address, email address and phone number. Others keep copies of the public record, so hiding the details again doesn’t remove them everywhere.') }}</p>
                        <form method="POST" action="{{ route('account.domains.privacy', $domain) }}" class="stack">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="hidden" value="0">
                            <label class="choice"><input type="checkbox" name="holder_agrees" value="1" required> {{ __('The holder agrees to this.') }}</label>
                            <p><button type="submit" class="btn ghost small">{{ __('Make the details public') }}</button></p>
                        </form>
                    </details>
                @endif
            @endif
            <p class="fine"><a href="{{ route('domain-rules', ['locale' => app()->getLocale()]) }}#privacy">{{ __('How WHOIS privacy works') }}</a></p>
        @endif
    </section>

    <section class="panel" aria-labelledby="changes-heading">
        <h2 id="changes-heading">{{ __('Recent changes') }}</h2>
        @php($visible = $operations->filter(fn ($operation) => $labels::operation($operation) !== null))
        @if ($visible->isEmpty())
            <p class="muted">{{ __('No changes yet.') }}</p>
        @else
            <ul class="list">
                @foreach ($visible as $operation)
                    <li>
                        <span>{{ $labels::operation($operation) }} <span class="muted">· {{ $format::dateTime($operation->created_at) }}</span></span>
                        <x-badge :status="$labels::operationStatus($operation)" />
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <p class="fine">
        <a href="{{ route('account.support.create', ['domain' => $domain->name]) }}">{{ __('Ask us about this domain') }}</a>
        · <a href="{{ route('account.domains') }}">{{ __('All domains') }}</a>
    </p>
@endsection
