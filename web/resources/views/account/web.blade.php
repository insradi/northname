@extends('layouts.account')

{{-- Web forwarding and the page a domain without a website shows (P61). The service box does both. --}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $webHost = \App\Forwarding\WebHost::class;
    $name = $format::domain($domain->name);
    $bag = $errors->getBag('webForward');
    // After a mistake the form shows what was sent; otherwise the forward being changed, or an empty form.
    $sent = $bag->isNotEmpty();
    $value = fn (string $field, mixed $otherwise): mixed => $sent ? old($field) : $otherwise;
    $permanent = (bool) $value('permanent', $editing->permanent ?? true);
    $page = ! $domain->parked_page ? 'none' : ($domain->for_sale ? $webHost::SALE : $webHost::PARKED);
    $hasWebsite = $onOurDns && $domain->parked_page && ! in_array($webHost::PARKED, $leads, true);
@endphp

@section('page-title', __('Web forwarding of :domain', ['domain' => $name]))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.show', $domain) }}">{{ __('Back to :domain', ['domain' => $name]) }}</a></p>
    <p class="intro">{{ __('Send the visitors of the domain, or of a name below it, to a website you have at another address. We take care of HTTPS. It comes with the domain, and your email stays as it is.') }}</p>

    @if ($errors->getBag('webForwardOff')->has('forward'))
        <p class="error" role="alert">{{ $errors->getBag('webForwardOff')->first('forward') }}</p>
    @endif

    <livewire:client-area.web-status-panel :domain="$domain" />

    <section class="panel" aria-labelledby="forward-heading">
        <h2 id="forward-heading">{{ $editing ? __('Change where :name leads', ['name' => $format::domain($editing->host)]) : __('Send visitors to another address') }}</h2>
        @if ($blocked)
            <p class="muted">{{ $blocked }}</p>
        @else
            @if ($onOurDns)
                <p>{{ __('A name that has A, AAAA or CNAME records now loses them, because its visitors go elsewhere. You can bring them back from the change history of the DNS.') }}</p>
            @endif
            <form method="POST" action="{{ route('account.domains.web.forwards.store', $domain) }}" class="stack">
                @csrf
                <div class="form-grid">
                    <x-field name="name" id="forward-name" :label="__('Name')" bag="webForward" :value="$value('name', $editing->name ?? '')" maxlength="253" autocomplete="off" autocapitalize="off" spellcheck="false"
                        :hint="__('Empty for :domain itself, or a name below it, such as shop.', ['domain' => $name])" />
                    <x-field name="target" id="forward-target" :label="__('Send visitors to')" bag="webForward" :value="$value('target', $editing->target ?? '')" required maxlength="2000" inputmode="url" autocomplete="off" autocapitalize="off" spellcheck="false"
                        :hint="__('For example https://www.example.com/shop')" />
                </div>

                <div class="field">
                    @if (! $editing)
                        <input type="hidden" name="www" value="0">
                        <label class="choice">
                            <input type="checkbox" name="www" value="1" @checked($value('www', true))>
                            <span>{{ __('Send visitors of www.:domain there too, when the name is empty', ['domain' => $name]) }}</span>
                        </label>
                    @endif
                    <input type="hidden" name="keep_path" value="0">
                    <label class="choice">
                        <input type="checkbox" name="keep_path" value="1" @checked($value('keep_path', $editing->keep_path ?? true))>
                        <span>{{ __('Keep what comes after the name: :domain/contact leads to /contact at the new address', ['domain' => $name]) }}</span>
                    </label>
                </div>

                <fieldset class="field">
                    <legend>{{ __('Kind') }}</legend>
                    <label class="choice">
                        <input type="radio" name="permanent" value="1" @checked($permanent)>
                        <span>{{ __('Permanent (301): search engines move over to the new address') }}</span>
                    </label>
                    <label class="choice">
                        <input type="radio" name="permanent" value="0" @checked(! $permanent)>
                        <span>{{ __('Temporary (302): search engines keep this one') }}</span>
                    </label>
                </fieldset>

                <p class="actions">
                    <button type="submit" class="btn">{{ $editing ? __('Save') : __('Send visitors there') }}</button>
                    @if ($editing)
                        <a href="{{ route('account.domains.web', $domain) }}">{{ __('Cancel') }}</a>
                    @endif
                </p>
            </form>
        @endif
    </section>

    @unless ($onOurDns)
        <section class="panel" aria-labelledby="records-heading">
            <h2 id="records-heading">{{ __('Records to add') }}</h2>
            <p>{{ __('The domain’s DNS is somewhere else, so add these records there for every name you forward, in the place of its A, AAAA and CNAME records.') }}</p>
            <div class="table-wrap">
                <table class="records">
                    <caption class="visually-hidden">{{ __('Records that lead a name to our servers') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Name') }}</th>
                            <th scope="col">{{ __('Type') }}</th>
                            <th scope="col">{{ __('Value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($addresses as $type => $values)
                            @foreach ($values as $address)
                                <tr>
                                    <td class="name">@</td>
                                    <td>{{ $type }}</td>
                                    <td class="value">{{ $address }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                        <tr>
                            <td class="name">www</td>
                            <td>CNAME</td>
                            <td class="value">{{ $boxHost }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="fine">{{ __('“@” is the domain itself. Every other name gets a CNAME record like www. With :brand DNS all of this happens by itself.') }}
                <a href="{{ route('account.domains.dns', $domain) }}">{{ __('Use :brand DNS') }}</a></p>
        </section>
    @endunless

    <section class="panel" aria-labelledby="page-heading">
        <h2 id="page-heading">{{ __('While there is no website') }}</h2>
        @if (! $onOurDns)
            <p class="muted">{{ __('We can show a page for a domain without a website once it uses :brand DNS.') }}</p>
        @else
            <p>{{ __('Until :domain and www.:domain lead somewhere, we can show visitors a simple page.', ['domain' => $name]) }}</p>
            @if ($hasWebsite)
                <p class="info">{{ __('They lead somewhere now, so visitors don’t see the page.') }}</p>
            @endif
            @if ($blocked)
                <p class="muted">{{ $blocked }}</p>
            @else
                <form method="POST" action="{{ route('account.domains.web.page', $domain) }}" class="stack">
                    @csrf
                    @method('PUT')
                    <fieldset class="field">
                        <legend>{{ __('Show visitors') }}</legend>
                        @foreach ([
                            $webHost::PARKED => __('A page saying the domain is registered at :brand'),
                            $webHost::SALE => __('The same page, saying it is for sale'),
                            'none' => __('Nothing'),
                        ] as $choice => $label)
                            <label class="choice">
                                <input type="radio" name="page" value="{{ $choice }}" @checked($page === $choice)>
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    <p class="fine">{{ __('“For sale” adds a form for writing to you. The message comes by email to the owners of this account, and whoever writes doesn’t see your address.') }}</p>
                    @if ($errors->getBag('webPage')->has('page'))
                        <p class="error">{{ $errors->getBag('webPage')->first('page') }}</p>
                    @endif
                    <p class="actions">
                        <button type="submit" class="btn">{{ __('Save') }}</button>
                        <a href="{{ route('account.domains.web.preview', [$domain, $page === 'none' ? $webHost::PARKED : $page]) }}">{{ __('See the page') }}</a>
                    </p>
                </form>
            @endif
        @endif
    </section>
@endsection
