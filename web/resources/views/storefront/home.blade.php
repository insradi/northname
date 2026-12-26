@extends('layouts.storefront')

@section('title', config('app.name').' · '.__('Domain names'))
@section('structured', \App\Storefront\StructuredData::script(\App\Storefront\StructuredData::shop()))

@php
    $brand = \App\Support\Brand::name();
    $nameservers = \App\Support\Brand::nameservers();
@endphp

@section('content')
    <section class="hero" id="search">
        <canvas id="chart" aria-hidden="true"></canvas>
        <div class="wrap">
            {{-- Where the registries are that the shop deals with itself. A shop that is no registrar shows none, and says so. --}}
            <div class="coords">
                @if (in_array('fi', $direct, true))
                    <span class="label">60°10′N 24°56′E · Helsinki</span>
                @endif
                @if (in_array('ax', $direct, true))
                    <span class="label">60°06′N 19°56′E · Mariehamn</span>
                @endif
            </div>
            {{-- The translation holds the <em> markup; it comes from our own lang files. --}}
            @if ($directText !== null)
                <h1>{!! __('Register at the <em>source.</em>') !!}</h1>
                <p class="lede">{{ __(':brand registers :endings directly with the registry. Other endings are registered through an established wholesale partner.', ['endings' => $directText]) }}</p>
            @else
                <h1>{!! __('Find your <em>domain.</em>') !!}</h1>
                <p class="lede">{{ __(':brand registers domains through established wholesale partners.') }}</p>
            @endif

            <livewire:storefront.domain-search :locale="app()->getLocale()" :query="$query" />
        </div>
    </section>

    @if ($directText !== null)
    <section class="band">
        <div class="wrap">
            <div class="head">
                <h2>{{ __('Two ways a domain reaches the registry.') }}</h2>
                <p>{{ __('For :endings we are a registrar ourselves, so we talk to the registry directly. For other endings we work with a wholesale partner, and every price shows which way your domain goes.', ['endings' => $directText]) }}</p>
            </div>

            <div class="source">
                <div class="lane">
                    <span class="label">{{ __('Direct') }}</span>
                    <h3>{{ __('Registrar at the registry') }}</h3>
                    <div class="path"><i class="you">{{ __('You') }}</i><s>→</s><i>{{ $brand }}</i><s>→</s><i>{{ __('Registry') }}</i></div>
                    <p>{{ __('Changes to nameservers, contacts and DNSSEC go straight to the registry.') }}</p>
                    <div class="tlds">@foreach ($direct as $ending)<b>.{{ $ending }}</b>@endforeach</div>
                </div>
                <div class="lane">
                    <span class="label">{{ __('Partner') }}</span>
                    <h3>{{ __('Through a wholesale partner') }}</h3>
                    <div class="path"><i class="you">{{ __('You') }}</i><s>→</s><i>{{ $brand }}</i><s>→</s><i>{{ __('Partner') }}</i><s>→</s><i>{{ __('Registry') }}</i></div>
                    <p>{{ __('Same account, same DNS, same invoice. One extra step behind the scenes, and we handle it.') }}</p>
                    <div class="tlds small">@foreach ($partnerEndings as $ending)<b>.{{ $ending }}</b>@endforeach</div>
                </div>
            </div>

            <div class="record">
                <pre><span class="c">; {{ __('example: a domain in your account') }}</span>
