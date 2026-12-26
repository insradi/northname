@extends('layouts.account')

{{-- Email forwarding (P62): addresses of the domain that go on to mailboxes elsewhere. The service box does it. --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\MailForwarding\ForwardTexts::class;
    $text = \App\Dns\Records\RecordText::class;
    $name = $format::domain($domain->name);
    $bag = $errors->getBag('mailAlias');
    $aliasError = $errors->getBag('mailAliases')->first('alias');
    // After a mistake the form shows what was sent; otherwise the address being changed, or an empty form.
    $value = fn (string $field, string $otherwise): string => $bag->isNotEmpty() ? (string) old($field) : $otherwise;
    $here = $plan !== null && $plan->isEmpty();
@endphp

@section('page-title', __('Email forwarding of :domain', ['domain' => $name]))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.show', $domain) }}">{{ __('Back to :domain', ['domain' => $name]) }}</a></p>
    <p class="intro">{{ __('Email to addresses of the domain goes on to mailboxes you already have. We refuse clear spam and keep no copy. It comes with the domain.') }}</p>

    @if ($aliasError)
        <p class="error" role="alert">{{ $aliasError }}</p>
    @endif

    <livewire:client-area.mail-status-panel :domain="$domain" />

    <section class="panel" aria-labelledby="addresses-heading">
        <h2 id="addresses-heading">{{ __('Addresses') }}</h2>
        @if ($aliases->isEmpty())
            <p class="muted">{{ __('No address yet.') }}</p>
        @else
            <ul class="findings">
                @foreach ($aliases as $alias)
                    <li>
                        <p>
                            <span class="dom-name">{{ $texts::address($alias) }}</span>
                            @if ($alias->isCatchAll())
                                <span class="muted">{{ __('every name without an address of its own') }}</span>
                            @endif
                            @if ($status = $texts::aliasStatus($alias))
                                <x-badge :status="$status" />
                            @endif
                        </p>
                        @if ($alias->paused_at && $alias->pause_reason)
                            <p class="fine">{{ $texts::pauseReason($alias->pause_reason, $texts::address($alias)) }}</p>
                        @endif
                        @foreach ($alias->routes as $route)
                            <p>→ {{ $route->destination->address }} <x-badge :status="$texts::mailboxStatus($route->destination)" /></p>
                            @if ($help = $texts::mailboxHelp($route->destination))
                                <p class="fine">{{ $help }}
                                    @if ($route->destination->pause_detail)
                                        {{ __('The mailbox’s server said:') }} <code>{{ $route->destination->pause_detail }}</code>
                                    @endif
                                </p>
                            @endif
                            @if (! $blocked && $route->destination->confirmed_at === null && $route->destination->stopped_at === null && $route->destination->paused_at === null)
                                <form method="POST" action="{{ route('account.domains.email.ask', [$domain, $alias, $route->destination]) }}" class="actions">
                                    @csrf
                                    <button type="submit" class="linkbtn">{{ __('Send the link again') }}<span class="visually-hidden"> {{ $route->destination->address }}</span></button>
                                </form>
                            @endif
                        @endforeach
                        @unless ($blocked)
                            <div class="actions">
                                <a href="{{ route('account.domains.email', [$domain, 'address' => $alias->local_part]) }}#address-heading">{{ __('Change') }}<span class="visually-hidden"> {{ $texts::address($alias) }}</span></a>
                                @if ($alias->paused_at || $alias->routes->contains(fn ($route) => $route->destination->paused_at !== null))
                                    <form method="POST" action="{{ route('account.domains.email.resume', [$domain, $alias]) }}">
                                        @csrf
                                        <button type="submit" class="linkbtn">{{ __('Try again') }}<span class="visually-hidden"> {{ $texts::address($alias) }}</span></button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('account.domains.email.switch', [$domain, $alias]) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="on" value="{{ $alias->enabled ? 0 : 1 }}">
                                    <button type="submit" class="linkbtn">{{ $alias->enabled ? __('Switch off') : __('Switch on') }}<span class="visually-hidden"> {{ $texts::address($alias) }}</span></button>
                                </form>
                                <form method="POST" action="{{ route('account.domains.email.destroy', [$domain, $alias]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="linkbtn">{{ __('Remove') }}<span class="visually-hidden"> {{ $texts::address($alias) }}</span></button>
                                </form>
                            </div>
                        @endunless
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="panel" aria-labelledby="address-heading">
        <h2 id="address-heading">{{ $editing ? __('Change where :address goes', ['address' => $texts::address($editing)]) : __('Add an address') }}</h2>
        @if ($blocked)
            <p class="muted">{{ $blocked }}</p>
        @else
            <form method="POST" action="{{ route('account.domains.email.store', $domain) }}" class="stack">
                @csrf
                <div class="form-grid">
                    <x-field name="name" id="alias-name" :label="__('Address')" bag="mailAlias" :value="$value('name', $editing->local_part ?? '')" required maxlength="320" autocomplete="off" autocapitalize="off" spellcheck="false"
                        :hint="__('The name before @:domain, such as info. Write * for every name that has no address of its own.', ['domain' => $name])" />
                    <x-field name="mailboxes" id="alias-mailboxes" :label="__('Forward to')" bag="mailAlias" :value="$value('mailboxes', $editing ? $editing->destinations->pluck('address')->implode(', ') : '')" required maxlength="2000" inputmode="email" autocomplete="off" autocapitalize="off" spellcheck="false"
                        :hint="__('A mailbox somewhere else, or several with commas between them. A new one gets a link to say yes first.')" />
                </div>
                <p class="actions">
                    <button type="submit" class="btn">{{ $editing ? __('Save') : __('Add the address') }}</button>
                    @if ($editing)
                        <a href="{{ route('account.domains.email', $domain) }}">{{ __('Cancel') }}</a>
                    @endif
                </p>
            </form>
            <p class="fine">{{ __('A domain can have :count addresses, and :limit messages a day are forwarded. A * gets much more spam than a few names of your own.', ['count' => $most, 'limit' => $limit]) }}</p>
        @endif
    </section>

    @if (! $here)
        <section class="panel" aria-labelledby="records-heading">
            <h2 id="records-heading">{{ __('Bring the domain’s email to us') }}</h2>
            @if ($plan === null)
                <p class="muted">{{ $planProblem }}</p>
            @elseif ($zone)
                <p>{{ __('Add your addresses first. Then these records change, and from then on the domain’s email comes to us instead of anywhere else:') }}</p>
                @include('account.partials.dns-changes', ['plan' => $plan])
                @if (! $onOurDns)
                    <p class="info">{{ __(':domain doesn’t use :brand DNS yet, so these records take effect once it does.', ['domain' => $name]) }}</p>
                @endif
                @if ($errors->getBag('mailRecords')->has('records'))
                    <p class="error" role="alert">{{ $errors->getBag('mailRecords')->first('records') }}</p>
                @endif
                @if ($blocked)
                    <p class="muted">{{ $blocked }}</p>
                @else
                    <form method="POST" action="{{ route('account.domains.email.records', $domain) }}">
                        @csrf
                        <input type="hidden" name="fingerprint" value="{{ $plan->fingerprint() }}">
                        <button type="submit" class="btn">{{ __('Bring the email here') }}</button>
                    </form>
                    <p class="fine">{{ __('You can undo it on the DNS page.') }}</p>
                @endif
            @else
                <p>{{ __('The domain’s DNS is somewhere else, so add the MX record there, in the place of the ones it has. The other two say that nobody sends email in the domain’s name: leave them out if somebody does.') }}</p>
                <div class="table-wrap">
                    <table class="records">
                        <caption class="visually-hidden">{{ __('Records that bring the domain’s email to us') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Name') }}</th>
                                <th scope="col">{{ __('Type') }}</th>
                                <th scope="col">{{ __('Value') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($plan->adds as $record)
                                <tr>
                                    <td class="name">{{ $record->name }}</td>
                                    <td>{{ $record->type->value }}</td>
                                    <td class="value">{{ $text::value($record->type, $record->content) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    <section class="panel" aria-labelledby="log-heading">
        <h2 id="log-heading">{{ __('What became of the email') }}</h2>
        <p>{{ __('Forwarded today: :today of :limit.', ['today' => $today, 'limit' => $limit]) }}
            @if (($counts['refused'] ?? 0) > 0)
                {{ __('Refused as spam in the last :days days: :count.', ['days' => config()->integer('northname.mail_forwarding.log_days'), 'count' => $counts['refused']]) }}
            @endif
        </p>
        @if ($latest->isEmpty())
            <p class="muted">{{ __('No email yet.') }}</p>
        @else
            <div class="table-wrap" tabindex="0" role="region" aria-labelledby="log-heading">
                <table class="records wide">
                    <caption class="visually-hidden">{{ __('The latest messages') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('When') }}</th>
                            <th scope="col">{{ __('To') }}</th>
                            <th scope="col">{{ __('From') }}</th>
                            <th scope="col">{{ __('What happened') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($latest as $event)
                            <tr>
                                <td>{{ $format::dateTime($event->at) }}</td>
                                <td class="name">{{ $event->recipient }}
                                    @if ($event->destination)
                                        <span class="fine-name">→ {{ $event->destination->address }}</span>
                                    @endif
                                </td>
                                <td class="name">{{ $event->sender_domain }}</td>
                                <td><x-badge :status="$texts::verdict($event->verdict)" />
                                    @if ($event->detail)
                                        <span class="fine-name">{{ $texts::detail($event->detail) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <p class="fine">{{ __('We keep this list for :days days, and no copy of any message.', ['days' => config()->integer('northname.mail_forwarding.log_days')]) }}</p>
    </section>
@endsection
