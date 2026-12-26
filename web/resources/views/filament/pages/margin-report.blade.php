@php
    use App\Pricing\MarginRow;
    use App\Support\Localization\LocaleFormat;

    $rows = $this->rows();
    $problems = $this->problemCount();
    $losses = $this->promoLosses();
    $labels = [
        MarginRow::OK => 'OK',
        MarginRow::NO_RULE => 'No active markup rule',
        MarginRow::THIN => 'Thin margin',
        MarginRow::NEGATIVE => 'At or below cost',
    ];
@endphp

<x-filament-panels::page>
    @if ($rows === [])
        <p class="text-sm text-gray-500 dark:text-gray-400">
            No wholesale costs are set yet. Add endings and their costs under Catalogue.
        </p>
    @else
        <p @class([
            'text-sm',
            'text-danger-600 dark:text-danger-400' => $problems > 0,
            'text-gray-500 dark:text-gray-400' => $problems === 0,
        ])>
            {{ $problems === 0
                ? 'Every priced ending keeps a margin.'
                : $problems.' of '.count($rows).' priced periods need attention.' }}
        </p>

        @if ($losses !== [])
            <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
                <table class="w-full text-sm">
                    <caption class="px-4 py-3 text-left font-medium text-danger-600 dark:text-danger-400">
                        Promo codes sell {{ count($losses) }} time(s) below cost, for one year{{ count($losses) > 50 ? '. The 50 largest losses:' : ':' }}
                    </caption>
                    <thead class="text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-3 text-left font-medium">Codes</th>
                            <th class="px-4 py-3 text-left font-medium">Ending</th>
                            <th class="px-4 py-3 text-left font-medium">Action</th>
                            <th class="px-4 py-3 text-right font-medium">Cost</th>
                            <th class="px-4 py-3 text-right font-medium">Price</th>
                            <th class="px-4 py-3 text-right font-medium">Margin</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_slice($losses, 0, 50) as $loss)
                            <tr class="border-t border-gray-100 dark:border-white/5">
                                <td class="px-4 py-3 font-medium">{{ $loss->codes }}</td>
                                <td class="px-4 py-3">.{{ $loss->ending }}</td>
                                <td class="px-4 py-3">{{ $loss->action->getLabel() }}</td>
                                <td class="px-4 py-3 text-right">{{ LocaleFormat::money($loss->costCents) }}</td>
                                <td class="px-4 py-3 text-right">{{ LocaleFormat::money($loss->priceCents) }}</td>
                                <td class="px-4 py-3 text-right text-danger-600 dark:text-danger-400">{{ LocaleFormat::money($loss->marginCents()) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
            <table class="w-full text-sm">
                <thead class="text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-3 text-left font-medium">Ending</th>
                        <th class="px-4 py-3 text-left font-medium">Action</th>
                        <th class="px-4 py-3 text-right font-medium">Period</th>
                        <th class="px-4 py-3 text-right font-medium">Cost</th>
                        <th class="px-4 py-3 text-right font-medium">Price</th>
                        <th class="px-4 py-3 text-right font-medium">Margin</th>
                        <th class="px-4 py-3 text-left font-medium">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="border-t border-gray-100 dark:border-white/5">
                            <td class="px-4 py-3 font-medium">.{{ $row->tld }}</td>
                            <td class="px-4 py-3">{{ $row->action->getLabel() }}</td>
                            <td class="px-4 py-3 text-right">{{ $row->years }} y</td>
                            <td class="px-4 py-3 text-right">{{ LocaleFormat::money($row->costCents) }}</td>
                            <td class="px-4 py-3 text-right">{{ $row->priceCents === null ? '—' : LocaleFormat::money($row->priceCents) }}</td>
                            <td class="px-4 py-3 text-right">
                                {{ $row->marginCents === null ? '—' : LocaleFormat::money($row->marginCents) }}
                                @if ($row->marginShare !== null)
                                    <span class="text-gray-500 dark:text-gray-400">({{ number_format($row->marginShare * 100, 1) }} %)</span>
                                @endif
                            </td>
                            <td @class([
                                'px-4 py-3',
                                'text-danger-600 dark:text-danger-400' => in_array($row->problem, [MarginRow::NEGATIVE, MarginRow::NO_RULE], true),
                                'text-warning-600 dark:text-warning-400' => $row->problem === MarginRow::THIN,
                            ])>{{ $labels[$row->problem] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