<span class="k">domain    </span> nordicbakery.{{ $direct[0] }}
<span class="k">registrar </span> {{ $brand }}
<span class="k">status    </span> ok
<span class="k">nserver   </span> {{ $nameservers['ns1'] }}
<span class="k">nserver   </span> {{ $nameservers['ns2'] }}
<span class="k">dnssec    </span> signed
<span class="k">expires   </span> 2027-09-15</pre>
                <p>{{ __('Your account shows the registry record of each domain: status, nameservers, DNSSEC and expiry date.') }}</p>
            </div>
        </div>
    </section>
    @endif

    <section class="band" id="pricing">
        <div class="wrap">
            <div class="head">
                <h2>{{ __('Prices per year.') }}</h2>
                <p>{{ __('Prices for a one-year period. Longer periods are offered at checkout.') }}</p>
            </div>
            {{-- A shop that sells nothing yet has none. --}}
            @if ($pricing !== [])
            <div class="table-wrap">
                <table class="pricing">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Ending') }}</th>
                            <th scope="col">{{ __('Register / yr') }}</th>
                            <th scope="col">{{ __('Renew / yr') }}</th>
                            <th scope="col">{{ __('Transfer') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($pricing as $row)
                            <tr @class(['is-direct' => $row['direct']])>
                                <td><a href="{{ route('domains.ending', ['ending' => $row['tld']]) }}">.{{ $row['tld'] }}</a><span @class(['chan', 'direct' => $row['direct']])>{{ $row['direct'] ? __('Direct') : __('Partner') }}</span></td>
                                @foreach (['register', 'renew', 'transfer'] as $action)
                                    <td>
                                        @if ($row[$action] !== null)
                                            @money($row[$action])
                                        @else
                                            <span class="muted">—</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
            <p class="fine">{{ $pricesPublished ? __('Prices in euros.') : __('Prices will be published soon.') }}
                @if ($endings > 0)
                    <a href="{{ route('prices') }}">{{ trans_choice('All :count ending|All :count endings', $endings) }}</a>
                @endif</p>
        </div>
    </section>

    <section class="band" id="included">
        <div class="wrap">
            <div class="head">
                <h2>{{ __('Included with every domain.') }}</h2>
                <p>{{ __('What you get without add-ons.') }}</p>
            </div>
            <dl class="incl">
                <div><dt>{{ __('DNS hosting') }}</dt><dd>{{ __('Use our nameservers :ns1 and :ns2, with an editor for the common record types.', $nameservers) }}</dd></div>
                <div><dt>{{ __('Services in one step') }}</dt><dd>{{ __('Google Workspace, Microsoft 365, website builders and many more: we put in the records they need, and you can take them back.') }}</dd></div>
                @if ($forwards)
                    <div><dt>{{ __('Forwarding') }}</dt><dd>{{ __('Send the domain’s visitors to any address, and its email to a mailbox you already have.') }}</dd></div>
                @endif
                <div><dt>{{ __('A check every night') }}</dt><dd>{{ __('We look at the domain’s nameservers, website, certificate and email records, and say what to put right.') }}</dd></div>
                <div><dt>{{ __('DNSSEC') }}</dt><dd>{{ __('Sign your zone and we publish the DS record at the registry for you.') }}</dd></div>
                <div><dt>{{ __('Transfer lock') }}</dt><dd>{{ __('Domains stay locked against unauthorised transfers until you unlock them.') }}</dd></div>
                @if ($privacy)
                    <div><dt>{{ __('WHOIS privacy') }}</dt><dd>{{ __('The public record shows nothing about you, for every ending that allows it.') }}</dd></div>
                @endif
                <div><dt>{{ __('Two-step sign-in') }}</dt><dd>{{ __('Protect your account with an authenticator app.') }}</dd></div>
                <div><dt>{{ __('Three languages') }}</dt><dd>{{ __('The site, your account and our emails in English, Finnish and Swedish.') }}</dd></div>
                <div><dt>{{ __('Renewal reminders') }}</dt><dd>{{ __('A reminder before a domain expires, and automatic renewal if you want it.') }}</dd></div>
                <div><dt>{{ __('Names you wait for') }}</dt><dd>{{ __('Somebody has the name you want? We watch it for you, and write when it becomes free.') }}</dd></div>
            </dl>
        </div>
    </section>

    <section class="band" id="transfer">
        <div class="wrap">
            <div class="head">
                <h2>{{ __('Move your domains here.') }}</h2>
                <p>{{ __('A transfer keeps your website and email running. Your DNS stays as it is until you decide to change it.') }}</p>
            </div>
            <ol class="steps">
                <li>
                    <span class="label">{{ __('Step :number', ['number' => 1]) }}</span>
                    <h3>{{ __('Get your transfer code') }}</h3>
                    <p>{{ __("Ask your current registrar for the domain's authorisation code, also called an auth code or transfer key.") }}</p>
                </li>
                <li>
                    <span class="label">{{ __('Step :number', ['number' => 2]) }}</span>
                    <h3>{{ __('Enter it at :brand') }}</h3>
                    <p>{{ __('Sign in, and paste the domain and its code. Many at once are fine too.') }}</p>
                    <p><a href="{{ route('account.transfer-in') }}">{{ __('Move domains here') }}</a></p>
                </li>
                <li>
                    <span class="label">{{ __('Step :number', ['number' => 3]) }}</span>
                    <h3>{{ __('Done') }}</h3>
                    <p>{{ __('The transfer completes once the registry accepts the code. Remaining registration time normally carries over.') }}</p>
                    <p><a href="{{ route('guides.show', ['guide' => 'transfer']) }}">{{ __('How to move a domain') }}</a></p>
                </li>
            </ol>
        </div>
    </section>
@endsection
