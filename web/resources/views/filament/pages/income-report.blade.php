@php
    use App\Billing\Income\IncomeYear;
    use App\Support\Localization\LocaleFormat;

    $report = $this->report();
    $money = fn (int $cents): string => LocaleFormat::money($cents, 'EUR', 'en');
    $notes = $report->notes();
@endphp

<x-filament-panels::page>
    <div class="flex flex-wrap items-end gap-4">
        <label class="text-sm">
            <span class="mb-1 block text-gray-500 dark:text-gray-400">Year</span>
            <select wire:model.live="year" class="rounded-lg border-gray-300 text-sm dark:border-white/20 dark:bg-gray-900">
                @foreach ($this->years() as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>

        <x-filament::button wire:click="downloadCsv" icon="heroicon-o-arrow-down-tray" color="gray">
            CSV
        </x-filament::button>

        <x-filament::button wire:click="downloadPdf" icon="heroicon-o-document-arrow-down" color="gray">
            PDF for the accountant
        </x-filament::button>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        {{ $report->period() }}{{ $report->complete ? '.' : ', so far.' }}
        Sales are paid orders, without account credit top-ups; refunds are counted when they complete; wholesale cost
        is the registry's cost at checkout for what was delivered. Sums of Northname's own records, not tax advice.
    </p>

    <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
        <table class="w-full text-sm">
            <thead class="text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="px-4 py-3 text-left font-medium">Month</th>
                    <th class="px-4 py-3 text-right font-medium">Sales</th>
                    <th class="px-4 py-3 text-right font-medium">Refunds</th>
                    <th class="px-4 py-3 text-right font-medium">Net sales</th>
                    <th class="px-4 py-3 text-right font-medium">Wholesale cost</th>
                    <th class="px-4 py-3 text-right font-medium">Gross margin</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report->months as $month)
                    <tr class="border-t border-gray-100 dark:border-white/5">
                        <td class="px-4 py-3">{{ $month->name() }}</td>
                        <td class="px-4 py-3 text-right">{{ $money($month->salesCents) }}</td>
                        <td class="px-4 py-3 text-right">{{ $money($month->refundsCents) }}</td>
                        <td class="px-4 py-3 text-right">{{ $money($month->netSalesCents()) }}</td>
                        <td class="px-4 py-3 text-right">{{ $money($month->costCents()) }}</td>
                        <td @class([
                            'px-4 py-3 text-right',
                            'text-danger-600 dark:text-danger-400' => $month->marginCents() < 0,
                        ])>{{ $money($month->marginCents()) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="border-t border-gray-300 font-medium dark:border-white/20">
                    <td class="px-4 py-3">{{ $report->year }}</td>
                    <td class="px-4 py-3 text-right">{{ $money($report->salesCents()) }}</td>
                    <td class="px-4 py-3 text-right">{{ $money($report->refundsCents()) }}</td>
                    <td class="px-4 py-3 text-right">{{ $money($report->netSalesCents()) }}</td>
                    <td class="px-4 py-3 text-right">{{ $money($report->costCents()) }}</td>
                    <td class="px-4 py-3 text-right">{{ $money($report->marginCents()) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="grid gap-4 md:grid-cols-3">
        <div class="rounded-xl border border-gray-200 bg-white p-4 text-sm dark:border-white/10 dark:bg-gray-900">
            <div class="mb-2 font-medium">Wholesale cost by registry</div>
            @foreach ($report->costByRegistry() as $registry => $cents)
                <div class="flex justify-between py-1">
                    <span>{{ IncomeYear::REGISTRIES[$registry] }}</span>
                    <span>{{ $money($cents) }}</span>
                </div>
            @endforeach
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 text-sm dark:border-white/10 dark:bg-gray-900">
            <div class="mb-2 font-medium">Money received</div>
            @foreach ($report->receivedByMethod as $method => $cents)
                <div class="flex justify-between py-1">
                    <span>{{ IncomeYear::METHODS[$method] }}</span>
                    <span>{{ $money($cents) }}</span>
                </div>
            @endforeach
            <p class="mt-2 text-gray-500 dark:text-gray-400">
                Top-ups included. Gateway fees are not recorded here: they are on PayPal's and the bank's statements.
            </p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 text-sm dark:border-white/10 dark:bg-gray-900">
            <div class="mb-2 font-medium">Account credit held by customers</div>
            <div class="flex justify-between py-1">
                <span>{{ $report->from->format('j F Y') }}</span>
                <span>{{ $money($report->creditHeldAtStartCents) }}</span>
            </div>
            <div class="flex justify-between py-1">
                <span>{{ $report->until->format('j F Y') }}</span>
                <span>{{ $money($report->creditHeldAtEndCents) }}</span>
            </div>
            <p class="mt-2 text-gray-500 dark:text-gray-400">
                VAT {{ $report->vatCents === 0 ? 'was not charged' : 'charged: '.$money($report->vatCents) }}.
                Net sales are {{ $report->thresholdPercent() }} % of the {{ $money($report->thresholdCents) }} VAT
                registration threshold.
            </p>
        </div>
    </div>

    @if ($notes !== [])
        <div class="rounded-xl border border-gray-200 bg-white p-4 text-sm dark:border-white/10 dark:bg-gray-900">
            <div class="mb-2 font-medium">Not in the sums above</div>
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($notes as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</x-filament-panels::page>
