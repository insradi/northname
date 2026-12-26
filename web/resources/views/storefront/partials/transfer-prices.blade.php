{{-- What moving a domain here costs (P70), for the endings listed first everywhere. In the guide about transfers as [[transfer-prices]]. --}}
@php
    $money = \App\Support\Localization\LocaleFormat::money(...);
    $direct = \App\Storefront\DomainSearchService::isDirect(...);
    $featured = config()->array('northname.storefront.featured_tlds');
    $rows = \App\Guides\EndingPages::query()->whereIn('name', $featured)->get()
        ->sortBy(fn ($tld) => array_search($tld->name, $featured, true))
        ->map(fn ($tld) => ['tld' => $tld, 'cents' => app(\App\Storefront\EndingPrices::class)->of($tld)['transfer']])
        ->filter(fn ($row) => $row['cents'] !== null);
@endphp
@if ($rows->isNotEmpty())
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th scope="col">{{ __('Ending') }}</th><th scope="col">{{ __('Moving it here') }}</th><th scope="col">{{ __('Its expiry date') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <th scope="row"><a href="{{ route('domains.ending', ['ending' => $row['tld']->name]) }}">.{{ $row['tld']->name }}</a></th>
                        <td>{{ $row['cents'] === 0 ? __('No charge') : $money($row['cents']) }}</td>
                        <td>{{ $direct($row['tld']) ? __('Stays as it is') : __('A year later') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
<p><a href="{{ route('prices') }}">{{ __('All endings and prices') }}</a></p>
